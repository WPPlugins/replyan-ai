<?php
/**
 * Fired when the plugin is deleted.
 *
 * Deletes the plugin's data only when "Delete all data when the plugin is deleted" is on
 * (Settings → General). That way an admin who deletes the plugin to reinstall or update
 * it keeps their conversations and settings. On multisite each site is checked and
 * cleaned on its own, by its own setting.
 *
 * Not deleted: images visitors uploaded in the chat. They are saved in the normal
 * uploads/YYYY/MM folders under the visitor's file name, and nothing records which
 * files they are.
 *
 * @package Replyan_AI
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Deletes the plugin's data on the current site, if the site asked for it.
 * A closure, not a function, so including this file twice can't fail.
 */
$replyan_ai_uninstall_site = static function () {
	global $wpdb;

	// The plugin is gone, so its scheduled events can't run. Deactivation clears them too.
	wp_clear_scheduled_hook( 'replyan_ai_daily_license_check' );
	wp_unschedule_hook( 'replyan_ai_analyze_conversation' );

	$settings = get_option( 'replyan_ai_settings', array() );
	if ( ! is_array( $settings ) || '1' !== (string) ( $settings['delete_data_on_uninstall'] ?? '0' ) ) {
		return;
	}

	// Every table the plugin creates. Listed by name, so no other plugin's table can match.
	// Add new tables here.
	$tables = array(
		'replyan_ai_sessions',
		'replyan_ai_messages',
		'replyan_ai_agents',
		'replyan_ai_agent_documents',
		'replyan_ai_knowledge_chunks',
		'replyan_ai_leads',
		'replyan_ai_notes',
		'replyan_ai_conversation_insights',
		'replyan_forms',
		'replyan_form_fields',
		'replyan_form_settings',
		'replyan_form_submissions',
		'replyan_agent_forms',
	);
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}{$table}`" );
	}

	// Every option the plugin writes starts with replyan_ai_ (settings, license details,
	// wizard state, AI categories, versions and migration flags). Each is deleted with
	// delete_option() so it also leaves the object cache.
	$options = $wpdb->get_col(
		$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'replyan_ai_' ) . '%' )
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// The Meta webhook's one-hour de-duplication transients (rai_mid_<hash>). With a
	// persistent object cache they aren't in this table and expire on their own.
	$transients = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_rai_mid_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_rai_mid_' ) . '%'
		)
	);
	foreach ( $transients as $transient ) {
		delete_option( $transient );
	}

	// The log folder (uploads/replyan-ai, with logs.txt). Skipped if it's a link, so a
	// link to another folder can't make this delete that folder's files.
	$uploads = wp_upload_dir( null, false );
	if ( empty( $uploads['basedir'] ) ) {
		return;
	}
	$log_dir = trailingslashit( $uploads['basedir'] ) . 'replyan-ai';
	if ( is_dir( $log_dir ) && ! is_link( $log_dir ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$wp_filesystem->delete( $log_dir, true, 'd' );
		}
	}
};

if ( is_multisite() ) {
	$replyan_ai_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $replyan_ai_site_ids as $replyan_ai_site_id ) {
		switch_to_blog( (int) $replyan_ai_site_id );
		$replyan_ai_uninstall_site();
		restore_current_blog();
	}
} else {
	$replyan_ai_uninstall_site();
}
