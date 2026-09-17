<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package Replyan_AI
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

// Only delete data if explicitly requested by an admin setting.
// This prevents catastrophic settings/data loss when administrators delete the plugin to update or reinstall it.
$settings = get_option( 'replyan_ai_settings', array() );
$delete_data_on_uninstall = ! empty( $settings['delete_data_on_uninstall'] ) && '1' === (string) $settings['delete_data_on_uninstall'];

if ( ! $delete_data_on_uninstall ) {
	return;
}

// Drop custom tables.
$replyan_ai_sessions_table = $wpdb->prefix . 'replyan_ai_sessions';
$replyan_ai_messages_table = $wpdb->prefix . 'replyan_ai_messages';
$replyan_ai_agents_table   = $wpdb->prefix . 'replyan_ai_agents';

// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$replyan_ai_sessions_table}" );
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$replyan_ai_messages_table}" );
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$replyan_ai_agents_table}" );

// Delete options.
delete_option( 'replyan_ai_settings' );
delete_option( 'replyan_ai_db_version' );
delete_option( 'replyan_ai_version' );
delete_option( 'replyan_ai_license_key' );
delete_option( 'replyan_ai_license_status' );
delete_option( 'replyan_ai_license_plan' );
delete_option( 'replyan_ai_license_features' );
delete_option( 'replyan_ai_license_checked_at' );
delete_option( 'replyan_ai_license_expires_at' );
delete_option( 'replyan_ai_settings_migrated_to_agent' );
