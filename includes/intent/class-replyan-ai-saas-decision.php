<?php
/**
 * SaaS Decision Service for Real-Time Intent Routing.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_SaaS_Decision {

	/**
	 * Short timeout in seconds to keep chat responses fast and responsive.
	 */
	const REQUEST_TIMEOUT = 2.5;

	/**
	 * Evaluates incoming message with SaaS /decision/route API.
	 *
	 * @param string $message    Incoming user message.
	 * @param string $session_id Chat session ID.
	 * @param int    $agent_id   Agent ID.
	 * @param array  $history    Recent chat history.
	 * @return array|null Parsed decision result or null on failure/fallback.
	 */
	public static function evaluate( string $message, string $session_id = '', int $agent_id = 0, array $history = array() ): ?array {
		$endpoint = self::get_endpoint();
		if ( empty( $endpoint ) ) {
			return null;
		}

		$available_forms = self::get_available_forms( $agent_id );
		$context_str     = self::build_context_summary( $history );
		$license_key     = get_option( 'replyan_ai_license_key', '' );

		$payload = array(
			'message'             => $message,
			'conversationContext' => ! empty( $context_str ) ? $context_str : 'Web Chat Widget',
			'availableForms'      => $available_forms,
			'site_url'            => home_url(),
		);

		if ( ! empty( $license_key ) ) {
			$payload['license_key'] = $license_key;
		}

		$response = wp_remote_post(
			$endpoint,
			array(
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode( $payload ),
				'timeout'     => self::REQUEST_TIMEOUT,
				'data_format' => 'body',
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( class_exists( 'Replyan_AI_Logs' ) ) {
				Replyan_AI_Logs::log( 'SaaS Decision API Connection Error: ' . $response->get_error_message() . ' - Falling back to local intent engine.' );
			}
			return null;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body_raw    = wp_remote_retrieve_body( $response );

		if ( 200 !== (int) $status_code || empty( $body_raw ) ) {
			if ( class_exists( 'Replyan_AI_Logs' ) ) {
				Replyan_AI_Logs::log( 'SaaS Decision API Error (' . $status_code . '): ' . substr( $body_raw, 0, 200 ) . ' - Falling back to local intent engine.' );
			}
			return null;
		}

		$data = json_decode( $body_raw, true );
		if ( json_last_error() !== JSON_ERROR_NONE || empty( $data['success'] ) || empty( $data['data'] ) ) {
			if ( class_exists( 'Replyan_AI_Logs' ) ) {
				Replyan_AI_Logs::log( 'SaaS Decision API JSON Parse Error - Falling back to local intent engine.' );
			}
			return null;
		}

		$decision = $data['data'];
		$decision['hasMultipleIntents'] = ! empty( $decision['hasMultipleIntents'] );
		$decision['intents']            = is_array( $decision['intents'] ?? null ) ? $decision['intents'] : array( $decision['intent'] ?? 'general' );
		$decision['decisions']          = is_array( $decision['decisions'] ?? null ) ? $decision['decisions'] : array();
		$decision['recommendedAction']  = $decision['recommendedAction'] ?? 'generative_reply';
		$decision['suggestedFormId']    = $decision['suggestedFormId'] ?? '';
		$decision['isDisambiguation']   = ! empty( $decision['isDisambiguation'] );
		$decision['suggestedForms']     = is_array( $decision['suggestedForms'] ?? null ) ? $decision['suggestedForms'] : array();

		return $decision;
	}

	/**
	 * Retrieves the SaaS Decision route endpoint.
	 *
	 * @return string
	 */
	public static function get_endpoint(): string {
		$base_url = defined( 'REPLYAN_AI_SAAS_URL' ) ? rtrim( REPLYAN_AI_SAAS_URL, '/' ) : 'http://localhost:3000';
		$base_url = apply_filters( 'replyan_ai_saas_url', $base_url );

		return $base_url . '/decision/route';
	}

	/**
	 * Gathers available active forms for the agent.
	 *
	 * @param int $agent_id
	 * @return array
	 */
	public static function get_available_forms( int $agent_id = 0 ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}

		$forms_table       = $wpdb->prefix . 'replyan_forms';
		$agent_forms_table = $wpdb->prefix . 'replyan_agent_forms';

		// Verify forms table exists before querying
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $forms_table ) ) !== $forms_table ) {
			return array();
		}

		// If no agent_id provided, resolve active or default agent
		if ( ! $agent_id ) {
			$settings = Replyan_AI_Settings::get();
			$agent_id = ! empty( $settings['default_agent_id'] ) ? (int) $settings['default_agent_id'] : 0;
			if ( ! $agent_id ) {
				$agents_table = $wpdb->prefix . 'replyan_ai_agents';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$latest_agent = $wpdb->get_row( "SELECT id FROM {$agents_table} ORDER BY created_at DESC LIMIT 1", ARRAY_A );
				$agent_id     = $latest_agent ? (int) $latest_agent['id'] : 0;
			}
		}

		$forms = array();
		if ( $agent_id > 0 ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$forms = $wpdb->get_results( $wpdb->prepare( "
				SELECT f.id, f.name, f.slug, f.ai_instruction, f.description 
				FROM {$forms_table} f
				INNER JOIN {$agent_forms_table} af ON f.id = af.form_id
				WHERE af.agent_id = %d AND f.status = 'active'
			", $agent_id ) );
			// phpcs:enable
		} else {
			// Only fallback to all active forms if no agent exists at all on the site
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$forms = $wpdb->get_results( "
				SELECT id, name, slug, ai_instruction, description 
				FROM {$forms_table} 
				WHERE status = 'active'
			" );
			// phpcs:enable
		}

		$result = array();
		if ( ! empty( $forms ) ) {
			foreach ( $forms as $f ) {
				$instruction = ! empty( $f->ai_instruction ) ? $f->ai_instruction : $f->description;
				$result[]    = array(
					'id'          => ! empty( $f->slug ) ? $f->slug : (string) $f->id,
					'name'        => $f->name,
					'instruction' => ! empty( $instruction ) ? $instruction : 'Please fill out this form.',
				);
			}
		}

		return $result;
	}

	/**
	 * Builds a concise string representation of recent conversation history.
	 *
	 * @param array $history
	 * @return string
	 */
	public static function build_context_summary( array $history = array() ): string {
		if ( empty( $history ) ) {
			return '';
		}

		$recent_turns = array_slice( $history, -4 );
		$lines        = array();

		foreach ( $recent_turns as $turn ) {
			if ( ! empty( $turn['role'] ) && ! empty( $turn['content'] ) ) {
				$role    = 'user' === $turn['role'] ? 'User' : 'Assistant';
				$content = wp_strip_all_tags( $turn['content'] );
				$lines[] = "{$role}: {$content}";
			}
		}

		return implode( "\n", $lines );
	}
}
