<?php
/**
 * The SEO operations, written once for REST, the internal chat and MCP.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Core\Mcp\CoreAbilities;
use UxStudio\Core\Mcp\McpError;
use UxStudio\Core\Mcp\Registry;
use UxStudio\Core\Mcp\Scopes;
use UxStudio\Seo\Config;

defined( 'ABSPATH' ) || exit;

/**
 * run() performs an operation as the current user and checks capabilities itself. It never asks for a
 * confirmation: MCP asks for it (definitions()), REST is a click of a person, and the chat does not call run() for
 * writes at all (ChatAdapter stores a proposal instead).
 */
final class Abilities {

	private const OBJECT_TYPES = array( 'post', 'term', 'user', 'attachment' );

	/** Name without prefix => true when it changes something. */
	public const NAMES = array(
		'audit'          => false,
		'list'           => false,
		'get'            => false,
		'suggest'        => false,
		'job-create'     => true,
		'job-status'     => false,
		'apply'          => true,
		'revert'         => true,
		'og-update'      => true,
		'social-refresh' => true,
		'settings'       => false,
	);

	/** Does this call change something (seo-settings only with values)? */
	public static function is_write( string $name, array $in ): bool {
		return 'settings' === $name ? ! empty( $in['values'] ) : ! empty( self::NAMES[ $name ] );
	}

	private static function require_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			throw new AiError( 'forbidden', __( 'You are not allowed to do this.', 'ux-studio' ), 403 );
		}
	}

	private static function require_object( array $in ): array {
		$type = (string) ( $in['type'] ?? '' );
		$id   = (int) ( $in['id'] ?? 0 );
		if ( ! in_array( $type, self::OBJECT_TYPES, true ) || ! Writer::can( $type, $id ) ) {
			throw new AiError( 'forbidden', __( 'You are not allowed to change this item.', 'ux-studio' ), 403 );
		}
		return array( $type, $id );
	}

	public static function run( string $name, array $in ): array {
		unset( $in['confirm'] );
		switch ( $name ) {
			case 'audit':
				self::require_admin();
				return Catalog::audit();
			case 'list':
				self::require_admin();
				return Catalog::list( $in );
			case 'get':
				list( $type, $id ) = self::require_object( $in );
				return Catalog::get( $type, $id );
			case 'suggest':
				list( $type, $id ) = self::require_object( $in );
				return Catalog::suggest( $type, $id, (string) ( $in['kind'] ?? 'titles' ), $in );
			case 'job-create':
				self::require_admin();
				return Jobs::create( $in, get_current_user_id() );
			case 'job-status':
				self::require_admin();
				if ( empty( $in['job_id'] ) ) {
					return array( 'jobs' => Jobs::all( 10 ) );
				}
				$limit = max( 1, min( 50, (int) ( $in['limit'] ?? 20 ) ) );
				return array(
					'job'   => Jobs::get( (int) $in['job_id'] ),
					'items' => Jobs::items( (int) $in['job_id'], sanitize_key( (string) ( $in['status'] ?? '' ) ), max( 0, (int) ( $in['cursor'] ?? 0 ) ), $limit ),
				);
			case 'apply':
				if ( ! empty( $in['changes'] ) ) {
					$changes = Proposals::changes( (array) $in['changes'] );
					$created = Proposals::create( 'apply', array( 'changes' => $changes ), get_current_user_id() );
					return Jobs::approve( $created['proposal_id'] );
				}
				self::require_admin();
				$job = Jobs::get( (int) ( $in['job_id'] ?? 0 ) );
				if ( 'generate' !== $job['kind'] ) {
					throw new AiError( 'forbidden', __( 'Only the results of bulk jobs can be applied this way.', 'ux-studio' ), 403 );
				}
				return Jobs::approve( $job['id'], ! empty( $in['item_ids'] ) ? (array) $in['item_ids'] : null );
			case 'revert':
				self::require_admin();
				return Jobs::revert( (int) ( $in['job_id'] ?? 0 ), ! empty( $in['item_ids'] ) ? (array) $in['item_ids'] : null );
			case 'og-update':
				list( $type, $id ) = self::require_object( $in );
				if ( ! empty( $in['generate'] ) ) {
					if ( 'ai' === $in['generate'] ) {
						return Social::generate_ai( $type, $id, (string) ( $in['prompt'] ?? '' ) );
					}
					if ( ! Social::rebuild( $type, $id ) ) {
						throw new AiError( 'unavailable', __( 'Sharing image templates are not available in this version.', 'ux-studio' ), 501 );
					}
					return array( 'built' => true );
				}
				$created = Proposals::create( 'og-update', array( 'type' => $type, 'id' => $id ) + $in, get_current_user_id() );
				$result  = Jobs::approve( $created['proposal_id'] );
				Social::rebuild( $type, $id );
				return $result;
			case 'social-refresh':
				list( $type, $id ) = self::require_object( $in );
				return Social::refresh( $type, $id );
			case 'settings':
				self::require_admin();
				if ( empty( $in['values'] ) ) {
					return self::templates();
				}
				$created = Proposals::create( 'settings', array( 'values' => (array) $in['values'] ), get_current_user_id() );
				return Jobs::approve( $created['proposal_id'] );
		}
		throw new AiError( 'unknown_tool', __( 'Unknown action.', 'ux-studio' ), 404 );
	}

	/** Title and description templates, keyed as seo-settings writes them ("pt.page.title"). */
	private static function templates(): array {
		$keys = array( 'home', 'search', 'error404', 'author', 'date' );
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			$keys[] = 'pt.' . $type;
		}
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			$keys[] = 'tax.' . $taxonomy;
		}
		$out = array();
		foreach ( $keys as $key ) {
			foreach ( array( 'title', 'description' ) as $field ) {
				$out[ $key . '.' . $field ] = (string) Config::get( 'titles.' . $key . '.' . $field, '' );
			}
		}
		return array( 'templates' => $out );
	}

	/** @return array<string, array{label:string,description:string,properties:array,required:string[]}> */
	public static function specs(): array {
		$type   = array( 'type' => 'string', 'enum' => self::OBJECT_TYPES, 'description' => 'Kind of object.' );
		$id     = array( 'type' => 'integer', 'description' => 'Object id.' );
		$object = array( 'type' => $type, 'id' => $id );
		$filter = array(
			'object_type' => array( 'type' => 'string', 'enum' => array( 'post', 'term', 'attachment' ) ),
			'subtypes'    => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Post types or taxonomies.' ),
			'missing'     => array( 'type' => 'string', 'enum' => array( 'title', 'description', 'og_image', 'alt' ) ),
			'duplicate'   => array( 'type' => 'string', 'enum' => array( 'title', 'description' ) ),
			'short'       => array( 'type' => 'string', 'enum' => array( 'title', 'description' ) ),
			'long'        => array( 'type' => 'string', 'enum' => array( 'title', 'description' ) ),
			'score_below' => array( 'type' => 'integer' ),
			'ids'         => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
		);
		$job_id = array( 'type' => 'integer', 'description' => 'Job number.' );
		$items  = array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'description' => 'Row ids of the job; omit for all.' );
		$spec   = static fn ( string $label, string $description, array $properties = array(), array $required = array() ): array => compact( 'label', 'description', 'properties', 'required' );

		return array(
			'audit'          => $spec( __( 'SEO audit', 'ux-studio' ), 'Counts of SEO problems of the site: missing or duplicate titles and descriptions, noindex, no sharing image, low score, images without alt text.' ),
			'list'           => $spec( __( 'List pages with SEO data', 'ux-studio' ), 'Pages, terms or images with their current title and description. Filter by type, missing, duplicate, short, long or score. Page with cursor.', $filter + array( 'limit' => array( 'type' => 'integer' ), 'cursor' => array( 'type' => 'integer' ) ) ),
			'get'            => $spec( __( 'SEO data of one item', 'ux-studio' ), 'Title, description, keywords, sharing data and history of one item.', $object, array( 'type', 'id' ) ),
			'suggest'        => $spec(
				__( 'Suggest SEO texts', 'ux-studio' ),
				'Ask the site\'s AI provider for suggestions for one item. Changes nothing. Costs money.',
				$object + array(
					'kind'     => array( 'type' => 'string', 'enum' => Suggester::TASKS ),
					'count'    => array( 'type' => 'integer', 'minimum' => 5, 'maximum' => 10 ),
					'tone'     => array( 'type' => 'string', 'enum' => array( 'shorter', 'sales', 'informative', 'other' ) ),
					'keyword'  => array( 'type' => 'string' ),
					'rules_id' => array( 'type' => 'string' ),
				),
				array( 'type', 'id', 'kind' )
			),
			'job-create'     => $spec(
				__( 'Start a bulk SEO job', 'ux-studio' ),
				'Background job that writes suggestions for many pages. Nothing is applied until approved. Hand written texts are skipped unless include_manual is true. Slugs are never changed.',
				$filter + array(
					'fields'         => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'title', 'description', 'og_title', 'og_description', 'keywords', 'alt' ) ) ),
					'rules'          => array( 'type' => 'object', 'description' => 'instructions, max_title, max_description, no_exclamation, title_ends_with.' ),
					'rules_id'       => array( 'type' => 'string' ),
					'include_manual' => array( 'type' => 'boolean' ),
					'limit_items'    => array( 'type' => 'integer' ),
					'limit_cost'     => array( 'type' => 'number', 'description' => 'USD.' ),
				)
			),
			'job-status'     => $spec( __( 'Bulk job status', 'ux-studio' ), 'Progress of a job and its rows (old and new values). Without job_id lists the latest jobs.', array( 'job_id' => $job_id, 'status' => array( 'type' => 'string' ), 'limit' => array( 'type' => 'integer' ), 'cursor' => array( 'type' => 'integer' ) ) ),
			'apply'          => $spec(
				__( 'Apply SEO changes', 'ux-studio' ),
				'Write values: either the rows of a finished job (job_id, item_ids) or explicit changes [{type,id,field,value}] with field title, description, keywords, og_title, og_description or alt.',
				array(
					'job_id'   => $job_id,
					'item_ids' => $items,
					'changes'  => array(
						'type'     => 'array',
						'maxItems' => 100,
						'items'    => array(
							'type'       => 'object',
							'properties' => $object + array(
								'field' => array( 'type' => 'string' ),
								'value' => array( 'type' => 'string' ),
							),
						),
					),
				)
			),
			'revert'         => $spec( __( 'Revert SEO changes', 'ux-studio' ), 'Put old values back for a job or some of its rows, only where nobody changed them since.', array( 'job_id' => $job_id, 'item_ids' => $items ), array( 'job_id' ) ),
			'og-update'      => $spec(
				__( 'Change the sharing image', 'ux-studio' ),
				'Set the sharing image of one item (image_id, focal point, template) or build a new one (generate: template or ai).',
				$object + array(
					'image_id' => array( 'type' => 'integer' ),
					'focal'    => array( 'type' => 'array', 'items' => array( 'type' => 'number' ), 'minItems' => 2, 'maxItems' => 2 ),
					'template' => array( 'type' => 'string' ),
					'generate' => array( 'type' => 'string', 'enum' => array( 'template', 'ai' ) ),
					'prompt'   => array( 'type' => 'string' ),
				),
				array( 'type', 'id' )
			),
			'social-refresh' => $spec( __( 'Refresh social previews', 'ux-studio' ), 'Send one page to social networks and search engines again.', $object, array( 'type', 'id' ) ),
			'settings'       => $spec( __( 'SEO title templates', 'ux-studio' ), 'Read the title and description templates, or change them with values such as {"pt.page.title":"%title% %sep% %sitename%"}.', array( 'values' => array( 'type' => 'object' ) ) ),
		);
	}

	/** Ability definitions for the MCP server (filter uxstudio_mcp_abilities). */
	public static function definitions( array $defs = array() ): array {
		foreach ( self::specs() as $name => $spec ) {
			$write      = self::NAMES[ $name ];
			$properties = $spec['properties'];
			if ( 'settings' === $name ) {
				$properties['confirm'] = array( 'type' => 'boolean', 'description' => 'Must be true to change templates. Ask the user first.' );
			}
			$defs[] = Registry::define(
				'seo/' . $name,
				$spec['label'],
				$spec['description'],
				// Suggestions spend the owner's AI budget, so a read token may not ask for them.
				$write || 'suggest' === $name ? Scopes::WRITE : Scopes::READ,
				$properties,
				$spec['required'],
				static fn ( array $in ): array => self::mcp( $name, $in ),
				array(
					'module'      => 'ai-markdown',
					'annotations' => array( 'readonly' => ! $write ),
					'confirm'     => $write ? static fn ( array $in ): array => self::confirmation( $name, $in ) : false,
				)
			);
		}
		return $defs;
	}

	private static function confirmation( string $name, array $in ): array {
		$out = array( 'message' => 'This changes the site. Explain it to the user and call again with confirm=true once they agree.' );
		if ( 'job-create' === $name ) {
			try {
				$out['data']    = Jobs::estimate( $in );
				$out['message'] = 'This starts paid AI requests. Show the count and cost estimate to the user, then call again with confirm=true.';
			} catch ( AiError $e ) {
				$out['message'] = $e->getMessage();
			}
		}
		return $out;
	}

	private static function mcp( string $name, array $in ): array {
		if ( 'settings' === $name && ! empty( $in['values'] ) ) {
			if ( ! Scopes::allows( CoreAbilities::caller_scopes(), Scopes::WRITE ) ) {
				throw new McpError( 'forbidden', 'This token may not change settings.' );
			}
			if ( empty( $in['confirm'] ) ) {
				throw new McpError( 'confirmation_required', 'Explain the template change to the user and call again with confirm=true.' );
			}
		}
		try {
			return self::run( $name, $in );
		} catch ( AiError $e ) {
			throw new McpError( $e->error_code, $e->getMessage() );
		}
	}
}
