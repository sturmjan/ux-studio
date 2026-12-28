<?php
/**
 * Form Builder REST controller.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Forms;

use UxStudio\Core\ActivityLog;
use UxStudio\Modules\AiAssistant\UsageLimiter;
use UxStudio\Modules\BotThrottle\Guard;
use UxStudio\Rest\Controller;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Admin routes (capability-gated, nonce via wp_rest as usual) manage form
 * definitions and the submissions archive. `/forms/submit` is the one public
 * route - registered directly (permission_callback => '__return_true') and
 * exempted from the login-required REST lockdown via the
 * uxstudio_rest_public_routes filter (see Module::allow_public_routes()).
 */
final class RestController extends Controller {

	private Module $module;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function register_routes(): void {
		$cap = $this->module->capability();

		$this->route( '/forms', 'GET', array( $this, 'list_forms' ), array(), $cap );
		// Picker for the "create_post" action's post-type select (PLAN.md 20.11/F4).
		$this->route( '/forms/post-types', 'GET', array( $this, 'list_post_type_options' ), array(), $cap );
		// Lightweight picker for the Gutenberg block (20.11/F2) - deliberately
		// `edit_posts`, not `manage_options`: any content editor placing a
		// block must be able to choose a form even without full form-builder access.
		$this->route( '/forms/options', 'GET', array( $this, 'list_form_options' ), array(), 'edit_posts' );
		$this->route( '/forms', 'POST', array( $this, 'create_form' ), array(), $cap );
		// Template gallery of the "new form" screen (PLAN.md 20.12): read-only catalog + creation from a template.
		// Pages for the redirect picker, IDs already set in Pixel & Tag Manager, may this user edit the script (0.7.3).
		$this->route( '/forms/after-submit-context', 'GET', array( $this, 'after_submit_context' ), array(), $cap );
		$this->route( '/forms/templates', 'GET', array( $this, 'list_templates' ), array(), $cap );
		$this->route(
			'/forms/from-template',
			'POST',
			array( $this, 'create_from_template' ),
			array(
				'template' => array( 'required' => true, 'type' => 'string' ),
				'title'    => array( 'required' => false, 'type' => 'string' ),
			),
			$cap
		);
		$this->route( '/forms/(?P<id>\d+)', 'GET', array( $this, 'get_form' ), $this->id_arg(), $cap );
		$this->route( '/forms/(?P<id>\d+)', 'POST', array( $this, 'update_form' ), $this->id_arg(), $cap );
		$this->route( '/forms/(?P<id>\d+)', 'DELETE', array( $this, 'delete_form' ), $this->id_arg(), $cap );
		$this->route( '/forms/(?P<id>\d+)/delete-with-submissions', 'POST', array( $this, 'delete_form_and_submissions' ), $this->id_arg(), $cap );
		$this->route_readonly( '/forms/(?P<id>\d+)/preview-email', array( $this, 'preview_email' ), $this->id_arg(), $cap );
		$this->route_readonly( '/forms/(?P<id>\d+)/preview-after-submit', array( $this, 'preview_after_submit' ), $this->id_arg(), $cap );
		// Live preview of the unsaved builder state (PLAN.md 50.4): draws HTML, writes nothing.
		$this->route_readonly( '/forms/(?P<id>\d+)/preview', array( $this, 'preview_form' ), $this->id_arg(), $cap );
		$this->route( '/forms/(?P<id>\d+)/revisions', 'GET', array( $this, 'list_revisions' ), $this->id_arg(), $cap );
		$this->route(
			'/forms/(?P<id>\d+)/revisions/(?P<revision_id>\d+)/restore',
			'POST',
			array( $this, 'restore_revision' ),
			array(
				'id'          => array( 'required' => true, 'type' => 'integer' ),
				'revision_id' => array( 'required' => true, 'type' => 'integer' ),
			),
			$cap
		);
		// AI drafts fields only (no side effects besides an AI-usage log entry),
		// but it does spend AI tokens - route(), not route_readonly() (see the
		// docblock on route_readonly() for why that distinction matters).
		$this->route( '/forms/(?P<id>\d+)/ai-generate', 'POST', array( $this, 'ai_generate' ), $this->id_arg(), $cap );
		// Can the generator run here (module on, API key set)? Reads settings only, never calls the AI.
		$this->route( '/forms/ai-status', 'GET', array( $this, 'ai_status' ), array(), $cap );
		// Which CAPTCHA the field uses (FormsCaptcha) and the button that fetches keys from UX1 Network app.
		// Provisioning writes the site-wide CAPTCHA keys of the Security module, so it needs manage_options.
		$this->route( '/forms/captcha/status', 'GET', array( $this, 'captcha_status' ), array(), $cap );
		$this->route( '/forms/captcha/provision', 'POST', array( $this, 'captcha_provision' ), array(), 'manage_options' );

		$this->route( '/forms/submissions', 'GET', array( $this, 'list_submissions' ), array(), $cap );
		$this->route( '/forms/submissions/export', 'GET', array( $this, 'export_submissions' ), array(), $cap );
		$this->route( '/forms/submissions/(?P<id>\d+)', 'GET', array( $this, 'get_submission' ), $this->id_arg(), $cap );
		$this->route( '/forms/submissions/(?P<id>\d+)', 'DELETE', array( $this, 'delete_submission' ), $this->id_arg(), $cap );
		$this->route( '/forms/submissions/(?P<id>\d+)/status', 'POST', array( $this, 'set_submission_status' ), $this->id_arg(), $cap );
		$this->route( '/forms/submissions/(?P<id>\d+)/resend', 'POST', array( $this, 'resend_submission' ), $this->id_arg(), $cap );
		$this->route(
			'/forms/submissions/(?P<id>\d+)/files/(?P<file_id>\d+)',
			'GET',
			array( $this, 'download_file' ),
			array(
				'id'      => array( 'required' => true, 'type' => 'integer' ),
				'file_id' => array( 'required' => true, 'type' => 'integer' ),
			),
			$cap
		);

		register_rest_route(
			self::NS,
			'/forms/submit',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'submit' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array( 'required' => true ),
				),
			)
		);
	}

	private function id_arg(): array {
		return array( 'id' => array( 'required' => true, 'type' => 'integer' ) );
	}

	// =====================================================================
	// Form CRUD
	// =====================================================================

	public function list_forms(): WP_REST_Response {
		return $this->ok( $this->module->list_forms() );
	}

	public function list_form_options(): WP_REST_Response {
		return $this->ok( $this->module->list_form_options() );
	}

	public function list_post_type_options(): WP_REST_Response {
		return $this->ok( $this->module->list_post_type_options() );
	}

	public function create_form( WP_REST_Request $request ) {
		$form = $this->module->create_form( (array) $request->get_json_params() );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_invalid', __( 'A form title is required.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		return $this->ok( $form );
	}

	public function list_templates(): WP_REST_Response {
		return $this->ok( $this->module->list_templates() );
	}

	public function create_from_template( WP_REST_Request $request ) {
		$form = $this->module->create_from_template( (string) $request->get_param( 'template' ), (string) $request->get_param( 'title' ) );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_template_unknown', __( 'This template does not exist.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( $form );
	}

	public function get_form( WP_REST_Request $request ) {
		$form = $this->module->get_form( (int) $request->get_param( 'id' ) );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'Form not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( $form );
	}

	public function update_form( WP_REST_Request $request ) {
		$form = $this->module->update_form( (int) $request->get_param( 'id' ), (array) $request->get_json_params() );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'Form not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( $form );
	}

	public function delete_form( WP_REST_Request $request ) {
		$deleted = $this->module->delete_form( (int) $request->get_param( 'id' ) );
		if ( ! $deleted ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'Form not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( array( 'deleted' => true ) );
	}

	public function delete_form_and_submissions( WP_REST_Request $request ) {
		$deleted = $this->module->delete_form_and_submissions( (int) $request->get_param( 'id' ) );
		if ( ! $deleted ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'Form not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( array( 'deleted' => true ) );
	}

	public function preview_email( WP_REST_Request $request ) {
		$form = $this->module->get_form( (int) $request->get_param( 'id' ) );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'Form not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$action = (array) $request->get_json_params();
		return $this->ok( $this->module->preview_email( $form, $action ) );
	}

	public function preview_form( WP_REST_Request $request ) {
		$saved = $this->module->get_form( (int) $request->get_param( 'id' ) );
		if ( null === $saved ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'Form not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$form = Preview::form( $saved, (array) $request->get_json_params(), $this->module );
		return $this->ok( array( 'document' => Preview::document( $form ) ) );
	}

	public function after_submit_context(): WP_REST_Response {
		return $this->ok( $this->module->after_submit_context() );
	}

	public function preview_after_submit( WP_REST_Request $request ) {
		$form = $this->module->get_form( (int) $request->get_param( 'id' ) );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'Form not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$body   = (array) $request->get_json_params();
		$scheme = 'dark' === ( $body['scheme'] ?? '' ) ? 'dark' : 'light';
		return $this->ok( $this->module->preview_after_submit( $form, (array) ( $body['config'] ?? array() ), $scheme ) );
	}

	// =====================================================================
	// Revisions (PLAN.md 20.11/F3)
	// =====================================================================

	public function list_revisions( WP_REST_Request $request ): WP_REST_Response {
		return $this->ok( $this->module->list_revisions( (int) $request->get_param( 'id' ) ) );
	}

	public function restore_revision( WP_REST_Request $request ) {
		$form = $this->module->restore_revision( (int) $request->get_param( 'id' ), (int) $request->get_param( 'revision_id' ) );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_revision_not_found', __( 'Revision not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( $form );
	}

	// =====================================================================
	// AI-assisted field generation (PLAN.md 20.11/F3)
	// =====================================================================

	public function captcha_status(): WP_REST_Response {
		return $this->ok( FormsCaptcha::status() );
	}

	/**
	 * POST forms/captcha/provision: keys for this site from UX1 Network app. The error text of UX1 Network
	 * app is passed on as it is; no secret ever leaves in a response.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function captcha_provision() {
		$result = FormsCaptcha::provision();
		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}

	public function ai_status(): WP_REST_Response {
		return $this->ok( Module::ai_status() );
	}

	public function ai_generate( WP_REST_Request $request ) {
		$limit_error = UsageLimiter::check();
		if ( null !== $limit_error ) {
			return new WP_Error( 'uxstudio_usage_limited', $limit_error, array( 'status' => 429 ) );
		}

		$description = mb_substr( sanitize_textarea_field( (string) $request->get_param( 'description' ) ), 0, \UxStudio\Modules\AiAssistant\ContentGenerator::FORM_PROMPT_MAX );
		$fields      = $this->module->generate_ai_fields( (int) $request->get_param( 'id' ), $description, (bool) $request->get_param( 'multistep' ) );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		return $this->ok( array( 'fields' => $fields ) );
	}

	// =====================================================================
	// Submissions archive (admin)
	// =====================================================================

	public function list_submissions( WP_REST_Request $request ): WP_REST_Response {
		$result = Submissions::query( $this->submission_query_args( $request ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) ?: 1 );
		$per_page = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ?: 20 ) );

		return $this->ok(
			$result['items'],
			array(
				'total'    => $result['total'],
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
	}

	public function get_submission( WP_REST_Request $request ) {
		$id         = (int) $request->get_param( 'id' );
		$submission = Submissions::get( $id );
		if ( null === $submission ) {
			return new WP_Error( 'uxstudio_forms_sub_not_found', __( 'Submission not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$submission['files']      = Submissions::files_for( $id );
		$submission['action_log'] = Actions::log_for_submission( $id );

		if ( 'unread' === $submission['status'] ) {
			Submissions::set_status( $id, 'read' );
			$submission['status'] = 'read';
		}

		return $this->ok( $submission );
	}

	public function set_submission_status( WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		if ( ! Submissions::set_status( $id, $status ) ) {
			return new WP_Error( 'uxstudio_forms_status_invalid', __( 'Invalid status or submission not found.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		ActivityLog::log( 'forms', 'status', 'submission', $id, array( 'status' => $status ) );
		return $this->ok( array( 'status' => $status ) );
	}

	public function delete_submission( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( ! Submissions::delete( $id ) ) {
			return new WP_Error( 'uxstudio_forms_sub_not_found', __( 'Submission not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		ActivityLog::log( 'forms', 'delete', 'submission', $id );
		return $this->ok( array( 'deleted' => true ) );
	}

	public function resend_submission( WP_REST_Request $request ) {
		$id         = (int) $request->get_param( 'id' );
		$submission = Submissions::get( $id );
		if ( null === $submission ) {
			return new WP_Error( 'uxstudio_forms_sub_not_found', __( 'Submission not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$form = $this->module->get_form( $submission['form_id'] );
		if ( null === $form ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'The parent form no longer exists.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		Actions::resend( $form, $submission );
		return $this->ok( array( 'log' => Actions::log_for_submission( $id ) ) );
	}

	public function export_submissions( WP_REST_Request $request ): WP_REST_Response {
		$rows = Submissions::query_raw_for_export( $this->submission_query_args( $request ) );
		$form_id = (int) $request->get_param( 'form_id' );
		$name    = $form_id ? sanitize_title( (string) ( $this->module->get_form( $form_id )['title'] ?? 'form' ) ) : 'uxstudio-forms';
		ActivityLog::log( 'forms', 'export', 'submissions', $form_id, array( 'count' => count( $rows ) ) );
		Csv::stream( $rows, $name . '-' . gmdate( 'Y-m-d' ) . '.csv' );
		exit; // Csv::stream() already exits; kept as an explicit safety net.
	}

	public function download_file( WP_REST_Request $request ) {
		$submission_id = (int) $request->get_param( 'id' );
		$file_id       = (int) $request->get_param( 'file_id' );

		$submission = Submissions::get( $submission_id );
		if ( null === $submission ) {
			return new WP_Error( 'uxstudio_forms_sub_not_found', __( 'Submission not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}

		$file = null;
		foreach ( Submissions::files_for( $submission_id ) as $candidate ) {
			if ( (int) $candidate['id'] === $file_id ) {
				$file = $candidate;
				break;
			}
		}
		if ( null === $file ) {
			return new WP_Error( 'uxstudio_forms_file_not_found', __( 'File not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}

		ActivityLog::log( 'forms', 'file_download', 'submission', $submission_id, array( 'field' => $file['field_key'] ) );
		FileStorage::stream( (string) $file['stored_path'], (string) $file['original_name'], (string) $file['mime'] );
		exit; // FileStorage::stream() already exits; kept as an explicit safety net.
	}

	/**
	 * @return array{form_id:int,status:string,q:string,from:string,to:string,page:int,per_page:int}
	 */
	private function submission_query_args( WP_REST_Request $request ): array {
		return array(
			'form_id'  => (int) $request->get_param( 'form_id' ),
			'status'   => sanitize_key( (string) $request->get_param( 'status' ) ),
			'q'        => sanitize_text_field( (string) $request->get_param( 'q' ) ),
			'from'     => sanitize_text_field( (string) $request->get_param( 'from' ) ),
			'to'       => sanitize_text_field( (string) $request->get_param( 'to' ) ),
			'page'     => (int) $request->get_param( 'page' ) ?: 1,
			'per_page' => (int) $request->get_param( 'per_page' ) ?: 20,
		);
	}

	// =====================================================================
	// Public submit
	// =====================================================================

	/**
	 * Public, unauthenticated. Anti-abuse layers, in order: burst rate limit
	 * (BotThrottle\Guard, shared infra - see PLAN.md 20.8), honeypot (always
	 * on, checked inside Submissions::submit()), then CAPTCHA if the form
	 * has a captcha field and a provider is configured.
	 */
	public function submit( WP_REST_Request $request ) {
		if ( Guard::exceeded( 'forms_submit', 20, 60, 300 ) ) {
			return new WP_Error( 'uxstudio_forms_rate_limited', __( 'Too many submissions, please try again later.', 'ux-studio' ), array( 'status' => 429 ) );
		}

		$form_id = (int) $request->get_param( 'id' );
		$form    = $this->module->get_form( $form_id );
		if ( null === $form || 'active' !== $form['status'] ) {
			return new WP_Error( 'uxstudio_forms_not_found', __( 'This form is not available.', 'ux-studio' ), array( 'status' => 404 ) );
		}

		if ( $this->form_has_captcha( $form ) ) {
			$why = FormsCaptcha::verify( (int) $form['id'] );
			if ( '' !== $why ) {
				return new WP_Error( 'uxstudio_forms_captcha', $why, array( 'status' => 422 ) );
			}
		}

		$raw_data = $request->get_param( 'data' );
		$input    = is_array( $raw_data ) ? $raw_data : (array) json_decode( (string) $raw_data, true );
		$files    = $request->get_file_params();
		$honeypot = (string) $request->get_param( Submissions::HONEYPOT_FIELD );

		$result = Submissions::submit( $form, $input, $files, $honeypot );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$redirect = '';
		if ( empty( $result['discarded'] ) ) {
			Stats::record_submission( (int) $form['id'] );
			Actions::run( $form, $result );
			$redirect = AfterSubmit::redirect_url( $form );
		} else {
			// A discarded (honeypot) submission looks like a success to the sender but is never counted as a conversion.
			$result['id'] = 0;
		}

		$response = AfterSubmit::response( $form, $result );
		if ( '' !== $redirect ) {
			$response['mode'] = 'redirect';
		} elseif ( 'redirect' === $response['mode'] ) {
			// The redirect target is gone (trashed page, empty address): show the thank-you instead of nothing.
			$response['mode'] = 'replace';
		}

		return $this->ok(
			array_merge(
				$response,
				array(
					// Plain text, as before 0.7.3, for anybody still reading `message`.
					'message'  => (string) ( $form['settings']['success_text'] ?? AfterSubmit::default_message() ),
					'redirect' => '' !== $redirect ? $redirect : null,
				)
			)
		);
	}

	private function form_has_captcha( array $form ): bool {
		foreach ( (array) $form['fields'] as $field ) {
			if ( 'captcha' === ( $field['type'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}
}
