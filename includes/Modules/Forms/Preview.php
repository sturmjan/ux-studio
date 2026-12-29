<?php
/**
 * Live preview of the builder: the unsaved form drawn by the public renderer (PLAN.md 50.4).
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Writes nothing. The document it returns is meant for an iframe with `sandbox="allow-scripts"`; its own CSP and
 * guard script block every request and submission on top of that.
 */
final class Preview {

	/**
	 * The stored form overlaid with the posted definition, sanitized the same way Module::update_form() does it.
	 * Tracking (and with it the custom "after submit" script) is never taken over: nothing runs in a preview.
	 *
	 * @param array $saved  Stored form.
	 * @param array $posted Unsaved definition: any of title, description, fields, settings.
	 * @return array<string, mixed>
	 */
	public static function form( array $saved, array $posted, Module $module ): array {
		$form = $saved;
		if ( array_key_exists( 'title', $posted ) ) {
			$form['title'] = sanitize_text_field( (string) $posted['title'] );
		}
		if ( array_key_exists( 'description', $posted ) ) {
			$form['description'] = sanitize_textarea_field( (string) $posted['description'] );
		}
		if ( array_key_exists( 'fields', $posted ) ) {
			$form['fields'] = Fields::sanitize_fields( $posted['fields'] );
		}
		if ( array_key_exists( 'settings', $posted ) ) {
			$form['settings'] = $module->sanitize_settings( $module->guard_settings( (array) $posted['settings'], (array) $saved['settings'] ) );
		}
		unset( $form['settings']['tracking'] );
		return $form;
	}

	/** A whole HTML document around the form. */
	public static function document( array $form ): string {
		$csp = "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src http: https: data:; form-action 'none'; base-uri 'none'";
		$css = 'html,body{margin:0;background:#fff;color:#111827;}body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;padding:16px;}'
			. '.uxs-fp-preview-note{margin:12px 0 0;font-size:13px;color:#6b7280;}.uxs-fp-preview-note[hidden]{display:none;}'
			. '.uxs-fp-captcha-placeholder{margin:0;padding:12px;border:1px dashed #d1d5db;border-radius:6px;font-size:13px;color:#6b7280;}';
		// The device switch of the builder decides the column widths, not the width of the frame.
		foreach ( array(
			'desktop' => 'var(--uxs-c,12)',
			'tablet'  => 'var(--uxs-ct,var(--uxs-c,12))',
			'mobile'  => 'var(--uxs-cm,var(--uxs-ct,var(--uxs-c,12)))',
		) as $device => $span ) {
			$css .= 'body[data-device="' . $device . '"] .uxs-fp-field,body[data-device="' . $device . '"] .uxs-fp-html{grid-column:span ' . $span . ';}';
		}

		return '<!DOCTYPE html><html><head><meta charset="utf-8">'
			. '<meta http-equiv="Content-Security-Policy" content="' . esc_attr( $csp ) . '">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1"><style>' . $css . '</style></head><body data-device="desktop">'
			. ( new PublicRenderer() )->render( $form, true )
			. '<p class="uxs-fp-preview-note" data-uxs-preview-note role="status" hidden>' . esc_html__( 'This is a preview, nothing is sent.', 'ux-studio' ) . '</p>'
			. '<script>' . self::guard_script() . '</script>'
			. '<script>' . PublicRenderer::runtime_body() . '</script>'
			. '<script>' . self::bridge_script() . '</script>'
			. '</body></html>';
	}

	/** Registered before the runtime: submitting and following links is impossible. */
	private static function guard_script(): string {
		return <<<'JS'
document.addEventListener( 'submit', function ( e ) { e.preventDefault(); e.stopImmediatePropagation(); }, true );
document.addEventListener( 'click', function ( e ) {
	var el = e.target.closest ? e.target.closest( 'a[href], area[href], [data-uxs-submit]' ) : null;
	if ( ! el ) { return; }
	e.preventDefault();
	if ( el.hasAttribute( 'data-uxs-submit' ) ) { document.querySelector( '[data-uxs-preview-note]' ).hidden = false; }
}, true );
JS;
	}

	/** Talks to the builder: device and step in, height and step out. */
	private static function bridge_script(): string {
		return <<<'JS'
( function () {
	var form = document.querySelector( '[data-uxs-form]' );
	var block = document.querySelector( 'script[data-uxs-form-config]' );
	function report( message ) { window.parent.postMessage( message, '*' ); }
	window.addEventListener( 'message', function ( e ) {
		if ( e.source !== window.parent || ! e.data ) { return; }
		if ( e.data.uxsPreview === 'device' ) { document.body.setAttribute( 'data-device', String( e.data.device ) ); }
		if ( e.data.uxsPreview === 'step' && form && block && window.UxStudioForms ) {
			var last = form.querySelectorAll( '[data-uxs-step]' ).length - 1;
			var step = Math.max( 0, Math.min( last, parseInt( e.data.step, 10 ) || 0 ) );
			if ( step > 0 ) { window.UxStudioForms.show( form, step, JSON.parse( block.textContent ), false ); }
		}
	} );
	document.addEventListener( 'click', function () {
		window.setTimeout( function () {
			if ( form ) { report( { uxsPreview: 'step', step: parseInt( form.getAttribute( 'data-uxs-current-step' ) || '0', 10 ) } ); }
		}, 0 );
	} );
	if ( window.ResizeObserver ) {
		new ResizeObserver( function () { report( { uxsPreview: 'height', height: document.body.offsetHeight } ); } ).observe( document.body );
	}
} )();
JS;
	}
}
