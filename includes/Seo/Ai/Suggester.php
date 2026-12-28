<?php
/**
 * AI suggestions with the site's own provider key.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Core\Settings;
use UxStudio\Modules\AiAssistant\ProviderFactory;
use UxStudio\Modules\AiAssistant\Providers\AiProviderInterface;
use UxStudio\Modules\AiAssistant\UsageLimiter;
use UxStudio\Modules\AiAssistant\UsageTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Every answer must be the JSON shape asked for. Texts are stripped of markup and template variables, and
 * figures that are not in the source are flagged. Nothing is stored here.
 */
final class Suggester {

	public const TASKS = array( 'titles', 'descriptions', 'og', 'keywords', 'alt', 'schema', 'links', 'advice' );

	private const SCHEMA_TYPES = array( 'Article', 'BlogPosting', 'Product', 'Service', 'FAQPage', 'HowTo', 'Event', 'Recipe', 'LocalBusiness', 'WebPage' );

	private ?AiProviderInterface $provider;
	private string $model;

	/** @var array{input_tokens:int,output_tokens:int} Tokens of the last request. */
	public array $usage = array(
		'input_tokens'  => 0,
		'output_tokens' => 0,
	);

	public function __construct( ?AiProviderInterface $provider = null, string $model = '' ) {
		$this->provider = $provider;
		$this->model    = $model;
	}

	/** The configured provider, or a clear error when it has no key. */
	private function provider(): AiProviderInterface {
		if ( $this->provider ) {
			return $this->provider;
		}
		$id = (string) ( new Settings( 'uxstudio_ai_assistant' ) )->get( 'default_provider', 'claude' );
		if ( ! ProviderFactory::has_api_key( $id ) ) {
			throw new AiError( 'no_api_key', __( 'No AI provider key is set. Add one in AI Assistant settings.', 'ux-studio' ), 424 );
		}
		return $this->provider = ProviderFactory::create( $id );
	}

	public function model(): string {
		if ( '' === $this->model ) {
			$provider    = $this->provider();
			$models      = $provider->get_models();
			$fallback    = (string) array_key_first( $models );
			$this->model = (string) ( new Settings( 'uxstudio_ai_assistant' ) )->get( $provider->get_id() . '_model', $fallback );
			$this->model = '' !== $this->model ? $this->model : $fallback;
		}
		return $this->model;
	}

	public function titles( array $source, array $opts = array() ): array {
		return $this->variants( 'titles', $source, $opts, 70 );
	}

	public function descriptions( array $source, array $opts = array() ): array {
		return $this->variants( 'descriptions', $source, $opts, 200 );
	}

	public function alts( array $source, array $opts = array() ): array {
		return $this->variants( 'alt', $source, $opts + array( 'count' => 5 ), 160 );
	}

	/** One alternative text for an image, used by the Images part. */
	public static function alt_text( int $attachment_id ): string|\WP_Error {
		try {
			return (string) ( ( new self() )->alts( Source::for_object( 'attachment', $attachment_id ), array( 'count' => 1 ) )['items'][0]['text'] ?? '' );
		} catch ( AiError $e ) {
			return new \WP_Error( 'uxstudio_seo_ai_' . $e->error_code, $e->getMessage(), array( 'status' => $e->status ) );
		}
	}

	/** @return array{items:array<int,array{title:string,description:string,flags:array}>} */
	public function og( array $source, array $opts = array() ): array {
		$data  = $this->ask( 'og', $source, self::counted( $opts ), array( 'variants' ) );
		$items = array();
		foreach ( self::rows( $data['variants'], 10 ) as $row ) {
			$title       = self::text( $row['title'] ?? null, 100 );
			$description = self::text( $row['description'] ?? null, 250 );
			$items[]     = array(
				'title'       => $title,
				'description' => $description,
				'flags'       => Facts::check( $title . "\n" . $description, self::haystack( $source ) ),
			);
		}
		return array( 'items' => $items );
	}

	/**
	 * One value per requested field, for bulk jobs.
	 *
	 * @param string[] $fields title|description|og_title|og_description|keywords|alt.
	 * @param array    $rules  Rule set (Rules::clean()).
	 * @return array<string, array{text:string,flags:array}>
	 */
	public function meta( array $source, array $fields, array $rules = array() ): array {
		$limits = array(
			'title'          => 120,
			'description'    => 300,
			'og_title'       => 120,
			'og_description' => 300,
			'keywords'       => 300,
			'alt'            => 160,
		);
		$fields = array_values( array_intersect( array_keys( $limits ), $fields ) );
		if ( ! $fields ) {
			throw new AiError( 'invalid_fields', __( 'No field to write.', 'ux-studio' ) );
		}
		$lines = array_merge( array( 'Fields: ' . implode( ', ', $fields ) ), Rules::prompt_lines( $rules ) );
		$data  = $this->ask( 'meta', $source, array( 'rules' => $lines ), array( 'values' ) );
		if ( ! is_array( $data['values'] ) || array_diff( array_keys( $data['values'] ), $fields ) ) {
			throw self::bad();
		}
		$out = array();
		foreach ( $fields as $field ) {
			$text          = self::text( $data['values'][ $field ] ?? null, $limits[ $field ] );
			$out[ $field ] = array(
				'text'  => $text,
				'flags' => array_merge( Facts::check( $text, self::haystack( $source ) ), Rules::check( $rules, $field, $text ) ),
			);
		}
		return $out;
	}

	/** @return array{primary:string,related:string[],subtopics:string[]} */
	public function keywords( array $source ): array {
		$data = $this->ask( 'keywords', $source, array(), array( 'primary', 'related', 'subtopics' ) );
		$list = static function ( $value, int $max ): array {
			if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
				throw self::bad();
			}
			return array_map( static fn ( $v ): string => self::text( $v, 120 ), array_slice( $value, 0, $max ) );
		};
		return array(
			'primary'   => self::text( $data['primary'], 120 ),
			'related'   => $list( $data['related'], 10 ),
			'subtopics' => $list( $data['subtopics'], 8 ),
		);
	}

	/** @return array{type:string,data:array<string,mixed>,flags:array} */
	public function schema( array $source ): array {
		$data = $this->ask( 'schema', $source, array(), array( 'type', 'data' ) );
		if ( ! is_string( $data['type'] ) || ! in_array( $data['type'], self::SCHEMA_TYPES, true ) || ! is_array( $data['data'] ) ) {
			throw self::bad();
		}
		$values = array();
		$clean  = self::deep( $data['data'], 0, $values, self::haystack( $source ) . "\n" . $source['url'] );
		return array(
			'type'  => $data['type'],
			'data'  => $clean,
			'flags' => Facts::check( implode( "\n", $values ), self::haystack( $source ) ),
		);
	}

	/**
	 * @param array<int, array{id:int,title:string,url:string}> $candidates Pages that may be linked.
	 * @return array{items:array<int,array{id:int,anchor:string,url:string,title:string,reason:string}>}
	 */
	public function links( array $source, array $candidates ): array {
		if ( ! $candidates ) {
			return array( 'items' => array() );
		}
		$by_id = array_column( $candidates, null, 'id' );
		$list  = implode( "\n", array_map( static fn ( array $c ): string => $c['id'] . ': ' . self::unmark( (string) $c['title'] ), $candidates ) );
		$data  = $this->ask( 'links', array( 'extra' => "Candidates:\n" . $list ) + $source, array(), array( 'links' ) );
		$items = array();
		foreach ( self::rows( $data['links'], 10 ) as $row ) {
			$id     = (int) ( $row['id'] ?? 0 );
			$anchor = self::text( $row['anchor'] ?? null, 120 );
			// Only listed pages and anchors that really are in the text.
			if ( isset( $by_id[ $id ] ) && false !== mb_stripos( $source['content'], $anchor ) ) {
				$items[] = array(
					'id'     => $id,
					'anchor' => $anchor,
					'url'    => (string) $by_id[ $id ]['url'],
					'title'  => (string) $by_id[ $id ]['title'],
					'reason' => self::text( $row['reason'] ?? '-', 300 ),
				);
			}
		}
		return array( 'items' => $items );
	}

	/** @return array{items:array<int,array{priority:string,text:string,flags:array}>} */
	public function advice( array $source ): array {
		$data  = $this->ask( 'advice', $source, array(), array( 'advice' ) );
		$items = array();
		foreach ( self::rows( $data['advice'], 8 ) as $row ) {
			$text     = self::text( $row['text'] ?? null, 500 );
			$priority = $row['priority'] ?? '';
			$items[]  = array(
				'priority' => in_array( $priority, array( 'high', 'medium', 'low' ), true ) ? $priority : 'medium',
				'text'     => $text,
				'flags'    => array(),
			);
		}
		return array( 'items' => $items );
	}

	private static function counted( array $opts ): array {
		$opts['count'] = max( 5, min( 10, (int) ( $opts['count'] ?? 5 ) ) );
		return $opts;
	}

	private function variants( string $task, array $source, array $opts, int $limit ): array {
		$data  = $this->ask( $task, $source, self::counted( $opts ), array( 'variants' ) );
		$items = array();
		if ( ! is_array( $data['variants'] ) || ! array_is_list( $data['variants'] ) || ! $data['variants'] ) {
			throw self::bad();
		}
		foreach ( array_slice( $data['variants'], 0, 10 ) as $value ) {
			$text = self::text( $value, $limit );
			if ( ! isset( $items[ $text ] ) ) {
				$items[ $text ] = array(
					'text'  => $text,
					'flags' => array_merge( Facts::check( $text, self::haystack( $source ) ), Rules::check( (array) ( $opts['rule_set'] ?? array() ), 'titles' === $task ? 'title' : 'description', $text ) ),
				);
			}
		}
		return array( 'items' => array_values( $items ) );
	}

	/** Send one request and decode the answer. */
	private function ask( string $task, array $source, array $opts, array $keys ): array {
		$provider = $this->provider();
		$limit    = UsageLimiter::check();
		if ( null !== $limit ) {
			throw new AiError( 'usage_limit', $limit, 429 );
		}
		if ( ! empty( $opts['rule_set'] ) ) {
			$opts['rules'] = array_merge( (array) ( $opts['rules'] ?? array() ), Rules::prompt_lines( $opts['rule_set'] ) );
		}
		$marker = bin2hex( random_bytes( 6 ) );
		$system = Prompts::system( $task, (string) $source['locale'], $marker, $opts );
		$lines  = array();
		foreach ( array(
			'site'    => 'Site',
			'kind'    => 'Page type',
			'url'     => 'Address',
			'keyword' => 'Primary keyword',
			'title'   => 'Title',
			'excerpt' => 'Excerpt',
			'extra'   => 'Context',
			'content' => 'Text',
		) as $key => $label ) {
			$value = self::unmark( (string) ( $source[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$lines[] = $label . ': ' . $value;
			}
		}
		$user  = "<page id=\"{$marker}\">\n" . implode( "\n", $lines ) . "\n</page id=\"{$marker}\">";
		$model = $this->model();

		try {
			$result = $provider->generate_content( $system, $user, $model, array( 'max_tokens' => 'meta' === $task ? 800 : 2000 ) );
		} catch ( \RuntimeException $e ) {
			throw new AiError( 'provider_error', $e->getMessage(), 424 );
		}
		$this->usage = array(
			'input_tokens'  => (int) ( $result['usage']['input_tokens'] ?? 0 ),
			'output_tokens' => (int) ( $result['usage']['output_tokens'] ?? 0 ),
		);
		UsageTracker::log( $provider->get_id(), $model, 'seo_' . $task, $this->usage['input_tokens'], $this->usage['output_tokens'] );

		$raw = trim( (string) ( $result['content'] ?? '' ) );
		if ( preg_match( '~^```(?:json)?\s*(.*?)\s*```$~s', $raw, $m ) ) {
			$raw = $m[1];
		}
		$data = json_decode( $raw, true, 16 );
		if ( ! is_array( $data ) || array_diff( array_keys( $data ), $keys ) || array_diff( $keys, array_keys( $data ) ) ) {
			throw self::bad();
		}
		return $data;
	}

	private static function bad(): AiError {
		return new AiError( 'invalid_answer', __( 'The AI answer did not have the expected format. Try again.', 'ux-studio' ), 424 );
	}

	/** @return array<int, array<string, mixed>> */
	private static function rows( $value, int $max ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array_filter( $value, static fn ( $v ): bool => ! is_array( $v ) ) ) {
			throw self::bad();
		}
		return array_slice( $value, 0, $max );
	}

	/** One line of plain text, without template variables. */
	public static function text( $value, int $max ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			throw self::bad();
		}
		$text = wp_strip_all_tags( (string) $value );
		$text = self::strip_variables( $text );
		$text = trim( (string) preg_replace( '~\s+~u', ' ', $text ) );
		if ( '' === $text ) {
			throw self::bad();
		}
		return mb_substr( $text, 0, $max );
	}

	/** A variable written by a model could print private fields of the page. */
	public static function strip_variables( string $text ): string {
		return (string) preg_replace( '~%%?[a-z][a-z0-9_]*(\([^)]*\))?%%?~i', '', $text );
	}

	private static function deep( array $data, int $depth, array &$values, string $haystack ): array {
		$out = array();
		foreach ( array_slice( $data, 0, 40, true ) as $key => $value ) {
			if ( is_string( $key ) && ! preg_match( '~^@?[A-Za-z][A-Za-z0-9]*$~', $key ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				if ( $depth < 3 ) {
					$out[ $key ] = self::deep( $value, $depth + 1, $values, $haystack );
				}
				continue;
			}
			if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
				continue;
			}
			$text = trim( self::strip_variables( wp_strip_all_tags( (string) $value ) ) );
			// Addresses that the page does not contain are dropped.
			if ( '' === $text || ( preg_match( '~^\s*[a-z]+:~i', $text ) && str_contains( $text, '//' ) && ! str_contains( $haystack, $text ) ) ) {
				continue;
			}
			$out[ $key ] = mb_substr( $text, 0, 1000 );
			$values[]    = $out[ $key ];
		}
		return $out;
	}

	/** Remove anything that looks like the data marker from page text. */
	private static function unmark( string $text ): string {
		return trim( (string) preg_replace( '~</?\s*page\b[^>]*>~i', ' ', $text ) );
	}

	private static function haystack( array $source ): string {
		return implode( "\n", array( $source['title'] ?? '', $source['content'] ?? '', $source['excerpt'] ?? '', $source['keyword'] ?? '', $source['site'] ?? '', $source['extra'] ?? '' ) );
	}
}
