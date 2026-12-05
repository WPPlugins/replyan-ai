<?php
/**
 * Database helpers for Chatbot AI message persistence.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

final class Replyan_AI_DB {
	/**
	 * Create custom tables for sessions and messages.
	 */
	public static function create_tables(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$sessions_table  = $wpdb->prefix . 'replyan_ai_sessions';
		$messages_table  = $wpdb->prefix . 'replyan_ai_messages';
		$agents_table    = $wpdb->prefix . 'replyan_ai_agents';

		$sql_sessions = "CREATE TABLE {$sessions_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(64) NOT NULL,
			user_id BIGINT(20) UNSIGNED DEFAULT 0,
			user_name VARCHAR(255) DEFAULT '',
			user_email VARCHAR(255) DEFAULT '',
			user_avatar TEXT DEFAULT NULL,
			source VARCHAR(50) DEFAULT 'default',
			page_title VARCHAR(255) DEFAULT '',
			page_url VARCHAR(255) DEFAULT '',
			ownership_token_hash VARCHAR(64) NULL,
			is_manual_mode TINYINT(1) DEFAULT 0,
			unread_count_admin INT(11) DEFAULT 0,
			unread_count_user INT(11) DEFAULT 0,
			agent_id BIGINT(20) UNSIGNED DEFAULT 0,
			started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY session_id (session_id),
			KEY user_id (user_id),
			KEY last_message_at (last_message_at)
		) {$charset_collate};";

		$sql_messages = "CREATE TABLE {$messages_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(64) NOT NULL,
			role VARCHAR(20) NOT NULL,
			content LONGTEXT NOT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY session_id (session_id),
			KEY created_at (created_at)
		) {$charset_collate};";

		$sql_agents = "CREATE TABLE {$agents_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			agent_name VARCHAR(255) NOT NULL,
			description TEXT NOT NULL,
			instruction LONGTEXT NOT NULL,
			provider VARCHAR(50) NOT NULL DEFAULT 'openai',
			model VARCHAR(100) NOT NULL,
			temperature FLOAT NOT NULL DEFAULT 0.8,
			max_tokens INT(11) NOT NULL DEFAULT 1000,
			enable_chat_history TINYINT(1) NOT NULL DEFAULT 1,
			chat_history_limit INT(11) NOT NULL DEFAULT 30,
			smart_delay INT(11) NOT NULL DEFAULT 0,
			include_woocommerce TINYINT(1) DEFAULT 0,
			facebook_page_id VARCHAR(100) DEFAULT NULL,
			facebook_page_name VARCHAR(255) DEFAULT NULL,
			facebook_page_token TEXT DEFAULT NULL,
			meta_instagram_id VARCHAR(100) DEFAULT NULL,
			meta_instagram_username VARCHAR(255) DEFAULT NULL,
			avatar TEXT DEFAULT NULL,
			theme_color VARCHAR(50) NOT NULL DEFAULT '#4f46e5',
			social_links LONGTEXT DEFAULT NULL,
			chat_title VARCHAR(255) DEFAULT 'AI Assistant',
			welcome_message TEXT DEFAULT NULL,
			placeholder VARCHAR(255) DEFAULT 'Type your question...',
			hero_bg_image TEXT DEFAULT NULL,
			business_info LONGTEXT DEFAULT NULL,
			payment_info LONGTEXT DEFAULT NULL,
			improved_responses LONGTEXT DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id)
		) {$charset_collate};";



		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_sessions );
		dbDelta( $sql_messages );
		dbDelta( $sql_agents );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$fb_page_id_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'facebook_page_id'" );
		if ( ! $fb_page_id_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN facebook_page_id VARCHAR(100) DEFAULT NULL AFTER include_woocommerce" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$fb_page_name_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'facebook_page_name'" );
		if ( ! $fb_page_name_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN facebook_page_name VARCHAR(255) DEFAULT NULL AFTER facebook_page_id" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$fb_page_token_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'facebook_page_token'" );
		if ( ! $fb_page_token_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN facebook_page_token TEXT DEFAULT NULL AFTER facebook_page_name" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$ig_id_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'meta_instagram_id'" );
		if ( ! $ig_id_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN meta_instagram_id VARCHAR(100) DEFAULT NULL AFTER facebook_page_token" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$ig_user_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'meta_instagram_username'" );
		if ( ! $ig_user_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN meta_instagram_username VARCHAR(255) DEFAULT NULL AFTER meta_instagram_id" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$avatar_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'avatar'" );
		if ( ! $avatar_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN avatar TEXT DEFAULT NULL AFTER facebook_page_token" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$theme_color_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'theme_color'" );
		if ( ! $theme_color_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN theme_color VARCHAR(50) NOT NULL DEFAULT '#4f46e5' AFTER avatar" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$social_links_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'social_links'" );
		if ( ! $social_links_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN social_links LONGTEXT DEFAULT NULL AFTER theme_color" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$chat_title_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'chat_title'" );
		if ( ! $chat_title_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN chat_title VARCHAR(255) DEFAULT 'AI Assistant' AFTER social_links" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$welcome_msg_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'welcome_message'" );
		if ( ! $welcome_msg_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN welcome_message TEXT DEFAULT NULL AFTER chat_title" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$placeholder_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'placeholder'" );
		if ( ! $placeholder_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN placeholder VARCHAR(255) DEFAULT 'Type your question...' AFTER welcome_message" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$hero_bg_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'hero_bg_image'" );
		if ( ! $hero_bg_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN hero_bg_image TEXT DEFAULT NULL AFTER placeholder" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$biz_info_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'business_info'" );
		if ( ! $biz_info_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN business_info LONGTEXT DEFAULT NULL AFTER hero_bg_image" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$pay_info_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'payment_info'" );
		if ( ! $pay_info_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN payment_info LONGTEXT DEFAULT NULL AFTER business_info" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$imp_resp_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'improved_responses'" );
		if ( ! $imp_resp_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN improved_responses LONGTEXT DEFAULT NULL AFTER payment_info" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$enable_chat_hist_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'enable_chat_history'" );
		if ( ! $enable_chat_hist_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN enable_chat_history TINYINT(1) NOT NULL DEFAULT 1 AFTER max_tokens" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$chat_hist_limit_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'chat_history_limit'" );
		if ( ! $chat_hist_limit_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN chat_history_limit INT(11) NOT NULL DEFAULT 30 AFTER enable_chat_history" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$smart_delay_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'smart_delay'" );
		if ( ! $smart_delay_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN smart_delay INT(11) NOT NULL DEFAULT 0 AFTER chat_history_limit" );
		}

		// Extra safety check in case dbDelta skipped the column.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$row = $wpdb->get_row( "SHOW COLUMNS FROM {$sessions_table} LIKE 'is_manual_mode'" );
		if ( ! $row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$sessions_table} ADD COLUMN is_manual_mode TINYINT(1) DEFAULT 0 AFTER user_email" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$source_row = $wpdb->get_row( "SHOW COLUMNS FROM {$sessions_table} LIKE 'source'" );
		if ( ! $source_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$sessions_table} ADD COLUMN source VARCHAR(50) DEFAULT 'default' AFTER user_email" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$page_title_row = $wpdb->get_row( "SHOW COLUMNS FROM {$sessions_table} LIKE 'page_title'" );
		if ( ! $page_title_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$sessions_table} ADD COLUMN page_title VARCHAR(255) DEFAULT '' AFTER source" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$page_url_row = $wpdb->get_row( "SHOW COLUMNS FROM {$sessions_table} LIKE 'page_url'" );
		if ( ! $page_url_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$sessions_table} ADD COLUMN page_url VARCHAR(255) DEFAULT '' AFTER page_title" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$agent_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'provider'" );
		if ( ! $agent_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN provider VARCHAR(50) NOT NULL DEFAULT 'openai' AFTER instruction" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$token_row = $wpdb->get_row( "SHOW COLUMNS FROM {$sessions_table} LIKE 'ownership_token_hash'" );
		if ( ! $token_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$sessions_table} ADD COLUMN ownership_token_hash VARCHAR(64) NULL AFTER page_url" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$agent_id_row = $wpdb->get_row( "SHOW COLUMNS FROM {$sessions_table} LIKE 'agent_id'" );
		if ( ! $agent_id_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$sessions_table} ADD COLUMN agent_id BIGINT(20) UNSIGNED DEFAULT 0 AFTER unread_count_user" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$include_woo_row = $wpdb->get_row( "SHOW COLUMNS FROM {$agents_table} LIKE 'include_woocommerce'" );
		if ( ! $include_woo_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$agents_table} ADD COLUMN include_woocommerce TINYINT(1) DEFAULT 0 AFTER max_tokens" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$user_avatar_row = $wpdb->get_row( "SHOW COLUMNS FROM {$sessions_table} LIKE 'user_avatar'" );
		if ( ! $user_avatar_row ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$sessions_table} ADD COLUMN user_avatar TEXT DEFAULT NULL AFTER user_email" );
		}

		if ( class_exists( 'Replyan_AI_Context_Awareness_DB' ) ) {
			Replyan_AI_Context_Awareness_DB::create_table();
		}

		self::create_pro_tables();
	}

	/**
	 * Create the tables used by Pro features: notes, leads, forms and conversation insights.
	 *
	 * They are created on every plan. Free code reads some of them (the Live Chat
	 * session list joins the insights table, and the dashboard counts leads and form
	 * submissions), and a site that activates Pro later needs them right away.
	 * The license gates the features, not the tables.
	 */
	public static function create_pro_tables(): void {
		global $wpdb;

		$charset_collate   = $wpdb->get_charset_collate();
		$notes_table       = $wpdb->prefix . 'replyan_ai_notes';
		$leads_table       = $wpdb->prefix . 'replyan_ai_leads';
		$insights_table    = $wpdb->prefix . 'replyan_ai_conversation_insights';
		$table_forms       = $wpdb->prefix . 'replyan_forms';
		$table_fields      = $wpdb->prefix . 'replyan_form_fields';
		$table_submissions = $wpdb->prefix . 'replyan_form_submissions';
		$table_agent_forms = $wpdb->prefix . 'replyan_agent_forms';
		$table_settings    = $wpdb->prefix . 'replyan_form_settings';

		$sql_notes = "CREATE TABLE {$notes_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(64) NOT NULL,
			author VARCHAR(255) NOT NULL,
			text LONGTEXT NOT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY session_id (session_id),
			KEY created_at (created_at)
		) {$charset_collate};";

		$sql_leads = "CREATE TABLE {$leads_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(64) NOT NULL,
			first_name VARCHAR(100) DEFAULT '',
			last_name VARCHAR(100) DEFAULT '',
			email VARCHAR(255) DEFAULT '',
			phone VARCHAR(50) DEFAULT '',
			address TEXT,
			postal_code VARCHAR(20) DEFAULT '',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY session_id (session_id)
		) {$charset_collate};";

		$sql_insights = "CREATE TABLE {$insights_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(64) NOT NULL,
			category TEXT,
			purpose TEXT,
			sentiment VARCHAR(50),
			sentiment_score DECIMAL(3,2),
			emotion VARCHAR(50),
			priority VARCHAR(50),
			summary TEXT,
			last_message_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY session_id (session_id)
		) {$charset_collate};";

		$sql_forms = "CREATE TABLE {$table_forms} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(191) NOT NULL,
			slug VARCHAR(191) NOT NULL,
			description TEXT DEFAULT NULL,
			ai_instruction TEXT DEFAULT NULL,
			button_text VARCHAR(191) DEFAULT NULL,
			success_message TEXT DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY status (status)
		) {$charset_collate};

		CREATE TABLE {$table_fields} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			form_id BIGINT(20) UNSIGNED NOT NULL,
			label VARCHAR(191) NOT NULL,
			field_key VARCHAR(191) NOT NULL,
			type VARCHAR(50) NOT NULL,
			placeholder VARCHAR(191) DEFAULT NULL,
			help_text TEXT DEFAULT NULL,
			options LONGTEXT DEFAULT NULL,
			is_required TINYINT(1) NOT NULL DEFAULT 0,
			sort_order INT(11) NOT NULL DEFAULT 0,
			validation_rules LONGTEXT DEFAULT NULL,
			ai_extract_hint TEXT DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY form_id (form_id),
			KEY field_key (field_key),
			KEY sort_order (sort_order)
		) {$charset_collate};

		CREATE TABLE {$table_submissions} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			form_id BIGINT(20) UNSIGNED NOT NULL,
			session_id VARCHAR(191) DEFAULT NULL,
			user_id BIGINT(20) UNSIGNED DEFAULT NULL,
			agent_id BIGINT(20) UNSIGNED DEFAULT NULL,
			`values` LONGTEXT NOT NULL,
			source VARCHAR(50) NOT NULL DEFAULT 'chat',
			status VARCHAR(20) NOT NULL DEFAULT 'new',
			ip_address VARCHAR(100) DEFAULT NULL,
			user_agent TEXT DEFAULT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY form_id (form_id),
			KEY session_id (session_id),
			KEY user_id (user_id),
			KEY agent_id (agent_id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset_collate};

		CREATE TABLE {$table_agent_forms} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			agent_id BIGINT(20) UNSIGNED NOT NULL,
			form_id BIGINT(20) UNSIGNED NOT NULL,
			is_default TINYINT(1) NOT NULL DEFAULT 0,
			sort_order INT(11) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY agent_id (agent_id),
			KEY form_id (form_id),
			KEY is_default (is_default)
		) {$charset_collate};

		CREATE TABLE {$table_settings} (
			form_id BIGINT(20) UNSIGNED NOT NULL,
			setting_key VARCHAR(50) NOT NULL,
			setting_value LONGTEXT,
			updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (form_id, setting_key)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_notes );
		dbDelta( $sql_leads );
		dbDelta( $sql_insights );
		dbDelta( $sql_forms );
	}

	/**
	 * Ensure a session row exists, then return/update it.
	 *
	 * @param string $session_id Random session identifier from the frontend.
	 * @param string $source     Source of the session (e.g., 'default' or 'pages').
	 * @param string $page_title The title of the page where the session started.
	 * @param string $page_url   The URL of the page where the session started.
	 * @param string $ownership_token_hash Token hash for session ownership.
	 * @param int    $agent_id   The AI agent ID handling this session.
	 * @return void
	 */
	public static function ensure_session( string $session_id, string $source = 'default', string $page_title = '', string $page_url = '', string $ownership_token_hash = '', int $agent_id = 0, string $custom_user_name = '', string $custom_user_avatar = '' ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'replyan_ai_sessions';

		$exists = $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT id FROM {$table} WHERE session_id = %s", $session_id )
		);

		if ( $exists ) {
			$update_data   = array( 'last_message_at' => current_time( 'mysql' ) );
			$update_format = array( '%s' );

			if ( '' !== trim( $custom_user_name ) ) {
				$update_data['user_name'] = sanitize_text_field( $custom_user_name );
				$update_format[]          = '%s';
			}

			if ( '' !== trim( $custom_user_avatar ) ) {
				$update_data['user_avatar'] = esc_url_raw( $custom_user_avatar );
				$update_format[]            = '%s';
			}

			if ( '' !== trim( $page_title ) ) {
				$update_data['page_title'] = sanitize_text_field( $page_title );
				$update_format[]           = '%s';
			}

			if ( '' !== trim( $page_url ) ) {
				$update_data['page_url'] = esc_url_raw( $page_url );
				$update_format[]         = '%s';
			}

			$wpdb->update(
				$table,
				$update_data,
				array( 'session_id' => $session_id ),
				$update_format,
				array( '%s' )
			);
			return;
		}

		$user_id     = get_current_user_id();
		$user_name   = '';
		$user_email  = '';
		$user_avatar = '';

		if ( $user_id > 0 ) {
			$user       = get_userdata( $user_id );
			$user_name  = $user ? $user->display_name : '';
			$user_email = $user ? $user->user_email : '';
		}

		if ( '' !== trim( $custom_user_name ) ) {
			$user_name = sanitize_text_field( $custom_user_name );
		}

		if ( '' !== trim( $custom_user_avatar ) ) {
			$user_avatar = esc_url_raw( $custom_user_avatar );
		}

		$insert_data = array(
			'session_id'      => $session_id,
			'user_id'         => $user_id,
			'user_name'       => $user_name,
			'user_email'      => $user_email,
			'user_avatar'     => $user_avatar,
			'source'          => $source,
			'page_title'      => $page_title,
			'page_url'        => $page_url,
			'agent_id'        => $agent_id,
			'started_at'      => current_time( 'mysql' ),
			'last_message_at' => current_time( 'mysql' ),
		);
		$insert_format = array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' );

		if ( '' !== $ownership_token_hash ) {
			$insert_data['ownership_token_hash'] = $ownership_token_hash;
			$insert_format[]                     = '%s';
		}

		$wpdb->insert( $table, $insert_data, $insert_format );
	}

	/**
	 * Save a single message.
	 *
	 * @param string $session_id Session identifier.
	 * @param string $role       Message role (user|assistant).
	 * @param string $content    Message content.
	 */
	public static function save_message( string $session_id, string $role, string $content ): int {
		global $wpdb;

		$table = $wpdb->prefix . 'replyan_ai_messages';

		$wpdb->insert(
			$table,
			array(
				'session_id' => $session_id,
				'role'       => $role,
				'content'    => $content,
				'created_at' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Get paginated sessions ordered by most recent activity.
	 *
	 * @param int    $page          Page number (1-based).
	 * @param int    $page            Current page.
	 * @param int    $per_page        Items per page.
	 * @param string $source_filter   Optional source filter ('all', 'default', 'pages').
	 * @param string $agent_filter    Optional agent filter ('all' or agent ID).
	 * @param string $category_filter Optional AI category filter ('all' or category name/id).
	 * @return array{sessions: array, total: int}
	 */
	public static function get_sessions( int $page = 1, int $per_page = 30, string $source_filter = 'all', string $agent_filter = 'all', string $category_filter = 'all' ): array {
		global $wpdb;

		$table          = $wpdb->prefix . 'replyan_ai_sessions';
		$insights_table = $wpdb->prefix . 'replyan_ai_conversation_insights';
		$offset         = ( $page - 1 ) * $per_page;

		$where = array();
		if ( 'all' !== $source_filter && '' !== $source_filter ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$where[] = $wpdb->prepare( 's.source = %s', $source_filter );
		}

		if ( 'all' !== $agent_filter && '' !== $agent_filter ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$where[] = $wpdb->prepare( 's.agent_id = %d', absint( $agent_filter ) );
		}

		if ( 'all' !== $category_filter && '' !== $category_filter ) {
			$cat_names = array( $category_filter );
			if ( class_exists( 'Replyan_Conversation_Insights' ) ) {
				$all_cats = Replyan_Conversation_Insights::get_categories();
				foreach ( $all_cats as $cat ) {
					if ( strcasecmp( $cat['id'] ?? '', $category_filter ) === 0 || strcasecmp( $cat['name'] ?? '', $category_filter ) === 0 ) {
						if ( ! empty( $cat['name'] ) ) {
							$cat_names[] = $cat['name'];
						}
						if ( ! empty( $cat['id'] ) ) {
							$cat_names[] = $cat['id'];
						}
					}
				}
			}
			$cat_names    = array_values( array_unique( $cat_names ) );
			$placeholders = implode( ', ', array_fill( 0, count( $cat_names ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$where[]      = $wpdb->prepare( "ci.category IN ({$placeholders})", ...$cat_names );
		}

		$where_clause = '';
		if ( ! empty( $where ) ) {
			$where_clause = 'WHERE ' . implode( ' AND ', $where );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} s LEFT JOIN {$insights_table} ci ON s.session_id = ci.session_id {$where_clause}" );

		$sessions = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT s.*, ci.category AS ai_category FROM {$table} s LEFT JOIN {$insights_table} ci ON s.session_id = ci.session_id {$where_clause} ORDER BY s.last_message_at DESC LIMIT %d OFFSET %d",
				$per_page,
				$offset
			),
			ARRAY_A
		);

		// A failed query returns null. Show an empty list instead of warning on the loop below.
		if ( ! is_array( $sessions ) ) {
			$sessions = array();
		}

		// Attach last message preview and agent name to each session.
		$msg_table   = $wpdb->prefix . 'replyan_ai_messages';
		$agent_table = $wpdb->prefix . 'replyan_ai_agents';
		$agents_map  = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$all_agents  = $wpdb->get_results( "SELECT id, agent_name FROM {$agent_table}", ARRAY_A );
		if ( ! empty( $all_agents ) ) {
			foreach ( $all_agents as $a ) {
				$agents_map[ (int) $a['id'] ] = $a['agent_name'];
			}
		}

		// Build category color map from configured categories
		$category_color_map = array();
		if ( class_exists( 'Replyan_Conversation_Insights' ) ) {
			$all_cats = Replyan_Conversation_Insights::get_categories();
			foreach ( $all_cats as $cat ) {
				if ( ! empty( $cat['name'] ) && ! empty( $cat['badge_color'] ) ) {
					$category_color_map[ strtolower( trim( $cat['name'] ) ) ] = $cat['badge_color'];
				}
				if ( ! empty( $cat['id'] ) && ! empty( $cat['badge_color'] ) ) {
					$category_color_map[ strtolower( trim( $cat['id'] ) ) ]   = $cat['badge_color'];
				}
			}
		}

		foreach ( $sessions as &$session ) {
			$last_msg = $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT content FROM {$msg_table} WHERE session_id = %s ORDER BY created_at DESC LIMIT 1",
					$session['session_id']
				)
			);
			$session['last_message'] = $last_msg ? wp_trim_words( $last_msg, 12, '...' ) : '';
			$agent_id                = isset( $session['agent_id'] ) ? (int) $session['agent_id'] : 0;
			$session['agent_name']   = isset( $agents_map[ $agent_id ] ) ? $agents_map[ $agent_id ] : '';

			$ai_cat = ! empty( $session['ai_category'] ) ? trim( (string) $session['ai_category'] ) : '';
			if ( '' !== $ai_cat ) {
				$cat_key                      = strtolower( $ai_cat );
				$session['ai_category_color'] = $category_color_map[ $cat_key ] ?? '#7c3aed';
			} else {
				$session['ai_category']       = null;
				$session['ai_category_color'] = null;
			}
		}

		return array(
			'sessions' => $sessions ?: array(),
			'total'    => $total,
		);
	}

	/**
	 * Get a single session by ID.
	 *
	 * @param string $session_id Session identifier.
	 * @return object|null Session object or null.
	 */
	public static function get_session_by_id( string $session_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_sessions';

		return $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT * FROM {$table} WHERE session_id = %s", $session_id )
		);
	}

	/**
	 * Get all messages for a given session.
	 *
	 * @param string $session_id Session identifier.
	 * @return array
	 */
	public static function get_messages( string $session_id ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'replyan_ai_messages';

		$messages = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT id, role, content, created_at FROM {$table} WHERE session_id = %s ORDER BY created_at ASC, id ASC",
				$session_id
			),
			ARRAY_A
		);

		return $messages ?: array();
	}

	/**
	 * Toggle manual mode for a session.
	 *
	 * @param string $session_id Session identifier.
	 * @param bool   $is_manual  Whether manual mode is enabled.
	 */
	public static function set_manual_mode( string $session_id, bool $is_manual ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_sessions';

		$wpdb->update(
			$table,
			array( 'is_manual_mode' => $is_manual ? 1 : 0 ),
			array( 'session_id' => $session_id ),
			array( '%d' ),
			array( '%s' )
		);
	}

	/**
	 * Increment unread count for either admin or user.
	 *
	 * @param string $session_id Session identifier.
	 * @param string $target     'admin' or 'user'.
	 */
	public static function increment_unread( string $session_id, string $target ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_sessions';
		$column = $target === 'admin' ? 'unread_count_admin' : 'unread_count_user';
		
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"UPDATE {$table} SET {$column} = {$column} + 1, last_message_at = %s WHERE session_id = %s",
				current_time( 'mysql' ),
				$session_id
			)
		);
	}

	/**
	 * Reset unread count.
	 *
	 * @param string $session_id Session identifier.
	 * @param string $target     'admin' or 'user'.
	 */
	public static function reset_unread( string $session_id, string $target ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_sessions';
		$column = $target === 'admin' ? 'unread_count_admin' : 'unread_count_user';
		
		$wpdb->update(
			$table,
			array( $column => 0 ),
			array( 'session_id' => $session_id ),
			array( '%d' ),
			array( '%s' )
		);
	}

	/**
	 * Save an AI Agent to the database.
	 *
	 * @param array $data Agent data.
	 * @return int|false Insert ID or false on failure.
	 */
	public static function save_agent( array $data ) {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_agents';

		$social_links = null;
		if ( ! empty( $data['social_links'] ) ) {
			$raw_links = is_string( $data['social_links'] ) ? json_decode( $data['social_links'], true ) : $data['social_links'];
			if ( is_array( $raw_links ) ) {
				$sanitized_links = array(
					'facebook'  => ! empty( $raw_links['facebook'] ) ? esc_url_raw( (string) $raw_links['facebook'] ) : '',
					'instagram' => ! empty( $raw_links['instagram'] ) ? esc_url_raw( (string) $raw_links['instagram'] ) : '',
					'telegram'  => ! empty( $raw_links['telegram'] ) ? esc_url_raw( (string) $raw_links['telegram'] ) : '',
					'twitter'   => ! empty( $raw_links['twitter'] ) ? esc_url_raw( (string) $raw_links['twitter'] ) : '',
					'linkedin'  => ! empty( $raw_links['linkedin'] ) ? esc_url_raw( (string) $raw_links['linkedin'] ) : '',
				);
				$social_links = wp_json_encode( $sanitized_links );
			}
		}

		$business_info = null;
		if ( ! empty( $data['business_info'] ) ) {
			$raw_business = is_string( $data['business_info'] ) ? json_decode( $data['business_info'], true ) : $data['business_info'];
			if ( is_array( $raw_business ) ) {
				$sanitized_business = array(
					'business_name' => sanitize_text_field( $raw_business['business_name'] ?? '' ),
					'phone'         => sanitize_text_field( $raw_business['phone'] ?? '' ),
					'email'         => sanitize_email( $raw_business['email'] ?? '' ),
					'address'       => sanitize_textarea_field( $raw_business['address'] ?? '' ),
				);
				$business_info = wp_json_encode( $sanitized_business );
			}
		}

		$payment_info = null;
		if ( ! empty( $data['payment_info'] ) ) {
			$raw_payments = is_string( $data['payment_info'] ) ? json_decode( $data['payment_info'], true ) : $data['payment_info'];
			if ( is_array( $raw_payments ) ) {
				$sanitized_payments = array();
				foreach ( $raw_payments as $item ) {
					if ( is_array( $item ) && ( ! empty( $item['payment_name'] ) || ! empty( $item['account_number'] ) ) ) {
						$sanitized_payments[] = array(
							'id'             => sanitize_text_field( $item['id'] ?? uniqid( 'pay_' ) ),
							'payment_name'   => sanitize_text_field( $item['payment_name'] ?? '' ),
							'account_number' => sanitize_text_field( $item['account_number'] ?? '' ),
							'account_holder' => sanitize_text_field( $item['account_holder'] ?? '' ),
						);
					}
				}
				$payment_info = wp_json_encode( $sanitized_payments );
			}
		}

		// Improved Responses (Few-shot Behavior Tuning)
		$improved_responses = null;
		if ( ! empty( $data['improved_responses'] ) ) {
			$raw_improved = is_string( $data['improved_responses'] ) ? json_decode( $data['improved_responses'], true ) : $data['improved_responses'];
			if ( is_array( $raw_improved ) ) {
				$sanitized_improved = array();
				foreach ( $raw_improved as $item ) {
					if ( is_array( $item ) && ( ! empty( $item['customer_query'] ) || ! empty( $item['ai_response'] ) ) ) {
						$sanitized_improved[] = array(
							'id'             => sanitize_text_field( $item['id'] ?? uniqid( 'cal_' ) ),
							'customer_query' => sanitize_textarea_field( $item['customer_query'] ?? '' ),
							'ai_response'    => sanitize_textarea_field( $item['ai_response'] ?? '' ),
							'enabled'        => isset( $item['enabled'] ) ? (bool) $item['enabled'] : true,
						);
					}
				}
				$improved_responses = wp_json_encode( $sanitized_improved );
			}
		}

		// Ensure columns exist in case migration hasn't run yet
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$biz_col = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'business_info'" );
		if ( ! $biz_col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN business_info LONGTEXT DEFAULT NULL AFTER hero_bg_image" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$pay_col = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'payment_info'" );
		if ( ! $pay_col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN payment_info LONGTEXT DEFAULT NULL AFTER business_info" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$imp_col = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'improved_responses'" );
		if ( ! $imp_col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN improved_responses LONGTEXT DEFAULT NULL AFTER payment_info" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$enable_chat_col = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'enable_chat_history'" );
		if ( ! $enable_chat_col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN enable_chat_history TINYINT(1) NOT NULL DEFAULT 1 AFTER max_tokens" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$chat_limit_col = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'chat_history_limit'" );
		if ( ! $chat_limit_col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN chat_history_limit INT(11) NOT NULL DEFAULT 30 AFTER enable_chat_history" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$smart_delay_col = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'smart_delay'" );
		if ( ! $smart_delay_col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN smart_delay INT(11) NOT NULL DEFAULT 0 AFTER chat_history_limit" );
		}

		$agent_data = array(
			'agent_name'  => sanitize_text_field( $data['agent_name'] ?? '' ),
			'description' => sanitize_textarea_field( $data['description'] ?? '' ),
			'instruction' => wp_kses_post( $data['instruction'] ?? '' ),
			'provider'    => sanitize_text_field( $data['provider'] ?? 'openai' ),
			'model'       => sanitize_text_field( $data['model'] ?? 'gpt-4.1-mini' ),
			'temperature' => (float) ( $data['temperature'] ?? 0.8 ),
			'max_tokens'  => absint( $data['max_tokens'] ?? 1000 ),
			'include_woocommerce' => isset( $data['include_woocommerce'] ) ? (int) $data['include_woocommerce'] : 0,
			'facebook_page_id'        => sanitize_text_field( $data['facebook_page_id'] ?? '' ),
			'facebook_page_name'      => sanitize_text_field( $data['facebook_page_name'] ?? '' ),
			'facebook_page_token'     => sanitize_text_field( $data['facebook_page_token'] ?? '' ),
			'meta_instagram_id'       => sanitize_text_field( $data['meta_instagram_id'] ?? '' ),
			'meta_instagram_username' => sanitize_text_field( $data['meta_instagram_username'] ?? '' ),
			'avatar'                  => sanitize_text_field( $data['avatar'] ?? '' ),
			'theme_color'             => sanitize_hex_color( $data['theme_color'] ?? '#4f46e5' ) ?: '#4f46e5',
			'social_links'            => $social_links,
			'chat_title'              => sanitize_text_field( $data['chat_title'] ?? 'AI Assistant' ),
			'welcome_message'         => sanitize_textarea_field( $data['welcome_message'] ?? '' ),
			'placeholder'             => sanitize_text_field( $data['placeholder'] ?? 'Type your question...' ),
			'hero_bg_image'           => esc_url_raw( $data['hero_bg_image'] ?? '' ),
			'business_info'           => $business_info,
			'payment_info'            => $payment_info,
			'improved_responses'      => $improved_responses,
			'enable_chat_history'     => isset( $data['enable_chat_history'] ) ? (int) (bool) $data['enable_chat_history'] : 1,
			'chat_history_limit'      => isset( $data['chat_history_limit'] ) ? max( 10, min( 50, absint( $data['chat_history_limit'] ) ) ) : 30,
			'smart_delay'             => isset( $data['smart_delay'] ) ? absint( $data['smart_delay'] ) : 0,
		);
		$format = array( '%s', '%s', '%s', '%s', '%s', '%f', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d' );

		if ( ! empty( $data['id'] ) ) {
			// Update existing agent
			$updated = $wpdb->update(
				$table,
				$agent_data,
				array( 'id' => (int) $data['id'] ),
				$format,
				array( '%d' )
			);

			if ( $updated !== false ) {
				self::sync_meta_integration( $agent_data );
				return (int) $data['id'];
			}

			return false;
		}

		// Insert new agent
		$agent_data['created_at'] = current_time( 'mysql' );
		$format[] = '%s';

		$inserted = $wpdb->insert(
			$table,
			$agent_data,
			$format
		);

		if ( $inserted ) {
			self::sync_meta_integration( $agent_data );
			return $wpdb->insert_id;
		}

		return false;
	}

	/**
	 * Format structured business information and payment details into system prompt markdown.
	 *
	 * @param array|object $agent Agent row or array.
	 * @return string Formatted markdown context.
	 */
	public static function format_business_and_payment_prompt( $agent ): string {
		if ( empty( $agent ) ) {
			return '';
		}

		$prompt = '';

		// Business Information
		$raw_business = is_array( $agent ) ? ( $agent['business_info'] ?? '' ) : ( $agent->business_info ?? '' );
		if ( ! empty( $raw_business ) ) {
			$business = is_string( $raw_business ) ? json_decode( $raw_business, true ) : $raw_business;
			if ( is_array( $business ) ) {
				$lines = array();
				if ( ! empty( $business['business_name'] ) ) {
					$lines[] = '- Business / Store Name: ' . $business['business_name'];
				}
				if ( ! empty( $business['phone'] ) ) {
					$lines[] = '- Phone / Contact Number: ' . $business['phone'];
				}
				if ( ! empty( $business['email'] ) ) {
					$lines[] = '- Email Address: ' . $business['email'];
				}
				if ( ! empty( $business['address'] ) ) {
					$lines[] = '- Address / Location: ' . $business['address'];
				}

				if ( ! empty( $lines ) ) {
					$prompt .= "\n\n# OFFICIAL BUSINESS INFORMATION\n";
					$prompt .= "Use the following verified business information to answer inquiries accurately. Treat this as the official source of truth for business contact and location details:\n";
					$prompt .= implode( "\n", $lines ) . "\n";
				}
			}
		}

		// Payment Information
		$raw_payment = is_array( $agent ) ? ( $agent['payment_info'] ?? '' ) : ( $agent->payment_info ?? '' );
		if ( ! empty( $raw_payment ) ) {
			$payments = is_string( $raw_payment ) ? json_decode( $raw_payment, true ) : $raw_payment;
			if ( is_array( $payments ) && ! empty( $payments ) ) {
				$lines = array();
				foreach ( $payments as $pay ) {
					if ( ! empty( $pay['payment_name'] ) || ! empty( $pay['account_number'] ) ) {
						$desc = '- ' . ( $pay['payment_name'] ?: 'Payment' ) . ': ' . ( $pay['account_number'] ?? '' );
						if ( ! empty( $pay['account_holder'] ) ) {
							$desc .= ' (Account Name: ' . $pay['account_holder'] . ')';
						}
						$lines[] = $desc;
					}
				}

				if ( ! empty( $lines ) ) {
					$prompt .= "\n\n# OFFICIAL PAYMENT INFORMATION\n";
					$prompt .= "When a customer asks how to pay, requests payment details, asks for GCash/bank accounts, or wants to settle an order, provide these verified payment options:\n";
					$prompt .= implode( "\n", $lines ) . "\n";
				}
			}
		}

		return $prompt;
	}

	/**
	 * Format improved responses (few-shot behavioral calibration examples) into structured Markdown for system prompt.
	 *
	 * @param array|object $agent Agent row from database.
	 * @return string Formatted Markdown to append to system prompt.
	 */
	public static function format_improved_responses_prompt( $agent ): string {
		$prompt       = '';
		$raw_improved = is_array( $agent ) ? ( $agent['improved_responses'] ?? '' ) : ( $agent->improved_responses ?? '' );

		if ( ! empty( $raw_improved ) ) {
			$items = is_string( $raw_improved ) ? json_decode( $raw_improved, true ) : $raw_improved;
			if ( is_array( $items ) && ! empty( $items ) ) {
				$scenarios = array();
				$count     = 1;
				foreach ( $items as $item ) {
					// Only include if enabled (or if enabled is not explicitly false)
					$is_enabled = ! isset( $item['enabled'] ) || true === $item['enabled'] || '1' === $item['enabled'] || 1 === $item['enabled'];
					if ( $is_enabled && ( ! empty( $item['customer_query'] ) || ! empty( $item['ai_response'] ) ) ) {
						$block   = "[Scenario {$count}]\n";
						$block  .= "Customer Query: \"" . trim( $item['customer_query'] ?? '' ) . "\"\n";
						$block  .= "Calibrated Response & Behavior: \"" . trim( $item['ai_response'] ?? '' ) . "\"";
						$scenarios[] = $block;
						$count++;
					}
				}

				if ( ! empty( $scenarios ) ) {
					$prompt .= "\n\n# CALIBRATED RESPONSE BEHAVIORS & FEW-SHOT EXAMPLES\n";
					$prompt .= "When answering customer inquiries that match or closely relate to the following scenarios, strictly adhere to these trained responses, tone, and guidance:\n\n";
					$prompt .= implode( "\n\n", $scenarios ) . "\n";
				}
			}
		}

		return $prompt;
	}

	/**
	 * Sync Facebook / Meta Integration details with the SaaS backend.
	 *
	 * @param array $agent_data Agent details including facebook_page_id and facebook_page_token.
	 * @return void
	 */
	public static function sync_meta_integration( array $agent_data ): void {
		if ( empty( $agent_data['facebook_page_id'] ) || empty( $agent_data['facebook_page_token'] ) ) {
			return;
		}

		$endpoint = defined( 'REPLYAN_AI_SAAS_URL' ) ? rtrim( REPLYAN_AI_SAAS_URL, '/' ) . '/api/integrations/meta/messenger/connect' : 'http://localhost:3000/api/integrations/meta/messenger/connect';

		$saas_data = [
			'page_id'      => $agent_data['facebook_page_id'],
			'page_token'   => $agent_data['facebook_page_token'],
			'instagram_id' => $agent_data['meta_instagram_id'] ?? '',
			'site_url'     => site_url(),
		];

		Replyan_AI_Logs::log( 'saas data: ' . json_encode( $saas_data ) );
		$response = wp_remote_post(
			$endpoint,
			array(
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'body'    => wp_json_encode( $saas_data ),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $response ) ) {
			Replyan_AI_Logs::log( 'Meta integration sync failed: ' . $response->get_error_message() );
		}
	}

	/**
	 * Get a single AI Agent by ID.
	 *
	 * @param int $id Agent ID.
	 * @return array|false Agent data array or false if not found.
	 */
	public static function get_agent_by_id( int $id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_agents';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$agent = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		return $agent ? $agent : false;
	}

	/**
	 * Get all saved AI Agents.
	 *
	 * @return array
	 */
	public static function get_agents(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_agents';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$agents = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at DESC", ARRAY_A );

		return $agents ?: array();
	}

	/**
	 * Delete an AI Agent.
	 *
	 * @param int $id Agent ID.
	 * @return bool
	 */
	public static function delete_agent( int $id ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_agents';

		$deleted = $wpdb->delete(
			$table,
			array( 'id' => $id ),
			array( '%d' )
		);

		return $deleted !== false;
	}

	/**
	 * Migrate legacy global settings (title, primary color, welcome message, placeholder)
	 * to the default agent if the default agent still has default/empty values.
	 *
	 * @return void
	 */
	public static function migrate_legacy_settings_to_default_agent(): void {
		global $wpdb;

		$agents_table = $wpdb->prefix . 'replyan_ai_agents';

		// Verify table exists.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		if ( $wpdb->get_var( "SHOW TABLES LIKE '{$agents_table}'" ) !== $agents_table ) {
			return;
		}

		$settings = Replyan_AI_Settings::get();
		$agents   = self::get_agents();

		if ( empty( $agents ) ) {
			return;
		}

		$default_agent_id = (int) ( $settings['default_agent_id'] ?? 0 );
		$target_agent     = null;

		if ( $default_agent_id > 0 ) {
			foreach ( $agents as $a ) {
				if ( (int) $a['id'] === $default_agent_id ) {
					$target_agent = $a;
					break;
				}
			}
		}

		if ( ! $target_agent ) {
			$target_agent = $agents[0];
		}

		$target_id = (int) $target_agent['id'];
		$updates   = array();
		$format    = array();

		// If the agent chat_title is default or empty, but user had custom title in settings:
		if ( ( empty( $target_agent['chat_title'] ) || 'AI Assistant' === $target_agent['chat_title'] ) && ! empty( $settings['title'] ) && 'AI Assistant' !== $settings['title'] ) {
			$updates['chat_title'] = sanitize_text_field( $settings['title'] );
			$format[]              = '%s';
		}

		// If the agent theme_color is default or empty, but user had custom primary_color:
		if ( ( empty( $target_agent['theme_color'] ) || '#4f46e5' === strtolower( (string) $target_agent['theme_color'] ) ) && ! empty( $settings['primary_color'] ) && '#2563eb' !== strtolower( (string) $settings['primary_color'] ) ) {
			$updates['theme_color'] = sanitize_hex_color( $settings['primary_color'] ) ?: '#4f46e5';
			$format[]               = '%s';
		}

		// If the agent welcome_message is empty, but user had custom welcome_message:
		if ( empty( $target_agent['welcome_message'] ) && ! empty( $settings['welcome_message'] ) ) {
			$updates['welcome_message'] = sanitize_textarea_field( $settings['welcome_message'] );
			$format[]                   = '%s';
		}

		// If the agent placeholder is default or empty, but user had custom placeholder:
		if ( ( empty( $target_agent['placeholder'] ) || 'Type your question...' === $target_agent['placeholder'] ) && ! empty( $settings['placeholder'] ) && 'Type your question...' !== $settings['placeholder'] ) {
			$updates['placeholder'] = sanitize_text_field( $settings['placeholder'] );
			$format[]               = '%s';
		}

		if ( ! empty( $updates ) ) {
			$wpdb->update(
				$agents_table,
				$updates,
				array( 'id' => $target_id ),
				$format,
				array( '%d' )
			);
		}
	}

}
