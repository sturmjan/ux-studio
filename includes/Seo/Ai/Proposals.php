<?php
/**
 * A write somebody else asked for (the chat model) and that waits for a click of a person.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Stored as a job of kind "proposal" (rows with old and new value) or "action" (one operation). Only the user who
 * the chat was talking to may approve or reject it, through the REST route. Nothing here can be reached from a
 * tool call.
 */
final class Proposals {

	/**
	 * @param string $tool Ability name without the "seo-" prefix.
	 * @param array  $args Validated arguments.
	 * @return array{proposal_id:int,kind:string,rows:int,summary:string}
	 */
	public static function create( string $tool, array $args, int $user_id ): array {
		switch ( $tool ) {
			case 'apply':
				if ( ! empty( $args['changes'] ) ) {
					return self::rows( self::changes( $args['changes'] ), $user_id );
				}
				$job = self::generated_job( (int) ( $args['job_id'] ?? 0 ) );
				return self::action(
					'approve_job',
					array(
						'job_id'   => $job['id'],
						'item_ids' => array_map( 'intval', (array) ( $args['item_ids'] ?? array() ) ),
					),
					/* translators: %d: job number. */
					sprintf( __( 'Apply the suggestions of job #%d.', 'ux-studio' ), $job['id'] ),
					$user_id
				);

			case 'settings':
				$changes = array();
				foreach ( (array) $args['values'] as $key => $value ) {
					$changes[] = array(
						'type'  => 'settings',
						'id'    => 0,
						'field' => (string) $key,
						// Templates keep variables, but none that reads an arbitrary field.
						'value' => (string) preg_replace( '~%%?[a-z][a-z0-9_]*\([^)]*\)%%?~i', '', (string) $value ),
					);
				}
				return self::rows( $changes, $user_id );

			case 'og-update':
				$type = (string) $args['type'];
				$id   = (int) $args['id'];
				self::require_object( $type, $id );
				if ( ! empty( $args['generate'] ) ) {
					return self::action( 'og_generate', $args, 'ai' === $args['generate'] ? __( 'Generate a new sharing image with AI (this costs money).', 'ux-studio' ) : __( 'Build the sharing image from the template.', 'ux-studio' ), $user_id );
				}
				$image = array_intersect_key( $args, array_flip( array( 'image_id', 'focal', 'template' ) ) );
				return self::rows(
					array(
						array(
							'type'  => $type,
							'id'    => $id,
							'field' => 'og_image',
							'value' => (string) wp_json_encode( $image + (array) json_decode( Writer::read( $type, $id, 'og_image' ), true ) ),
						),
					),
					$user_id
				);

			case 'job-create':
				$estimate = Jobs::estimate( $args );
				return self::action(
					'job_create',
					$args,
					/* translators: 1: pages, 2: cost. */
					sprintf( __( 'Start a bulk job for %1$d pages, estimated cost about %2$s USD.', 'ux-studio' ), $estimate['count'], number_format( $estimate['cost_usd'], 2 ) ),
					$user_id
				);

			case 'revert':
				$job = Jobs::get( (int) $args['job_id'] );
				return self::action(
					'revert',
					$args,
					/* translators: %d: job number. */
					sprintf( __( 'Put back the old values of job #%d.', 'ux-studio' ), $job['id'] ),
					$user_id
				);

			case 'social-refresh':
				self::require_object( (string) $args['type'], (int) $args['id'] );
				return self::action( 'social_refresh', $args, __( 'Send the page to the social networks and search engines again.', 'ux-studio' ), $user_id );
		}
		throw new AiError( 'unknown_tool', __( 'Unknown action.', 'ux-studio' ) );
	}

	private static function require_object( string $type, int $id ): void {
		if ( ! Writer::can( $type, $id ) ) {
			throw new AiError( 'forbidden', __( 'You are not allowed to change this item.', 'ux-studio' ), 403 );
		}
	}

	private static function generated_job( int $id ): array {
		$job = Jobs::get( $id );
		if ( 'generate' !== $job['kind'] ) {
			throw new AiError( 'forbidden', __( 'Only the results of bulk jobs can be applied this way.', 'ux-studio' ), 403 );
		}
		return $job;
	}

	/** Checked rows from model or client input. */
	public static function changes( array $changes ): array {
		$out = array();
		foreach ( array_slice( $changes, 0, 100 ) as $change ) {
			$type  = (string) ( $change['type'] ?? '' );
			$id    = (int) ( $change['id'] ?? 0 );
			$field = (string) ( $change['field'] ?? '' );
			if ( ! Writer::valid( $type, $field ) || ! is_string( $change['value'] ?? null ) ) {
				throw new AiError( 'invalid_field', __( 'This field cannot be changed.', 'ux-studio' ) );
			}
			self::require_object( $type, $id );
			$value = $change['value'];
			if ( 'settings' !== $type && ! in_array( $field, array( 'og_image', 'schema' ), true ) ) {
				$value = trim( Suggester::strip_variables( wp_strip_all_tags( $value ) ) );
			}
			$out[] = array(
				'type'  => $type,
				'id'    => $id,
				'field' => $field,
				'value' => mb_substr( $value, 0, 'schema' === $field ? 10000 : 600 ),
			);
		}
		if ( ! $out ) {
			throw new AiError( 'invalid_field', __( 'There is nothing to change.', 'ux-studio' ) );
		}
		return $out;
	}

	/** A proposal of values. */
	private static function rows( array $changes, int $user_id ): array {
		$id = Jobs::insert_job( 'proposal', 'review', $user_id, array() );
		foreach ( $changes as $c ) {
			$old = Writer::read( $c['type'], $c['id'], $c['field'] );
			if ( $old === $c['value'] ) {
				continue;
			}
			$flags = array();
			if ( in_array( $c['type'], array( 'post', 'term' ), true ) && in_array( $c['field'], array( 'title', 'description', 'og_title', 'og_description' ), true ) ) {
				$source = Source::for_object( $c['type'], $c['id'] );
				$flags  = Facts::check( $c['value'], implode( "\n", array( $source['title'], $source['content'], $source['excerpt'], $source['keyword'], $source['site'] ) ) );
			}
			if ( Writer::is_manual( $c['type'], $c['id'], $c['field'] ) ) {
				$flags[] = array(
					'type'  => 'manual',
					'value' => '',
				);
			}
			Jobs::insert_item( $id, $c['type'], $c['id'], $c['field'], 'proposed', $old, $c['value'], $flags );
		}
		$rows = count( Jobs::items( $id, 'proposed', 0, 500 ) );
		if ( ! $rows ) {
			Jobs::set_status( $id, 'done' );
			throw new AiError( 'no_change', __( 'The values are already like that.', 'ux-studio' ), 409 );
		}
		return array(
			'proposal_id' => $id,
			'kind'        => 'proposal',
			'rows'        => $rows,
			/* translators: %d: number of values. */
			'summary'     => sprintf( __( 'Change %d values.', 'ux-studio' ), $rows ),
		);
	}

	private static function action( string $action, array $args, string $summary, int $user_id ): array {
		unset( $args['confirm'] );
		$id = Jobs::insert_job(
			'action',
			'review',
			$user_id,
			array(
				'action'  => $action,
				'args'    => $args,
				'summary' => $summary,
			)
		);
		return array(
			'proposal_id' => $id,
			'kind'        => 'action',
			'rows'        => 0,
			'summary'     => $summary,
		);
	}

	/** The job of a proposal that belongs to the user. */
	private static function own( int $id, int $user_id ): array {
		$job = Jobs::get( $id );
		if ( ! in_array( $job['kind'], array( 'proposal', 'action' ), true ) || $job['user_id'] !== $user_id ) {
			throw new AiError( 'not_found', __( 'The proposal was not found.', 'ux-studio' ), 404 );
		}
		return $job;
	}

	public static function view( int $id, int $user_id ): array {
		$job = self::own( $id, $user_id );
		return array(
			'proposal_id' => $job['id'],
			'kind'        => $job['kind'],
			'status'      => $job['status'],
			'summary'     => (string) ( $job['params']['summary'] ?? '' ),
			'message'     => $job['message'],
			'items'       => Jobs::items( $id, '', 0, 100 ),
		);
	}

	/**
	 * @param int[]|null          $rows  Ticked rows (null = all).
	 * @param array<int, string> $edits Values the person changed.
	 */
	public static function approve( int $id, int $user_id, ?array $rows = null, array $edits = array() ): array {
		$job = self::own( $id, $user_id );
		if ( 'proposal' === $job['kind'] ) {
			if ( 'review' !== $job['status'] ) {
				throw new AiError( 'invalid_status', __( 'This proposal was already decided.', 'ux-studio' ), 409 );
			}
			$result = Jobs::approve( $id, $rows, $edits );
			// Rows left unticked are not offered again; a row refused for lack of rights stays open.
			if ( ! $result['denied'] ) {
				Jobs::reject( $id );
			}
			return self::view( $id, $user_id );
		}
		// Taken atomically, so that two clicks run it once.
		if ( ! Jobs::set_status( $id, 'done', '', array( 'review' ) ) ) {
			throw new AiError( 'invalid_status', __( 'This proposal was already decided.', 'ux-studio' ), 409 );
		}
		try {
			$result = self::execute( $job['params']['action'], (array) $job['params']['args'], $user_id );
		} catch ( \Throwable $e ) {
			Jobs::set_status( $id, 'review', mb_substr( $e->getMessage(), 0, 500 ) );
			throw $e;
		}
		return self::view( $id, $user_id ) + array( 'result' => $result );
	}

	public static function reject( int $id, int $user_id ): array {
		$job = self::own( $id, $user_id );
		if ( 'proposal' === $job['kind'] ) {
			Jobs::reject( $id );
		}
		Jobs::set_status( $id, 'rejected', '', array( 'review' ) );
		return self::view( $id, $user_id );
	}

	private static function execute( string $action, array $args, int $user_id ): array {
		switch ( $action ) {
			case 'approve_job':
				$job = self::generated_job( (int) $args['job_id'] );
				return Jobs::approve( $job['id'], $args['item_ids'] ? $args['item_ids'] : null );
			case 'job_create':
				return Jobs::create( $args, $user_id );
			case 'revert':
				return Jobs::revert( (int) $args['job_id'], ! empty( $args['item_ids'] ) ? (array) $args['item_ids'] : null );
			case 'social_refresh':
				self::require_object( (string) $args['type'], (int) $args['id'] );
				return Social::refresh( (string) $args['type'], (int) $args['id'] );
			case 'og_generate':
				self::require_object( (string) $args['type'], (int) $args['id'] );
				if ( 'ai' === $args['generate'] ) {
					return Social::generate_ai( (string) $args['type'], (int) $args['id'], (string) ( $args['prompt'] ?? '' ) );
				}
				if ( ! Social::rebuild( (string) $args['type'], (int) $args['id'] ) ) {
					throw new AiError( 'unavailable', __( 'Sharing image templates are not available in this version.', 'ux-studio' ), 501 );
				}
				return array( 'built' => true );
		}
		throw new AiError( 'unknown_tool', __( 'Unknown action.', 'ux-studio' ) );
	}
}
