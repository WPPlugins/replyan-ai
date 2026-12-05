<?php
/**
 * Anthropic implementation for Replyan AI.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Anthropic {

	/** Claude models the plugin offers. */
	public const MODEL_OPUS   = 'claude-opus-5-5';
	public const MODEL_SONNET = 'claude-sonnet-5-5';
	public const MODEL_HAIKU  = 'claude-haiku-5-5';

	/** Messages API version, sent in the anthropic-version header. */
	private const API_VERSION = '2023-06-01';

	/**
	 * Smallest max_tokens sent to Claude.
	 *
	 * Current Claude models can think before they answer, and thinking counts toward
	 * max_tokens. A small limit can end the response before any reply text is written.
	 */
	private const MIN_MAX_TOKENS = 4096;

	/** Valid values for output_config.effort. */
	private const EFFORT_LEVELS = array( 'low', 'medium', 'high', 'xhigh', 'max' );

	/**
	 * Models with server-side refusal fallback. Claude Haiku 5.5 has none, and a
	 * request that asks for it is not retried, so it is left out.
	 */
	private const FALLBACK_MODELS = array( self::MODEL_OPUS, self::MODEL_SONNET );
	private const FALLBACK_BETA   = 'server-side-fallback-2026-07-01';

	/**
	 * Send a chat request to the Anthropic API.
	 *
	 * @param array  $settings Plugin settings (API key, model, etc.). An optional
	 *                         'anthropic_effort' key overrides the default effort ('low').
	 * @param string $message  The user message
	 * @param array  $history  Chat history array
	 * @return array|\WP_Error The HTTP response
	 */
	public static function send_request( array $settings, string $message, array $history = array() ) {
		$anthropic_messages = array();

		// Anthropic strictly requires 'user' and 'assistant' roles, and they must alternate.
		// For MVP, we pass them directly, but we skip any 'system' roles in history.
		foreach ( $history as $msg ) {
			if ( isset( $msg['role'], $msg['content'] ) ) {
				$role = $msg['role'];
				if ( in_array( $role, array( 'user', 'assistant' ), true ) ) {
					$anthropic_messages[] = array(
						'role'    => $role,
						'content' => $msg['content'],
					);
				}
			}
		}

		$anthropic_messages[] = array(
			'role'    => 'user',
			'content' => $message,
		);

		// Combine adjacent messages with the same role to prevent API errors.
		$normalized_messages = array();
		foreach ( $anthropic_messages as $msg ) {
			$last_index = count( $normalized_messages ) - 1;
			if ( $last_index >= 0 && $normalized_messages[ $last_index ]['role'] === $msg['role'] ) {
				$normalized_messages[ $last_index ]['content'] .= "\n\n" . $msg['content'];
			} else {
				$normalized_messages[] = $msg;
			}
		}

		// If the first message is assistant, prepend a dummy user message, since Anthropic requires starting with user.
		if ( ! empty( $normalized_messages ) && 'assistant' === $normalized_messages[0]['role'] ) {
			array_unshift( $normalized_messages, array( 'role' => 'user', 'content' => '(Continued conversation)' ) );
		}

		// No temperature: Claude Opus 5.5 rejects it, and Sonnet 5.5 and Haiku 5.5 reject any non-default value.
		$body_args = array(
			'model'         => self::normalize_model( (string) $settings['model'] ),
			'system'        => $settings['system_prompt'],
			'messages'      => $normalized_messages,
			'max_tokens'    => max( self::MIN_MAX_TOKENS, absint( $settings['max_tokens'] ) ),
			'output_config' => array( 'effort' => self::effort( $settings ) ),
		);

		$api_key = ! empty( $settings['anthropic_api_key'] ) ? $settings['anthropic_api_key'] : $settings['api_key'];
		$timeout = isset( $settings['timeout'] ) ? absint( $settings['timeout'] ) : 60;

		return self::post( $api_key, $body_args, $timeout );
	}

	/**
	 * POST a request body to the Messages API.
	 *
	 * Adds the required headers. For models that support it, also asks the API to
	 * retry a request that a safety classifier declines on its recommended fallback model.
	 *
	 * @param string $api_key Anthropic API key.
	 * @param array  $body    Request body. 'model' must be set.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array|\WP_Error The HTTP response.
	 */
	public static function post( string $api_key, array $body, int $timeout = 60 ) {
		$headers = array(
			'x-api-key'         => $api_key,
			'anthropic-version' => self::API_VERSION,
			'Content-Type'      => 'application/json',
		);

		if ( in_array( $body['model'] ?? '', self::FALLBACK_MODELS, true ) ) {
			$headers['anthropic-beta'] = self::FALLBACK_BETA;
			$body['fallbacks']         = 'default';
		}

		return wp_remote_post(
			Replyan_AI_Endpoints::ANTHROPIC_MESSAGES,
			array(
				'timeout' => $timeout,
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);
	}

	/**
	 * Get the reply text from a decoded Messages API response.
	 *
	 * Joins every text block. Current models can put thinking blocks (and, after a
	 * fallback, a fallback block) before the answer, so the first block is not always text.
	 * Returns '' for a refusal, so a partly written reply is never shown.
	 *
	 * @param array $body Decoded response body.
	 * @return string
	 */
	public static function get_text( array $body ): string {
		if ( empty( $body['content'] ) || ! is_array( $body['content'] ) ) {
			return '';
		}

		if ( isset( $body['stop_reason'] ) && 'refusal' === $body['stop_reason'] ) {
			return '';
		}

		$parts = array();
		foreach ( $body['content'] as $block ) {
			if ( is_array( $block ) && isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
				$parts[] = (string) $block['text'];
			}
		}

		return implode( '', $parts );
	}

	/**
	 * Explain why a successful response has no reply text.
	 *
	 * @param array $body Decoded response body.
	 * @return string The message, or '' when there is nothing specific to report.
	 */
	public static function get_error( array $body ): string {
		$stop_reason = isset( $body['stop_reason'] ) ? (string) $body['stop_reason'] : '';

		if ( 'refusal' === $stop_reason ) {
			return __( 'Claude declined to answer this message.', 'replyan-ai' );
		}

		if ( 'max_tokens' === $stop_reason && '' === trim( self::get_text( $body ) ) ) {
			return __( 'Claude reached its token limit before writing a reply. Try raising Max Tokens for this agent.', 'replyan-ai' );
		}

		return '';
	}

	/**
	 * Map a retired or invalid Claude model ID to its current replacement.
	 *
	 * Every Claude 3.x model is retired, and the "claude-4-*" IDs that older plugin
	 * versions offered never existed. Each maps to the current model of the same tier.
	 * Any other ID is returned unchanged.
	 *
	 * @param string $model Model ID.
	 * @return string
	 */
	public static function normalize_model( string $model ): string {
		$model = trim( $model );

		if ( 0 !== strpos( $model, 'claude-3' ) && 0 !== strpos( $model, 'claude-4-' ) ) {
			return $model;
		}

		if ( false !== strpos( $model, 'opus' ) ) {
			return self::MODEL_OPUS;
		}

		if ( false !== strpos( $model, 'haiku' ) ) {
			return self::MODEL_HAIKU;
		}

		return self::MODEL_SONNET;
	}

	/**
	 * Move saved agents and the plugin-level model off retired Claude model IDs.
	 *
	 * Called once from Replyan_AI_Plugin::maybe_create_tables(). Requests also map
	 * old IDs at send time, so this mainly keeps the admin model picker accurate.
	 */
	public static function migrate_saved_models(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'replyan_ai_agents';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, model FROM {$table} WHERE model LIKE %s", $wpdb->esc_like( 'claude-' ) . '%' ), ARRAY_A );

		foreach ( (array) $rows as $row ) {
			$new_model = self::normalize_model( (string) $row['model'] );
			if ( $new_model !== $row['model'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $table, array( 'model' => $new_model ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
			}
		}

		$settings = get_option( Replyan_AI_Settings::OPTION_NAME, false );
		if ( is_array( $settings ) && isset( $settings['model'] ) ) {
			$new_model = self::normalize_model( (string) $settings['model'] );
			if ( $new_model !== $settings['model'] ) {
				$settings['model'] = $new_model;
				update_option( Replyan_AI_Settings::OPTION_NAME, $settings );
			}
		}
	}

	/**
	 * The effort level for a request: 'low' unless the settings ask for another valid level.
	 *
	 * @param array $settings Request settings.
	 * @return string
	 */
	private static function effort( array $settings ): string {
		$effort = isset( $settings['anthropic_effort'] ) ? (string) $settings['anthropic_effort'] : 'low';

		return in_array( $effort, self::EFFORT_LEVELS, true ) ? $effort : 'low';
	}
}
