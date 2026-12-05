<?php
/**
 * Meta Messenger Webhook Handler
 *
 * Receives forwarded Facebook Messenger events from the Replyan SaaS backend,
 * generates AI responses using configured agent settings, records conversations
 * in the database, and dispatches replies back to Meta via the Graph API.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_SaaS_Meta {

	private static $instance = null;

	public static function instance(): Replyan_AI_SaaS_Meta {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'add_query_vars' ) );
		add_action( 'parse_request', array( $this, 'check_webhook_request' ) );
		add_action( 'replyan_ai_admin_message_sent', array( $this, 'on_admin_send_message' ), 10, 2 );
	}

	public static function add_rewrite_rules(): void {
		add_rewrite_rule( '^replyan/v1/admin/meta/v1/webhook/?$', 'index.php?replyan_meta_webhook=1', 'top' );
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = 'replyan_meta_webhook';
		return $vars;
	}

	/**
	 * Early intercept to handle the webhook before WP_Query or template hierarchy runs.
	 *
	 * @param WP $wp Current WordPress environment object.
	 */
	public function check_webhook_request( $wp ): void {
		$is_webhook = false;

		if ( ! empty( $wp->query_vars['replyan_meta_webhook'] ) ) {
			$is_webhook = true;
		} else {
			// Fallback check on request URI in case rewrite rules have not been flushed yet
			$path = trim( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
			if ( preg_match( '#replyan/v1/admin/meta/v1/webhook$#i', $path ) ) {
				$is_webhook = true;
			}
		}

		if ( $is_webhook ) {
			$this->handle_webhook();
			exit;
		}
	}

	/**
	 * Process the incoming webhook request.
	 */
	public function handle_webhook(): void {
		// Health check / verification response for GET/HEAD
		if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'POST' ) {
			wp_send_json(
				array(
					'status'  => 'ok',
					'message' => 'Replyan Meta Webhook Endpoint Ready',
				),
				200
			);
			exit;
		}

		// Read raw input
		$raw_payload = file_get_contents( 'php://input' );
		if ( empty( $raw_payload ) ) {
			wp_send_json(
				array(
					'status'  => 'error',
					'message' => 'Empty request body',
				),
				400
			);
			exit;
		}

		$data = json_decode( $raw_payload, true );
		if ( ! is_array( $data ) ) {
			wp_send_json(
				array(
					'status'  => 'error',
					'message' => 'Invalid JSON payload',
				),
				400
			);
			exit;
		}

		// Extract fields from contract payload
		$event       = isset( $data['event'] ) && is_array( $data['event'] ) ? $data['event'] : array();
		$platform    = ! empty( $data['platform'] ) ? sanitize_text_field( $data['platform'] ) : 'facebook';
		$is_instagram = ( 'instagram' === $platform );
		$page_id     = sanitize_text_field( $data['page_id'] ?? ( $event['recipient']['id'] ?? '' ) );
		$page_token  = sanitize_text_field( $data['page_token'] ?? '' );
		$mid         = sanitize_text_field( $data['mid'] ?? ( $event['message']['mid'] ?? '' ) );
		$text        = sanitize_textarea_field( $data['text'] ?? ( $event['message']['text'] ?? '' ) );
		$sender_id   = sanitize_text_field( $data['sender_id'] ?? ( $event['sender']['id'] ?? '' ) );
		$sender_name = ! empty( $data['sender_name'] ) ? sanitize_text_field( $data['sender_name'] ) : '';
		if ( empty( $sender_name ) && ! empty( $data['first_name'] ) ) {
			$sender_name = sanitize_text_field( trim( $data['first_name'] . ' ' . ( $data['last_name'] ?? '' ) ) );
		}
		if ( empty( $sender_name ) && ! empty( $data['username'] ) ) {
			$sender_name = '@' . sanitize_text_field( $data['username'] );
		}
		$profile_pic = ! empty( $data['profile_pic'] ) ? esc_url_raw( $data['profile_pic'] ) : '';

		// Deduplication via Meta message ID (mid) using WP transients (1 hour TTL)
		if ( ! empty( $mid ) ) {
			$transient_key = 'rai_mid_' . substr( md5( $mid ), 0, 20 );
			if ( get_transient( $transient_key ) ) {
				wp_send_json(
					array(
						'status'  => 'ok',
						'message' => 'Duplicate message ignored',
					),
					200
				);
				exit;
			}
			set_transient( $transient_key, 1, HOUR_IN_SECONDS );
		}

		// If no text provided (e.g. read receipt, delivery, echo, or empty event)
		if ( '' === trim( $text ) ) {
			wp_send_json(
				array(
					'status'  => 'ok',
					'message' => 'Event received with no message text',
				),
				200
			);
			exit;
		}

		// Resolve AI agent for this Facebook Page
		global $wpdb;
		$agents_table = $wpdb->prefix . 'replyan_ai_agents';
		$agent        = null;

		if ( ! empty( $page_id ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$agent = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$agents_table} WHERE facebook_page_id = %s OR meta_instagram_id = %s LIMIT 1", $page_id, $page_id ),
				ARRAY_A
			);
		}

		if ( ! $agent ) {
			$settings         = Replyan_AI_Settings::get();
			$default_agent_id = (int) ( $settings['default_agent_id'] ?? 0 );
			if ( $default_agent_id > 0 ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$agent = $wpdb->get_row(
					$wpdb->prepare( "SELECT * FROM {$agents_table} WHERE id = %d", $default_agent_id ),
					ARRAY_A
				);
			}
		}

		if ( ! $agent ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$agent = $wpdb->get_row( "SELECT * FROM {$agents_table} ORDER BY created_at DESC LIMIT 1", ARRAY_A );
		}

		// Safeguard: Ignore messages sent by the bot/page itself to prevent self-reply loops
		$agent_fb_id = is_array( $agent ) ? ( $agent['facebook_page_id'] ?? '' ) : ( $agent->facebook_page_id ?? '' );
		$agent_ig_id = is_array( $agent ) ? ( $agent['meta_instagram_id'] ?? '' ) : ( $agent->meta_instagram_id ?? '' );

		if (
			! empty( $data['is_echo'] ) ||
			! empty( $event['message']['is_echo'] ) ||
			( ! empty( $sender_id ) && $sender_id === $page_id ) ||
			( ! empty( $agent_fb_id ) && $sender_id === $agent_fb_id ) ||
			( ! empty( $agent_ig_id ) && $sender_id === $agent_ig_id )
		) {
			wp_send_json(
				array(
					'status'  => 'ok',
					'message' => 'Echo or self-message ignored to prevent loops',
				),
				200
			);
			exit;
		}

		// Fallback to agent's stored page token if omitted in payload
		if ( empty( $page_token ) && ! empty( $agent['facebook_page_token'] ) ) {
			$page_token = $agent['facebook_page_token'];
		}

		// Generate session ID: ig_{page_id}_{sender_id} or fb_{page_id}_{sender_id}
		$prefix     = $is_instagram ? 'ig_' : 'fb_';
		$session_id = $prefix . $page_id . '_' . $sender_id;
		if ( strlen( $session_id ) > 64 ) {
			$session_id = $prefix . md5( $page_id . '_' . $sender_id );
		}

		$agent_id = $agent ? (int) $agent['id'] : 0;

		$page_name = ! empty( $data['page_name'] ) ? sanitize_text_field( $data['page_name'] ) : '';
		if ( empty( $page_name ) ) {
			if ( $is_instagram && ! empty( $agent['meta_instagram_username'] ) ) {
				$page_name = '@' . sanitize_text_field( $agent['meta_instagram_username'] );
			} elseif ( ! empty( $agent['facebook_page_name'] ) ) {
				$page_name = sanitize_text_field( $agent['facebook_page_name'] );
			}
		}
		if ( empty( $page_name ) ) {
			$page_name = $is_instagram ? 'Instagram Account' : 'Facebook Page';
		}

		$page_url = $is_instagram ? 'https://instagram.com/' : 'https://facebook.com/' . $page_id;
		if ( $is_instagram && ! empty( $agent['meta_instagram_username'] ) ) {
			$page_url = 'https://instagram.com/' . ltrim( $agent['meta_instagram_username'], '@' );
		}

		// Record session and incoming message
		$source = $is_instagram ? 'instagram' : 'facebook';
		Replyan_AI_DB::ensure_session(
			$session_id,
			$source,
			$page_name,
			$page_url,
			'',
			$agent_id,
			$sender_name,
			$profile_pic
		);
		Replyan_AI_DB::save_message( $session_id, 'user', $text );
		Replyan_AI_DB::increment_unread( $session_id, 'admin' );

		// Check if manual takeover mode is active for this session
		$session_obj    = Replyan_AI_DB::get_session_by_id( $session_id );
		$is_manual      = $session_obj && (int) $session_obj->is_manual_mode === 1;
		$is_intercepted = apply_filters( 'replyan_ai_intercept_message', $is_manual, $session_id );

		if ( $is_intercepted ) {
			wp_send_json(
				array(
					'status'  => 'ok',
					'message' => 'Manual mode active; message stored for admin takeover',
				),
				200
			);
			exit;
		}

		// Generate AI response
		$settings = Replyan_AI_Settings::get();
		$ajax     = new Replyan_AI_Ajax();

		// Fetch conversation history for context (up to 10 previous messages)
		$history     = array();
		$db_messages = Replyan_AI_DB::get_messages( $session_id );
		if ( ! empty( $db_messages ) ) {
			$prior_messages = array_slice( $db_messages, 0, -1 );
			$recent         = array_slice( $prior_messages, -10 );
			foreach ( $recent as $m ) {
				$history[] = array(
					'role'    => $m['role'],
					'content' => $m['content'],
				);
			}
		}

		// Query SaaS decision engine for real-time intent routing
		if ( class_exists( 'Replyan_AI_Intent_Engine' ) ) {
			$immediate_decision = Replyan_AI_Intent_Engine::instance()->route_decision( $text, $session_id, $agent_id, $history );
			if ( ! empty( $immediate_decision['reply'] ) ) {
				$reply = $immediate_decision['reply'];

				// Pre-delivery check for human takeover
				$session_obj    = Replyan_AI_DB::get_session_by_id( $session_id );
				$is_manual      = $session_obj && (int) $session_obj->is_manual_mode === 1;
				$is_intercepted = apply_filters( 'replyan_ai_intercept_message', $is_manual, $session_id );

				if ( $is_intercepted ) {
					wp_send_json( array( 'status' => 'ok', 'message' => 'Suppressed in-flight response due to human takeover' ), 200 );
					exit;
				}

				Replyan_AI_DB::save_message( $session_id, 'assistant', $reply );
				do_action( 'replyan_ai_after_response', $session_id );

				$this->send_meta_response( $sender_id, $page_id, $page_access_token, $channel, $reply, $session_id );

				wp_send_json( array( 'status' => 'ok' ), 200 );
				exit;
			}
		}

		$response = $ajax->send_to_provider( $settings, $text, $history, $session_id, $agent_id );

		if ( is_wp_error( $response ) ) {
			if ( class_exists( 'Replyan_AI_Logs' ) ) {
				Replyan_AI_Logs::log( 'Meta AI Provider Error: ' . $response->get_error_message() );
			}
			wp_send_json(
				array(
					'status' => 'ok',
					'error'  => $response->get_error_message(),
				),
				200
			);
			exit;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = json_decode( wp_remote_retrieve_body( $response ), true );

		$reply = '';
		if ( isset( $body['choices'][0]['message']['content'] ) ) {
			$reply = $body['choices'][0]['message']['content'];
		} elseif ( isset( $body['content'] ) && is_array( $body['content'] ) ) {
			$reply = Replyan_AI_Anthropic::get_text( $body );
		} elseif ( isset( $body['candidates'][0]['content']['parts'][0]['text'] ) ) {
			$reply = $body['candidates'][0]['content']['parts'][0]['text'];
		}

		if ( '' !== trim( $reply ) ) {
			$context = array(
				'settings' => $settings,
				'message'  => $text,
				'history'  => $history,
				'agent_id' => $agent_id,
			);
			$reply = apply_filters( 'replyan_ai_parse_response', $reply, $session_id, $context );

			// Parse action details for Meta Messenger (e.g. show_form)
			$meta_action     = self::parse_messenger_action( $reply, $session_id );
			$message_to_send = $meta_action['text'];

			// Pre-delivery check for human takeover before saving or dispatching to Meta Graph API
			$session_obj    = Replyan_AI_DB::get_session_by_id( $session_id );
			$is_manual      = $session_obj && (int) $session_obj->is_manual_mode === 1;
			$is_intercepted = apply_filters( 'replyan_ai_intercept_message', $is_manual, $session_id );

			if ( $is_intercepted ) {
				if ( class_exists( 'Replyan_AI_Logs' ) ) {
					Replyan_AI_Logs::log( 'Suppressed in-flight Meta AI response for session ' . $session_id . ' due to human takeover.' );
				}
				wp_send_json( array( 'status' => 'ok', 'message' => 'In-flight response suppressed due to human takeover' ), 200 );
				exit;
			}

			// Save AI response to DB (always saves clean, human-readable text)
			Replyan_AI_DB::save_message( $session_id, 'assistant', $message_to_send );
			do_action( 'replyan_ai_after_response', $session_id );

			// Dispatch to Meta Graph API
			if ( ! empty( $page_token ) && ! empty( $sender_id ) ) {
				$sent = false;

				// If action is show_form, attempt to send native Button Template if URL is HTTPS
				if ( 'show_form' === $meta_action['action'] && ! empty( $meta_action['form_link'] ) ) {
					$form_url  = $meta_action['form_link'];
					$is_https  = ( 0 === strpos( strtolower( $form_url ), 'https://' ) );
					$allow_btn = apply_filters( 'replyan_ai_meta_use_button_template', $is_https, $form_url, $session_id );

					if ( $allow_btn ) {
						$btn_title = __( '📅 Open Form', 'replyan-ai' );
						$title_len = function_exists( 'mb_strlen' ) ? mb_strlen( $btn_title ) : strlen( $btn_title );
						if ( $title_len > 20 ) {
							$btn_title = function_exists( 'mb_substr' ) ? mb_substr( $btn_title, 0, 20 ) : substr( $btn_title, 0, 20 );
						}

						$buttons = array(
							array(
								'type'                 => 'web_url',
								'url'                  => $form_url,
								'title'                => $btn_title,
								'webview_height_ratio' => 'tall',
							),
						);

						$sent = self::send_facebook_button_template( $sender_id, $meta_action['invitation'], $buttons, $page_token );
					}
				}

				// Fallback to text message with link if button template was not applicable or failed
				if ( ! $sent ) {
					self::send_facebook_message( $sender_id, $message_to_send, $page_token );
				}
			}
		}

		wp_send_json( array( 'status' => 'ok' ), 200 );
		exit;
	}

	/**
	 * Parses an AI or Intent Engine response to extract actions and formatted text for Messenger.
	 *
	 * @param string $reply      Raw response string.
	 * @param string $session_id Session identifier.
	 * @return array Parsed action details.
	 */
	public static function parse_messenger_action( string $reply, string $session_id ): array {
		$trimmed = trim( $reply );
		$result  = array(
			'text'       => $reply,
			'action'     => '',
			'form_id'    => '',
			'form_link'  => '',
			'invitation' => $reply,
		);

		if ( preg_match( '/\{.*"action"\s*:\s*"[^"]+".*\}/s', $trimmed, $matches ) ) {
			$data = json_decode( $matches[0], true );

			if ( json_last_error() === JSON_ERROR_NONE && isset( $data['action'] ) ) {
				$result['action'] = sanitize_key( $data['action'] );

				if ( 'show_form' === $result['action'] && ! empty( $data['form_id'] ) ) {
					$invitation = ! empty( $data['reply'] ) ? trim( $data['reply'] ) : __( 'Please fill out the form to proceed:', 'replyan-ai' );
					$form_slug  = sanitize_text_field( $data['form_id'] );

					$using_permalinks = (bool) get_option( 'permalink_structure' );
					if ( $using_permalinks ) {
						$form_link = untrailingslashit( home_url() ) . '/rai/' . rawurlencode( $form_slug ) . '/' . rawurlencode( $session_id );
					} else {
						$form_link = add_query_arg(
							array(
								'replyan_ai_form'    => $form_slug,
								'replyan_ai_session' => $session_id,
							),
							home_url( '/' )
						);
					}

					/**
					 * Filter the standalone form URL for Meta Messenger.
					 *
					 * @param string $form_link  Form URL.
					 * @param string $form_slug  Form slug/identifier.
					 * @param string $session_id Session identifier.
					 */
					$form_link = apply_filters( 'replyan_ai_form_standalone_url', $form_link, $form_slug, $session_id );

					$result['form_id']    = $form_slug;
					$result['form_link']  = $form_link;
					$result['invitation'] = $invitation;
					$result['text']       = $invitation . "\n\n👉 " . __( 'Please complete your form here:', 'replyan-ai' ) . "\n" . esc_url_raw( $form_link );
					return $result;
				}

				if ( ! empty( $data['reply'] ) ) {
					$result['text']       = $data['reply'];
					$result['invitation'] = $data['reply'];
					return $result;
				}
			}
		}

		return $result;
	}

	/**
	 * Formats message for Meta Messenger (backward compatible wrapper).
	 *
	 * When the AI triggers an action like "show_form", converts the JSON payload
	 * into a human-friendly message containing the clickable standalone form link.
	 *
	 * @param string $reply      Raw response from AI or Intent Engine.
	 * @param string $session_id Active session identifier.
	 * @return string Formatted text for Messenger.
	 */
	public static function format_message_for_messenger( string $reply, string $session_id ): string {
		$parsed = self::parse_messenger_action( $reply, $session_id );
		return $parsed['text'];
	}

	/**
	 * Send a native button template message to a recipient via Meta Graph API.
	 *
	 * @param string $recipient_id Page-Scoped ID (PSID) of the recipient.
	 * @param string $text         Text to accompany the buttons (max 640 characters).
	 * @param array  $buttons      Array of button structures (max 3 buttons).
	 * @param string $access_token Facebook Page access token.
	 * @return bool True if successfully sent, false otherwise.
	 */
	public static function send_facebook_button_template( string $recipient_id, string $text, array $buttons, string $access_token ): bool {
		if ( empty( $recipient_id ) || empty( $text ) || empty( $buttons ) || empty( $access_token ) ) {
			return false;
		}

		// Ensure text adheres to Meta's 640-character maximum for button templates
		$text_len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		if ( $text_len > 640 ) {
			$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 637 ) . '...' : substr( $text, 0, 637 ) . '...';
		}

		// Meta accepts a maximum of 3 buttons
		if ( count( $buttons ) > 3 ) {
			$buttons = array_slice( $buttons, 0, 3 );
		}

		$sanitized_buttons = array();
		foreach ( $buttons as $btn ) {
			if ( empty( $btn['type'] ) ) {
				continue;
			}

			$btn_type  = sanitize_key( $btn['type'] );
			$btn_title = ! empty( $btn['title'] ) ? sanitize_text_field( $btn['title'] ) : '';
			$title_len = function_exists( 'mb_strlen' ) ? mb_strlen( $btn_title ) : strlen( $btn_title );
			if ( $title_len > 20 ) {
				$btn_title = function_exists( 'mb_substr' ) ? mb_substr( $btn_title, 0, 20 ) : substr( $btn_title, 0, 20 );
			}

			if ( 'web_url' === $btn_type && ! empty( $btn['url'] ) ) {
				$sanitized_buttons[] = array(
					'type'                 => 'web_url',
					'url'                  => esc_url_raw( $btn['url'] ),
					'title'                => $btn_title,
					'webview_height_ratio' => ! empty( $btn['webview_height_ratio'] ) ? sanitize_key( $btn['webview_height_ratio'] ) : 'tall',
				);
			} elseif ( 'postback' === $btn_type && isset( $btn['payload'] ) ) {
				$sanitized_buttons[] = array(
					'type'    => 'postback',
					'title'   => $btn_title,
					'payload' => sanitize_text_field( $btn['payload'] ),
				);
			}
		}

		if ( empty( $sanitized_buttons ) ) {
			return false;
		}

		$payload = array(
			'recipient'      => array( 'id' => $recipient_id ),
			'messaging_type' => 'RESPONSE',
			'message'        => array(
				'attachment' => array(
					'type'    => 'template',
					'payload' => array(
						'template_type' => 'button',
						'text'          => $text,
						'buttons'       => $sanitized_buttons,
					),
				),
			),
		);

		$endpoint = 'https://graph.facebook.com/v21.0/me/messages?access_token=' . rawurlencode( $access_token );

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( class_exists( 'Replyan_AI_Logs' ) ) {
				Replyan_AI_Logs::log( 'Meta Button Template API Error: ' . $response->get_error_message() );
			}
			return false;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code > 299 ) {
			$resp_body = wp_remote_retrieve_body( $response );
			if ( class_exists( 'Replyan_AI_Logs' ) ) {
				Replyan_AI_Logs::log( 'Meta Button Template Error (' . $code . '): ' . $resp_body );
			}
			return false;
		}

		return true;
	}

	/**
	 * Send a message to a recipient via Meta Graph API.
	 *
	 * @param string $recipient_id Page-Scoped ID (PSID) of the recipient.
	 * @param string $text         Message content.
	 * @param string $access_token Facebook Page access token.
	 * @return bool True if successfully sent, false otherwise.
	 */
	public static function send_facebook_message( string $recipient_id, string $text, string $access_token ): bool {
		if ( empty( $recipient_id ) || empty( $text ) || empty( $access_token ) ) {
			return false;
		}

		// Split text into chunks if it exceeds Meta's 2000 character limit
		$chunks = array();
		$len    = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		if ( $len > 2000 ) {
			$chunks = str_split( $text, 2000 );
		} else {
			$chunks = array( $text );
		}

		$endpoint = 'https://graph.facebook.com/v21.0/me/messages?access_token=' . rawurlencode( $access_token );

		foreach ( $chunks as $chunk ) {
			$payload = array(
				'recipient'      => array( 'id' => $recipient_id ),
				'messaging_type' => 'RESPONSE',
				'message'        => array( 'text' => $chunk ),
			);

			$response = wp_remote_post(
				$endpoint,
				array(
					'timeout' => 15,
					'headers' => array(
						'Content-Type' => 'application/json',
					),
					'body'    => wp_json_encode( $payload ),
				)
			);

			if ( is_wp_error( $response ) ) {
				if ( class_exists( 'Replyan_AI_Logs' ) ) {
					Replyan_AI_Logs::log( 'Meta Graph API Error: ' . $response->get_error_message() );
				}
				return false;
			}

			$code = wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code > 299 ) {
				$resp_body = wp_remote_retrieve_body( $response );
				if ( class_exists( 'Replyan_AI_Logs' ) ) {
					Replyan_AI_Logs::log( 'Meta Graph API Error (' . $code . '): ' . $resp_body );
				}
				return false;
			}
		}

		return true;
	}

	/**
	 * When an admin replies manually from Live Chat, dispatch to Meta Messenger if the session is Facebook.
	 *
	 * @param string $session_id Session identifier.
	 * @param string $content    Message content.
	 */
	public function on_admin_send_message( string $session_id, string $content ): void {
		$session = Replyan_AI_DB::get_session_by_id( $session_id );
		if ( ! $session || ( 'facebook' !== $session->source && 'instagram' !== $session->source ) ) {
			return;
		}

		$sender_id = '';
		$page_id   = '';
		if ( 0 === strpos( $session_id, 'fb_' ) || 0 === strpos( $session_id, 'ig_' ) ) {
			$parts = explode( '_', substr( $session_id, 3 ) );
			if ( count( $parts ) >= 2 ) {
				$page_id   = $parts[0];
				$sender_id = $parts[1];
			}
		}

		if ( empty( $sender_id ) || empty( $page_id ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'replyan_ai_agents';
		$agent = null;

		if ( ! empty( $session->agent_id ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$agent = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $session->agent_id ),
				ARRAY_A
			);
		}

		if ( ! $agent ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$agent = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE facebook_page_id = %s OR meta_instagram_id = %s LIMIT 1", $page_id, $page_id ),
				ARRAY_A
			);
		}

		$token = $agent['facebook_page_token'] ?? '';
		if ( ! empty( $token ) ) {
			self::send_facebook_message( $sender_id, $content, $token );
		}
	}
}
