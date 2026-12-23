<?php
/**
 * Source: Fluent Forms.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\Mapping;

defined( 'ABSPATH' ) || exit;

/**
 * Tables `fluentform_forms` (`form_fields` JSON), `fluentform_form_meta` (`formSettings`, `notifications`) and
 * `fluentform_submissions` (`response` JSON). Uploaded files stay where they are, their addresses are copied
 * as text.
 */
final class FluentFormsSource extends AbstractFormsSource {

	private const TYPES = array(
		'input_text'          => 'text',
		'input_email'         => 'email',
		'input_number'        => 'number',
		'textarea'            => 'textarea',
		'select'              => 'select',
		'select_country'      => 'text',
		'input_radio'         => 'radio',
		'input_checkbox'      => 'checkbox_group',
		'input_url'           => 'url',
		'input_date'          => 'date',
		'input_password'      => 'password',
		'input_hidden'        => 'hidden',
		'input_file'          => 'file',
		'input_image'         => 'file',
		'phone'               => 'tel',
		'custom_html'         => 'html',
		'form_step'           => 'step',
		'terms_and_condition' => 'acceptance',
		'gdpr_agreement'      => 'acceptance',
	);

	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'fluentform_' . $name;
	}

	private function exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB
	}

	protected function read_forms(): array {
		global $wpdb;
		$forms = $this->table( 'forms' );
		if ( ! $this->exists( $forms ) ) {
			return array();
		}
		$meta_table = $this->table( 'form_meta' );
		$out        = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, title, form_fields FROM {$forms} ORDER BY id ASC LIMIT 1000" ) as $row ) { // phpcs:ignore WordPress.DB
			$settings      = array();
			$notifications = array();
			if ( $this->exists( $meta_table ) ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, value FROM {$meta_table} WHERE form_id = %d AND meta_key IN ('formSettings','notifications') ORDER BY id ASC", $row->id ) ) as $meta ) { // phpcs:ignore WordPress.DB
					$value = json_decode( (string) $meta->value, true );
					if ( ! is_array( $value ) ) {
						continue;
					}
					if ( 'notifications' === $meta->meta_key ) {
						$notifications[] = $value;
					} else {
						$settings = $value;
					}
				}
			}
			$out[] = $this->convert( (int) $row->id, (string) $row->title, (array) json_decode( (string) $row->form_fields, true ), $settings, $notifications );
		}
		return $out;
	}

	/**
	 * One Fluent Forms form as a UX1 form. Public for the tests.
	 *
	 * @param array<string, mixed>             $definition    Decoded `form_fields`.
	 * @param array<string, mixed>             $settings      `formSettings` meta.
	 * @param array<int, array<string, mixed>> $notifications `notifications` meta rows.
	 * @return array<string, mixed>
	 */
	public function convert( int $id, string $title, array $definition, array $settings, array $notifications ): array {
		$state = array(
			'fields' => array(),
			'map'    => array(),
			'lost'   => array(),
			'used'   => array(),
			'tags'   => array(),
		);
		$this->walk( (array) ( $definition['fields'] ?? array() ), $state );
		$lost = &$state['lost'];

		$actions = array();
		foreach ( $notifications as $note ) {
			if ( array_key_exists( 'enabled', $note ) && ! filter_var( $note['enabled'], FILTER_VALIDATE_BOOLEAN ) ) {
				continue;
			}
			$send = (array) ( $note['sendTo'] ?? array() );
			$kind = (string) ( $send['type'] ?? 'email' );
			if ( 'field' === $kind ) {
				$to = $state['tags'][ (string) ( $send['field'] ?? '' ) ] ?? '';
			} elseif ( 'email' === $kind ) {
				$to = $this->tags( (string) ( $send['email'] ?? '' ), $state['tags'], $lost );
			} else {
				$to     = '';
				$lost[] = __( 'an e-mail with conditional recipient routing', 'ux-studio' );
			}
			if ( '' === $to ) {
				continue;
			}
			if ( ! empty( $note['bcc'] ) ) {
				$lost[] = __( 'the Bcc recipients of an e-mail', 'ux-studio' );
			}
			if ( ! empty( $note['conditionals']['status'] ) ) {
				// Sending it without its condition would mail people who should not get it.
				$lost[] = __( 'an e-mail that is sent only under a condition', 'ux-studio' );
				continue;
			}
			$text      = fn( string $key ): string => $this->tags( (string) ( $note[ $key ] ?? '' ), $state['tags'], $lost );
			$actions[] = array(
				'type'          => 'email',
				'to'            => $to,
				'subject'       => $text( 'subject' ),
				'from_name'     => $text( 'fromName' ),
				'from_email'    => $text( 'fromEmail' ),
				'reply_to'      => $text( 'replyTo' ),
				'message'       => $text( 'message' ),
				'include_table' => false,
			);
		}

		$confirmation = (array) ( $settings['confirmation'] ?? array() );
		$after        = array(
			'mode'    => 'replace',
			'message' => (string) ( $confirmation['messageToShow'] ?? '' ),
		);
		$to_type      = (string) ( $confirmation['redirectTo'] ?? 'samePage' );
		if ( 'customUrl' === $to_type && ! empty( $confirmation['customUrl'] ) ) {
			$after = array(
				'mode'          => 'redirect',
				'redirect_type' => 'url',
				'redirect_url'  => (string) $confirmation['customUrl'],
			);
		} elseif ( 'customPage' === $to_type && ! empty( $confirmation['customPage'] ) ) {
			$after = array(
				'mode'             => 'redirect',
				'redirect_type'    => 'page',
				'redirect_page_id' => (int) $confirmation['customPage'],
			);
		}

		return array(
			'key'      => 'form:' . $id,
			'title'    => $title,
			'fields'   => $state['fields'],
			'settings' => array(
				'submit_text'  => wp_strip_all_tags( (string) ( $definition['submitButton']['settings']['button_ui']['text'] ?? '' ) ),
				'actions'      => $actions,
				'after_submit' => $after,
			),
			'map'      => $state['map'],
			'lost'     => $state['lost'],
		);
	}

	/**
	 * @param array<int|string, mixed> $elements Elements.
	 * @param array<string, mixed>     $state    Collected fields, map, losses.
	 * @param string                   $parent   Name of the name / address element the children belong to.
	 */
	private function walk( array $elements, array &$state, string $parent = '' ): void {
		foreach ( $elements as $sub => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$kind     = (string) ( $element['element'] ?? '' );
			$atts     = (array) ( $element['attributes'] ?? array() );
			$settings = (array) ( $element['settings'] ?? array() );
			$name     = (string) ( $atts['name'] ?? '' );
			if ( 'container' === $kind ) {
				foreach ( (array) ( $element['columns'] ?? array() ) as $column ) {
					$this->walk( (array) ( $column['fields'] ?? array() ), $state );
				}
				continue;
			}
			if ( 'input_name' === $kind || 'address' === $kind ) {
				$this->walk( (array) ( $element['fields'] ?? array() ), $state, $name );
				continue;
			}
			if ( '' !== $parent && array_key_exists( 'visible', $settings ) && ! $settings['visible'] ) {
				continue;
			}
			$label = wp_strip_all_tags( (string) ( $settings['label'] ?? $settings['admin_field_label'] ?? '' ) );
			if ( ! isset( self::TYPES[ $kind ] ) ) {
				if ( ! in_array( $kind, array( 'section_break', 'recaptcha', 'hcaptcha', 'turnstile', 'button' ), true ) ) {
					/* translators: 1: field label, 2: element type. */
					$state['lost'][] = sprintf( __( 'the field "%1$s" (%2$s)', 'ux-studio' ), $label, $kind );
				}
				if ( in_array( $kind, array( 'recaptcha', 'hcaptcha', 'turnstile' ), true ) ) {
					$state['lost'][] = __( 'the CAPTCHA (set it up in the form settings)', 'ux-studio' );
				}
				continue;
			}
			if ( ! empty( $settings['conditional_logics']['status'] ) ) {
				/* translators: %s: field label. */
				$state['lost'][] = sprintf( __( 'the conditional logic of "%s"', 'ux-studio' ), $label );
			}
			$field = array(
				'type'          => self::TYPES[ $kind ],
				'label'         => $label,
				'required'      => ! empty( $settings['validation_rules']['required']['value'] ),
				'placeholder'   => (string) ( $atts['placeholder'] ?? '' ),
				'default_value' => is_scalar( $atts['value'] ?? '' ) ? (string) ( $atts['value'] ?? '' ) : '',
			);
			if ( false !== strpos( $field['default_value'], '{' ) || in_array( $field['type'], array( 'radio', 'checkbox_group', 'select' ), true ) ) {
				$field['default_value'] = '';
			}
			if ( in_array( $field['type'], array( 'select', 'radio', 'checkbox_group' ), true ) ) {
				$field['options'] = array();
				foreach ( (array) ( $settings['advanced_options'] ?? array() ) as $option ) {
					$field['options'][] = array(
						'label' => (string) ( $option['label'] ?? '' ),
						'value' => (string) ( $option['value'] ?? '' ),
					);
				}
				if ( 'select' === $kind && ! empty( $atts['multiple'] ) ) {
					$field['type'] = 'multiselect';
				}
				if ( 'select' === $kind ) {
					$field['placeholder'] = (string) ( $settings['placeholder'] ?? '' );
				}
			}
			if ( 'acceptance' === $field['type'] ) {
				$field['placeholder'] = (string) ( $settings['tnc_html'] ?? $label );
				$field['required']    = 'gdpr_agreement' === $kind || $field['required'];
			}
			if ( 'html' === $field['type'] ) {
				$field['html'] = (string) ( $settings['html_codes'] ?? '' );
			}

			$source         = '' !== $parent ? $parent . '.' . $name : $name;
			$field['key']   = self::unique_key( '' !== $name ? ( '' !== $parent ? $parent . '_' . $name : $name ) : $kind, $state['used'] );
			$state['fields'][] = $field;
			if ( in_array( $field['type'], array( 'html', 'step' ), true ) || '' === $name ) {
				continue;
			}
			$target = array(
				'key'   => $field['key'],
				'type'  => $field['type'],
				'label' => '' !== $label ? $label : $name,
			);
			if ( '' !== $parent ) {
				$target['sub']              = $name;
				$state['map'][ $parent ][]  = $target;
				$state['tags'][ $parent ]   = trim( ( $state['tags'][ $parent ] ?? '' ) . ' {' . $field['key'] . '}' );
			} else {
				$state['map'][ $name ][] = $target;
			}
			$state['tags'][ $source ] = '{' . $field['key'] . '}';
		}
	}

	/**
	 * Fluent Forms shortcodes to merge tags.
	 *
	 * @param array<string, string> $tags Source field name => merge tags.
	 * @param string[]              $lost Extended.
	 */
	private function tags( string $text, array $tags, array &$lost ): string {
		$text = strtr(
			$text,
			array(
				'{all_data}'                       => '{submission_table}',
				'{all_data_without_hidden_fields}' => '{submission_table}',
				'{wp.admin_email}'                 => (string) get_option( 'admin_email' ),
				'{wp.site_title}'                  => (string) get_bloginfo( 'name' ),
			)
		);
		return (string) preg_replace_callback(
			'/\{([a-z_]+)\.([^{}\s]+)\}/i',
			static function ( array $m ) use ( $tags, &$lost ): string {
				if ( 'inputs' === $m[1] && isset( $tags[ $m[2] ] ) ) {
					return $tags[ $m[2] ];
				}
				/* translators: %s: shortcode. */
				$lost[] = sprintf( __( 'the shortcode %s', 'ux-studio' ), $m[0] );
				return $m[0];
			},
			$text
		);
	}

	protected function entry_count(): int {
		global $wpdb;
		$table = $this->table( 'submissions' );
		return $this->exists( $table ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status IS NULL OR status <> 'trashed'" ) : 0; // phpcs:ignore WordPress.DB
	}

	protected function entry_rows( int $after, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'submissions' );
		if ( ! $this->exists( $table ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, form_id, response, source_url, status, created_at FROM {$table} WHERE id > %d AND (status IS NULL OR status <> 'trashed') ORDER BY id ASC LIMIT %d", $after, $limit ) ) as $row ) { // phpcs:ignore WordPress.DB
			$values = array();
			foreach ( (array) json_decode( (string) $row->response, true ) as $name => $value ) {
				// Internal fields of the plugin and of WordPress (nonce, referrer).
				if ( 0 !== strpos( (string) $name, '_' ) ) {
					$values[ $name ] = $value;
				}
			}
			$status = (string) $row->status;
			$out[]  = array(
				'id'         => (int) $row->id,
				'form_key'   => 'form:' . (int) $row->form_id,
				'created_at' => (string) $row->created_at,
				'status'     => 'spam' === $status ? 'spam' : ( 'read' === $status ? 'read' : 'unread' ),
				'values'     => $values,
				'url'        => (string) $row->source_url,
			);
		}
		return $out;
	}

	protected function map_extra( Mapping $m ): void {
		$m->lossy( __( 'Payments, integrations (feeds) and uploaded files are not copied. Addresses of uploaded files stay in the submissions as text.', 'ux-studio' ) );
	}
}
