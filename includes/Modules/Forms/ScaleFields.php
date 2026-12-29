<?php
/**
 * The "scale" field types: star rating, NPS (0-10) and slider.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Definition attributes, public markup and value checks of the three types in one place. Rating and NPS are native
 * radio groups and the slider is a native range input, so they work from the keyboard and without JavaScript.
 */
final class ScaleFields {

	public const TYPES = array( 'rating', 'nps', 'slider' );

	/** Types whose value reads as "4 / 5" (the maximum is kept in the submission's field snapshot). */
	public const SCORE_TYPES = array( 'rating', 'nps' );

	public static function is_scale( string $type ): bool {
		return in_array( $type, self::TYPES, true );
	}

	/**
	 * @param array $field Raw field definition.
	 * @return array<string, mixed> Attributes to add to the sanitized definition.
	 */
	public static function attributes( string $type, array $field ): array {
		if ( 'rating' === $type ) {
			$max = is_numeric( $field['max'] ?? null ) ? (int) $field['max'] : 5;
			return array( 'max' => max( 3, min( 10, $max ) ) );
		}
		if ( 'nps' === $type ) {
			return array(
				'max'       => 10,
				'min_label' => sanitize_text_field( (string) ( $field['min_label'] ?? '' ) ),
				'max_label' => sanitize_text_field( (string) ( $field['max_label'] ?? '' ) ),
			);
		}
		$min  = is_numeric( $field['min'] ?? null ) ? (float) $field['min'] : 0.0;
		$max  = is_numeric( $field['max'] ?? null ) ? (float) $field['max'] : 100.0;
		$step = is_numeric( $field['step'] ?? null ) ? (float) $field['step'] : 1.0;
		if ( $max <= $min ) {
			$max = $min + 100;
		}
		if ( $step <= 0 || $step > $max - $min ) {
			$step = min( 1.0, $max - $min );
		}
		return array(
			'min'  => $min,
			'max'  => $max,
			'step' => $step,
			// A range input always sends a value, there is nothing to require.
			'required' => false,
		);
	}

	/**
	 * @param mixed $value Raw input.
	 * @return int|float|string '' = nothing sent, a number, or a string that validate() refuses.
	 */
	public static function sanitize_value( $value ) {
		if ( ! is_scalar( $value ) ) {
			return 'invalid';
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
			return 'invalid';
		}
		$number = (float) $value;
		return floor( $number ) === $number && abs( $number ) < 1e15 ? (int) $number : $number;
	}

	/**
	 * @param array            $field Sanitized definition.
	 * @param int|float|string $value Non-empty result of sanitize_value().
	 */
	public static function validate( array $field, $value ): ?string {
		$invalid = __( 'Invalid choice.', 'ux-studio' );
		if ( is_string( $value ) ) {
			return $invalid;
		}
		$type = (string) $field['type'];
		if ( 'rating' === $type ) {
			return is_int( $value ) && $value >= 1 && $value <= (int) ( $field['max'] ?? 5 ) ? null : $invalid;
		}
		if ( 'nps' === $type ) {
			return is_int( $value ) && $value >= 0 && $value <= 10 ? null : $invalid;
		}
		$min  = (float) ( $field['min'] ?? 0 );
		$max  = (float) ( $field['max'] ?? 100 );
		$step = (float) ( $field['step'] ?? 1 );
		if ( $value < $min ) {
			return __( 'Value is too low.', 'ux-studio' );
		}
		if ( $value > $max ) {
			return __( 'Value is too high.', 'ux-studio' );
		}
		$steps = ( $value - $min ) / ( $step > 0 ? $step : 1 );
		return abs( $steps - round( $steps ) ) < 1e-6 ? null : $invalid;
	}

	/** Where the slider starts: the default value when it is a valid one, else the middle. */
	public static function slider_start( array $field, string $default ): float {
		$value = self::sanitize_value( $default );
		if ( '' !== $value && null === self::validate( $field, $value ) ) {
			return (float) $value;
		}
		$min  = (float) $field['min'];
		$step = (float) $field['step'];
		return round( $min + floor( ( (float) $field['max'] - $min ) / 2 / $step ) * $step, 10 );
	}

	/**
	 * @param array  $field       Sanitized definition.
	 * @param string $uid         Id of the control.
	 * @param string $group_label Id of the element naming a radio group, '' for the slider.
	 */
	public static function render( array $field, string $uid, string $group_label ): string {
		$type     = (string) $field['type'];
		$name     = (string) $field['key'];
		$default  = Fields::resolve_default_token( (string) ( $field['default_value'] ?? '' ) );
		$required = ! empty( $field['required'] ) ? ' required' : '';

		if ( 'slider' === $type ) {
			$start = self::slider_start( $field, $default );
			return sprintf(
				'<div class="uxs-fp-slider"><input type="range" id="%1$s" name="%2$s" min="%3$s" max="%4$s" step="%5$s" value="%6$s">'
					. '<div class="uxs-fp-scale-ends"><span>%3$s</span><output for="%1$s" data-uxs-slider-value>%6$s</output><span>%4$s</span></div></div>',
				esc_attr( $uid ),
				esc_attr( $name ),
				esc_attr( (string) $field['min'] ),
				esc_attr( (string) $field['max'] ),
				esc_attr( (string) $field['step'] ),
				esc_attr( (string) $start )
			);
		}

		$is_stars = 'rating' === $type;
		$first    = $is_stars ? 1 : 0;
		$max      = (int) ( $field['max'] ?? ( $is_stars ? 5 : 10 ) );
		$labelled = '' !== $group_label ? ' aria-labelledby="' . esc_attr( $group_label ) . '"' : '';
		$html     = '<div class="' . ( $is_stars ? 'uxs-fp-stars' : 'uxs-fp-options uxs-fp-options--inline uxs-fp-nps' ) . '" role="radiogroup"' . $labelled . '>';

		for ( $i = $first; $i <= $max; $i++ ) {
			$input = sprintf(
				'<input type="radio" id="%1$s" name="%2$s" value="%3$d"%4$s%5$s>',
				esc_attr( $uid . '-' . $i ),
				esc_attr( $name ),
				$i,
				$i === $first ? $required : '',
				(string) $i === $default ? ' checked' : ''
			);
			$html .= $is_stars
				? '<label class="uxs-fp-star">' . $input . '<span aria-hidden="true">&#9733;</span><span class="uxs-sr-only">' . esc_html( $i . ' / ' . $max ) . '</span></label>'
				: '<label class="uxs-fp-option">' . $input . ' <span>' . (int) $i . '</span></label>';
		}
		$html .= '</div>';

		$low  = (string) ( $field['min_label'] ?? '' );
		$high = (string) ( $field['max_label'] ?? '' );
		if ( '' !== $low . $high ) {
			$html .= '<div class="uxs-fp-scale-ends"><span>' . esc_html( $low ) . '</span><span>' . esc_html( $high ) . '</span></div>';
		}
		return $html;
	}

	public static function css(): string {
		// The two :has() rules stay apart from the plain :checked one: a browser without :has() drops a whole rule.
		return '.uxs-fp-stars{display:flex;flex-wrap:wrap;align-self:flex-start;}'
			. '.uxs-fp-star{position:relative;cursor:pointer;padding:0 2px;font-size:32px;line-height:1.2;color:#8b939f;}'
			. '.uxs-fp-star input{position:absolute;inset:0;width:100%;height:100%;margin:0;opacity:0;cursor:pointer;}'
			. '.uxs-fp-star input:checked + span{color:#f59e0b;}'
			. '.uxs-fp-star:has(~ .uxs-fp-star input:checked) span{color:#f59e0b;}'
			. '.uxs-fp-star input:focus-visible + span{outline:2px solid #2563eb;border-radius:4px;}'
			. '.uxs-fp-field.has-error .uxs-fp-star{color:#dc2626;}'
			. '.uxs-fp-nps{gap:6px;}.uxs-fp-nps .uxs-fp-option{min-width:40px;padding:8px 6px;}'
			. '.uxs-fp-slider input[type=range]{width:100%;margin:0;min-height:32px;accent-color:#2563eb;}'
			. '.uxs-fp-scale-ends{display:flex;justify-content:space-between;gap:12px;font-size:12px;color:#6b7280;}'
			. '.uxs-fp-scale-ends output{font-size:14px;font-weight:700;color:#1f2937;}';
	}

	/** "4 / 5" for rating and NPS answers, the value as it is otherwise. */
	public static function display( array $meta, string $text ): string {
		if ( '' !== $text && in_array( $meta['type'] ?? '', self::SCORE_TYPES, true ) && ! empty( $meta['max'] ) ) {
			return $text . ' / ' . (int) $meta['max'];
		}
		return $text;
	}
}
