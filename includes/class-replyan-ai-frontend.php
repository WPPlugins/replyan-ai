<?php
/**
 * Frontend widget rendering and assets.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Frontend {
	public function register_hooks(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_footer', array( $this, 'render_floating_chat' ) );
		add_shortcode( 'replyan_ai', array( $this, 'render_shortcode' ) );
		add_action( 'wp_ajax_replyan_ai_refresh_nonces', array( $this, 'ajax_refresh_nonces' ) );
		add_action( 'wp_ajax_nopriv_replyan_ai_refresh_nonces', array( $this, 'ajax_refresh_nonces' ) );
	}

	/**
	 * Fresh nonces for the widget.
	 *
	 * The nonces are written into the page. A full-page cache can serve that HTML after
	 * they expire (12-24 hours), and every chat request then fails with 403. The widget
	 * calls this when a request is refused, then retries once.
	 *
	 * This uses admin-ajax, not REST: admin-ajax identifies a logged-in visitor from
	 * their cookies alone, so the nonces are valid for that user. A REST request without
	 * a valid nonce would run as a logged-out visitor. Page caches don't cache admin-ajax,
	 * and admin-ajax.php already sends no-cache headers.
	 */
	public function ajax_refresh_nonces(): void {
		nocache_headers();
		wp_send_json_success(
			array(
				'nonce'     => wp_create_nonce( Replyan_AI_Settings::NONCE_ACTION ),
				'restNonce' => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	public function enqueue_assets(): void {
		$settings = Replyan_AI_Settings::get();

		if ( '1' !== $settings['enabled'] ) {
			return;
		}

		$agents           = Replyan_AI_DB::get_agents();
		$default_agent_id = (int) ( $settings['default_agent_id'] ?? 0 );
		$default_agent    = null;

		foreach ( $agents as $a ) {
			if ( (int) $a['id'] === $default_agent_id ) {
				$default_agent = $a;
				break;
			}
		}
		if ( ! $default_agent && ! empty( $agents ) ) {
			$default_agent = $agents[0];
		}

		$agent_avatar    = ! empty( $default_agent['avatar'] ) ? $default_agent['avatar'] : '';
		$theme_color     = ! empty( $default_agent['theme_color'] ) ? $default_agent['theme_color'] : ( $settings['primary_color'] ?? '#2563eb' );
		$chat_title      = ! empty( $default_agent['chat_title'] ) ? $default_agent['chat_title'] : ( ! empty( $default_agent['agent_name'] ) ? $default_agent['agent_name'] : ( $settings['title'] ?? 'AI Assistant' ) );
		$welcome_message = ! empty( $default_agent['welcome_message'] ) ? $default_agent['welcome_message'] : ( $settings['welcome_message'] ?? "Hi there \u{1F44B}\nHow can we help you?" );
		$placeholder     = ! empty( $default_agent['placeholder'] ) ? $default_agent['placeholder'] : ( $settings['placeholder'] ?? 'Type your question...' );
		$hero_bg_image   = ! empty( $default_agent['hero_bg_image'] ) ? $default_agent['hero_bg_image'] : '';

		Replyan_AI_Assets::enqueue( 'replyan-ai-frontend', 'src/frontend/main.jsx' );

		wp_localize_script(
			'replyan-ai-frontend',
			'replyan_ai_frontend',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'homeUrl'         => home_url(),
				'wcAjaxUrl'       => class_exists( 'WooCommerce' ) && class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( '%%endpoint%%' ) : home_url( '/?wc-ajax=%%endpoint%%' ),
				'restUrl'         => esc_url_raw( rest_url( 'replyan/v1/' ) ),
				'restNonce'       => wp_create_nonce( 'wp_rest' ),
				'nonce'           => wp_create_nonce( Replyan_AI_Settings::NONCE_ACTION ),
				'title'           => $chat_title,
				'welcomeMessage'  => $welcome_message,
				'placeholder'     => $placeholder,
				'primaryColor'    => $settings['primary_color'],
				'themeColor'      => $theme_color,
				'agentAvatar'     => $agent_avatar,
				'heroBgImage'     => $hero_bg_image,
				'socialLinks'     => ! empty( $default_agent['social_links'] ) ? $default_agent['social_links'] : '',
				'enableChatHistory' => ! empty( $default_agent ) ? (bool) ( $default_agent['enable_chat_history'] ?? 1 ) : true,
				'chatHistoryLimit'  => ! empty( $default_agent ) ? (int) ( $default_agent['chat_history_limit'] ?? 30 ) : 30,
				'smartDelay'        => ! empty( $default_agent ) ? (int) ( $default_agent['smart_delay'] ?? 0 ) : 0,
				'enableSpeechBubble' => '0' !== ( $settings['enable_speech_bubble'] ?? '1' ),
				'autoOpen'         => '1' === $settings['auto_open'],
				'autoOpenBehavior' => $settings['auto_open_behavior'] ?? 'once_per_session',
				'enableUserSound' => '1' === $settings['enable_user_sound'],
				'userSoundFile'   => $settings['user_sound_file'],
				'pluginUrl'       => REPLYAN_AI_URL,
				'is_pro'          => Replyan_AI_License::isPro(),
				'i18n'            => array(
					'open'       => __( 'Open chat', 'replyan-ai' ),
					'close'      => __( 'Close chat', 'replyan-ai' ),
					'send'       => __( 'Send', 'replyan-ai' ),
					'thinking'   => __( 'Thinking...', 'replyan-ai' ),
					'error'      => __( 'Sorry, I could not send that message. Please try again.', 'replyan-ai' ),
					'emptyInput' => __( 'Please type a message first.', 'replyan-ai' ),
				),
			)
		);
	}

	public function render_floating_chat(): void {
		$settings = Replyan_AI_Settings::get();

		if ( '1' !== $settings['enabled'] ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $this->get_chat_markup( 'replyan-ai-floating replyan-ai-' . esc_attr( $settings['position'] ) );
	}

	public function render_shortcode( $atts ): string {
		$settings = Replyan_AI_Settings::get();

		if ( '1' !== $settings['enabled'] ) {
			return '';
		}

		$atts = shortcode_atts( array(
			'agent' => '',
		), $atts );

		return $this->get_chat_markup( 'replyan-ai-inline', $atts['agent'] );
	}

	private function get_chat_markup( string $classes, string $agent_id = '' ): string {
		$settings = Replyan_AI_Settings::get();

		$agents           = Replyan_AI_DB::get_agents();
		$default_agent_id = (int) ( $settings['default_agent_id'] ?? 0 );
		$active_agent     = null;

		if ( ! empty( $agent_id ) ) {
			foreach ( $agents as $a ) {
				if ( (int) $a['id'] === (int) $agent_id ) {
					$active_agent = $a;
					break;
				}
			}
		}

		if ( ! $active_agent ) {
			foreach ( $agents as $a ) {
				if ( (int) $a['id'] === $default_agent_id ) {
					$active_agent = $a;
					break;
				}
			}
		}

		if ( ! $active_agent && ! empty( $agents ) ) {
			$active_agent = $agents[0];
		}

		$agent_avatar    = ! empty( $active_agent['avatar'] ) ? $active_agent['avatar'] : '';
		$theme_color     = ! empty( $active_agent['theme_color'] ) ? $active_agent['theme_color'] : ( $settings['primary_color'] ?? '#2563eb' );
		$social_links    = ! empty( $active_agent['social_links'] ) ? $active_agent['social_links'] : '';
		$chat_title      = ! empty( $active_agent['chat_title'] ) ? $active_agent['chat_title'] : ( ! empty( $active_agent['agent_name'] ) ? $active_agent['agent_name'] : ( $settings['title'] ?? 'AI Assistant' ) );
		$welcome_message = ! empty( $active_agent['welcome_message'] ) ? $active_agent['welcome_message'] : ( $settings['welcome_message'] ?? "Hi there \u{1F44B}\nHow can we help you?" );
		$placeholder     = ! empty( $active_agent['placeholder'] ) ? $active_agent['placeholder'] : ( $settings['placeholder'] ?? 'Type your question...' );
		$hero_bg_image   = ! empty( $active_agent['hero_bg_image'] ) ? $active_agent['hero_bg_image'] : '';
		$enable_chat_history = ! empty( $active_agent ) ? (int) ( $active_agent['enable_chat_history'] ?? 1 ) : 1;
		$chat_history_limit  = ! empty( $active_agent ) ? (int) ( $active_agent['chat_history_limit'] ?? 30 ) : 30;
		$smart_delay         = ! empty( $active_agent ) ? (int) ( $active_agent['smart_delay'] ?? 0 ) : 0;

		ob_start();
		$display_mode = false !== strpos( $classes, 'replyan-ai-inline' ) ? 'inline' : 'floating';
		?>
		<div
			class="replyan-ai-root <?php echo esc_attr( $classes ); ?>"
			style="--replyan-ai-primary: <?php echo esc_attr( $theme_color ); ?>;"
			data-mode="<?php echo esc_attr( $display_mode ); ?>"
			data-position="<?php echo esc_attr( $settings['position'] ); ?>"
			data-title="<?php echo esc_attr( $chat_title ); ?>"
			data-welcome-message="<?php echo esc_attr( $welcome_message ); ?>"
			data-placeholder="<?php echo esc_attr( $placeholder ); ?>"
			data-agent="<?php echo esc_attr( ! empty( $active_agent['id'] ) ? $active_agent['id'] : $agent_id ); ?>"
			data-avatar="<?php echo esc_attr( $agent_avatar ); ?>"
			data-hero-bg="<?php echo esc_url( $hero_bg_image ); ?>"
			data-theme-color="<?php echo esc_attr( $theme_color ); ?>"
			data-social-links="<?php echo esc_attr( $social_links ); ?>"
			data-enable-speech-bubble="<?php echo esc_attr( $settings['enable_speech_bubble'] ?? '1' ); ?>"
			data-enable-chat-history="<?php echo esc_attr( $enable_chat_history ); ?>"
			data-chat-history-limit="<?php echo esc_attr( $chat_history_limit ); ?>"
			data-smart-delay="<?php echo esc_attr( $smart_delay ); ?>"
		></div>
		<?php
		return (string) ob_get_clean();
	}
}
