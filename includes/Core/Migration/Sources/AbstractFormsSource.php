<?php
/**
 * Shared data phase of the form plugin sources.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\AbstractSource;
use UxStudio\Core\Migration\Mapping;
use UxStudio\Core\Migration\MigrationMap;
use UxStudio\Modules\Forms\Module as FormsModule;

defined( 'ABSPATH' ) || exit;

/**
 * Target module `forms`: form definitions and, when the admin ticks "also move the submissions", the stored
 * submissions. The old plugin is only read.
 *
 * Every form is created as a DRAFT: it does nothing until the admin publishes it and puts its shortcode on a
 * page. The old plugin is never deactivated by the switch (plugin_slugs() is empty), because the pages still
 * hold its shortcodes and would show them as plain text without it.
 */
abstract class AbstractFormsSource extends AbstractSource {

	protected const BATCH = 200;

	/** The forms module keeps at most this many actions of one form. */
	private const MAX_ACTIONS = 5;

	/** @var array<string, array<string, mixed>>|null Normalized forms by key. */
	private ?array $forms = null;

	/**
	 * Every form of the old plugin. One form: `key` (`form:<id>`), `title`, `fields` (UX1 definitions),
	 * `settings`, `map` (source field name => [target keys, types, labels]), `lost` (string[]).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	abstract protected function read_forms(): array;

	/** How many stored submissions the plugin has (0 when it stores none). */
	protected function entry_count(): int {
		return 0;
	}

	/**
	 * Submissions with an id above $after, oldest id first. One: `id`, `form_key`, `created_at` (site local
	 * time), `status` (unread|read|spam), `values` (source field name => value), `url`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function entry_rows( int $after, int $limit ): array {
		return array();
	}

	/** @return array<string, array<string, mixed>> */
	protected function forms(): array {
		if ( null === $this->forms ) {
			$this->forms = array();
			foreach ( $this->read_forms() as $form ) {
				$this->forms[ $form['key'] ] = $form;
			}
		}
		return $this->forms;
	}

	public function plugin_slugs(): array {
		return array();
	}

	public function options(): array {
		if ( 0 === $this->entry_count() ) {
			return array();
		}
		return array(
			array(
				'key'     => 'entries',
				'label'   => __( 'Also move the stored submissions', 'ux-studio' ),
				'help'    => __( 'Copies the submissions the old plugin stored. They contain personal data. Uploaded files are not copied.', 'ux-studio' ),
				'default' => false,
			),
		);
	}

	protected function has_data(): bool {
		return array() !== $this->forms();
	}

	protected function changes_behavior(): bool {
		return false;
	}

	protected function map( bool $active ): Mapping {
		$m = new Mapping();
		if ( ! $this->forms() ) {
			$m->note( __( 'The plugin has no forms stored, there is nothing to transfer.', 'ux-studio' ) );
			return $m;
		}
		$m->note( __( 'Forms are created as drafts. Publish each one and replace the old shortcode on your pages with [uxstudio_form id="..."]; the switch does not turn the old plugin off, do that yourself afterwards.', 'ux-studio' ) );
		$m->note( __( 'The layout (HTML between the fields) is not copied. Check every form and its e-mails before publishing it.', 'ux-studio' ) );
		foreach ( $this->forms() as $form ) {
			if ( $form['lost'] ) {
				$m->lossy(
					sprintf(
						/* translators: 1: form name, 2: list of what is not transferred. */
						__( 'Form "%1$s", not transferred: %2$s', 'ux-studio' ),
						$form['title'],
						implode( '; ', array_unique( $form['lost'] ) )
					)
				);
			}
		}
		$this->map_extra( $m );
		return $m;
	}

	/** Plugin specific notes. */
	protected function map_extra( Mapping $m ): void {}

	protected function data_kind(): string {
		return 'form';
	}

	protected function data_label(): string {
		return __( 'Forms and submissions', 'ux-studio' );
	}

	protected function data_total( array $options ): int {
		return count( $this->forms() ) + ( ! empty( $options['entries'] ) ? $this->entry_count() : 0 );
	}

	protected function data_plan( array $options ): array {
		return array(
			array(
				'key'   => 'form',
				'label' => __( 'Forms', 'ux-studio' ),
				'count' => count( $this->forms() ),
			),
			array(
				'key'   => 'entry',
				'label' => __( 'Stored submissions', 'ux-studio' ),
				'count' => $this->entry_count(),
			),
		);
	}

	/** Forms in the first batch, then the submissions by id. */
	protected function read_batch( $position, int $limit, array $options ): array {
		$with_entries = ! empty( $options['entries'] ) && $this->entry_count() > 0;
		if ( null === $position ) {
			$items = array();
			foreach ( $this->forms() as $form ) {
				$items[] = array(
					'key'   => $form['key'],
					'label' => $form['title'],
					'type'  => 'form',
				);
			}
			return array(
				'items' => $items,
				'next'  => 0,
				'done'  => ! $with_entries,
			);
		}
		$after = (int) $position;
		$items = array();
		$rows  = $with_entries ? $this->entry_rows( $after, $limit ) : array();
		foreach ( $rows as $row ) {
			$after   = (int) $row['id'];
			$items[] = array(
				'key'   => 'entry:' . $row['id'],
				'label' => '#' . $row['id'],
				'type'  => 'entry',
				'row'   => $row,
			);
		}
		return array(
			'items' => $items,
			'next'  => $after,
			'done'  => count( $rows ) < $limit,
		);
	}

	public function target_tables(): array {
		// No table snapshot: restoring it would wipe inquiries received after the move. The rollback deletes the mapped rows.
		return array();
	}

	protected function prepare_data(): void {
		FormsModule::ensure_tables();
	}

	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB
	}

	/** Id of the UX1 Studio object an earlier run created and that still exists, or 0. Writes nothing. */
	private function existing( string $key, string $type ): int {
		global $wpdb;
		$table = $wpdb->prefix . ( 'form' === $type ? 'uxstudio_forms' : 'uxstudio_form_submissions' );
		if ( ! $this->table_exists( $table ) || ! $this->table_exists( MigrationMap::table() ) ) {
			return 0;
		}
		$id = (int) MigrationMap::get( $this->slug, $key, 'form' === $type ? 'form' : 'form_entry' );
		return $id > 0 ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", $id ) ) : 0; // phpcs:ignore WordPress.DB
	}

	protected function preview_item( array $item, array $ctx ): array {
		if ( $this->existing( (string) $item['key'], (string) $item['type'] ) ) {
			return array( 'status' => 'unchanged' );
		}
		if ( 'entry' === $item['type'] && ! isset( $this->forms()[ $item['row']['form_key'] ] ) ) {
			return $this->orphan();
		}
		return array( 'status' => 'created' );
	}

	/** @return array{status:string,message:string} */
	private function orphan(): array {
		return array(
			'status'  => 'skipped',
			'message' => __( 'The form of this submission no longer exists.', 'ux-studio' ),
		);
	}

	protected function apply_item( array $item, array $ctx ): array {
		if ( $this->existing( (string) $item['key'], (string) $item['type'] ) ) {
			return array( 'status' => 'unchanged' );
		}
		return 'form' === $item['type'] ? $this->create_form( $this->forms()[ $item['key'] ] ) : $this->create_entry( $item['row'] );
	}

	/**
	 * @param array<string, mixed> $form Normalized form.
	 * @return array<string, mixed>
	 */
	private function create_form( array $form ): array {
		$created = ( new FormsModule( 'forms', array() ) )->create_form(
			array(
				'title'    => mb_substr( '' !== $form['title'] ? $form['title'] : $form['key'], 0, 190 ),
				'fields'   => $form['fields'],
				'settings' => $form['settings'],
				'status'   => 'draft',
			)
		);
		if ( empty( $created['id'] ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'The form could not be created.', 'ux-studio' ),
			);
		}
		return array(
			'status'   => 'created',
			'map_type' => 'form',
			'map_id'   => (string) $created['id'],
		);
	}

	/**
	 * @param array<string, mixed> $row Stored submission.
	 * @return array<string, mixed>
	 */
	private function create_entry( array $row ): array {
		global $wpdb;
		$form = $this->forms()[ $row['form_key'] ] ?? null;
		$id   = $form ? $this->existing( (string) $row['form_key'], 'form' ) : 0;
		if ( ! $id ) {
			return $this->orphan();
		}
		$converted = self::convert_values( $form, (array) $row['values'] );
		$search    = implode( ' ', array_map( static fn( $v ): string => is_array( $v ) ? implode( ' ', $v ) : (string) $v, $converted['values'] ) );
		$ok        = $wpdb->insert(
			$wpdb->prefix . 'uxstudio_form_submissions',
			array(
				'form_id'              => $id,
				'form_title'           => mb_substr( (string) $form['title'], 0, 190 ),
				'values_json'          => wp_json_encode( $converted['values'] ),
				'fields_snapshot_json' => wp_json_encode( $converted['snapshot'] ),
				'meta_json'            => wp_json_encode(
					array(
						'ip_hash'    => '',
						'user_agent' => '',
						'referrer'   => '',
						'page_url'   => esc_url_raw( (string) ( $row['url'] ?? '' ) ),
					)
				),
				'search_text'          => wp_strip_all_tags( $search ),
				'status'               => (string) $row['status'],
				'created_at'           => mb_substr( (string) $row['created_at'], 0, 19 ),
			)
		);
		return false === $ok
			? array(
				'status'  => 'error',
				'message' => __( 'A submission could not be copied.', 'ux-studio' ),
			)
			: array(
				'status'   => 'created',
				'map_type' => 'form_entry',
				'map_id'   => (string) $wpdb->insert_id,
			);
	}

	/**
	 * Source values under the target field keys. A value of a field the form no longer has is kept under its
	 * old name, so nothing stored is silently dropped; passwords are never copied.
	 *
	 * @param array<string, mixed> $form   Normalized form.
	 * @param array<string, mixed> $values Source values.
	 * @return array{values:array<string, mixed>,snapshot:array<string, array{label:string,type:string}>}
	 */
	public static function convert_values( array $form, array $values ): array {
		$out      = array();
		$snapshot = array();
		foreach ( $values as $name => $value ) {
			$targets = $form['map'][ $name ] ?? array(
				array(
					'key'   => sanitize_key( (string) $name ),
					'type'  => 'text',
					'label' => (string) $name,
				),
			);
			foreach ( $targets as $target ) {
				if ( '' === $target['key'] || 'password' === $target['type'] ) {
					continue;
				}
				$part = isset( $target['sub'] ) ? ( is_array( $value ) ? ( $value[ $target['sub'] ] ?? '' ) : $value ) : $value;
				if ( is_array( $part ) ) {
					$part = array_values( array_map( 'strval', array_filter( $part, 'is_scalar' ) ) );
					$part = in_array( $target['type'], array( 'checkbox_group', 'multiselect' ), true ) ? $part : implode( ', ', $part );
				} else {
					$part = (string) $part;
				}
				$type = $target['type'];
				if ( in_array( $type, array( 'file', 'signature' ), true ) ) {
					// The old files stay where they are: a `file` value without an uploaded file is shown nowhere.
					$type = preg_match( '#^https?://\S+$#', (string) $part ) ? 'url' : 'text';
				}
				$out[ $target['key'] ]      = $part;
				$snapshot[ $target['key'] ] = array(
					'label' => $target['label'],
					'type'  => $type,
				);
			}
		}
		return array(
			'values'   => $out,
			'snapshot' => $snapshot,
		);
	}

	protected function verify_item( array $item ): array {
		$ok = $this->existing( (string) $item['key'], (string) $item['type'] ) > 0
			|| ( 'entry' === $item['type'] && ! isset( $this->forms()[ $item['row']['form_key'] ] ) );
		return array(
			'ok'     => $ok,
			'detail' => $ok ? '' : __( 'Not found in UX1 Studio.', 'ux-studio' ),
		);
	}

	/* ── Helpers of the converters ── */

	/** A field key that is safe and not yet used in the form. */
	protected static function unique_key( string $wanted, array &$used ): string {
		$base = sanitize_key( $wanted );
		$base = '' === $base ? 'field' : substr( $base, 0, 60 );
		$key  = $base;
		for ( $n = 2; in_array( $key, $used, true ); ++$n ) {
			$key = $base . '_' . $n;
		}
		$used[] = $key;
		return $key;
	}

	/**
	 * The module sends one e-mail action to one plain address: a recipient list becomes one action per address,
	 * `Name <address>` becomes the address. An action left without a recipient is dropped (the module would send
	 * it to the site administrator instead).
	 *
	 * @param array<int, array<string, mixed>> $actions E-mail actions with the old `to` and `reply_to` texts.
	 * @param string[]                         $lost    Extended.
	 * @return array<int, array<string, mixed>>
	 */
	protected static function email_actions( array $actions, array &$lost ): array {
		$out = array();
		foreach ( $actions as $action ) {
			$seen     = count( $lost );
			$to       = self::addresses( (string) $action['to'], $lost );
			$reply_to = self::addresses( (string) $action['reply_to'], $lost );
			if ( ! $to && count( $lost ) === $seen ) {
				$lost[] = __( 'an e-mail without a recipient', 'ux-studio' );
			}
			if ( count( $reply_to ) > 1 ) {
				$lost[] = __( 'all Reply-To addresses but the first one', 'ux-studio' );
			}
			foreach ( $to as $address ) {
				$out[] = array_merge(
					$action,
					array(
						'to'       => $address,
						'reply_to' => $reply_to[0] ?? '',
					)
				);
			}
		}
		if ( count( $out ) > self::MAX_ACTIONS ) {
			/* translators: %s: e-mail addresses. */
			$lost[] = sprintf( __( 'the e-mails to %s (a form keeps five actions)', 'ux-studio' ), implode( ', ', array_column( array_slice( $out, self::MAX_ACTIONS ), 'to' ) ) );
		}
		return array_slice( $out, 0, self::MAX_ACTIONS );
	}

	/**
	 * @param string[] $lost Extended.
	 * @return string[] Addresses or merge tags.
	 */
	private static function addresses( string $list, array &$lost ): array {
		$out = array();
		// A comma inside a quoted name does not split.
		foreach ( preg_split( '/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $list ) ?: array() as $piece ) {
			$piece = trim( $piece );
			if ( preg_match( '/<([^<>]*)>$/', $piece, $m ) ) {
				$piece = trim( $m[1] );
			}
			if ( '' === $piece ) {
				continue;
			}
			if ( false === strpos( $piece, '@' ) && false === strpos( $piece, '{' ) ) {
				/* translators: %s: text. */
				$lost[] = sprintf( __( 'the e-mail recipient "%s" (not an address)', 'ux-studio' ), $piece );
				continue;
			}
			$out[] = $piece;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The "After submit" redirect to an address the old plugin already redirects to.
	 *
	 * @param string[] $lost Extended.
	 * @return array<string, mixed>|null Null when the address cannot be used.
	 */
	protected static function redirect_after( string $url, array &$lost ): ?array {
		if ( false !== strpos( $url, '{' ) ) {
			/* translators: %s: address. */
			$lost[] = sprintf( __( 'the redirect to %s (it contains a smart tag)', 'ux-studio' ), $url );
			return null;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return array(
			'mode'              => 'redirect',
			'redirect_type'     => 'url',
			'redirect_url'      => $url,
			// The module blanks an address of another site unless it is explicitly allowed.
			'redirect_external' => '' !== $host && strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== $host,
		);
	}

	/** Text (or ready HTML) of an e-mail or a confirmation as HTML. */
	protected static function html( string $text, bool $is_html ): string {
		if ( $is_html || '' === trim( $text ) ) {
			return $text;
		}
		$paragraphs = preg_split( "/\n{2,}/", str_replace( "\r", '', trim( $text ) ) ) ?: array();
		return '<p>' . implode( '</p><p>', array_map( 'nl2br', $paragraphs ) ) . '</p>';
	}
}
