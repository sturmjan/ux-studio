<?php
/**
 * Source: WPForms (form definitions).
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\Mapping;

defined( 'ABSPATH' ) || exit;

/**
 * Forms: posts of type `wpforms`, the definition is JSON in post_content (`fields`, `settings`). WPForms Lite
 * stores no submissions; where the paid version keeps them could not be verified, so they are not read.
 */
final class WpFormsSource extends AbstractFormsSource {

	private const TYPES = array(
		'text'          => 'text',
		'textarea'      => 'textarea',
		'email'         => 'email',
		'number'        => 'number',
		'number-slider' => 'number',
		'select'        => 'select',
		'radio'         => 'radio',
		'checkbox'      => 'checkbox_group',
		'gdpr-checkbox' => 'acceptance',
		'name'          => 'text',
		'url'           => 'url',
		'phone'         => 'tel',
		'hidden'        => 'hidden',
		'password'      => 'password',
		'file-upload'   => 'file',
		'pagebreak'     => 'step',
		'html'          => 'html',
	);

	protected function read_forms(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( "SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE post_type = 'wpforms' AND post_status NOT IN ('trash','auto-draft') ORDER BY ID ASC LIMIT 1000" ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( $rows as $row ) {
			// The same decoding as wpforms_decode(): JSON, then unslash.
			$data = json_decode( (string) $row->post_content, true );
			if ( is_array( $data ) ) {
				$out[] = $this->convert( (int) $row->ID, (string) $row->post_title, (array) wp_unslash( $data ) );
			}
		}
		return $out;
	}

	/**
	 * One WPForms definition as a UX1 form. Public for the tests.
	 *
	 * @param array<string, mixed> $data Decoded definition.
	 * @return array<string, mixed>
	 */
	public function convert( int $id, string $title, array $data ): array {
		$settings = (array) ( $data['settings'] ?? array() );
		$fields   = array();
		$map      = array();
		$lost     = array();
		$used     = array();
		$tags     = array();

		foreach ( (array) ( $data['fields'] ?? array() ) as $field ) {
			$type  = (string) ( $field['type'] ?? '' );
			$fid   = (string) ( $field['id'] ?? '' );
			$label = (string) ( $field['label'] ?? '' );
			if ( ! isset( self::TYPES[ $type ] ) ) {
				if ( 'divider' !== $type ) {
					/* translators: 1: field label, 2: field type. */
					$lost[] = sprintf( __( 'the field "%1$s" (%2$s)', 'ux-studio' ), $label, $type );
				}
				continue;
			}
			if ( ! empty( $field['conditionals'] ) ) {
				/* translators: %s: field label. */
				$lost[] = sprintf( __( 'the conditional logic of "%s"', 'ux-studio' ), $label );
			}
			$base = array(
				'type'          => self::TYPES[ $type ],
				'label'         => $label,
				'required'      => ! empty( $field['required'] ),
				'placeholder'   => (string) ( $field['placeholder'] ?? '' ),
				'default_value' => (string) ( $field['default_value'] ?? '' ),
				'css_class'     => (string) ( $field['css'] ?? '' ),
			);
			if ( preg_match( '/\{[a-z_]+/i', $base['default_value'] ) ) {
				$base['default_value'] = '';
				/* translators: %s: field label. */
				$lost[] = sprintf( __( 'the dynamic default value of "%s"', 'ux-studio' ), $label );
			}

			// A name field with parts becomes one field per part.
			$format = (string) ( $field['format'] ?? 'first-last' );
			if ( 'name' === $type && 'simple' !== $format ) {
				$parts = 'first-middle-last' === $format ? array( 'first', 'middle', 'last' ) : array( 'first', 'last' );
				$keys  = array();
				foreach ( $parts as $part ) {
					$one                  = $base;
					$one['label']         = trim( $label . ' (' . $part . ')' );
					$one['key']           = self::unique_key( $label . '_' . $part, $used );
					$one['required']      = $base['required'] && 'middle' !== $part;
					$one['placeholder']   = (string) ( $field[ $part . '_placeholder' ] ?? '' );
					$one['default_value'] = '';
					$one['width']         = 50;
					$fields[]             = $one;
					$keys[]               = '{' . $one['key'] . '}';
					$map[ $fid ][]        = array(
						'key'   => $one['key'],
						'type'  => 'text',
						'label' => $one['label'],
						'sub'   => $part,
					);
				}
				$tags[ $fid ] = implode( ' ', $keys );
				continue;
			}

			if ( in_array( $base['type'], array( 'select', 'radio', 'checkbox_group', 'acceptance' ), true ) ) {
				$choices = array();
				foreach ( (array) ( $field['choices'] ?? array() ) as $choice ) {
					$value     = (string) ( $choice['value'] ?? '' );
					$choices[] = array(
						'label' => (string) ( $choice['label'] ?? '' ),
						'value' => '' !== $value ? $value : (string) ( $choice['label'] ?? '' ),
					);
				}
				if ( 'acceptance' === $base['type'] ) {
					$base['placeholder'] = (string) ( $choices[0]['label'] ?? $label );
				} else {
					$base['options'] = $choices;
					if ( 'select' === $type && ! empty( $field['multiple'] ) ) {
						$base['type'] = 'multiselect';
					}
				}
			}
			if ( 'step' === $base['type'] ) {
				$base['step_title'] = (string) ( $field['title'] ?? $label );
			}
			if ( 'html' === $base['type'] ) {
				$base['html'] = (string) ( $field['code'] ?? '' );
			}

			$base['key'] = self::unique_key( '' !== $label ? $label : 'field_' . $fid, $used );
			$fields[]    = $base;
			if ( ! in_array( $base['type'], array( 'step', 'html' ), true ) ) {
				$map[ $fid ]  = array(
					array(
						'key'   => $base['key'],
						'type'  => $base['type'],
						'label' => $label,
					),
				);
				$tags[ $fid ] = '{' . $base['key'] . '}';
			}
		}

		$actions = array();
		if ( ! empty( $settings['notification_enable'] ) ) {
			foreach ( (array) ( $settings['notifications'] ?? array() ) as $note ) {
				if ( empty( $note['email'] ) || ( isset( $note['enable'] ) && 0 === (int) $note['enable'] ) ) {
					continue;
				}
				if ( ! empty( $note['conditional_logic'] ) ) {
					// Sending it without its condition would mail people who should not get it.
					$lost[] = __( 'an e-mail that is sent only under a condition', 'ux-studio' );
					continue;
				}
				if ( ! empty( $note['carboncopy'] ) ) {
					$lost[] = __( 'the Cc recipients of an e-mail', 'ux-studio' );
				}
				$text      = fn( string $key ): string => $this->tags( (string) ( $note[ $key ] ?? '' ), $tags, $lost );
				$message   = (string) ( $note['message'] ?? '' );
				$actions[] = array(
					'type'          => 'email',
					'to'            => $text( 'email' ),
					'subject'       => $text( 'subject' ),
					'from_name'     => $text( 'sender_name' ),
					'from_email'    => $text( 'sender_address' ),
					'reply_to'      => $text( 'replyto' ),
					'message'       => self::html( $this->tags( '' !== $message ? $message : '{all_fields}', $tags, $lost ), false ),
					'include_table' => false,
				);
			}
		}

		$actions = self::email_actions( $actions, $lost );

		$confirmations = (array) ( $settings['confirmations'] ?? array() );
		$first         = (array) ( reset( $confirmations ) ?: array() );
		$after         = array(
			'mode'    => 'replace',
			'message' => (string) ( $first['message'] ?? '' ),
		);
		if ( 'redirect' === ( $first['type'] ?? '' ) && ! empty( $first['redirect'] ) ) {
			$after = self::redirect_after( (string) $first['redirect'], $lost ) ?? $after;
		} elseif ( 'page' === ( $first['type'] ?? '' ) && ! empty( $first['page'] ) ) {
			$after = array(
				'mode'             => 'redirect',
				'redirect_type'    => 'page',
				'redirect_page_id' => (int) $first['page'],
			);
		}
		if ( count( $confirmations ) > 1 ) {
			$lost[] = __( 'all confirmations but the first one', 'ux-studio' );
		}

		return array(
			'key'      => 'form:' . $id,
			'title'    => '' !== $title ? $title : (string) ( $settings['form_title'] ?? '' ),
			'fields'   => $fields,
			'settings' => array(
				'submit_text'  => (string) ( $settings['submit_text'] ?? '' ),
				'actions'      => $actions,
				'after_submit' => $after,
			),
			'map'      => $map,
			'lost'     => $lost,
		);
	}

	/**
	 * Smart tags to merge tags.
	 *
	 * @param array<string, string> $tags Field id => merge tags.
	 * @param string[]              $lost Extended.
	 */
	private function tags( string $text, array $tags, array &$lost ): string {
		$text = strtr(
			$text,
			array(
				'{all_fields}'  => '{submission_table}',
				'{admin_email}' => (string) get_option( 'admin_email' ),
				'{site_name}'   => (string) get_bloginfo( 'name' ),
				'{form_name}'   => '{form_title}',
			)
		);
		return (string) preg_replace_callback(
			'/\{field_id="(\d+)[^"]*"\}|\{(?!submission_table\}|form_title\})[a-z_]+(?: [a-z_]+="[^"]*")*\}/',
			static function ( array $m ) use ( $tags, &$lost ): string {
				if ( isset( $m[1] ) && isset( $tags[ $m[1] ] ) ) {
					return $tags[ $m[1] ];
				}
				// A tag that is already one of the merge tags made above stays.
				foreach ( $tags as $merge ) {
					if ( false !== strpos( $merge, $m[0] ) ) {
						return $m[0];
					}
				}
				/* translators: %s: smart tag. */
				$lost[] = sprintf( __( 'the smart tag %s', 'ux-studio' ), $m[0] );
				return $m[0];
			},
			$text
		);
	}

	protected function map_extra( Mapping $m ): void {
		$m->lossy( __( 'Submissions are not copied. WPForms Lite stores none; export the entries of the paid version from WPForms itself before you remove it.', 'ux-studio' ) );
	}
}
