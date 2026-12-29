<?php
/**
 * Form Builder module - definitions, public rendering (shortcode) and the
 * submissions archive. See PLAN.md §20 for the full design.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Forms;

use UxStudio\Core\ActivityLog;
use UxStudio\Core\DB;
use UxStudio\Modules\BaseModule;

defined( 'ABSPATH' ) || exit;

/**
 * Forms are stored in their own tables (not CPT+postmeta) - they are
 * configuration+data, same reasoning as Destima's sister module. Definitions
 * live in uxstudio_forms; every submission snapshots the field labels/types
 * it was answered against so the archive stays readable even after the form
 * is edited or deleted (see Submissions/PLAN.md 20.3).
 */
final class Module extends BaseModule {

	/** Schema version for this module's own tables. */
	private const DB_VERSION = 3;

	/** Multi-step progress indicators: segments, numbered circles with titles, a filling bar, or none. */
	public const PROGRESS_STYLES = array( 'steps', 'numbers', 'bar', 'none' );

	/** Form shells, see sanitize_settings(). */
	public const LAYOUTS = array( 'plain', 'card', 'inline' );

	public function boot(): void {
		DB::ensure_module_tables( 'forms', self::DB_VERSION, array( $this, 'migrate' ) );

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'init', array( $this, 'register_shortcode' ) );
		// After init, so the labels can be translated; the CSP header is sent later (send_headers).
		add_action( 'init', array( InlineScripts::class, 'register' ) );
		add_filter( 'uxstudio_rest_public_routes', array( $this, 'allow_public_routes' ) );
		add_action( 'ux_studio/admin_assets', array( $this, 'enqueue_editor' ) );

		DashboardWidget::register();
		GutenbergBlock::register( $this );
		// Only ever fires when Elementor itself calls it - see ElementorWidget's
		// class docblock for why that makes the `extends \Elementor\Widget_Base`
		// safe without Elementor being present (PLAN.md 20.7/F3). The class must
		// not be touched before that hook: loading it without Elementor's base
		// class is a fatal error that disabled the whole module.
		add_action(
			'elementor/widgets/register',
			function ( $widgets_manager ): void {
				ElementorWidget::register_with( $this, $widgets_manager );
			}
		);

		// Optional per-form GDPR/retention auto-cleanup (PLAN.md 20.2/20.6/F4) -
		// archive stays permanent by default, this sweep only ever touches a
		// form that explicitly opted in via `retention_days` (Retention::run()).
		add_action( Retention::CRON_HOOK, array( Retention::class, 'run' ) );
		Retention::ensure_cron_scheduled();
		add_action( Retention::CRON_HOOK, array( Stats::class, 'prune' ) );
	}

	/** Create or upgrade the tables also while the module is off (the migration wizard writes into them). */
	public static function ensure_tables(): void {
		DB::ensure_module_tables( 'forms', self::DB_VERSION, array( new self( 'forms', array() ), 'migrate' ) );
	}

	/**
	 * @param int $from Previously installed schema version (0 = fresh install).
	 */
	public function migrate( int $from ): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_forms (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				title VARCHAR(190) NOT NULL DEFAULT '',
				description TEXT NULL,
				fields_json LONGTEXT NOT NULL,
				settings_json LONGTEXT NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				created_by BIGINT UNSIGNED NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY status (status)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_form_submissions (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id BIGINT UNSIGNED NOT NULL,
				form_title VARCHAR(190) NOT NULL DEFAULT '',
				values_json LONGTEXT NOT NULL,
				fields_snapshot_json LONGTEXT NOT NULL,
				meta_json LONGTEXT NULL,
				search_text MEDIUMTEXT NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'unread',
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY form_id (form_id),
				KEY status (status),
				KEY created_at (created_at),
				FULLTEXT KEY search_text (search_text)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_form_submission_files (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				submission_id BIGINT UNSIGNED NOT NULL,
				field_key VARCHAR(190) NOT NULL DEFAULT '',
				original_name VARCHAR(255) NOT NULL DEFAULT '',
				stored_path VARCHAR(500) NOT NULL DEFAULT '',
				mime VARCHAR(100) NOT NULL DEFAULT '',
				size INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY submission_id (submission_id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_form_action_log (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				submission_id BIGINT UNSIGNED NOT NULL,
				action_type VARCHAR(30) NOT NULL DEFAULT '',
				status VARCHAR(10) NOT NULL DEFAULT '',
				detail TEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY submission_id (submission_id)
			) {$charset};"
		);

		// v2 (F3, PLAN.md 20.11): form definition revision history.
		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_form_revisions (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id BIGINT UNSIGNED NOT NULL,
				title VARCHAR(190) NOT NULL DEFAULT '',
				fields_json LONGTEXT NOT NULL,
				settings_json LONGTEXT NOT NULL,
				created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY form_id (form_id)
			) {$charset};"
		);

		// v3 (PLAN.md 50.4): daily statistics counters.
		Stats::migrate();
	}

	public function register_rest_routes(): void {
		( new RestController( $this ) )->register_routes();
		( new StatsRestController( $this ) )->register_routes();
	}

	public function rest_controller(): ?string {
		return RestController::class;
	}

	public function capability(): string {
		return 'manage_options';
	}

	/**
	 * The public submit route has no logged-in user - it must stay reachable
	 * even when Security Optimization restricts the whole REST API to
	 * logged-in requests (see SecurityOptimization\Module::is_public_rest_route()).
	 *
	 * @param mixed $routes Route prefixes already registered as public.
	 */
	public function allow_public_routes( $routes ): array {
		$routes   = is_array( $routes ) ? $routes : array();
		$routes[] = '/uxstudio/v1/forms/submit';
		$routes[] = '/uxstudio/v1/forms/hit';
		return $routes;
	}

	public function register_shortcode(): void {
		add_shortcode( 'uxstudio_form', array( $this, 'render_shortcode' ) );
	}

	// =====================================================================
	// Form CRUD
	// =====================================================================

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function list_forms(): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT id, title, description, status, created_at, updated_at FROM {$wpdb->prefix}uxstudio_forms ORDER BY updated_at DESC", ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		return array_map(
			function ( array $row ): array {
				global $wpdb;
				$count = (int) $wpdb->get_var(
					$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}uxstudio_form_submissions WHERE form_id = %d AND status != 'trash'", $row['id'] )
				);
				$unread = (int) $wpdb->get_var(
					$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}uxstudio_form_submissions WHERE form_id = %d AND status = 'unread'", $row['id'] )
				);
				return array(
					'id'               => (int) $row['id'],
					'title'            => (string) $row['title'],
					'description'      => (string) $row['description'],
					'status'           => (string) $row['status'],
					'created_at'       => (string) $row['created_at'],
					'updated_at'       => (string) $row['updated_at'],
					'submissions'      => $count,
					'unread'           => $unread,
				);
			},
			$rows
		);
	}

	public function get_form( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}uxstudio_forms WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $this->row_to_array( $row ) : null;
	}

	/**
	 * @param array $data { title, description, fields, settings, status }.
	 */
	public function create_form( array $data ): ?array {
		$title = sanitize_text_field( (string) ( $data['title'] ?? '' ) );
		if ( '' === $title ) {
			return null;
		}

		$settings = $this->guard_settings( (array) ( $data['settings'] ?? array() ), array() );

		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->insert(
			"{$wpdb->prefix}uxstudio_forms",
			array(
				'title'         => $title,
				'description'   => sanitize_textarea_field( (string) ( $data['description'] ?? '' ) ),
				'fields_json'   => wp_json_encode( Fields::sanitize_fields( $data['fields'] ?? array() ) ),
				'settings_json' => wp_json_encode( $this->sanitize_settings( $settings ) ),
				'status'        => $this->sanitize_status( $data['status'] ?? 'draft' ),
				'created_by'    => get_current_user_id(),
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		$id = (int) $wpdb->insert_id;
		if ( $id > 0 ) {
			ActivityLog::log( 'forms', 'create', 'form', $id );
			InlineScripts::rebuild();
		}
		return $this->get_form( $id );
	}

	/**
	 * Settings about to be written: the custom "after submit" script is only taken from a user who may add scripts
	 * to the site (AfterSubmit::user_can_edit_script()); anybody else keeps the stored script, whatever they send.
	 *
	 * @param array $incoming Settings from the client (or a revision).
	 * @param array $existing Stored settings, empty for a new form.
	 * @return array<string, mixed>
	 */
	public function guard_settings( array $incoming, array $existing ): array {
		$incoming['tracking'] = AfterSubmit::guard_tracking(
			$incoming['tracking'] ?? null,
			$existing['tracking'] ?? null,
			AfterSubmit::user_can_edit_script()
		);
		return $incoming;
	}

	/**
	 * Gallery data for the "new form" screen (PLAN.md 20.12).
	 *
	 * @return array{categories:array,templates:array}
	 */
	public function list_templates(): array {
		return array(
			'categories' => Templates::categories(),
			'templates'  => Templates::catalog(),
		);
	}

	/**
	 * Creates a form from a template through create_form(), so fields,
	 * settings and actions pass the same sanitizing as any other save.
	 *
	 * @param string $template_id Template id.
	 * @param string $title       Form name; '' = the template's title.
	 */
	public function create_from_template( string $template_id, string $title = '' ): ?array {
		$payload = Templates::payload( sanitize_key( $template_id ), sanitize_text_field( $title ) );
		if ( null === $payload ) {
			return null;
		}
		return $this->create_form( $payload );
	}

	/**
	 * WP's own editor (TinyMCE + media buttons) for the WYSIWYG message of the
	 * e-mail actions, loaded on the UX1 Studio screen only while this module is on.
	 */
	public function enqueue_editor(): void {
		wp_enqueue_editor();
		// CodeMirror for the custom "after submit" script; false when the user turned syntax highlighting off.
		if ( function_exists( 'wp_enqueue_code_editor' ) ) {
			wp_enqueue_code_editor( array( 'type' => 'application/javascript' ) );
		}
	}

	/**
	 * @param array $data Partial update payload.
	 */
	public function update_form( int $id, array $data ): ?array {
		$existing = $this->get_form( $id );
		if ( null === $existing ) {
			return null;
		}

		// Snapshot the state that is about to be replaced - but only when the
		// definition itself (title/fields/settings) actually changes; a
		// status-only toggle (e.g. draft -> active) isn't a definition edit
		// and would just spam the history (PLAN.md 20.11/F3 Revisions).
		if ( array_key_exists( 'title', $data ) || array_key_exists( 'fields', $data ) || array_key_exists( 'settings', $data ) ) {
			Revisions::snapshot( $id, $existing );
		}

		global $wpdb;
		$update = array( 'updated_at' => current_time( 'mysql' ) );
		$format = array( '%s' );

		if ( array_key_exists( 'title', $data ) ) {
			$title = sanitize_text_field( (string) $data['title'] );
			if ( '' === $title ) {
				return null;
			}
			$update['title'] = $title;
			$format[]         = '%s';
		}
		if ( array_key_exists( 'description', $data ) ) {
			$update['description'] = sanitize_textarea_field( (string) $data['description'] );
			$format[]               = '%s';
		}
		if ( array_key_exists( 'fields', $data ) ) {
			$update['fields_json'] = wp_json_encode( Fields::sanitize_fields( $data['fields'] ) );
			$format[]               = '%s';
		}
		if ( array_key_exists( 'settings', $data ) ) {
			$update['settings_json'] = wp_json_encode( $this->sanitize_settings( $this->guard_settings( (array) $data['settings'], (array) $existing['settings'] ) ) );
			$format[]                 = '%s';
		}
		if ( array_key_exists( 'status', $data ) ) {
			$update['status'] = $this->sanitize_status( $data['status'] );
			$format[]          = '%s';
		}

		$wpdb->update( "{$wpdb->prefix}uxstudio_forms", $update, array( 'id' => $id ), $format, array( '%d' ) );
		ActivityLog::log( 'forms', 'update', 'form', $id );
		InlineScripts::rebuild();

		return $this->get_form( $id );
	}

	/**
	 * Deletes only the form definition. Submissions are kept on purpose
	 * (PLAN.md 20.3) - clearing them is a separate, explicit archive action.
	 */
	public function delete_form( int $id ): bool {
		if ( null === $this->get_form( $id ) ) {
			return false;
		}
		global $wpdb;
		$deleted = false !== $wpdb->delete( "{$wpdb->prefix}uxstudio_forms", array( 'id' => $id ), array( '%d' ) );
		if ( $deleted ) {
			// Unlike submissions (kept on purpose, PLAN.md 20.3), revision
			// history has no value once the definition it documents is gone.
			Revisions::delete_for_form( $id );
			Stats::delete_for_form( $id );
			ActivityLog::log( 'forms', 'delete', 'form', $id );
			InlineScripts::rebuild();
		}
		return $deleted;
	}

	/**
	 * Also deletes all of the form's submissions + attached files. Called
	 * from a dedicated REST route so the UI can require explicit, separate
	 * confirmation from a plain "delete form" action.
	 */
	public function delete_form_and_submissions( int $id ): bool {
		Submissions::delete_for_form( $id );
		return $this->delete_form( $id );
	}

	// =====================================================================
	// Revisions (PLAN.md 20.11/F3)
	// =====================================================================

	/**
	 * @return array<int, array{id:int,title:string,field_count:int,created_by:int,created_by_name:string,created_at:string}>
	 */
	public function list_revisions( int $form_id ): array {
		return Revisions::list_for( $form_id );
	}

	/**
	 * Restores an older revision as the form's live definition. Snapshots the
	 * current (about-to-be-discarded) state first, so restoring is itself
	 * just another entry in the history - never a one-way, unrecoverable action.
	 */
	public function restore_revision( int $form_id, int $revision_id ): ?array {
		$existing = $this->get_form( $form_id );
		if ( null === $existing ) {
			return null;
		}
		$revision = Revisions::get( $form_id, $revision_id );
		if ( null === $revision ) {
			return null;
		}

		Revisions::snapshot( $form_id, $existing );

		global $wpdb;
		$wpdb->update(
			"{$wpdb->prefix}uxstudio_forms",
			array(
				'title'         => $revision['title'],
				'fields_json'   => wp_json_encode( Fields::sanitize_fields( $revision['fields'] ) ),
				'settings_json' => wp_json_encode( $this->sanitize_settings( $this->guard_settings( (array) $revision['settings'], (array) $existing['settings'] ) ) ),
				'updated_at'    => current_time( 'mysql' ),
			),
			array( 'id' => $form_id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		ActivityLog::log( 'forms', 'restore_revision', 'form', $form_id, array( 'revision_id' => $revision_id ) );
		InlineScripts::rebuild();

		return $this->get_form( $form_id );
	}

	// =====================================================================
	// AI-assisted field generation (PLAN.md 20.11/F3)
	// =====================================================================

	/**
	 * Can the generator run on this site right now? The AI Assistant module must be on and the default provider
	 * must have an API key. Never calls the AI.
	 *
	 * @return array{available:bool,reason:string,provider:string} reason: '' | module_off | no_key.
	 */
	public static function ai_status(): array {
		$modules = \UxStudio\Plugin::instance()->modules ?? null;
		if ( ! $modules || ! in_array( 'ai-assistant', $modules->enabled_ids(), true ) ) {
			return array(
				'available' => false,
				'reason'    => 'module_off',
				'provider'  => '',
			);
		}
		$provider = (string) ( new \UxStudio\Core\Settings( 'uxstudio_ai_assistant' ) )->get( 'default_provider', 'claude' );
		if ( ! \UxStudio\Modules\AiAssistant\ProviderFactory::has_api_key( $provider ) ) {
			return array(
				'available' => false,
				'reason'    => 'no_key',
				'provider'  => $provider,
			);
		}
		return array(
			'available' => true,
			'reason'    => '',
			'provider'  => $provider,
		);
	}

	/**
	 * Drafts fields from a plain-language description via the plugin's
	 * shared AI core (AiAssistant\ContentGenerator - no bespoke AI client
	 * here) and sanitizes the result through the exact same allowlist real
	 * builder input goes through, so an AI response can never smuggle an
	 * invalid type or a key collision into a form (PLAN.md 20.8 baseline:
	 * server-side validation always, never trust the input - AI output is
	 * just another untrusted input).
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error Sanitized field definitions, or an error.
	 */
	public function generate_ai_fields( int $form_id, string $description, bool $multistep = false ) {
		$status = self::ai_status();
		if ( ! $status['available'] ) {
			return new \WP_Error(
				'uxstudio_forms_ai_unavailable',
				'module_off' === $status['reason']
					? __( 'The AI Assistant module is off. Switch it on to use AI form generation.', 'ux-studio' )
					: __( 'No API key is set for the AI Assistant. Add one in the AI Assistant settings to use AI form generation.', 'ux-studio' ),
				array(
					'status' => 424,
					'reason' => $status['reason'],
				)
			);
		}

		$form          = $this->get_form( $form_id );
		$existing_keys = null !== $form ? wp_list_pluck( (array) $form['fields'], 'key' ) : array();

		try {
			$generator = new \UxStudio\Modules\AiAssistant\ContentGenerator();
			$result    = $generator->generate_form_fields( $description, $multistep );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'uxstudio_forms_ai_failed', $e->getMessage(), array( 'status' => 400 ) );
		}

		$raw_fields = array();
		foreach ( (array) ( $result['fields'] ?? array() ) as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			// The AI returns options as plain strings; Fields::sanitize_field()
			// already accepts that shape (see sanitize_options()).
			$raw_fields[] = $field;
		}

		return Fields::sanitize_fields( $raw_fields, array_map( 'strval', $existing_keys ) );
	}

	// =====================================================================
	// Public rendering (shortcode)
	// =====================================================================

	/**
	 * [uxstudio_form id="1"] - scoped inline styles, vanilla-JS multi-step
	 * navigation + client-side condition preview (server re-validates
	 * everything at submit, see Submissions::submit()). Pattern mirrors
	 * NoticeBoard::render_shortcode()/PopupManager's front-end delivery -
	 * the public site never loads the admin React bundle.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function render_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => 0 ), is_array( $atts ) ? $atts : array(), 'uxstudio_form' );
		$id   = (int) $atts['id'];
		if ( $id <= 0 ) {
			return '';
		}

		$form = $this->get_form( $id );
		if ( null === $form || 'active' !== $form['status'] ) {
			return '';
		}

		$closed = Availability::state( $form );
		if ( '' !== $closed ) {
			return Availability::closed_html( $form, $closed );
		}

		return ( new PublicRenderer() )->render( $form );
	}

	// =====================================================================
	// Email action preview (builder "Preview" button)
	// =====================================================================

	/**
	 * Renders one email action with sample data pulled from the form's own
	 * field labels - no real submission required, no email is sent. Reuses
	 * the exact same renderer the real send uses (Actions::run()), so the
	 * preview can never drift from what actually goes out.
	 *
	 * @param array $form   Full form array.
	 * @param array $action Raw (unsaved) action config from the builder.
	 * @return array{subject:string,html:string,warnings:array<int,array{code:string,message:string}>,layout:array{header_bg:string,link_color:string}}
	 */
	public function preview_email( array $form, array $action ): array {
		$fields_snapshot = array();
		$values          = array();
		foreach ( (array) $form['fields'] as $field ) {
			$type = (string) ( $field['type'] ?? '' );
			$key  = (string) ( $field['key'] ?? '' );
			if ( '' === $key || in_array( $type, array( 'html', 'step', 'captcha' ), true ) ) {
				continue;
			}
			$fields_snapshot[ $key ] = array(
				'label' => (string) ( $field['label'] ?? $key ),
				'type'  => $type,
				'max'   => $field['max'] ?? null,
			);
			$values[ $key ] = $this->sample_value( $field );
		}

		$context = array(
			'form_title'      => (string) ( $form['title'] ?? '' ),
			'submission_date' => current_time( 'mysql' ),
			'fields_snapshot' => $fields_snapshot,
			'values'          => $values,
		);

		$subject = EmailTemplateRenderer::merge_tags( sanitize_text_field( (string) ( $action['subject'] ?? '' ) ) ?: (string) ( $form['title'] ?? '' ), $context );

		// Same builder as Actions::run_email() (custom template included), so a
		// preview can never drift from what actually goes out.
		$html = EmailTemplateRenderer::build_html( $action, (string) ( $form['title'] ?? '' ), $context );

		$layout   = EmailTemplateRenderer::layout_options( $action );
		$warnings = 'custom' !== (string) ( $action['template'] ?? '' )
			? EmailTemplateRenderer::contrast_warnings( $layout['header_bg'], $layout['link_color'] )
			: array();

		return array(
			'subject'  => $subject,
			'html'     => $html,
			'warnings' => $warnings,
			// Resolved colours (the template default where the action sets none), for the colour pickers.
			'layout'   => array(
				'header_bg'  => $layout['header_bg'],
				'link_color' => $layout['link_color'],
			),
		);
	}

	/**
	 * @param array $field Field definition.
	 * @return mixed Realistic placeholder value for the email preview.
	 */
	private function sample_value( array $field ) {
		switch ( (string) ( $field['type'] ?? '' ) ) {
			case 'checkbox':
			case 'acceptance':
				return '1';
			case 'checkbox_group':
			case 'multiselect':
				return array_slice( array_column( (array) ( $field['options'] ?? array() ), 'label' ), 0, 2 );
			case 'select':
			case 'radio':
				return (string) ( $field['options'][0]['label'] ?? '' );
			case 'number':
				return '42';
			case 'rating':
				return (string) ( (int) ( $field['max'] ?? 5 ) - 1 );
			case 'nps':
				return '9';
			case 'slider':
				return (string) ScaleFields::slider_start( $field, '' );
			case 'email':
				return 'jana.novakova@example.com';
			case 'date':
				return current_time( 'Y-m-d' );
			default:
				return (string) ( $field['label'] ?? $field['key'] ?? '' );
		}
	}

	// =====================================================================
	// "After submit" builder support (0.7.3)
	// =====================================================================

	/**
	 * What the After submit / Conversion tracking cards need besides the form: the pages for the redirect picker,
	 * the IDs already configured in the Pixel & Tag Manager module and whether this user may edit the script.
	 *
	 * @return array<string, mixed>
	 */
	public function after_submit_context(): array {
		$pages = array();
		foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 300, 'orderby' => 'title', 'order' => 'ASC', 'suppress_filters' => true ) ) as $page ) {
			$pages[] = array(
				'id'    => (int) $page->ID,
				'title' => '' !== $page->post_title ? $page->post_title : '#' . $page->ID,
			);
		}

		$modules = \UxStudio\Plugin::instance()->modules ?? null;
		$active  = $modules && in_array( 'pixel-tag-manager', $modules->enabled_ids(), true );
		$ga      = '';
		$meta    = '';
		if ( $active ) {
			$settings = new \UxStudio\Core\Settings( 'uxstudio_pixel_tag_manager' );
			$ga       = (string) $settings->get( 'google_analytics', '' );
			$meta     = (string) $settings->get( 'facebook_pixel', '' );
		}

		return array(
			'pages'           => $pages,
			'can_edit_script' => AfterSubmit::user_can_edit_script(),
			'pixel'           => array(
				'active'  => $active,
				'ga_id'   => $ga,
				'ads_id'  => 0 === strpos( $ga, 'AW-' ) ? $ga : '',
				'meta_id' => $meta,
			),
		);
	}

	/**
	 * Renders the thank-you box for the builder's live preview: same sanitizer, same merge, same markup and CSS as
	 * the public form, with sample values taken from the form's fields.
	 *
	 * @param array  $form   Full form array.
	 * @param array  $config Unsaved `after_submit` settings from the builder.
	 * @param string $scheme light|dark - the page colour behind the box.
	 * @return array{document:string,redirect:string}
	 */
	public function preview_after_submit( array $form, array $config, string $scheme ): array {
		$values = array();
		foreach ( (array) $form['fields'] as $field ) {
			$type = (string) ( $field['type'] ?? '' );
			$key  = (string) ( $field['key'] ?? '' );
			if ( '' === $key || in_array( $type, array( 'html', 'step', 'captcha', 'file', 'signature', 'password' ), true ) ) {
				continue;
			}
			$values[ $key ] = $this->sample_value( $field );
		}

		$clean                            = AfterSubmit::sanitize( $config );
		$form['settings']['after_submit'] = $clean;
		$data                             = AfterSubmit::response( $form, array( 'id' => 0, 'values' => $values ) );

		return array(
			'document' => AfterSubmit::preview_document( $data, $scheme ),
			'redirect' => 'redirect' === $clean['mode'] ? AfterSubmit::redirect_url( $form ) : '',
		);
	}

	// =====================================================================
	// Internal helpers
	// =====================================================================

	/**
	 * @param array $row Raw DB row.
	 * @return array<string, mixed>
	 */
	private function row_to_array( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'title'        => (string) $row['title'],
			'description'  => (string) $row['description'],
			'fields'       => (array) ( json_decode( (string) $row['fields_json'], true ) ?: array() ),
			'settings'     => $this->sanitize_settings( (array) ( json_decode( (string) $row['settings_json'], true ) ?: array() ) ),
			'status'       => (string) $row['status'],
			'created_by'   => (int) $row['created_by'],
			'created_at'   => (string) $row['created_at'],
			'updated_at'   => (string) $row['updated_at'],
		);
	}

	private function sanitize_status( $status ): string {
		$status = (string) $status;
		return in_array( $status, array( 'active', 'draft', 'archived' ), true ) ? $status : 'draft';
	}

	/**
	 * @param mixed $settings Raw settings payload.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $settings ): array {
		$settings = is_array( $settings ) ? $settings : array();

		$label_display = in_array( $settings['label_display'] ?? 'visible', array( 'visible', 'placeholder_only' ), true ) ? ( $settings['label_display'] ?? 'visible' ) : 'visible';
		$progress      = in_array( $settings['progress_style'] ?? 'steps', self::PROGRESS_STYLES, true ) ? ( $settings['progress_style'] ?? 'steps' ) : 'steps';
		$layout        = in_array( $settings['layout'] ?? 'plain', self::LAYOUTS, true ) ? ( $settings['layout'] ?? 'plain' ) : 'plain';
		$columns       = 2 === (int) ( $settings['columns'] ?? 1 ) ? 2 : 1;

		// A redirect action of a form saved before 0.7.3 is folded into the "After submit" redirect mode (see
		// AfterSubmit::sanitize()); the actions list itself no longer carries redirects, so two can never conflict.
		$legacy_redirect = '';
		$actions         = array();
		foreach ( (array) ( $settings['actions'] ?? array() ) as $action ) {
			if ( ! is_array( $action ) ) {
				continue;
			}
			switch ( $action['type'] ?? '' ) {
				case 'email':
					$actions[] = $this->sanitize_email_action( $action );
					break;
				case 'webhook':
					$actions[] = $this->sanitize_webhook_action( $action );
					break;
				case 'redirect':
					if ( '' === $legacy_redirect ) {
						$legacy_redirect = (string) ( $action['url'] ?? '' );
					}
					continue 2;
				case 'create_post':
					$actions[] = $this->sanitize_create_post_action( $action );
					break;
				default:
					// Unknown/future action types are dropped.
					continue 2;
			}
			if ( count( $actions ) >= 5 ) {
				break;
			}
		}

		$after_submit = AfterSubmit::sanitize(
			$settings['after_submit'] ?? null,
			(string) ( $settings['success_text'] ?? '' ),
			$legacy_redirect
		);

		return array(
			'label_display'   => $label_display,
			'progress_style'  => $progress,
			// Look (set from the presets in the Appearance tab, no custom CSS needed):
			// plain | card (header with title + description, footer with the buttons) | inline (one-row signup).
			'layout'            => $layout,
			// 2 = fields at full width become two columns (wide types such as textarea stay full width).
			'columns'           => $columns,
			// Numbered section headings ("1", "2", ...) in front of every step title.
			'numbered_sections' => ! empty( $settings['numbered_sections'] ),
			'submit_text'       => mb_substr( sanitize_text_field( (string) ( $settings['submit_text'] ?? '' ) ), 0, 60 ),
			// Thank-you screen / redirect (0.7.3) and conversion tracking; `success_text` stays as the plain-text
			// form of the message so older readers of the key keep working.
			'after_submit'    => $after_submit,
			'success_text'    => AfterSubmit::message_to_text( '' !== $after_submit['message'] ? $after_submit['message'] : '<p>' . esc_html( AfterSubmit::default_message() ) . '</p>' ),
			'tracking'        => AfterSubmit::sanitize_tracking( $settings['tracking'] ?? null ),
			'captcha_enabled' => ! empty( $settings['captcha_enabled'] ),
			// Per-form HMAC secret for the webhook action (PLAN.md 20.2/20.8) -
			// generated once and kept stable across saves; never accepted as
			// client input, only ever round-tripped or (re)generated here, so
			// it can never be set to an attacker-chosen value.
			'webhook_secret'  => $this->sanitize_webhook_secret( $settings['webhook_secret'] ?? '' ),
			'actions'         => $actions,
			// Optional GDPR/retention auto-mazání (PLAN.md 20.2/20.6/F4) - null
			// (the default) means "keep forever", the archive's default stance.
			'retention_days'  => $this->sanitize_retention_days( $settings['retention_days'] ?? null ),
			// Opening / closing date, response limit and the "closed" message.
			'closing'         => Availability::sanitize( $settings['closing'] ?? null ),
		);
	}

	/**
	 * @param mixed $days Raw retention_days input.
	 * @return int|null Positive day count, or null ("keep forever").
	 */
	private function sanitize_retention_days( $days ): ?int {
		if ( null === $days || '' === $days ) {
			return null;
		}
		if ( ! is_numeric( $days ) ) {
			return null;
		}
		$days = (int) $days;
		return $days > 0 ? min( 3650, $days ) : null;
	}

	/**
	 * @param array $action { post_type, post_status, title_template, content_template, author_id }.
	 */
	private function sanitize_create_post_action( array $action ): array {
		$post_type = sanitize_key( (string) ( $action['post_type'] ?? 'post' ) );
		if ( ! post_type_exists( $post_type ) ) {
			$post_type = 'post';
		}
		$status = (string) ( $action['post_status'] ?? 'draft' );

		return array(
			'type'              => 'create_post',
			'post_type'         => $post_type,
			'post_status'       => in_array( $status, array( 'draft', 'pending', 'private', 'publish' ), true ) ? $status : 'draft',
			'title_template'    => sanitize_text_field( (string) ( $action['title_template'] ?? '' ) ),
			// Not wp_kses_post()-restricted to inline-safe HTML like the email
			// action's message - a created post's content goes through the
			// normal post-editing/publishing pipeline (revisions, capability
			// checks on display) same as any other post content, so the
			// standard post_content allowlist is the right one here.
			'content_template'  => wp_kses_post( (string) ( $action['content_template'] ?? '' ) ),
			'author_id'         => max( 0, (int) ( $action['author_id'] ?? 0 ) ),
		);
	}

	/**
	 * @param array $action { to, subject, message, template, include_table, cta_text, cta_url, custom_html }.
	 */
	private function sanitize_email_action( array $action ): array {
		$template  = (string) ( $action['template'] ?? '' );
		$is_custom = 'custom' === $template;

		$logo_id = max( 0, (int) ( $action['logo_id'] ?? 0 ) );
		if ( $logo_id > 0 && ! wp_attachment_is_image( $logo_id ) ) {
			$logo_id = 0;
		}
		$logo_position = (string) ( $action['logo_position'] ?? 'left' );

		return array(
			'type'          => 'email',
			'to'            => sanitize_text_field( (string) ( $action['to'] ?? '' ) ),
			'subject'       => sanitize_text_field( (string) ( $action['subject'] ?? '' ) ),
			// Sender: '' = whatever WordPress / the SMTP module sends from. Reply-To may be a merge tag such as {email}.
			'from_name'     => sanitize_text_field( (string) ( $action['from_name'] ?? '' ) ),
			'from_email'    => sanitize_email( (string) ( $action['from_email'] ?? '' ) ),
			'reply_to'      => sanitize_text_field( (string) ( $action['reply_to'] ?? '' ) ),
			// WYSIWYG (TinyMCE) message: explicit allowlist incl. images and links, see EmailTemplateRenderer::sanitize_message().
			'message'       => EmailTemplateRenderer::sanitize_message( (string) ( $action['message'] ?? '' ) ),
			'template'      => $is_custom || EmailTemplateRenderer::is_valid_template( $template ) ? $template : 'branded',
			'include_table' => ! isset( $action['include_table'] ) || ! empty( $action['include_table'] ),
			'cta_text'      => sanitize_text_field( (string) ( $action['cta_text'] ?? '' ) ),
			'cta_url'       => esc_url_raw( (string) ( $action['cta_url'] ?? '' ), array( 'http', 'https', 'mailto', 'tel' ) ),
			// Header (stored per action): logo from the Media Library, its position and max width,
			// header background and link colour ('' = the chosen template's default accent).
			'logo_id'       => $logo_id,
			'logo_url'      => $logo_id > 0 ? (string) wp_get_attachment_image_url( $logo_id, 'medium' ) : '',
			'logo_position' => in_array( $logo_position, EmailTemplateRenderer::LOGO_POSITIONS, true ) ? $logo_position : 'left',
			'logo_width'    => EmailTemplateRenderer::clamp_logo_width( $action['logo_width'] ?? EmailTemplateRenderer::LOGO_WIDTH_DEFAULT ),
			'header_bg'     => EmailTemplateRenderer::sanitize_hex( $action['header_bg'] ?? '' ),
			'link_color'    => EmailTemplateRenderer::sanitize_hex( $action['link_color'] ?? '' ),
			// User-authored full HTML email document (PLAN.md 20.11/F3 "custom
			// HTML template editor") - only ever used when template === 'custom'
			// (Actions::run_email()/preview_email() below), but always
			// sanitized/stored regardless so switching template back and forth
			// never silently loses what was written.
			'custom_html'   => EmailTemplateRenderer::sanitize_custom_html( (string) ( $action['custom_html'] ?? '' ) ),
		);
	}

	/**
	 * @param array $action { url }.
	 */
	private function sanitize_webhook_action( array $action ): array {
		return array(
			'type' => 'webhook',
			'url'  => esc_url_raw( (string) ( $action['url'] ?? '' ) ),
		);
	}

	/**
	 * Keeps an already-valid 64 hex char secret as-is (round-tripped from a
	 * previous read), otherwise generates a fresh cryptographically random
	 * one - so every form always has a stable secret available the moment a
	 * webhook action is added, without ever trusting a client-supplied value.
	 */
	private function sanitize_webhook_secret( $secret ): string {
		$secret = (string) $secret;
		if ( 64 === strlen( $secret ) && ctype_xdigit( $secret ) ) {
			return $secret;
		}
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Minimal { id, title, status } list for pickers that only need
	 * `edit_posts` (e.g. the Gutenberg block's form select) - unlike every
	 * other route here, which stays gated behind `manage_options` since it
	 * exposes full form configuration.
	 *
	 * @return array<int, array{id:int,title:string,status:string}>
	 */
	public function list_form_options(): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT id, title, status FROM {$wpdb->prefix}uxstudio_forms ORDER BY title ASC", ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		return array_map(
			static function ( array $row ): array {
				return array(
					'id'     => (int) $row['id'],
					'title'  => (string) $row['title'],
					'status' => (string) $row['status'],
				);
			},
			$rows
		);
	}

	/**
	 * Post types offered by the `create_post` action's picker (PLAN.md 20.11/F4) -
	 * anything with an admin UI except attachments (media has its own upload
	 * flow, never makes sense as a form-submission target).
	 *
	 * @return array<int, array{id:string,label:string}>
	 */
	public function list_post_type_options(): array {
		$types = get_post_types( array( 'show_ui' => true ), 'objects' );
		$out   = array();
		foreach ( $types as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			$out[] = array(
				'id'    => $type->name,
				'label' => (string) $type->labels->singular_name,
			);
		}
		return $out;
	}
}
