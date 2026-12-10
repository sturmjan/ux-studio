<?php
/**
 * AI Assistant module - chat widget with knowledge base (RAG), FAQ, human
 * handoff, blog auto-generation and multi-provider support.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

use UxStudio\Core\DB;
use UxStudio\Core\Retention;
use UxStudio\Core\Security;
use UxStudio\Modules\AiAssistant\Mcp\McpBootstrap;
use UxStudio\Modules\BaseModule;

defined( 'ABSPATH' ) || exit;

/**
 * This is the module's foundation layer: schema, provider factory, usage
 * tracking/limiting, error logging and the base settings screen. Later waves
 * add their own REST controllers/bootstrap classes for chat, knowledge base,
 * handoff, blog pilot and MCP - wired in from boot() (see the comment below).
 */
final class Module extends BaseModule {

	private const SECRET_CLAUDE   = 'uxstudio_secret_ai_assistant_claude_api_key';
	private const SECRET_OPENAI   = 'uxstudio_secret_ai_assistant_openai_api_key';
	private const SECRET_DEEPSEEK = 'uxstudio_secret_ai_assistant_deepseek_api_key';
	private const SECRET_CLAUDE_CODE = 'uxstudio_secret_ai_assistant_claude_code_api_key';
	private const SECRET_CAPTCHA     = 'uxstudio_secret_ai_assistant_captcha_api_key';
	private const SECRET_IMAGE_GEMINI = 'uxstudio_secret_ai_assistant_image_gemini_api_key';
	private const SECRET_IMAGE_OPENAI = 'uxstudio_secret_ai_assistant_image_openai_api_key';

	/**
	 * provider id => secret option name.
	 *
	 * @var array<string, string>
	 */
	private const PROVIDER_SECRETS = array(
		'claude'      => self::SECRET_CLAUDE,
		'openai'      => self::SECRET_OPENAI,
		'deepseek'    => self::SECRET_DEEPSEEK,
		'claude_code' => self::SECRET_CLAUDE_CODE,
		'captcha'     => self::SECRET_CAPTCHA,
		// Image providers (the settings fields are image_gemini_api_key / image_openai_api_key).
		'image_gemini' => self::SECRET_IMAGE_GEMINI,
		'image_openai' => self::SECRET_IMAGE_OPENAI,
	);

	/** Module schema version, see migrate(). */
	private const DB_VERSION = 3;

	/** Daily purge of the usage/error log and internal chat history (see Core\Retention). */
	private const RETENTION_HOOK = 'uxstudio_ai_assistant_retention';

	private const DEFAULT_CHAT_HISTORY_RETENTION_DAYS = 365;

	/** Allowed range of numeric widget settings: key => [min, max]. */
	private const NUMBER_RANGES = array(
		'widget_auto_open_delay'    => array( 0, 120 ),
		'widget_auto_open_cooldown' => array( 0, 365 ),
		'widget_inactivity_timeout' => array( 0, 600 ),
		'widget_handoff_timeout'    => array( 0, 3600 ),
		'spam_max_links'            => array( 0, 20 ),
	);

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		DB::ensure_module_tables( 'ai-assistant', self::DB_VERSION, array( $this, 'migrate' ) );

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		add_action( self::RETENTION_HOOK, array( $this, 'purge_old_rows' ) );
		Retention::ensure_scheduled( self::RETENTION_HOOK );

		ChatBootstrap::register();
		KnowledgeBootstrap::register();
		HandoffBootstrap::register();
		ContentBootstrap::register();
		SeoBootstrap::register();
		BlogPilotBootstrap::register();
		InternalChatBootstrap::register();
		McpBootstrap::register();
		ModelCatalog::register();
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ), 9998 );
	}

	/** Tabs of the module screen as sub-items of its WordPress menu item (id => label); same ids as the screen's tabs. */
	private static function menu_tabs(): array {
		return array(
			'settings'      => __( 'Settings', 'ux-studio' ),
			'widget'        => __( 'Widget', 'ux-studio' ),
			'usage'         => __( 'Usage', 'ux-studio' ),
			'conversations' => __( 'Conversations', 'ux-studio' ),
			'handoff'       => __( 'Handoff', 'ux-studio' ),
			'inquiries'     => __( 'Inquiries', 'ux-studio' ),
			'knowledge'     => __( 'Knowledge Hub', 'ux-studio' ),
			'rag'           => __( 'RAG Training', 'ux-studio' ),
			'content'       => __( 'Content Creator', 'ux-studio' ),
			'blog-pilot'    => __( 'Blog Pilot', 'ux-studio' ),
			'internal-chat' => __( 'Internal Chat', 'ux-studio' ),
			'mcp'           => __( 'MCP', 'ux-studio' ),
		);
	}

	/**
	 * Own top-level item in the WordPress menu (independent of the module-links switch of the Admin Customiser)
	 * with the tabs of the module screen as sub-items. The bubble counts visitors waiting for an operator plus new
	 * inquiries. Which item is highlighted is decided in the browser, see print_menu_sync().
	 */
	public function add_admin_menu(): void {
		$count = \UxStudio\Modules\AdminCustomiser\ModuleLinks::count( 'ai-assistant' );
		$label = __( 'AI Assistant', 'ux-studio' );
		$title = $label . ( $count > 0 ? ' <span class="update-plugins count-' . $count . '"><span class="plugin-count">' . number_format_i18n( $count ) . '</span></span>' : '' );
		$slug  = 'admin.php?page=ux-studio#/module?id=ai-assistant';
		add_menu_page( $label, $title, 'manage_options', $slug, '', 'dashicons-format-chat', 30 );
		foreach ( self::menu_tabs() as $tab => $tab_label ) {
			// The first sub-item repeats the top-level link (WordPress would add it anyway, under the top-level title).
			add_submenu_page( $slug, $tab_label, $tab_label, 'manage_options', 'settings' === $tab ? $slug : $slug . '&tab=' . $tab );
		}
		add_action( 'admin_footer', array( $this, 'print_menu_sync' ) );
	}

	/**
	 * The module screen is a page of UX1 Studio (hash routing), so WordPress highlights "UX1 Studio" there. This
	 * moves the highlight to the AI Assistant item and its current tab while the screen shows this module, and
	 * back when the visitor goes elsewhere in the app. Runs on every hash change; no request is made.
	 */
	public function print_menu_sync(): void {
		if ( 'ux-studio' !== ( $_GET['page'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		?>
<script id="uxs-ai-menu-sync">
( function () {
	var menu = document.getElementById( 'adminmenu' );
	if ( ! menu ) { return; }
	var mine = menu.querySelector( 'li.menu-top > a[href*="id=ai-assistant"]' );
	var app = menu.querySelector( 'li.menu-top > a[href$="page=ux-studio"]' );
	if ( ! mine || ! app ) { return; }
	var mineLi = mine.parentNode, appLi = app.parentNode;
	var open = [ 'wp-has-current-submenu', 'wp-menu-open' ], shut = [ 'wp-not-current-submenu' ];
	var appWasCurrent = appLi.classList.contains( 'wp-has-current-submenu' );
	function mark( li, a, on ) {
		open.forEach( function ( c ) { li.classList.toggle( c, on ); a.classList.toggle( c, on ); } );
		shut.forEach( function ( c ) { li.classList.toggle( c, ! on ); a.classList.toggle( c, ! on ); } );
		li.classList.toggle( 'current', on && li === mineLi );
	}
	function sync() {
		var hash = window.location.hash;
		var isAi = /[?&]id=ai-assistant(&|$)/.test( hash );
		var tab = ( hash.match( /[?&]tab=([\w-]+)/ ) || [] )[1] || 'settings';
		mark( mineLi, mine, isAi );
		mark( appLi, app, ! isAi && appWasCurrent );
		mineLi.querySelectorAll( '.wp-submenu li' ).forEach( function ( li ) {
			var a = li.querySelector( 'a' );
			var href = a ? a.getAttribute( 'href' ) || '' : '';
			var m = href.match( /[?&]tab=([\w-]+)/ );
			var on = isAi && ( ( m ? m[1] : 'settings' ) === tab );
			li.classList.toggle( 'current', on );
			if ( a ) { a.classList.toggle( 'current', on ); }
		} );
	}
	window.addEventListener( 'hashchange', sync );
	sync();
} )();
</script>
		<?php
	}
	/**
	 * Unschedule the retention purge when the module is switched off.
	 */
	public function on_disable(): void {
		Retention::unschedule( self::RETENTION_HOOK );
		ModelCatalog::unschedule();
	}

	/**
	 * Cron callback: drop usage/error-log rows and internal chat history older
	 * than their retention settings (0 = keep forever). All three tables
	 * index created_at.
	 */
	public function purge_old_rows(): void {
		$usage_days = max( 0, (int) $this->settings->get( 'usage_retention_days', Retention::DEFAULT_DAYS ) );
		Retention::purge( 'uxstudio_ai_assistant_usage', $usage_days );
		Retention::purge( 'uxstudio_ai_assistant_error_log', $usage_days );
		Retention::purge( 'uxstudio_ai_assistant_chat_history', max( 0, (int) $this->settings->get( 'chat_history_retention_days', self::DEFAULT_CHAT_HISTORY_RETENTION_DAYS ) ) );
	}

	/**
	 * Register the module REST controller.
	 */
	public function register_rest_routes(): void {
		( new RestController( $this ) )->register_routes();
	}

	/**
	 * REST controller class.
	 */
	public function rest_controller(): ?string {
		return RestController::class;
	}

	/**
	 * Creates all 14 AI Assistant tables. Called via DB::ensure_module_tables()
	 * so it only ever runs for sites where this module is enabled.
	 *
	 * Schema versions: 1 = initial schema; 2 = conversations.session_id is UNIQUE (duplicate rows merged first,
	 * see ConversationDedupe); 3 = blog_generated_posts.keyword and .summary (focus keyword and angle of the topic, used
	 * to write the article again). Old rows get the empty defaults; generators need no migration (new options live in
	 * their JSON config and are optional).
	 *
	 * @param int $from Previously installed module schema version (0 = fresh install).
	 */
	public function migrate( int $from ): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();

		if ( $from >= 1 && $from < 2 ) {
			// The UNIQUE key below cannot be created while a session still has several rows.
			ConversationDedupe::merge_all();
		}

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_conversations (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				session_id varchar(64) NOT NULL,
				visitor_ip varchar(45) DEFAULT '',
				visitor_user_agent varchar(500) DEFAULT '',
				page_url varchar(500) DEFAULT '',
				messages longtext,
				status varchar(20) NOT NULL DEFAULT 'active',
				gdpr_consent tinyint(1) NOT NULL DEFAULT 0,
				rating tinyint(1) UNSIGNED NOT NULL DEFAULT 0,
				rating_feedback text,
				handoff_status varchar(20) NOT NULL DEFAULT 'ai',
				handoff_requested_at datetime DEFAULT NULL,
				handoff_assigned_to bigint(20) UNSIGNED DEFAULT NULL,
				handoff_started_at datetime DEFAULT NULL,
				operator_unread int UNSIGNED NOT NULL DEFAULT 0,
				customer_unread int UNSIGNED NOT NULL DEFAULT 0,
				last_message_at datetime DEFAULT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY session_id_unique (session_id),
				KEY status (status),
				KEY created_at (created_at),
				KEY rating (rating),
				KEY handoff_status (handoff_status),
				KEY handoff_assigned_to (handoff_assigned_to),
				KEY last_message_at (last_message_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_knowledge (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				document_id bigint(20) UNSIGNED DEFAULT NULL,
				title varchar(500) NOT NULL DEFAULT '',
				content longtext NOT NULL,
				chunk_index int NOT NULL DEFAULT 0,
				metadata text,
				use_public tinyint(1) NOT NULL DEFAULT 1,
				use_internal tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY document_id (document_id),
				FULLTEXT KEY ft_content (content, title)
			) {$charset} ENGINE=InnoDB;"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_documents (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				title varchar(500) NOT NULL DEFAULT '',
				file_name varchar(255) NOT NULL DEFAULT '',
				file_path varchar(500) NOT NULL DEFAULT '',
				file_type varchar(20) NOT NULL DEFAULT '',
				file_size bigint(20) UNSIGNED NOT NULL DEFAULT 0,
				chunk_count int NOT NULL DEFAULT 0,
				use_public tinyint(1) NOT NULL DEFAULT 1,
				use_internal tinyint(1) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'processing',
				error_message text,
				author_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY status (status)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_faqs (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				question varchar(500) NOT NULL,
				answer text NOT NULL,
				category varchar(100) DEFAULT '',
				sort_order int NOT NULL DEFAULT 0,
				is_active tinyint(1) NOT NULL DEFAULT 1,
				use_public tinyint(1) NOT NULL DEFAULT 1,
				use_internal tinyint(1) NOT NULL DEFAULT 0,
				views int NOT NULL DEFAULT 0,
				helpful_yes int NOT NULL DEFAULT 0,
				helpful_no int NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY is_active (is_active),
				KEY sort_order (sort_order),
				FULLTEXT KEY ft_faq (question, answer)
			) {$charset} ENGINE=InnoDB;"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_product_index (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				product_id bigint(20) UNSIGNED NOT NULL,
				parent_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
				product_type varchar(20) NOT NULL DEFAULT 'simple',
				name varchar(500) NOT NULL DEFAULT '',
				sku varchar(100) DEFAULT '',
				price decimal(10,2) DEFAULT NULL,
				categories text,
				attributes text,
				description_text text,
				image_url varchar(500) DEFAULT '',
				permalink varchar(500) DEFAULT '',
				stock_status varchar(20) NOT NULL DEFAULT 'instock',
				indexed_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY product_id (product_id),
				KEY parent_id (parent_id),
				KEY stock_status (stock_status),
				FULLTEXT KEY ft_product (name, description_text)
			) {$charset} ENGINE=InnoDB;"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_content_index (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				post_id bigint(20) UNSIGNED NOT NULL,
				post_type varchar(20) NOT NULL DEFAULT 'post',
				post_title varchar(500) NOT NULL DEFAULT '',
				content_text longtext,
				categories text,
				attributes text,
				image_url varchar(500) DEFAULT '',
				permalink varchar(500) DEFAULT '',
				indexed_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY post_id (post_id),
				KEY post_type (post_type),
				FULLTEXT KEY ft_content (post_title, content_text)
			) {$charset} ENGINE=InnoDB;"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_usage (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				session_id varchar(64) DEFAULT '',
				user_id bigint(20) UNSIGNED NOT NULL DEFAULT 0,
				provider varchar(50) NOT NULL DEFAULT '',
				model varchar(100) NOT NULL DEFAULT '',
				feature varchar(50) NOT NULL DEFAULT 'chat',
				input_tokens int UNSIGNED NOT NULL DEFAULT 0,
				output_tokens int UNSIGNED NOT NULL DEFAULT 0,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY provider (provider),
				KEY feature (feature),
				KEY user_id (user_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_chat_history (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				user_id bigint(20) UNSIGNED NOT NULL,
				title varchar(255) NOT NULL DEFAULT '',
				messages longtext NOT NULL,
				provider varchar(50) NOT NULL DEFAULT '',
				model varchar(100) NOT NULL DEFAULT '',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY user_id (user_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_inquiries (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				type varchar(20) NOT NULL DEFAULT 'email',
				session_id varchar(64) DEFAULT '',
				name varchar(255) DEFAULT '',
				email varchar(255) DEFAULT '',
				phone varchar(50) DEFAULT '',
				message text,
				page_url varchar(500) DEFAULT '',
				status varchar(20) NOT NULL DEFAULT 'new',
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY type (type),
				KEY status (status),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_error_log (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				session_id varchar(64) DEFAULT '',
				provider varchar(50) DEFAULT '',
				model varchar(100) DEFAULT '',
				error_type varchar(50) NOT NULL DEFAULT 'unknown',
				error_message text,
				http_status smallint UNSIGNED DEFAULT NULL,
				response_excerpt text,
				user_message text,
				page_url varchar(500) DEFAULT '',
				visitor_ip varchar(45) DEFAULT '',
				context longtext,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY session_id (session_id),
				KEY provider (provider),
				KEY error_type (error_type),
				KEY created_at (created_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_vectors (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				chat_target varchar(20) NOT NULL DEFAULT 'public',
				source_type varchar(50) NOT NULL,
				source_id bigint(20) UNSIGNED DEFAULT NULL,
				chunk_text text NOT NULL,
				chunk_index int NOT NULL DEFAULT 0,
				vector longtext NOT NULL,
				embedding_model varchar(100) NOT NULL DEFAULT '',
				metadata text,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY chat_target (chat_target),
				KEY source_type (source_type),
				KEY source_id (source_id),
				FULLTEXT KEY ft_chunk (chunk_text)
			) {$charset} ENGINE=InnoDB;"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_training_sources (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				type varchar(50) NOT NULL,
				title varchar(500) NOT NULL DEFAULT '',
				source_url varchar(2000) DEFAULT '',
				content longtext,
				chunk_count int NOT NULL DEFAULT 0,
				vector_count int NOT NULL DEFAULT 0,
				use_public tinyint(1) NOT NULL DEFAULT 1,
				use_internal tinyint(1) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'pending',
				error_message text,
				last_crawled_at datetime DEFAULT NULL,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY type (type),
				KEY status (status)
			) {$charset} ENGINE=InnoDB;"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_blog_generators (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				title varchar(255) NOT NULL DEFAULT '',
				topics text,
				article_types text,
				provider varchar(50) NOT NULL DEFAULT '',
				model varchar(100) NOT NULL DEFAULT '',
				config text,
				schedule_type varchar(20) NOT NULL DEFAULT 'daily',
				schedule_config text,
				posts_per_run int NOT NULL DEFAULT 1,
				status varchar(20) NOT NULL DEFAULT 'active',
				total_posts int NOT NULL DEFAULT 0,
				last_run_at datetime DEFAULT NULL,
				last_error text,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY status (status)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$wpdb->prefix}uxstudio_ai_assistant_blog_generated_posts (
				id bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				generator_id bigint(20) UNSIGNED NOT NULL,
				post_id bigint(20) UNSIGNED NOT NULL,
				topic varchar(500) DEFAULT '',
				article_type varchar(100) DEFAULT '',
				provider varchar(50) DEFAULT '',
				model varchar(100) DEFAULT '',
				tokens_used int UNSIGNED NOT NULL DEFAULT 0,
				keyword varchar(255) NOT NULL DEFAULT '',
				summary text,
				created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY generator_id (generator_id),
				KEY post_id (post_id)
			) {$charset};"
		);

		if ( $from >= 1 && $from < 2 ) {
			ConversationDedupe::ensure_unique_key();
		}
	}

	/**
	 * Keeps a stored model id selectable after the provider's model list moved on
	 * (otherwise the select shows "choose" although a working model is saved).
	 *
	 * @param array<string, string> $models Models offered by the provider.
	 * @param string                $key    Settings key holding the chosen model.
	 * @return array<string, string>
	 */
	private static function models_with_current( array $models, string $key ): array {
		$stored  = get_option( 'uxstudio_ai_assistant', array() );
		$current = is_array( $stored ) ? (string) ( $stored[ $key ] ?? '' ) : '';
		if ( '' !== $current && ! isset( $models[ $current ] ) ) {
			$models[ $current ] = $current . ' (' . __( 'saved, no longer listed', 'ux-studio' ) . ')';
		}
		return $models;
	}

	/**
	 * Settings schema: default provider + per-provider API key/model, plus
	 * usage limits and general chat behaviour.
	 */
	public function settings_schema(): array {
		return $this->with_key_status( $this->build_settings_schema() );
	}

	/**
	 * A stored key is never sent back to the browser, so the field is empty after saving. Dots as a placeholder and a
	 * help line under each key field therefore say that a key is stored, otherwise a saved key looks like a lost one.
	 *
	 * @param array<int, array<string, mixed>> $schema Schema.
	 * @return array<int, array<string, mixed>>
	 */
	private function with_key_status( array $schema ): array {
		foreach ( $schema as $i => $field ) {
			$key = (string) ( $field['key'] ?? '' );
			foreach ( self::PROVIDER_SECRETS as $provider_id => $secret_option ) {
				if ( $provider_id . '_api_key' !== $key ) {
					continue;
				}
				$saved                = '' !== Security::get_secret( $secret_option );
				$schema[ $i ]['help'] = $saved
					? __( '✓ A key is saved (stored encrypted, the real value is never shown again). The dots are only a marker - enter a new key to replace it, otherwise leave the field alone.', 'ux-studio' )
					: __( 'No key saved yet. Paste it here and save; it is stored encrypted.', 'ux-studio' );
				if ( $saved ) {
					// Placeholder, not a value: nothing that looks like a key is ever submitted back.
					$schema[ $i ]['placeholder'] = str_repeat( '•', 24 );
				}
			}
		}
		return $schema;
	}

	private function build_settings_schema(): array {
		$providers      = ProviderFactory::get_all_providers();
		$provider_names = wp_list_pluck( $providers, 'label' );

		return array(
			array(
				'key'     => 'default_provider',
				'type'    => 'select',
				'label'   => __( 'Default AI provider', 'ux-studio' ),
				'options' => $provider_names,
				'default' => 'claude',
			),
			array(
				'key'     => 'fallback_open',
				'type'    => 'reveal',
				'label'   => __( 'Backup AI provider', 'ux-studio' ),
				'button'  => __( 'Add a backup provider', 'ux-studio' ),
				'default' => false,
				'show_if' => array(
					array( 'key' => 'fallback_open', 'truthy' => false ),
					array( 'key' => 'fallback_provider', 'truthy' => false ),
				),
			),
			array(
				'key'     => 'fallback_provider',
				'type'    => 'select',
				'label'   => __( 'Backup AI provider', 'ux-studio' ),
				'help'    => __( 'Used only when the default provider fails (outage, limit, invalid key). Pick "Select an option" to have no backup.', 'ux-studio' ),
				'options' => $provider_names,
				'default' => '',
				'show_if' => array( 'any' => array( array( 'key' => 'fallback_open', 'truthy' => true ), array( 'key' => 'fallback_provider', 'truthy' => true ) ) ),
			),
			array(
				'key'     => 'claude_api_key',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'claude' ), array( 'key' => 'fallback_provider', 'equals' => 'claude' ) ) ),
				'type'    => 'text',
				'label'   => __( 'Claude API key', 'ux-studio' ),
				'help'    => __( 'Stored encrypted. Leave blank to keep the current key.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'claude_model',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'claude' ), array( 'key' => 'fallback_provider', 'equals' => 'claude' ) ) ),
				'type'    => 'select',
				'label'   => __( 'Claude model', 'ux-studio' ),
				'options' => self::models_with_current( $providers['claude']['models'], 'claude_model' ),
				'default' => array_key_first( $providers['claude']['models'] ),
			),
			array(
				'key'     => 'openai_api_key',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'openai' ), array( 'key' => 'fallback_provider', 'equals' => 'openai' ) ) ),
				'type'    => 'text',
				'label'   => __( 'OpenAI API key', 'ux-studio' ),
				'help'    => __( 'Stored encrypted. Leave blank to keep the current key.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'openai_model',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'openai' ), array( 'key' => 'fallback_provider', 'equals' => 'openai' ) ) ),
				'type'    => 'select',
				'label'   => __( 'OpenAI model', 'ux-studio' ),
				'options' => self::models_with_current( $providers['openai']['models'], 'openai_model' ),
				'default' => array_key_first( $providers['openai']['models'] ),
			),
			array(
				'key'     => 'deepseek_api_key',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'deepseek' ), array( 'key' => 'fallback_provider', 'equals' => 'deepseek' ) ) ),
				'type'    => 'text',
				'label'   => __( 'DeepSeek API key', 'ux-studio' ),
				'help'    => __( 'Stored encrypted. Leave blank to keep the current key.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'deepseek_model',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'deepseek' ), array( 'key' => 'fallback_provider', 'equals' => 'deepseek' ) ) ),
				'type'    => 'select',
				'label'   => __( 'DeepSeek model', 'ux-studio' ),
				'options' => self::models_with_current( $providers['deepseek']['models'], 'deepseek_model' ),
				'default' => array_key_first( $providers['deepseek']['models'] ),
			),
			array(
				'key'     => 'claude_code_api_key',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'claude_code' ), array( 'key' => 'fallback_provider', 'equals' => 'claude_code' ) ) ),
				'type'    => 'text',
				'label'   => __( 'Claude Code Bridge token', 'ux-studio' ),
				'help'    => __( 'Development provider: a local Claude Code Bridge daemon. Stored encrypted. Leave blank to keep the current token.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'claude_code_url',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'claude_code' ), array( 'key' => 'fallback_provider', 'equals' => 'claude_code' ) ) ),
				'type'    => 'text',
				'label'   => __( 'Claude Code Bridge URL', 'ux-studio' ),
				'help'    => __( 'For example http://127.0.0.1:7777 (without a trailing slash).', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'claude_code_workdir',
				'show_if' => array( 'any' => array( array( 'key' => 'default_provider', 'equals' => 'claude_code' ), array( 'key' => 'fallback_provider', 'equals' => 'claude_code' ) ) ),
				'type'    => 'text',
				'label'   => __( 'Claude Code Bridge working directory', 'ux-studio' ),
				'help'    => __( 'Must be on the bridge allowlist.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'image_provider',
				'type'    => 'select',
				'label'   => __( 'Image provider', 'ux-studio' ),
				'help'    => __( 'Used by the Image card in Content Creator and, when allowed, by the internal chat. Gemini has a free preview tier; OpenAI is always paid.', 'ux-studio' ),
				'options' => array(
					'gemini' => 'Google Gemini (Nano Banana)',
					'openai' => 'OpenAI (gpt-image)',
				),
				'default' => 'gemini',
			),
			array(
				'key'     => 'image_gemini_api_key',
				'type'    => 'text',
				'label'   => __( 'Gemini image API key', 'ux-studio' ),
				'help'    => __( 'Google AI Studio key for image generation. Stored encrypted. Leave blank to keep the current key.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'image_openai_api_key',
				'type'    => 'text',
				'label'   => __( 'OpenAI image API key', 'ux-studio' ),
				'help'    => __( 'OpenAI key for image generation (separate from the chat key above). Stored encrypted. Leave blank to keep the current key.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'image_openai_model',
				'type'    => 'select',
				'label'   => __( 'OpenAI image model', 'ux-studio' ),
				'help'    => __( 'Only used when the image provider is OpenAI. The cheapest model is GPT Image 1 Mini.', 'ux-studio' ),
				'options' => self::models_with_current( ImageService::openai_models(), 'image_openai_model' ),
				'default' => 'gpt-image-1',
			),
			array(
				'key'     => 'monthly_token_limit',
				'type'    => 'number',
				'label'   => __( 'Monthly token limit', 'ux-studio' ),
				'help'    => __( 'Site-wide, all AI features incl. the public chat. Default 2,000,000 protects against a runaway bill from the anonymous chat. 0 = unlimited. Resets on the 1st of each month.', 'ux-studio' ),
				'default' => UsageLimiter::DEFAULT_MONTHLY_TOKEN_LIMIT,
			),
			array(
				'key'     => 'daily_request_limit',
				'type'    => 'number',
				'label'   => __( 'Daily request limit (site-wide)', 'ux-studio' ),
				'help'    => __( 'All AI requests per day incl. the public chat. Default 500. 0 = unlimited.', 'ux-studio' ),
				'default' => UsageLimiter::DEFAULT_DAILY_REQUEST_LIMIT,
			),
			array(
				'key'     => 'user_daily_request_limit',
				'type'    => 'number',
				'label'   => __( 'Daily request limit (per user)', 'ux-studio' ),
				'help'    => __( 'Logged-in users only - anonymous chat visitors are bound by the site-wide limits and a per-IP rate limit. 0 = unlimited.', 'ux-studio' ),
				'default' => 0,
			),
			array(
				'key'     => 'notification_email_hourly_limit',
				'type'    => 'number',
				'label'   => __( 'Notification e-mails per hour', 'ux-studio' ),
				'help'    => __( 'Cap on admin e-mails triggered from the public chat (contact form, callback, operator request). Requests above the cap are still saved, just not e-mailed. 0 = no e-mails.', 'ux-studio' ),
				'default' => PublicGuard::DEFAULT_EMAILS_PER_HOUR,
			),
			array(
				'key'     => 'usage_retention_days',
				'type'    => 'number',
				'label'   => __( 'Keep usage statistics and error log (days)', 'ux-studio' ),
				'help'    => __( 'Older rows are deleted daily. 0 = keep forever.', 'ux-studio' ),
				'default' => Retention::DEFAULT_DAYS,
			),
			array(
				'key'     => 'chat_history_retention_days',
				'type'    => 'number',
				'label'   => __( 'Keep internal chat history (days)', 'ux-studio' ),
				'help'    => __( 'Saved internal (admin) chat conversations started earlier are deleted daily. 0 = keep forever.', 'ux-studio' ),
				'default' => self::DEFAULT_CHAT_HISTORY_RETENTION_DAYS,
			),
			array(
				'key'     => 'mcp_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Turn on MCP (tool calling)', 'ux-studio' ),
				'default' => false,
			),
			array(
				'key'     => 'recency_boost',
				'type'    => 'select',
				'label'   => __( 'Prefer newer posts', 'ux-studio' ),
				'help'    => __( 'When the chat searches the site, newer posts and events rank higher and posts older than a year lower (pages are not affected). Strong suits a site whose news changes weekly (a ski resort); off ranks by text match only.', 'ux-studio' ),
				'options' => array(
					'normal' => __( 'Normal', 'ux-studio' ),
					'strong' => __( 'Strong', 'ux-studio' ),
					'off'    => __( 'Off', 'ux-studio' ),
				),
				'default' => 'normal',
			),
			array(
				'key'     => 'search_synonyms',
				'type'    => 'textarea',
				'label'   => __( 'Search vocabulary (synonyms)', 'ux-studio' ),
				'help'    => __( 'Words that mean the same on your site, one group per line, separated by commas. A question with one of them also searches for the others (pages, posts and the vector search of RAG Training). Example: "běžky, běžkování, běžkujeme, běžecké tratě" and "půjčovna, půjčovny, zápůjčka".', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'log_tool_calls',
				'type'    => 'toggle',
				'label'   => __( 'Log tool calls (for debugging)', 'ux-studio' ),
				'help'    => __( 'Saves what the model searched for and what it got back to the error log (type "tool"), so you can see why it answered as it did. Contains page texts; switch it off when you are done.', 'ux-studio' ),
				'default' => false,
			),
			array(
				'key'     => 'language',
				'type'    => 'select',
				'label'   => __( 'Chat language', 'ux-studio' ),
				'options' => array(
					'cs'   => __( 'Czech', 'ux-studio' ),
					'en'   => __( 'English', 'ux-studio' ),
					'auto' => __( 'Automatic (language of the site)', 'ux-studio' ),
				),
				'default' => 'cs',
			),
			array(
				'key'     => 'contact_email',
				'type'    => 'text',
				'label'   => __( 'Contact e-mail', 'ux-studio' ),
				'help'    => __( 'Receives messages and callback requests from the chat contact form. Empty or invalid = the site admin e-mail.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'operator_notifications_enabled',
				'type'    => 'toggle',
				'label'   => __( 'E-mail me when a customer asks for an operator', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'operator_notification_email',
				'type'    => 'text',
				'label'   => __( 'Operator notification e-mail', 'ux-studio' ),
				'help'    => __( 'Empty or invalid = the site admin e-mail.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'custom_system_prompt',
				'type'    => 'textarea',
				'label'   => __( 'Custom system prompt', 'ux-studio' ),
				'help'    => __( 'Appended to the default system prompt of the public chat and the content generator.', 'ux-studio' ),
				'default' => '',
			),

			// --- Widget tab -------------------------------------------------
			array(
				'key'     => 'widget_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Show chat widget on the frontend', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'widget_admins_only',
				'type'    => 'toggle',
				'label'   => __( 'Show the chat only to logged-in administrators (for testing)', 'ux-studio' ),
				'default' => false,
			),
			array(
				'key'     => 'widget_type',
				'type'    => 'select',
				'label'   => __( 'Widget type', 'ux-studio' ),
				'options' => array(
					'bubble'  => __( 'Floating bubble', 'ux-studio' ),
					'sidebar' => __( 'Sidebar panel', 'ux-studio' ),
				),
				'default' => 'bubble',
			),
			array(
				'key'     => 'widget_position',
				'type'    => 'select',
				'label'   => __( 'Position', 'ux-studio' ),
				'options' => array(
					'bottom-right' => __( 'Bottom right', 'ux-studio' ),
					'bottom-left'  => __( 'Bottom left', 'ux-studio' ),
				),
				'default' => 'bottom-right',
			),
			array(
				'key'     => 'widget_color',
				'type'    => 'color',
				'label'   => __( 'Primary color', 'ux-studio' ),
				'default' => '#2271b1',
			),
			array(
				'key'     => 'widget_text_color',
				'type'    => 'color',
				'label'   => __( 'Text color', 'ux-studio' ),
				'default' => '#ffffff',
			),
			array(
				'key'     => 'widget_title',
				'type'    => 'text',
				'label'   => __( 'Widget title', 'ux-studio' ),
				'help'    => __( 'Shown in the chat window header. Empty = default text for the chat language.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'widget_greeting',
				'type'    => 'textarea',
				'label'   => __( 'Greeting message', 'ux-studio' ),
				'help'    => __( 'Empty = default text for the chat language.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'widget_placeholder',
				'type'    => 'text',
				'label'   => __( 'Input placeholder', 'ux-studio' ),
				'help'    => __( 'Empty = default text for the chat language.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'widget_gdpr_text',
				'type'    => 'textarea',
				'label'   => __( 'GDPR notice', 'ux-studio' ),
				'help'    => __( 'Empty = default text for the chat language.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'widget_auto_open',
				'type'    => 'toggle',
				'label'   => __( 'Open the chat automatically after the page loads', 'ux-studio' ),
				'default' => false,
			),
			array(
				'key'     => 'widget_auto_open_delay',
				'type'    => 'number',
				'label'   => __( 'Auto-open delay (seconds)', 'ux-studio' ),
				'help'    => __( '0 to 120.', 'ux-studio' ),
				'default' => 5,
			),
			array(
				'key'     => 'widget_auto_open_sound',
				'type'    => 'toggle',
				'label'   => __( 'Play a sound on auto-open', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'widget_auto_open_cooldown',
				'type'    => 'number',
				'label'   => __( 'Do not auto-open after closing (days)', 'ux-studio' ),
				'help'    => __( 'If the visitor closes the chat manually, auto-open is disabled for this many days (stored in a cookie). 0 = auto-open every time.', 'ux-studio' ),
				'default' => 30,
			),
			array(
				'key'     => 'widget_inactivity_timeout',
				'type'    => 'number',
				'label'   => __( 'Inactivity timeout (seconds)', 'ux-studio' ),
				'help'    => __( 'After this time of inactivity the chat asks whether it can help further. 0 = off.', 'ux-studio' ),
				'default' => 60,
			),
			array(
				'key'     => 'widget_contact_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Let visitors send a message by e-mail', 'ux-studio' ),
				'help'    => __( 'Shows the envelope button with the contact form in the chat and offers the form when the assistant fails. When off, the button and the form are gone and the server refuses the form.', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'spam_captcha_provider',
				'type'    => 'select',
				'label'   => __( 'Captcha for the contact form', 'ux-studio' ),
				'help'    => __( 'The honeypot, the time trap and the other checks are always on. A captcha is an extra step; its script is loaded only when the form opens.', 'ux-studio' ),
				'options' => array(
					'none'      => __( 'None', 'ux-studio' ),
					'turnstile' => 'Cloudflare Turnstile',
					'recaptcha' => 'Google reCAPTCHA v3',
					'hcaptcha'  => 'hCaptcha',
				),
				'default' => 'none',
			),
			array(
				'key'     => 'spam_captcha_site_key',
				'type'    => 'text',
				'label'   => __( 'Captcha site key', 'ux-studio' ),
				'help'    => __( 'The public key of the captcha (it is in the page anyway).', 'ux-studio' ),
				'default' => '',
				'show_if' => array( 'key' => 'spam_captcha_provider', 'in' => array( 'turnstile', 'recaptcha', 'hcaptcha' ) ),
			),
			array(
				'key'     => 'captcha_api_key',
				'type'    => 'text',
				'label'   => __( 'Captcha secret key', 'ux-studio' ),
				'help'    => __( 'Stored encrypted. Leave blank to keep the current key.', 'ux-studio' ),
				'default' => '',
				'show_if' => array( 'key' => 'spam_captcha_provider', 'in' => array( 'turnstile', 'recaptcha', 'hcaptcha' ) ),
			),
			array(
				'key'     => 'spam_protect_chat',
				'type'    => 'toggle',
				'label'   => __( 'Protect the chat itself too', 'ux-studio' ),
				'help'    => __( 'The chat and the operator request need a pass the widget gets first (after the captcha, when one is set). Stops robots from using up the token limit. Off by default so that the chat stays fluent.', 'ux-studio' ),
				'default' => false,
			),
			array(
				'key'     => 'spam_max_links',
				'type'    => 'number',
				'label'   => __( 'Most links in a message', 'ux-studio' ),
				'help'    => __( 'A contact message with more links is refused as spam.', 'ux-studio' ),
				'default' => SpamGuard::DEFAULT_MAX_LINKS,
			),
			array(
				'key'     => 'spam_banned_words',
				'type'    => 'textarea',
				'label'   => __( 'Banned words', 'ux-studio' ),
				'help'    => __( 'One per line or separated by commas. A message that contains one of them is refused.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'handoff_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Let visitors call an operator', 'ux-studio' ),
				'help'    => __( 'Shows the "call an operator" button in the chat. When off, the button is hidden and requests for an operator are refused.', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'widget_handoff_timeout',
				'type'    => 'number',
				'label'   => __( 'Operator wait timeout (seconds)', 'ux-studio' ),
				'help'    => __( 'If no operator joins in this time, the customer sees an apology with the contact form. 0 = no timeout.', 'ux-studio' ),
				'default' => 120,
			),
			array(
				'key'     => 'widget_handoff_timeout_message',
				'type'    => 'textarea',
				'label'   => __( 'Message after the timeout', 'ux-studio' ),
				'help'    => __( 'Empty = default text for the chat language.', 'ux-studio' ),
				'default' => '',
			),

			// --- Internal chatbot -------------------------------------------
			array(
				'key'     => 'chatbot_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Turn on the internal chatbot', 'ux-studio' ),
				'help'    => __( 'When off, the Internal Chat tab refuses new messages.', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'chatbot_provider',
				'type'    => 'select',
				'label'   => __( 'Internal chatbot provider (override)', 'ux-studio' ),
				'help'    => __( 'Empty = the default provider.', 'ux-studio' ),
				'options' => $provider_names,
				'default' => '',
			),
			array(
				'key'     => 'chatbot_model',
				'type'    => 'text',
				'label'   => __( 'Internal chatbot model (override)', 'ux-studio' ),
				'help'    => __( 'Empty = the model configured for the chosen provider.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'chatbot_greeting',
				'type'    => 'textarea',
				'label'   => __( 'Internal chatbot greeting', 'ux-studio' ),
				'help'    => __( 'Shown as the first message of a new internal conversation.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'chatbot_system_prompt',
				'type'    => 'textarea',
				'label'   => __( 'Internal chatbot system prompt', 'ux-studio' ),
				'help'    => __( 'Appended to the default prompt of the internal chatbot.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'chat_images_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Allow images in chat', 'ux-studio' ),
				'help'    => __( 'The internal chat may generate an image when the user asks for one. Every image costs money (up to about 0.13 USD each) and counts toward the daily request limit. Needs an image API key above and a chat provider with tool support; with the Claude Code Bridge this setting has no effect. Off by default. Never applies to the public visitor widget.', 'ux-studio' ),
				'default' => false,
			),
			array(
				'key'     => 'internal_rag_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Internal knowledge base (RAG)', 'ux-studio' ),
				'help'    => __( 'The internal chat uses vectors trained for the internal chat target.', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'internal_guide_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Site guide (Guide module)', 'ux-studio' ),
				'help'    => __( 'The internal chat knows the Guide module setup checklist.', 'ux-studio' ),
				'default' => true,
			),

			// --- Content generation defaults --------------------------------
			array(
				'key'     => 'default_tone',
				'type'    => 'select',
				'label'   => __( 'Default tone of generated content', 'ux-studio' ),
				'options' => self::tone_options(),
				'default' => 'neutral',
			),
			array(
				'key'     => 'default_length',
				'type'    => 'select',
				'label'   => __( 'Default length of generated content', 'ux-studio' ),
				'options' => self::length_options(),
				'default' => 'medium',
			),
			array(
				'key'     => 'content_language',
				'type'    => 'text',
				'label'   => __( 'Content language (override)', 'ux-studio' ),
				'help'    => __( 'Free text, e.g. "Slovak". Empty = the chat language.', 'ux-studio' ),
				'default' => '',
			),

			// --- Indexing ---------------------------------------------------
			array(
				'key'     => 'index_post_types',
				'type'    => 'multiselect',
				'label'   => __( 'Post types to index', 'ux-studio' ),
				'help'    => __( 'Content of these post types is searchable by the chat. Products are indexed separately.', 'ux-studio' ),
				'options' => self::indexable_post_types(),
				'default' => array( 'post', 'page' ),
			),
			array(
				'key'     => 'index_acf_types',
				'type'    => 'multiselect',
				'label'   => __( 'ACF field types to index', 'ux-studio' ),
				'help'    => __( 'Shared by the content and product index. Structural types (tab, group, ...) are always skipped.', 'ux-studio' ),
				'options' => array_combine( AssistantConfig::ACF_DATA_TYPES, AssistantConfig::ACF_DATA_TYPES ),
				'default' => AssistantConfig::to_list( AssistantConfig::DEFAULT_ACF_TYPES ),
			),
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function tone_options(): array {
		return array(
			'neutral'      => __( 'Neutral', 'ux-studio' ),
			'professional' => __( 'Professional', 'ux-studio' ),
			'formal'       => __( 'Formal', 'ux-studio' ),
			'trustworthy'  => __( 'Trustworthy', 'ux-studio' ),
			'friendly'     => __( 'Friendly', 'ux-studio' ),
			'witty'        => __( 'Witty', 'ux-studio' ),
			'persuasive'   => __( 'Persuasive', 'ux-studio' ),
			'enthusiastic' => __( 'Enthusiastic', 'ux-studio' ),
		);
	}

	/**
	 * @return array<string, string>
	 */
	public static function length_options(): array {
		return array(
			'short'  => __( 'Short', 'ux-studio' ),
			'medium' => __( 'Medium', 'ux-studio' ),
			'long'   => __( 'Long', 'ux-studio' ),
		);
	}

	/**
	 * Public post types that can be added to the content index (products have their own indexer).
	 *
	 * @return array<string, string>
	 */
	private static function indexable_post_types(): array {
		$options = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( in_array( $type->name, array( 'attachment', 'product', 'product_variation' ), true ) ) {
				continue;
			}
			$options[ $type->name ] = $type->label . ' (' . $type->name . ')';
		}
		return $options;
	}

	/**
	 * Intercept the three API key fields before they reach the plain settings
	 * option; everything else goes through the normal schema-based save.
	 *
	 * @param array $input Raw input.
	 */
	public function save_settings( array $input ): array {
		foreach ( self::PROVIDER_SECRETS as $provider_id => $secret_option ) {
			$field = $provider_id . '_api_key';
			if ( array_key_exists( $field, $input ) && '' !== (string) $input[ $field ] ) {
				Security::store_secret( $secret_option, (string) $input[ $field ] );
			}
			unset( $input[ $field ] );
		}

		// E-mails: keep only valid addresses (an invalid one would silently swallow notifications).
		foreach ( array( 'contact_email', 'operator_notification_email' ) as $email_key ) {
			if ( array_key_exists( $email_key, $input ) ) {
				$email                = sanitize_email( (string) $input[ $email_key ] );
				$input[ $email_key ] = is_email( $email ) ? $email : '';
			}
		}

		// Numeric widget settings: clamp to the ranges the widget supports.
		foreach ( self::NUMBER_RANGES as $num_key => $range ) {
			if ( array_key_exists( $num_key, $input ) ) {
				$input[ $num_key ] = max( $range[0], min( $range[1], (int) $input[ $num_key ] ) );
			}
		}

		return parent::save_settings( $input );
	}

	/**
	 * Never leak the raw keys back to the client; expose only whether each is set.
	 */
	public function settings_values(): array {
		$values = parent::settings_values();

		// Migrated legacy values: '1'/'0' strings for toggles (a '0' string is truthy in JS)
		// and comma-separated strings for the indexing lists.
		foreach ( $this->settings_schema() as $field ) {
			if ( 'toggle' === $field['type'] ) {
				$values[ $field['key'] ] = filter_var( $values[ $field['key'] ], FILTER_VALIDATE_BOOLEAN );
			}
		}
		foreach ( array( 'index_post_types', 'index_acf_types' ) as $list_key ) {
			$values[ $list_key ] = AssistantConfig::to_list( $values[ $list_key ] );
		}

		$values['spam_blocked_30d'] = SpamGuard::blocked_last_30_days();

		foreach ( self::PROVIDER_SECRETS as $provider_id => $secret_option ) {
			$values[ $provider_id . '_api_key' ]   = '';
			$values[ 'has_' . $provider_id . '_api_key' ] = '' !== Security::get_secret( $secret_option );
		}
		return $values;
	}
}
