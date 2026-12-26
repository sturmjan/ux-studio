<?php
/**
 * REST routes of the old editor panel: local score, AI helpers with the site's own provider key.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Ai\AiError;
use UxStudio\Seo\Ai\Catalog;
use UxStudio\Seo\Ai\LocalScore;
use UxStudio\Seo\Ai\Source;
use UxStudio\Seo\Ai\Suggester;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * POST uxstudio/v1/ai-assistant/seo/(score|topic-research|schema|link-suggestions)
 *
 * Nothing is stored. Nothing is sent anywhere but to the configured AI provider (the score needs none).
 */
final class SeoScorePanel extends Controller {

	public function register_routes(): void {
		// The score is recomputed while typing and costs nothing, so it must not spend the write budget.
		$this->route_readonly(
			'/ai-assistant/seo/score',
			array( $this, 'score' ),
			array(
				'title'         => array( 'required' => false, 'type' => 'string' ),
				'content'       => array( 'required' => true, 'type' => 'string' ),
				'meta_title'    => array( 'required' => false, 'type' => 'string' ),
				'meta_desc'     => array( 'required' => false, 'type' => 'string' ),
				'focus_keyword' => array( 'required' => false, 'type' => 'string' ),
				'slug'          => array( 'required' => false, 'type' => 'string' ),
			)
		);

		// The others cost AI tokens: the normal rate limit applies.
		$this->route(
			'/ai-assistant/seo/topic-research',
			'POST',
			array( $this, 'topic_research' ),
			array(
				'seed_keyword' => array( 'required' => true, 'type' => 'string' ),
			)
		);

		$this->route(
			'/ai-assistant/seo/schema',
			'POST',
			array( $this, 'schema' ),
			array(
				'title'   => array( 'required' => false, 'type' => 'string' ),
				'content' => array( 'required' => true, 'type' => 'string' ),
			)
		);

		$this->route(
			'/ai-assistant/seo/link-suggestions',
			'POST',
			array( $this, 'link_suggestions' ),
			array(
				'content'     => array( 'required' => true, 'type' => 'string' ),
				'exclude_url' => array( 'required' => false, 'type' => 'string' ),
			)
		);
	}

	public function score( WP_REST_Request $request ) {
		$fields = array();
		foreach ( array( 'title', 'content', 'meta_title', 'meta_desc', 'focus_keyword', 'slug' ) as $key ) {
			$fields[ $key ] = (string) $request->get_param( $key );
		}
		return new WP_REST_Response( LocalScore::analyze( $fields ), 200 );
	}

	public function topic_research( WP_REST_Request $request ) {
		return $this->answer(
			static function () use ( $request ): array {
				$seed              = sanitize_text_field( (string) $request->get_param( 'seed_keyword' ) );
				$source            = Source::blank();
				$source['title']   = $seed;
				$source['keyword'] = $seed;
				$found             = ( new Suggester() )->keywords( $source );
				return array(
					'seed_keyword'     => $seed,
					'related_keywords' => $found['related'],
					'subtopics'        => $found['subtopics'],
				);
			}
		);
	}

	public function schema( WP_REST_Request $request ) {
		return $this->answer(
			static function () use ( $request ): array {
				$source            = Source::blank();
				$source['title']   = sanitize_text_field( (string) $request->get_param( 'title' ) );
				$source['content'] = Source::plain( (string) $request->get_param( 'content' ) );
				$schema            = ( new Suggester() )->schema( $source );
				return array(
					'schema' => array( array( '@context' => 'https://schema.org', '@type' => $schema['type'] ) + $schema['data'] ),
					'flags'  => $schema['flags'],
				);
			}
		);
	}

	public function link_suggestions( WP_REST_Request $request ) {
		return $this->answer(
			static function () use ( $request ): array {
				$source            = Source::blank();
				$source['content'] = Source::plain( (string) $request->get_param( 'content' ) );
				$found             = ( new Suggester() )->links( $source, Catalog::link_candidates( 0, (string) $request->get_param( 'exclude_url' ) ) );
				return array( 'suggestions' => $found['items'] );
			}
		);
	}

	private function answer( callable $work ) {
		try {
			return new WP_REST_Response( array( 'success' => true ) + $work(), 200 );
		} catch ( AiError $e ) {
			return new WP_Error( 'uxstudio_seo_ai_' . $e->error_code, $e->getMessage(), array( 'status' => $e->status ) );
		}
	}
}
