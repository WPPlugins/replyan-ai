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
			embedding_model VARCHAR(191) NOT NULL DEFAULT '',
			is_active TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY agent_id (agent_id),
			KEY chunk_index (chunk_index),
			KEY post_type (post_type),
			KEY is_active (is_active)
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

		// Same fallback for the columns added in DB version 3.7. Search filters on them,
		// so a missing column would turn off knowledge base retrieval.
		if ( ! self::has_column( $chunks_table, 'embedding_model' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE {$chunks_table} ADD COLUMN embedding_model VARCHAR(191) NOT NULL DEFAULT '' AFTER checksum" );
		}
		if ( ! self::has_column( $chunks_table, 'is_active' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "ALTER TABLE {$chunks_table} ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER embedding_model, ADD INDEX is_active (is_active)" );
		}
	}

	/**
	 * One-time data migration for DB version 3.7. Runs once, after create_table() has
	 * added the new columns.
	 *
	 * - Inactive documents used to be hidden by writing a negative agent_id into their
	 *   chunks. The column is unsigned, so MySQL stored 0 and the chunks became global.
	 *   Give those chunks back to their document's agent and mark them inactive.
	 * - Chunks saved before 3.7 don't record their embedding model. Stamp them with the
	 *   model configured now, the best available guess.
	 * - The similarity threshold setting was never read and defaulted to 0.75, far above
	 *   the 0.22 the retrieval code is tuned to. Reset it to the new default.
	 *
	 * @return bool False if the new columns are missing, so the caller retries later.
	 */
	public static function migrate_to_3_7(): bool {
		global $wpdb;

		$chunks_table = $wpdb->prefix . 'replyan_ai_knowledge_chunks';
		$docs_table   = $wpdb->prefix . 'replyan_ai_agent_documents';

		if ( ! self::has_column( $chunks_table, 'is_active' ) || ! self::has_column( $chunks_table, 'embedding_model' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			"UPDATE {$chunks_table} c
			INNER JOIN {$docs_table} d ON d.id = c.post_id AND c.post_type = 'document'
			SET c.agent_id = d.agent_id, c.is_active = IF( d.status = 'inactive', 0, 1 )"
		);

		$model_key = ( new Replyan_AI_Embedding_Service() )->get_model_key();
		if ( '' !== $model_key ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "UPDATE {$chunks_table} SET embedding_model = %s WHERE embedding_model = ''", $model_key ) );
		}

		$settings = get_option( Replyan_AI_Settings::OPTION_NAME, array() );
		if ( is_array( $settings ) && isset( $settings['similarity_threshold'] ) ) {
			$settings['similarity_threshold'] = Replyan_AI_Settings::DEFAULT_SIMILARITY_THRESHOLD;
			if ( 'gemini' === ( $settings['embedding_provider'] ?? '' ) ) {
				$settings['embedding_model'] = Replyan_AI_Embedding_Service::GEMINI_MODEL;
			}
			update_option( Replyan_AI_Settings::OPTION_NAME, $settings );
		}

		wp_cache_delete( 'replyan_ai_has_chunks', 'replyan_ai' );

		return true;
	}

	/**
	 * Whether a table has a column.
	 *
	 * @param string $table  Full table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	private static function has_column( string $table, string $column ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (bool) $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
	}
}
