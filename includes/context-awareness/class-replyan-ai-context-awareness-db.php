<?php
/**
 * Database operations for the Context Awareness module.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Context_Awareness_DB {

	/**
	 * Create custom tables for context awareness.
	 */
	public static function create_table(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$chunks_table    = $wpdb->prefix . 'replyan_ai_knowledge_chunks';
		$docs_table      = $wpdb->prefix . 'replyan_ai_agent_documents';

		$sql_chunks = "CREATE TABLE {$chunks_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			agent_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			chunk_index INT(11) NOT NULL DEFAULT 0,
			post_type VARCHAR(255) NOT NULL DEFAULT 'post',
			title VARCHAR(255) NOT NULL DEFAULT '',
			url TEXT NOT NULL,
			content LONGTEXT NOT NULL,
			embedding LONGTEXT NULL,
			token_count INT(11) NOT NULL DEFAULT 0,
			checksum VARCHAR(64) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY agent_id (agent_id),
			KEY chunk_index (chunk_index),
			KEY post_type (post_type)
		) {$charset_collate};";

		$sql_docs = "CREATE TABLE {$docs_table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			agent_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			title VARCHAR(255) NOT NULL DEFAULT '',
			file_name VARCHAR(255) NOT NULL DEFAULT '',
			file_size BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			content LONGTEXT NOT NULL,
			status VARCHAR(50) NOT NULL DEFAULT 'ready',
			chunk_count INT(11) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY agent_id (agent_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		dbDelta( $sql_chunks );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
		dbDelta( $sql_docs );

		// Fallback check to ensure agent_id column exists if table was already created
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$agent_id_col = $wpdb->get_row( "SHOW COLUMNS FROM {$chunks_table} LIKE 'agent_id'" );
		if ( ! $agent_id_col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( "ALTER TABLE {$chunks_table} ADD COLUMN agent_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0 AFTER post_id, ADD INDEX agent_id (agent_id)" );
		}
	}
}
