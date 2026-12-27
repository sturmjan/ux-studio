<?php
/**
 * Address, map, opening hours and branch finder: shortcodes and blocks.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Local;

use UxStudio\Seo\Config;

defined( 'ABSPATH' ) || exit;

/**
 * A map never contacts another server before the visitor asks for it: the page holds a button and a plain link.
 * Scripts are printed only where a map or the finder is shown.
 */
final class BranchViews {

	public const SCRIPT = 'uxstudio-seo-local-blocks';

	private static array $printed = array();

	public static function boot(): void {
		add_shortcode( 'uxstudio_branch_address', array( self::class, 'address' ) );
		add_shortcode( 'uxstudio_branch_map', array( self::class, 'map' ) );
		add_shortcode( 'uxstudio_branch_hours', array( self::class, 'hours' ) );
		add_shortcode( 'uxstudio_branch_finder', array( self::class, 'finder' ) );
		if ( did_action( 'init' ) && ! doing_action( 'init' ) ) {
			self::register_blocks();
		} else {
			add_action( 'init', array( self::class, 'register_blocks' ) );
		}
	}

	public static function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		if ( is_admin() ) {
			self::register_script();
			add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_data' ) );
		}
		foreach ( array( 'branch-address' => 'address', 'branch-map' => 'map', 'branch-hours' => 'hours', 'branch-finder' => 'finder' ) as $name => $method ) {
			register_block_type(
				'uxstudio/' . $name,
				array(
					'api_version'           => 3,
					'attributes'            => array(
						'id' => array(
							'type'    => 'number',
							'default' => 0,
						),
					),
					'editor_script_handles' => array( self::SCRIPT ),
					'render_callback'       => static fn ( $attributes ): string => self::$method( (array) $attributes ),
				)
			);
		}
	}

	/** Names of the branches for the select of the blocks. */
	public static function editor_data(): void {
		$list = array();
		foreach ( Branches::all() as $id => $branch ) {
			$list[] = array(
				'id'   => (int) $id,
				'name' => (string) ( $branch['name'] ?? '' ),
			);
		}
		wp_add_inline_script( self::SCRIPT, 'window.uxStudioBranches=' . wp_json_encode( $list, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}

	/** The editor script is the webpack entry `seo-local-blocks`. */
	private static function register_script(): void {
		$files = defined( 'UXSTUDIO_PATH' ) ? array_merge( glob( UXSTUDIO_PATH . 'build/seo-local-blocks.*.js' ) ?: array(), glob( UXSTUDIO_PATH . 'build/seo-local-blocks.js' ) ?: array() ) : array();
		if ( ! $files || ! defined( 'UXSTUDIO_URL' ) ) {
			return;
		}
		$file  = basename( $files[0] );
		$asset = UXSTUDIO_PATH . 'build/' . preg_replace( '/\.js$/', '.asset.php', $file );
		$asset = is_readable( $asset ) ? include $asset : array(
			'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			'version'      => UXSTUDIO_VERSION,
		);
		wp_register_script( self::SCRIPT, UXSTUDIO_URL . 'build/' . $file, $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( self::SCRIPT, 'ux-studio', UXSTUDIO_PATH . 'languages' );
	}

	/** The branch asked for, else the first one. */
	private static function pick( $atts ): array {
		$all = Branches::all();
		$id  = (int) ( ( (array) $atts )['id'] ?? 0 );
		if ( $id > 0 ) {
			return isset( $all[ $id ] ) ? array( $id, $all[ $id ] ) : array( 0, array() );
		}
		$first = array_key_first( $all );
		return null === $first ? array( 0, array() ) : array( (int) $first, $all[ $first ] );
	}

	private static function lines( array $branch ): string {
		$lines = array( '<strong class="uxs-branch__name">' . esc_html( (string) ( $branch['name'] ?? '' ) ) . '</strong>' );
		$line  = Branches::address_line( $branch );
		if ( '' !== $line ) {
			$lines[] = '<span class="uxs-branch__address">' . esc_html( $line ) . '</span>';
		}
		if ( ! empty( $branch['phone'] ) ) {
			$lines[] = '<a href="' . esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', (string) $branch['phone'] ) ) . '">' . esc_html( (string) $branch['phone'] ) . '</a>';
		}
		if ( ! empty( $branch['email'] ) ) {
			$email   = antispambot( (string) $branch['email'] );
			$lines[] = '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>';
		}
		return implode( '<br />', $lines );
	}

	/** @param array|string $atts id. */
	public static function address( $atts ): string {
		list( $id, $branch ) = self::pick( $atts );
		return $id ? '<address class="uxs-branch">' . self::lines( $branch ) . '</address>' : '';
	}

	/** Opening hours stay in the Opening Hours module. @param array|string $atts id. */
	public static function hours( $atts ): string {
		list( $id ) = self::pick( $atts );
		return $id && shortcode_exists( 'opening_hours' ) ? do_shortcode( '[opening_hours id="' . $id . '"]' ) : '';
	}

	/**
	 * Addresses of one provider: `link` opens the map, `embed` goes into a frame ('' = no frame).
	 *
	 * @return array{link:string,embed:string,provider:string}
	 */
	public static function map_urls( array $branch, string $provider ): array {
		$position = Branches::has_position( $branch );
		$lat      = $position ? (float) $branch['lat'] : 0.0;
		$lng      = $position ? (float) $branch['lng'] : 0.0;
		$query    = rawurlencode( $position ? $lat . ',' . $lng : Branches::address_line( $branch ) );
		if ( 'google' === $provider ) {
			return array(
				'provider' => 'Google Maps',
				'link'     => 'https://www.google.com/maps/search/?api=1&query=' . $query,
				'embed'    => 'https://maps.google.com/maps?q=' . $query . '&output=embed',
			);
		}
		if ( 'mapy' === $provider && $position ) {
			return array(
				'provider' => 'Mapy.com',
				'link'     => 'https://mapy.com/fnc/v1/showmap?center=' . $lng . ',' . $lat . '&zoom=16&marker=true',
				'embed'    => '',
			);
		}
		if ( ! $position ) {
			return array(
				'provider' => 'OpenStreetMap',
				'link'     => 'https://www.openstreetmap.org/search?query=' . $query,
				'embed'    => '',
			);
		}
		$box = implode( ',', array( $lng - 0.006, $lat - 0.004, $lng + 0.006, $lat + 0.004 ) );
		return array(
			'provider' => 'OpenStreetMap',
			'link'     => 'https://www.openstreetmap.org/?mlat=' . $lat . '&mlon=' . $lng . '#map=17/' . $lat . '/' . $lng,
			'embed'    => 'link' === $provider ? '' : 'https://www.openstreetmap.org/export/embed.html?bbox=' . rawurlencode( $box ) . '&layer=mapnik&marker=' . rawurlencode( $lat . ',' . $lng ),
		);
	}

	/** @param array|string $atts id. */
	public static function map( $atts ): string {
		list( $id, $branch ) = self::pick( $atts );
		if ( ! $id || ( ! Branches::has_position( $branch ) && '' === Branches::address_line( $branch ) ) ) {
			return '';
		}
		$urls = self::map_urls( $branch, (string) Config::runtime( 'local.map_provider', 'osm' ) );
		$html = '<a href="' . esc_url( $urls['link'] ) . '" target="_blank" rel="noopener noreferrer">'
			/* translators: %s: name of the map service. */
			. esc_html( sprintf( __( 'Open in %s', 'ux-studio' ), $urls['provider'] ) ) . '</a>';
		if ( '' !== $urls['embed'] ) {
			/* translators: %s: name of the map service. */
			$note = sprintf( __( 'Showing the map loads content from %s.', 'ux-studio' ), $urls['provider'] );
			$html = '<div class="uxs-map__frame" style="min-height:8em"><p>' . esc_html( $note ) . '</p>'
				. '<button type="button" data-uxs-map="' . esc_url( $urls['embed'] ) . '" data-title="' . esc_attr( (string) $branch['name'] ) . '">' . esc_html__( 'Show the map', 'ux-studio' ) . '</button></div>' . $html
				. self::script(
					'map',
					'document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest("[data-uxs-map]");if(!b)return;var f=document.createElement("iframe");f.src=b.getAttribute("data-uxs-map");f.title=b.getAttribute("data-title");f.style.cssText="width:100%;height:22em;border:0";f.referrerPolicy="strict-origin-when-cross-origin";f.setAttribute("sandbox","allow-scripts allow-same-origin allow-popups");b.parentNode.replaceChildren(f);});'
				);
		}
		return '<div class="uxs-map">' . $html . '</div>';
	}

	/** Every branch is listed without a script; the script only filters and sorts. */
	public static function finder( $atts = array() ): string {
		$items = '';
		foreach ( Branches::all() as $branch ) {
			$data  = Branches::has_position( $branch ) ? ' data-lat="' . esc_attr( (string) (float) $branch['lat'] ) . '" data-lng="' . esc_attr( (string) (float) $branch['lng'] ) . '"' : '';
			$link  = ! empty( $branch['url'] ) ? '<br /><a href="' . esc_url( (string) $branch['url'] ) . '">' . esc_html__( 'Branch page', 'ux-studio' ) . '</a>' : '';
			$items .= '<li' . $data . ' data-text="' . esc_attr( mb_strtolower( ( $branch['name'] ?? '' ) . ' ' . Branches::address_line( $branch ) ) ) . '"><address>' . self::lines( $branch ) . $link . '</address> <span class="uxs-finder__distance"></span></li>';
		}
		if ( '' === $items ) {
			return '';
		}
		$geocode = 'nominatim' === Config::runtime( 'local.geocoder', 'off' ) ? rest_url( 'uxstudio/v1/seo/local/geocode' ) : '';
		return '<div class="uxs-finder" data-geocode="' . esc_url( $geocode ) . '" data-none="' . esc_attr__( 'Nothing found.', 'ux-studio' ) . '">'
			. '<form class="uxs-finder__form"><label>' . esc_html__( 'Town or postcode', 'ux-studio' ) . ' <input type="search" name="q" maxlength="100" /></label> '
			. '<button type="submit">' . esc_html__( 'Search', 'ux-studio' ) . '</button> '
			. '<button type="button" data-near>' . esc_html__( 'Use my location', 'ux-studio' ) . '</button></form>'
			. '<p class="uxs-finder__status" role="status"></p><ul class="uxs-finder__list">' . $items . '</ul></div>'
			. self::script( 'finder', self::finder_js() );
	}

	private static function finder_js(): string {
		return <<<'JS'
document.querySelectorAll(".uxs-finder").forEach(function(box){
var list=box.querySelector("ul"),items=[].slice.call(list.children),status=box.querySelector(".uxs-finder__status"),form=box.querySelector("form");
function near(la,ln){status.textContent="";var r=Math.PI/180;
items.forEach(function(li){li.hidden=false;var a=li.getAttribute("data-lat");li.d=1e9;if(a!==null){var b=li.getAttribute("data-lng"),x=Math.sin((a-la)*r/2),y=Math.sin((b-ln)*r/2);li.d=12742*Math.asin(Math.sqrt(x*x+Math.cos(la*r)*Math.cos(a*r)*y*y));}
li.querySelector(".uxs-finder__distance").textContent=li.d<1e9?li.d.toFixed(1)+" km":"";});
items.slice().sort(function(a,b){return a.d-b.d}).forEach(function(li){list.appendChild(li)});}
function text(q){var n=0;items.forEach(function(li){li.hidden=li.getAttribute("data-text").indexOf(q)<0;if(!li.hidden)n++;});status.textContent=n?"":box.getAttribute("data-none");}
form.addEventListener("submit",function(e){e.preventDefault();var q=form.q.value.trim().toLowerCase(),url=box.getAttribute("data-geocode");
if(!q||!url){text(q);return;}
fetch(url+(url.indexOf("?")<0?"?":"&")+"q="+encodeURIComponent(q)).then(function(r){return r.ok?r.json():null}).then(function(j){if(j&&j.data){near(j.data.lat,j.data.lng);}else{text(q);}}).catch(function(){text(q)});});
box.querySelector("[data-near]").addEventListener("click",function(){if(navigator.geolocation)navigator.geolocation.getCurrentPosition(function(p){near(p.coords.latitude,p.coords.longitude)},function(){status.textContent=box.getAttribute("data-none")});});
});
JS;
	}

	/** An inline script, once per page. */
	private static function script( string $id, string $js ): string {
		if ( isset( self::$printed[ $id ] ) ) {
			return '';
		}
		self::$printed[ $id ] = true;
		// Run after the whole page, so that every finder exists.
		if ( 'finder' === $id ) {
			$js = 'document.addEventListener("DOMContentLoaded",function(){' . $js . '});';
		}
		return '<script>' . $js . '</script>';
	}
}
