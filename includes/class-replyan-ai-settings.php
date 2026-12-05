<?php
/**
 * Shared settings helpers for Chatbot AI.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Settings {
	public const OPTION_NAME = 'replyan_ai_settings';
	public const NONCE_ACTION = 'replyan_ai_chat';
	public const SETTINGS_GROUP = 'replyan_ai_settings_group';
	public const SETTINGS_PAGE = 'replyan-ai';

	/**
	 * Minimum cosine similarity for a vector match to enter the AI context. It matches
	 * the value the retrieval code was tuned to: with current embedding models, even
	 * relevant text rarely scores above 0.5.
	 */
	public const DEFAULT_SIMILARITY_THRESHOLD = 0.22;

	public static function defaults(): array {
		return array(
			'enabled'          => '1',
			'title'            => 'AI Assistant',
			'welcome_message'  => 'Hi! How can I help you today?',
			'placeholder'      => 'Type your question...',
			'api_key'                   => '',
			'api_key_enabled'           => '1',
			'anthropic_api_key'         => '',
			'anthropic_api_key_enabled' => '1',
			'gemini_api_key'            => '',
			'gemini_api_key_enabled'    => '1',
			'openrouter_api_key'        => '',
			'openrouter_api_key_enabled'=> '1',
			'model'                     => 'gpt-4o',
			'system_prompt'    => 'You are a helpful assistant for this website. Keep replies clear, friendly, and concise.',
			'temperature'      => '0.2',
			'max_tokens'       => '500',
			'position'         => 'bottom-right',
			'primary_color'    => '#2563eb',
			'enable_speech_bubble' => '1',
			'auto_open'          => '0',
			'auto_open_behavior' => 'once_per_session',
			'display_mode'     => 'floating',
			'settings_version' => '2',
			'default_agent_id' => 0,
			'embedding_provider' => '',
			'embedding_model'    => '',
			'similarity_threshold' => self::DEFAULT_SIMILARITY_THRESHOLD,
			'knowledge_sources'  => array( 'post', 'page' ),
			'index_permalinks'   => '1',
			'cpt_fields_config'  => array(),
			'enable_admin_sound' => '0',
			'admin_sound_file'   => '',
			'enable_user_sound'  => '0',
			'user_sound_file'    => '',
			'delete_data_on_uninstall' => '0',
		);
	}

	public static function get(): array {
		return wp_parse_args( get_option( self::OPTION_NAME, array() ), self::defaults() );
	}

	public static function activate(): void {
		if ( false === get_option( self::OPTION_NAME, false ) ) {
			add_option( self::OPTION_NAME, self::defaults() );
		}
	}

	public static function maybe_upgrade(): void {
		$settings = get_option( self::OPTION_NAME, false );

		if ( ! is_array( $settings ) || isset( $settings['settings_version'] ) ) {
			return;
		}

		if ( isset( $settings['temperature'] ) && '0.7' === (string) $settings['temperature'] ) {
			$settings['temperature'] = '0.2';
		}

		$settings['settings_version'] = '2';
		update_option( self::OPTION_NAME, $settings );
	}

	public static function allowed_models(): array {
		return array(
			'gpt-4o-mini'                 => __( 'GPT-4o mini', 'replyan-ai' ),
			'gpt-4o'                      => __( 'GPT-4o', 'replyan-ai' ),
			'gpt-4.1-mini'                => __( 'GPT-4.1 mini', 'replyan-ai' ),
			'gpt-4.1'                     => __( 'GPT-4.1', 'replyan-ai' ),
			'gpt-5'                       => __( 'GPT-5', 'replyan-ai' ),
			'gpt-5-mini'                  => __( 'GPT-5 mini', 'replyan-ai' ),
			'claude-opus-5-5'             => __( 'Claude Opus 5.5', 'replyan-ai' ),
			'claude-sonnet-5-5'           => __( 'Claude Sonnet 5.5', 'replyan-ai' ),
			'claude-haiku-5-5'            => __( 'Claude Haiku 5.5', 'replyan-ai' ),
			'gemini-2.0-flash'            => __( 'Gemini 2.0 Flash', 'replyan-ai' ),
			'gemini-2.5-flash'            => __( 'Gemini 2.5 Flash', 'replyan-ai' ),
			'gemini-2.5-pro'              => __( 'Gemini 2.5 Pro', 'replyan-ai' ),
		);
	}

	public static function sanitize( array $input ): array {
		$defaults = self::defaults();
		$current  = self::get();
		$output   = array();

		$output['enabled']      = isset( $input['enabled'] ) ? ( empty( $input['enabled'] ) ? '0' : '1' ) : ( $current['enabled'] ?? '1' );
		$output['enable_speech_bubble'] = isset( $input['enable_speech_bubble'] ) ? ( empty( $input['enable_speech_bubble'] ) ? '0' : '1' ) : ( $current['enable_speech_bubble'] ?? '1' );
		$output['auto_open']          = isset( $input['auto_open'] ) ? ( empty( $input['auto_open'] ) ? '0' : '1' ) : ( $current['auto_open'] ?? '0' );
		$output['auto_open_behavior'] = isset( $input['auto_open_behavior'] ) && in_array( $input['auto_open_behavior'], array( 'once_per_session', 'always' ), true )
			? $input['auto_open_behavior']
			: ( $current['auto_open_behavior'] ?? $defaults['auto_open_behavior'] );
		$output['display_mode'] = isset( $input['display_mode'] ) && in_array( $input['display_mode'], array( 'floating', 'shortcode' ), true )
			? $input['display_mode']
			: ( $current['display_mode'] ?? $defaults['display_mode'] );

		$output['title']           = isset( $input['title'] ) ? sanitize_text_field( $input['title'] ) : ( $current['title'] ?? $defaults['title'] );
		$output['welcome_message'] = isset( $input['welcome_message'] ) ? sanitize_textarea_field( $input['welcome_message'] ) : ( $current['welcome_message'] ?? $defaults['welcome_message'] );
		$output['placeholder']     = isset( $input['placeholder'] ) ? sanitize_text_field( $input['placeholder'] ) : ( $current['placeholder'] ?? $defaults['placeholder'] );
		$output['model']           = isset( $input['model'] ) ? self::sanitize_model( $input['model'] ) : ( $current['model'] ?? $defaults['model'] );
		$output['system_prompt']   = isset( $input['system_prompt'] ) ? sanitize_textarea_field( $input['system_prompt'] ) : ( $current['system_prompt'] ?? $defaults['system_prompt'] );

		$output['position'] = isset( $input['position'] ) && in_array( $input['position'], array( 'bottom-right', 'bottom-left' ), true )
			? $input['position']
			: ( $current['position'] ?? $defaults['position'] );

		$output['primary_color'] = isset( $input['primary_color'] )
			? ( sanitize_hex_color( $input['primary_color'] ) ?: ( $current['primary_color'] ?? $defaults['primary_color'] ) )
			: ( $current['primary_color'] ?? $defaults['primary_color'] );

		$output['temperature'] = isset( $input['temperature'] )
			? (string) min( 2, max( 0, (float) $input['temperature'] ) )
			: (string) ( $current['temperature'] ?? $defaults['temperature'] );

		$output['max_tokens'] = isset( $input['max_tokens'] )
			? (string) min( 4000, max( 50, absint( $input['max_tokens'] ) ) )
			: (string) ( $current['max_tokens'] ?? $defaults['max_tokens'] );

		$output['default_agent_id'] = isset( $input['default_agent_id'] )
			? absint( $input['default_agent_id'] )
			: absint( $current['default_agent_id'] ?? $defaults['default_agent_id'] );

		$output['knowledge_sources'] = isset( $input['knowledge_sources'] ) && is_array( $input['knowledge_sources'] )
			? array_values( array_map( 'sanitize_text_field', $input['knowledge_sources'] ) )
			: ( $current['knowledge_sources'] ?? $defaults['knowledge_sources'] );

		$output['index_permalinks'] = isset( $input['index_permalinks'] )
			? ( empty( $input['index_permalinks'] ) ? '0' : '1' )
			: ( $current['index_permalinks'] ?? '1' );

		if ( isset( $input['cpt_fields_config'] ) && is_array( $input['cpt_fields_config'] ) ) {
			$clean_cpt_config = array();
			foreach ( $input['cpt_fields_config'] as $cpt_key => $cpt_val ) {
				$clean_key = sanitize_key( $cpt_key );
				if ( ! empty( $clean_key ) && is_array( $cpt_val ) ) {
					$clean_cpt_config[ $clean_key ] = array(
						'include_content'   => ! empty( $cpt_val['include_content'] ),
						'include_permalink' => ! empty( $cpt_val['include_permalink'] ),
						'taxonomies'        => isset( $cpt_val['taxonomies'] ) && is_array( $cpt_val['taxonomies'] ) ? array_values( array_map( 'sanitize_text_field', $cpt_val['taxonomies'] ) ) : array(),
						'custom_fields'     => isset( $cpt_val['custom_fields'] ) && is_array( $cpt_val['custom_fields'] ) ? array_values( array_map( 'sanitize_text_field', $cpt_val['custom_fields'] ) ) : array(),
					);
				}
			}
			$output['cpt_fields_config'] = $clean_cpt_config;
		} else {
			$output['cpt_fields_config'] = $current['cpt_fields_config'] ?? array();
		}

		$output['embedding_provider'] = isset( $input['embedding_provider'] )
			? sanitize_text_field( $input['embedding_provider'] )
			: ( $current['embedding_provider'] ?? $defaults['embedding_provider'] );

		$output['embedding_model'] = isset( $input['embedding_model'] )
			? sanitize_text_field( $input['embedding_model'] )
			: ( $current['embedding_model'] ?? $defaults['embedding_model'] );

		$output['similarity_threshold'] = isset( $input['similarity_threshold'] )
			? (float) min( 0.99, max( 0.1, (float) $input['similarity_threshold'] ) )
			: (float) ( $current['similarity_threshold'] ?? $defaults['similarity_threshold'] );

		$output['delete_data_on_uninstall'] = isset( $input['delete_data_on_uninstall'] )
			? ( empty( $input['delete_data_on_uninstall'] ) ? '0' : '1' )
			: ( $current['delete_data_on_uninstall'] ?? '0' );

		$output['settings_version'] = '2';

		// Sound notification settings.
		$output['enable_admin_sound'] = isset( $input['enable_admin_sound'] )
			? ( empty( $input['enable_admin_sound'] ) ? '0' : '1' )
			: ( $current['enable_admin_sound'] ?? '0' );

		$output['admin_sound_file'] = isset( $input['admin_sound_file'] )
			? sanitize_file_name( $input['admin_sound_file'] )
			: ( $current['admin_sound_file'] ?? '' );

		$output['enable_user_sound'] = isset( $input['enable_user_sound'] )
			? ( empty( $input['enable_user_sound'] ) ? '0' : '1' )
			: ( $current['enable_user_sound'] ?? '0' );

		$output['user_sound_file'] = isset( $input['user_sound_file'] )
			? sanitize_file_name( $input['user_sound_file'] )
			: ( $current['user_sound_file'] ?? '' );

		// OpenAI Key Handling
		$new_api_key    = isset( $input['api_key'] ) ? sanitize_text_field( $input['api_key'] ) : '';
		$delete_api_key = ( '1' === ( $input['api_key_delete'] ?? '0' ) );

		if ( $delete_api_key ) {
			$output['api_key']         = '';
			$output['api_key_enabled'] = '0';
		} elseif ( '' !== $new_api_key ) {
			$output['api_key']         = $new_api_key;
			$output['api_key_enabled'] = '1';
		} else {
			$output['api_key']         = $current['api_key'] ?? '';
			$output['api_key_enabled'] = isset( $input['api_key_enabled'] )
				? ( empty( $input['api_key_enabled'] ) ? '0' : '1' )
				: ( $current['api_key_enabled'] ?? '1' );
		}

		// Anthropic Key Handling
		$new_anthropic_key    = isset( $input['anthropic_api_key'] ) ? sanitize_text_field( $input['anthropic_api_key'] ) : '';
		$delete_anthropic_key = ( '1' === ( $input['anthropic_api_key_delete'] ?? '0' ) );

		if ( $delete_anthropic_key ) {
			$output['anthropic_api_key']         = '';
			$output['anthropic_api_key_enabled'] = '0';
		} elseif ( '' !== $new_anthropic_key ) {
			$output['anthropic_api_key']         = $new_anthropic_key;
			$output['anthropic_api_key_enabled'] = '1';
		} else {
			$output['anthropic_api_key']         = $current['anthropic_api_key'] ?? '';
			$output['anthropic_api_key_enabled'] = isset( $input['anthropic_api_key_enabled'] )
				? ( empty( $input['anthropic_api_key_enabled'] ) ? '0' : '1' )
				: ( $current['anthropic_api_key_enabled'] ?? '1' );
		}

		// Gemini Key Handling
		$new_gemini_key    = isset( $input['gemini_api_key'] ) ? sanitize_text_field( $input['gemini_api_key'] ) : '';
		$delete_gemini_key = ( '1' === ( $input['gemini_api_key_delete'] ?? '0' ) );

		if ( $delete_gemini_key ) {
			$output['gemini_api_key']         = '';
			$output['gemini_api_key_enabled'] = '0';
		} elseif ( '' !== $new_gemini_key ) {
			$output['gemini_api_key']         = $new_gemini_key;
			$output['gemini_api_key_enabled'] = '1';
		} else {
			$output['gemini_api_key']         = $current['gemini_api_key'] ?? '';
			$output['gemini_api_key_enabled'] = isset( $input['gemini_api_key_enabled'] )
				? ( empty( $input['gemini_api_key_enabled'] ) ? '0' : '1' )
				: ( $current['gemini_api_key_enabled'] ?? '1' );
		}

		// OpenRouter Key Handling
		$new_openrouter_key    = isset( $input['openrouter_api_key'] ) ? sanitize_text_field( $input['openrouter_api_key'] ) : '';
		$delete_openrouter_key = ( '1' === ( $input['openrouter_api_key_delete'] ?? '0' ) );

		if ( $delete_openrouter_key ) {
			$output['openrouter_api_key']         = '';
			$output['openrouter_api_key_enabled'] = '0';
		} elseif ( '' !== $new_openrouter_key ) {
			$output['openrouter_api_key']         = $new_openrouter_key;
			$output['openrouter_api_key_enabled'] = '1';
		} else {
			$output['openrouter_api_key']         = $current['openrouter_api_key'] ?? '';
			$output['openrouter_api_key_enabled'] = isset( $input['openrouter_api_key_enabled'] )
				? ( empty( $input['openrouter_api_key_enabled'] ) ? '0' : '1' )
				: ( $current['openrouter_api_key_enabled'] ?? '1' );
		}

		return $output;
	}

	private static function sanitize_model( string $model ): string {
		$allowed_models = array_keys( self::allowed_models() );

		if ( in_array( $model, $allowed_models, true ) ) {
			return $model;
		}

		if ( strpos( $model, 'openrouter/' ) === 0 ) {
			return sanitize_text_field( $model );
		}

		return self::defaults()['model'];
	}
}
