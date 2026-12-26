<?php
/**
 * rel and target of links, added while the page is rendered.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

use UxStudio\Modules\LinkManager\LinkRules;

defined( 'ABSPATH' ) || exit;

/**
 * Pure and idempotent: existing rel tokens stay, an existing target is never replaced, only opening <a> tags change.
 *
 * Options: home_host, nofollow_external, nofollow_images, new_tab_external, new_tab_images, only_domains[],
 * exclude_domains[], sponsored_domains[], ugc_domains[], comment (bool: comment text), comments_ugc.
 */
final class Output {

	public const KEEP_CLASS = 'uxstudio-keep-link';

	public static function process( string $html, array $options ): string {
		if ( '' === $html || false === stripos( $html, '<a' ) ) {
			return $html;
		}
		$tokens  = Html::tokens( $html );
		$changed = false;
		$cache   = array();
		foreach ( $tokens as $i => $token ) {
			if ( 'tag' !== $token['type'] || 'a' !== $token['name'] || $token['close'] ) {
				continue;
			}
			$attrs = Html::attributes( $token['raw'] );
			$href  = $attrs['href']['value'] ?? '';
			if ( '' === $href || str_contains( $attrs['class']['value'] ?? '', self::KEEP_CLASS ) ) {
				continue;
			}
			$decision = $cache[ $href ] ?? ( $cache[ $href ] = self::decide( $href, $options ) );
			if ( ! $decision['rel'] && ! $decision['blank'] ) {
				continue;
			}
			$tag = $token['raw'];
			$rel = $decision['rel'];
			if ( $decision['blank'] && ! isset( $attrs['target'] ) ) {
				$tag   = Html::set_attribute( $tag, 'target', '_blank' );
				$rel[] = 'noopener';
			}
			if ( $rel ) {
				$old = $attrs['rel']['value'] ?? '';
				$new = LinkRules::merge_rel( $old, array_values( array_unique( $rel ) ) );
				if ( $new !== $old ) {
					$tag = Html::set_attribute( $tag, 'rel', $new );
				}
			}
			if ( $tag !== $token['raw'] ) {
				$tokens[ $i ]['raw'] = $tag;
				$changed             = true;
			}
		}
		return $changed ? Html::join( $tokens ) : $html;
	}

	/**
	 * @return array{rel:string[],blank:bool}
	 */
	public static function decide( string $href, array $o ): array {
		$out  = array( 'rel' => array(), 'blank' => false );
		$info = LinkRules::classify( $href, (string) ( $o['home_host'] ?? '' ), false, array() );
		if ( 'skip' === $info['kind'] || 'anchor' === $info['kind'] ) {
			return $out;
		}
		$external = 'external' === $info['kind'];
		$image    = Url::is_image( $href );
		if ( $image ) {
			if ( ! empty( $o['nofollow_images'] ) ) {
				$out['rel'][] = 'nofollow';
			}
			$out['blank'] = ! empty( $o['new_tab_images'] );
		}
		if ( ! $external ) {
			return $out;
		}
		$host = $info['host'];
		$path = $info['host_path'];
		if ( LinkRules::listed( (array) ( $o['exclude_domains'] ?? array() ), $host, $path )
			|| ( ! empty( $o['only_domains'] ) && ! LinkRules::listed( (array) $o['only_domains'], $host, $path ) ) ) {
			return $out;
		}
		if ( ! empty( $o['nofollow_external'] ) ) {
			$out['rel'][] = 'nofollow';
		}
		if ( LinkRules::listed( (array) ( $o['sponsored_domains'] ?? array() ), $host, $path ) ) {
			$out['rel'][] = 'sponsored';
		}
		if ( LinkRules::listed( (array) ( $o['ugc_domains'] ?? array() ), $host, $path ) ) {
			$out['rel'][] = 'ugc';
		}
		if ( ! empty( $o['comment'] ) && ! empty( $o['comments_ugc'] ) ) {
			array_push( $out['rel'], 'nofollow', 'ugc' );
		}
		$out['rel']   = array_values( array_unique( $out['rel'] ) );
		$out['blank'] = $out['blank'] || ! empty( $o['new_tab_external'] );
		return $out;
	}
}
