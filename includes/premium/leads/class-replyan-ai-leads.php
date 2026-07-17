<?php
/**
 * Leads (Premium Module)
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Leads {
	public function register_hooks(): void {
		add_action( 'wp_ajax_replyan_ai_get_lead', array( $this, 'get_lead' ) );
		add_action( 'wp_ajax_replyan_ai_save_lead', array( $this, 'save_lead' ) );
	}

	/**
	 * Create the leads table.
	 */
	public static function create_table(): void {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();
		$table           = $wpdb->prefix . 'replyan_ai_leads';

		$sql = "CREATE TABLE {$table} (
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

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Get lead info for a session.
	 *
	 * @param string $session_id Session identifier.
	 * @return array|null
	 */
	public static function db_get_lead( string $session_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_leads';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE session_id = %s", $session_id ),
			ARRAY_A
		);
		// phpcs:enable
		return $row;
	}

	/**
	 * Save lead info for a session.
	 *
	 * @param string $session_id Session identifier.
	 * @param array  $data       Lead data.
	 * @return bool
	 */
	public static function db_save_lead( string $session_id, array $data ): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_leads';

		$exists = self::db_get_lead( $session_id );

		$lead_data = array(
			'session_id'  => $session_id,
			'first_name'  => sanitize_text_field( $data['first_name'] ?? '' ),
			'last_name'   => sanitize_text_field( $data['last_name'] ?? '' ),
			'email'       => sanitize_email( $data['email'] ?? '' ),
			'phone'       => sanitize_text_field( $data['phone'] ?? '' ),
			'address'     => sanitize_textarea_field( $data['address'] ?? '' ),
			'postal_code' => sanitize_text_field( $data['postal_code'] ?? '' ),
			'updated_at'  => current_time( 'mysql' ),
		);

		if ( $exists ) {
			// Merge existing data so we don't overwrite with empty strings
			foreach ( array( 'first_name', 'last_name', 'email', 'phone', 'address', 'postal_code' ) as $field ) {
				if ( empty( $lead_data[ $field ] ) && ! empty( $exists[ $field ] ) ) {
					$lead_data[ $field ] = $exists[ $field ];
				}
			}
		}

		if ( $exists ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->update(
				$table,
				$lead_data,
				array( 'session_id' => $session_id ),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%s' )
			);
			// phpcs:enable
			return $updated !== false;
		} else {
			$lead_data['created_at'] = current_time( 'mysql' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$inserted = $wpdb->insert(
				$table,
				$lead_data,
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			// phpcs:enable
			return $inserted !== false;
		}
	}

	public function get_lead(): void {
		check_ajax_referer( 'replyan_ai_admin_messages', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$session_id = sanitize_text_field( wp_unslash( $_POST['session_id'] ?? '' ) );
		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Missing session' ) );
		}

		$lead = self::db_get_lead( $session_id );
		wp_send_json_success( array( 'lead' => $lead ) );
	}

	public function save_lead(): void {
		check_ajax_referer( 'replyan_ai_admin_messages', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$session_id = sanitize_text_field( wp_unslash( $_POST['session_id'] ?? '' ) );
		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Missing session' ) );
		}

		$data = array(
			'first_name'  => sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) ),
			'last_name'   => sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) ),
			'email'       => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
			'phone'       => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
			'address'     => sanitize_textarea_field( wp_unslash( $_POST['address'] ?? '' ) ),
			'postal_code' => sanitize_text_field( wp_unslash( $_POST['postal_code'] ?? '' ) ),
		);

		$saved = self::db_save_lead( $session_id, $data );
		if ( $saved ) {
			wp_send_json_success( array( 'message' => 'Lead saved successfully' ) );
		} else {
			wp_send_json_error( array( 'message' => 'Failed to save lead' ) );
		}
	}
}
