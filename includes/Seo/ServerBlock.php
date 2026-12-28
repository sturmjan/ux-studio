<?php
/**
 * A server-rendered block without a build step.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the block on the server and a tiny editor script that previews it through the core block renderer.
 */
final class ServerBlock {

	/** @var array<string, array{title:string,description:string,icon:string}> */
	private static array $blocks = array();

	/**
	 * @param string   $name        Block name, uxstudio/...
	 * @param string   $title       Title in the inserter.
	 * @param string   $description Description in the inserter.
	 * @param string   $icon        Dashicon name (the block inserter only knows those).
	 * @param callable $render      function( array $attributes ): string.
	 */
	public static function register( string $name, string $title, string $description, string $icon, callable $render ): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		if ( ! self::$blocks ) {
			add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_assets' ) );
		}
		self::$blocks[ $name ] = array(
			'title'       => $title,
			'description' => $description,
			'icon'        => $icon,
		);
		register_block_type(
			$name,
			array(
				'api_version'     => 2,
				'title'           => $title,
				'description'     => $description,
				'category'        => 'widgets',
				'icon'            => $icon,
				'render_callback' => $render,
			)
		);
	}

	public static function editor_assets(): void {
		$handle = 'uxstudio-seo-blocks';
		wp_register_script( $handle, false, array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-server-side-render' ), UXSTUDIO_VERSION, true );
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, self::script() );
	}

	private static function script(): string {
		$list = array();
		foreach ( self::$blocks as $name => $block ) {
			$list[] = array( 'name' => $name ) + $block;
		}
		return '(function(wp){'
			. 'var el=wp.element.createElement;'
			. wp_json_encode( $list ) . '.forEach(function(b){'
			. 'if(wp.blocks.getBlockType(b.name)){return;}'
			. 'wp.blocks.registerBlockType(b.name,{apiVersion:2,title:b.title,description:b.description,icon:b.icon,category:"widgets",'
			. 'edit:function(p){return el("div",wp.blockEditor.useBlockProps(),el(wp.serverSideRender,{block:b.name,attributes:p.attributes}));},'
			. 'save:function(){return null;}});'
			. '});})(window.wp);';
	}
}
