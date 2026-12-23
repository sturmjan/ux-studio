<?php
/**
 * Source: Contact Form 7, with the submissions stored by Flamingo.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\Mapping;

defined( 'ABSPATH' ) || exit;

/**
 * Forms: posts of type `wpcf7_contact_form`, meta `_form`, `_mail`, `_mail_2`, `_messages`,
 * `_additional_settings` (older versions: without the underscore). Contact Form 7 stores no submissions; its
 * companion Flamingo does: posts of type `flamingo_inbound`, meta `_fields`, `_field_<name>`, `_meta`, the
 * form is the channel term the form's meta `_flamingo` points to.
 */
final class ContactForm7Source extends AbstractFormsSource {

	/** Tag type => UX1 field type. Verified against the modules of Contact Form 7 6.2. */
	private const TYPES = array(
		'text'       => 'text',
		'email'      => 'email',
		'url'        => 'url',
		'tel'        => 'tel',
		'textarea'   => 'textarea',
		'number'     => 'number',
		'range'      => 'number',
		'date'       => 'date',
		'hidden'     => 'hidden',
		'select'     => 'select',
		'checkbox'   => 'checkbox_group',
		'radio'      => 'radio',
		'acceptance' => 'acceptance',
		'file'       => 'file',
		'captchar'   => 'captcha',
	);

	/** Tags that produce no field. */
	private const NO_FIELD = array( 'submit', 'response', 'count', 'captchac', 'quiz', 'reflection', 'output' );

	private function posts( string $type, string $status_sql, int $after = 0, int $limit = 1000 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_status, post_date FROM {$wpdb->posts} WHERE post_type = %s AND post_status {$status_sql} AND ID > %d ORDER BY ID ASC LIMIT %d", $type, $after, $limit ) ); // phpcs:ignore WordPress.DB
	}

	private function prop( int $id, string $name ) {
		$value = get_post_meta( $id, '_' . $name, true );
		return '' === $value ? get_post_meta( $id, $name, true ) : $value;
	}

	protected function read_forms(): array {
		$out = array();
		foreach ( $this->posts( 'wpcf7_contact_form', "NOT IN ('trash','auto-draft')" ) as $post ) {
			$id    = (int) $post->ID;
			$out[] = $this->convert(
				$id,
				(string) $post->post_title,
				array(
					'form'     => (string) $this->prop( $id, 'form' ),
					'mail'     => (array) $this->prop( $id, 'mail' ),
					'mail_2'   => (array) $this->prop( $id, 'mail_2' ),
					'messages' => (array) $this->prop( $id, 'messages' ),
					'extra'    => (string) $this->prop( $id, 'additional_settings' ),
				)
			);
		}
		return $out;
	}

	/**
	 * One Contact Form 7 form as a UX1 form. Public and free of database calls, for the tests.
	 *
	 * @param array{form:string,mail:array,mail_2:array,messages:array,extra:string} $props Form properties.
	 * @return array<string, mixed>
	 */
	public function convert( int $id, string $title, array $props ): array {
		$template = (string) $props['form'];
		$fields   = array();
		$map      = array();
		$lost     = array();
		$used     = array();
		$submit   = '';
		$before   = 0;

		preg_match_all( '/(\[?)\[([a-zA-Z_][a-zA-Z0-9_]*\*?)(?:[ \t\r\n]+([^\]]*?))?(?:[ \t\r\n]*\/)?\](?:([^\[]*?)\[\/\2\])?(\]?)/u', $template, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $matches as $match ) {
			if ( '[' === $match[1][0] && ']' === ( $match[5][0] ?? '' ) ) {
				continue; // [[escaped]].
			}
			$full     = $match[2][0];
			$type     = rtrim( $full, '*' );
			$offset   = $match[0][1];
			$preceding = substr( $template, $before, $offset - $before );
			$label     = self::label_before( substr( $template, 0, $offset ), $preceding );
			$before    = $offset + strlen( $match[0][0] );
			$atts      = (string) ( $match[3][0] ?? '' );
			$content   = trim( (string) ( $match[4][0] ?? '' ) );
			preg_match_all( '/"([^"]*)"|\'([^\']*)\'/', $atts, $quoted, PREG_SET_ORDER );
			$values  = array_map( static fn( array $q ): string => $q[2] ?? $q[1], $quoted );
			$options = preg_split( '/\s+/', trim( (string) preg_replace( '/"[^"]*"|\'[^\']*\'/', ' ', $atts ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();

			if ( 'submit' === $type ) {
				$submit = (string) ( $values[0] ?? '' );
				continue;
			}
			if ( in_array( $type, self::NO_FIELD, true ) ) {
				if ( 'quiz' === $type ) {
					$lost[] = __( 'the quiz question (spam protection)', 'ux-studio' );
				}
				continue;
			}
			if ( 'password' === $type && isset( $options[0] ) ) {
				// An add-on field: its stored values must not travel with the submissions.
				$map[ $options[0] ] = array(
					array(
						'key'   => '',
						'type'  => 'password',
						'label' => $options[0],
					),
				);
			}
			if ( ! isset( self::TYPES[ $type ] ) ) {
				/* translators: %s: tag name. */
				$lost[] = sprintf( __( 'the field [%s] of another add-on', 'ux-studio' ), $full );
				continue;
			}
			$name = (string) array_shift( $options );
			if ( '' === $name ) {
				continue;
			}

			$target = self::TYPES[ $type ];
			$has    = static fn( string $option ): bool => in_array( $option, $options, true );
			$opt    = static function ( string $prefix ) use ( $options ): string {
				foreach ( $options as $option ) {
					if ( 0 === strpos( $option, $prefix . ':' ) ) {
						return substr( $option, strlen( $prefix ) + 1 );
					}
				}
				return '';
			};
			$field  = array(
				'type'      => $target,
				'label'     => '' !== $label ? $label : ucfirst( trim( str_replace( array( '-', '_' ), ' ', $name ) ) ),
				'required'  => '*' === substr( $full, -1 ),
				'css_class' => $opt( 'class' ),
			);

			if ( in_array( $target, array( 'select', 'radio', 'checkbox_group' ), true ) ) {
				if ( 'select' === $target && $has( 'first_as_label' ) && $values ) {
					$field['placeholder'] = (string) array_shift( $values );
				}
				$choices = array();
				foreach ( $values as $value ) {
					$parts = explode( '|', $value, 2 );
					if ( isset( $parts[1] ) ) {
						/* translators: %s: field name. */
						$lost[] = sprintf( __( 'the hidden e-mail values behind the choices of "%s"', 'ux-studio' ), $name );
					}
					$choices[] = array(
						'label' => $parts[0],
						'value' => $parts[0],
					);
				}
				if ( 'select' === $target && $has( 'multiple' ) ) {
					$field['type'] = 'multiselect';
				}
				if ( 'checkbox_group' === $target && 1 === count( $choices ) ) {
					$field['type']        = 'checkbox';
					$field['placeholder'] = $choices[0]['label'];
				} else {
					$field['options'] = $choices;
				}
				if ( $has( 'free_text' ) ) {
					/* translators: %s: field name. */
					$lost[] = sprintf( __( 'the free text choice of "%s"', 'ux-studio' ), $name );
				}
			} elseif ( 'acceptance' === $target ) {
				$field['placeholder'] = '' !== $content ? $content : (string) ( $values[0] ?? '' );
				$field['required']    = ! $has( 'optional' );
				if ( '' === $field['placeholder'] ) {
					$field['placeholder'] = $field['label'];
				}
			} elseif ( 'file' === $target ) {
				$field['accept'] = preg_split( '/[|,]/', $opt( 'filetypes' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
				if ( preg_match( '/^(\d+)(kb|mb)?$/i', $opt( 'limit' ), $limit ) ) {
					$unit                 = strtolower( $limit[2] ?? '' );
					$bytes                = (int) $limit[1] * ( 'mb' === $unit ? 1048576 : ( 'kb' === $unit ? 1024 : 1 ) );
					$field['max_size_mb'] = max( 1, (int) ceil( $bytes / 1048576 ) );
				}
			} else {
				$first = (string) ( $values[0] ?? '' );
				if ( $has( 'placeholder' ) || $has( 'watermark' ) ) {
					$field['placeholder'] = $first;
				} else {
					$field['default_value'] = $first;
				}
				foreach ( array( 'minlength', 'maxlength', 'min', 'max' ) as $limit_name ) {
					if ( is_numeric( $opt( $limit_name ) ) ) {
						$field[ $limit_name ] = $opt( $limit_name );
					}
				}
			}

			$field['key'] = self::unique_key( $name, $used );
			$fields[]     = $field;
			$map[ $name ] = array(
				array(
					'key'   => $field['key'],
					'type'  => $field['type'],
					'label' => $field['label'],
				),
			);
		}

		$actions = array();
		foreach ( array( 'mail', 'mail_2' ) as $slot ) {
			$mail = $props[ $slot ];
			if ( empty( $mail['recipient'] ) || ( 'mail_2' === $slot && empty( $mail['active'] ) ) ) {
				continue;
			}
			$actions[] = $this->mail_action( $mail, $map, $lost );
		}
		$actions = self::email_actions( $actions, $lost );

		if ( '' !== trim( $props['extra'] ) ) {
			$lost[] = __( 'the additional settings of the form', 'ux-studio' );
		}

		return array(
			'key'      => 'form:' . $id,
			'title'    => $title,
			'fields'   => $fields,
			'settings' => array(
				'submit_text'  => $submit,
				'actions'      => $actions,
				'after_submit' => array(
					'mode'    => 'replace',
					'message' => esc_html( (string) ( $props['messages']['mail_sent_ok'] ?? '' ) ),
				),
			),
			'map'      => $map,
			'lost'     => $lost,
		);
	}

	/** Label of a tag: the text of the surrounding <label>, else the last text before the tag. */
	private static function label_before( string $head, string $preceding ): string {
		$open = strripos( $head, '<label' );
		$text = $preceding;
		if ( false !== $open && false === stripos( substr( $head, $open ), '</label>' ) ) {
			$text = substr( $head, $open );
			$text = (string) preg_replace( '/\[[^\]]*\]/', ' ', $text );
		}
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", wp_strip_all_tags( $text ) ) ) ) );
		return $lines ? rtrim( (string) end( $lines ), ' :*' ) : '';
	}

	/**
	 * @param array<string, mixed>  $mail Mail property.
	 * @param array<string, mixed>  $map  Field name => targets.
	 * @param string[]              $lost Extended.
	 * @return array<string, mixed>
	 */
	private function mail_action( array $mail, array $map, array &$lost ): array {
		$tags = array(
			'[_site_title]'       => (string) get_bloginfo( 'name' ),
			'[_site_admin_email]' => (string) get_option( 'admin_email' ),
			'[_site_url]'         => (string) home_url(),
			'[_date]'             => '{submission_date}',
		);
		foreach ( $map as $name => $targets ) {
			if ( '' === $targets[0]['key'] ) {
				continue;
			}
			$tags[ '[' . $name . ']' ] = '{' . $targets[0]['key'] . '}';
		}
		$replace = static function ( string $text ) use ( $tags, &$lost ): string {
			$text = strtr( $text, $tags );
			if ( preg_match_all( '/\[_?[a-zA-Z][\w.-]*\]/', $text, $left ) ) {
				/* translators: %s: tag names. */
				$lost[] = sprintf( __( 'the mail tags %s (left in the e-mail text)', 'ux-studio' ), implode( ', ', array_unique( $left[0] ) ) );
			}
			return $text;
		};

		$from_name  = '';
		$from_email = $replace( (string) ( $mail['sender'] ?? '' ) );
		if ( preg_match( '/^(.*)<([^>]*)>\s*$/', $from_email, $sender ) ) {
			$from_name  = trim( $sender[1], " \"'" );
			$from_email = trim( $sender[2] );
		}
		$reply_to = '';
		foreach ( preg_split( '/\r\n|\r|\n/', (string) ( $mail['additional_headers'] ?? '' ) ) ?: array() as $header ) {
			if ( preg_match( '/^\s*reply-to\s*:\s*(.+)$/i', $header, $h ) ) {
				$reply_to = $replace( trim( $h[1] ) );
			} elseif ( '' !== trim( $header ) ) {
				$lost[] = __( 'e-mail headers other than Reply-To (for example Cc or Bcc)', 'ux-studio' );
			}
		}
		if ( '' !== trim( (string) ( $mail['attachments'] ?? '' ) ) ) {
			$lost[] = __( 'e-mail attachments', 'ux-studio' );
		}

		return array(
			'type'          => 'email',
			'to'            => $replace( (string) $mail['recipient'] ),
			'subject'       => $replace( (string) ( $mail['subject'] ?? '' ) ),
			'from_name'     => $from_name,
			'from_email'    => $from_email,
			'reply_to'      => $reply_to,
			// A plain text body is escaped, or `<address>` would be read as a tag and disappear.
			'message'       => ! empty( $mail['use_html'] )
				? $replace( (string) ( $mail['body'] ?? '' ) )
				: self::html( esc_html( $replace( (string) ( $mail['body'] ?? '' ) ) ), false ),
			'include_table' => false,
		);
	}

	/** @return array<int, string> Flamingo channel term id => form key. */
	private function channels(): array {
		$out = array();
		foreach ( array_keys( $this->forms() ) as $key ) {
			$meta = get_post_meta( (int) substr( $key, 5 ), '_flamingo', true );
			if ( is_array( $meta ) && ! empty( $meta['channel'] ) ) {
				$out[ (int) $meta['channel'] ] = $key;
			}
		}
		return $out;
	}

	private function entry_where(): string {
		global $wpdb;
		$channels = implode( ',', array_map( 'intval', array_keys( $this->channels() ) ) );
		return "FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID
			INNER JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id AND t.taxonomy = 'flamingo_inbound_channel'
			WHERE p.post_type = 'flamingo_inbound' AND p.post_status IN ('publish','flamingo-spam') AND t.term_id IN ({$channels})";
	}

	protected function entry_count(): int {
		global $wpdb;
		return $this->channels() ? (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT p.ID) ' . $this->entry_where() ) : 0; // phpcs:ignore WordPress.DB
	}

	protected function entry_rows( int $after, int $limit ): array {
		global $wpdb;
		$channels = $this->channels();
		if ( ! $channels ) {
			return array();
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, p.post_status, p.post_date, t.term_id ' . $this->entry_where() . ' AND p.ID > %d GROUP BY p.ID ORDER BY p.ID ASC LIMIT %d', $after, $limit ) ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( $rows as $row ) {
			$id     = (int) $row->ID;
			$values = array();
			foreach ( (array) get_post_meta( $id, '_fields', true ) as $name => $value ) {
				$key = sanitize_key( '_field_' . $name );
				// Flamingo keeps the value in its own meta and leaves null in `_fields`; old records keep it there.
				$values[ $name ] = metadata_exists( 'post', $id, $key ) ? get_post_meta( $id, $key, true ) : $value;
			}
			$meta  = (array) get_post_meta( $id, '_meta', true );
			$out[] = array(
				'id'         => $id,
				'form_key'   => $channels[ (int) $row->term_id ] ?? '',
				'created_at' => (string) $row->post_date,
				'status'     => 'flamingo-spam' === $row->post_status ? 'spam' : 'read',
				'values'     => $values,
				'url'        => (string) ( $meta['url'] ?? '' ),
			);
		}
		return $out;
	}

	protected function map_extra( Mapping $m ): void {
		if ( 0 === $this->entry_count() ) {
			$m->note( __( 'Contact Form 7 stores no submissions. Submissions saved by the Flamingo plugin are offered when there are any.', 'ux-studio' ) );
		}
	}
}
