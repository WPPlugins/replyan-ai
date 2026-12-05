<?php
/**
 * Form router: decides, before the reply is written, which of the agent's forms the
 * visitor's message asks for, or that none does.
 *
 * Picking a form is a separate, short AI call that only answers this one question.
 * The reply is then written knowing the answer: with only the chosen form, or with no
 * form at all. A single call that also has to follow the agent's persona and knowledge
 * base tends to stretch the nearest form to fit (a registration form for an
 * appointment, say) or to offer one where none exists.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Replyan_AI_Form_Router {

	/** How many earlier messages the router sees, for follow-ups such as "yes". */
	const HISTORY_MESSAGES = 4;

	/** Longest earlier message passed to the router, in characters. */
	const HISTORY_MESSAGE_CHARS = 400;

	/** Seconds to wait for the router before writing the reply without it. */
	const TIMEOUT = 10;

	/**
	 * Decides which of the agent's forms the message asks for.
	 *
	 * @param string $message  The visitor's message.
	 * @param array  $history  Earlier messages, oldest first, each with 'role' and 'content'.
	 * @param int    $agent_id The agent (0: the default agent).
	 * @return string|null The chosen form's ID (its slug), '' when no form fits, or null when
	 *                     the agent has no forms or no decision could be made.
	 */
	public static function decide( string $message, array $history, int $agent_id ): ?string {
		if ( '' === trim( $message ) || ! class_exists( 'Replyan_AI_SaaS_Decision' ) ) {
			return null;
		}

		$forms = Replyan_AI_SaaS_Decision::get_available_forms( $agent_id );
		if ( empty( $forms ) ) {
			return null;
		}

		$answer = self::ask( self::system_prompt( $forms ), self::user_prompt( $message, $history ), $agent_id );
		if ( null === $answer ) {
			return null;
		}

		return self::parse_answer( $answer, $forms );
	}

	/**
	 * Instructions for the router.
	 *
	 * @param array $forms The agent's forms, from Replyan_AI_SaaS_Decision::get_available_forms().
	 * @return string
	 */
	public static function system_prompt( array $forms ): string {
		$list = '';
		foreach ( array_values( $forms ) as $index => $form ) {
			$list .= ( $index + 1 ) . '. id: "' . $form['id'] . '" | name: ' . $form['name'] . ' | use when: ' . $form['instruction'] . "\n";
		}

		return "You are a classifier for a website's chat assistant. You never reply to the visitor. You decide whether the visitor's latest message asks for one of the website's forms.\n\n"
			. "Forms:\n" . $list . "\n"
			. "How to decide:\n"
			. "- Pick a form only when what the visitor wants clearly matches that form's name and \"use when\" description.\n"
			. "- Never stretch a form to cover a different request. A registration form is not an appointment or booking form. An appointment form is not a quotation, feedback, or registration form. A feedback form is not a complaint about an order unless its description says so.\n"
			. "- If the visitor wants something that none of the forms covers, the answer is none. Do not pick the closest form.\n"
			. "- Questions that only ask for information (prices, hours, location, availability, whether a service or branch exists), greetings, thanks, and small talk: none.\n"
			. "- If the assistant's last message offered a specific form and the visitor now agrees (for example \"yes\", \"sure\", \"ok\", \"sige\"), pick that form.\n"
			. "- The visitor may write in any language or mix languages, and may misspell words.\n\n"
			. "Answer with JSON only, no other text: {\"form_id\": \"<an id from the list, or none>\"}";
	}

	/**
	 * The conversation as the router sees it.
	 *
	 * @param string $message The visitor's message.
	 * @param array  $history Earlier messages, oldest first.
	 * @return string
	 */
	public static function user_prompt( string $message, array $history ): string {
		// Some callers include the current message as the last history entry.
		$last = end( $history );
		if ( is_array( $last ) && 'user' === ( $last['role'] ?? '' ) && trim( (string) ( $last['content'] ?? '' ) ) === trim( $message ) ) {
			array_pop( $history );
		}

		$lines = array();
		foreach ( array_slice( $history, -self::HISTORY_MESSAGES ) as $item ) {
			if ( ! is_array( $item ) || ! in_array( $item['role'] ?? '', array( 'user', 'assistant' ), true ) ) {
				continue;
			}
			$text = self::history_text( (string) ( $item['content'] ?? '' ) );
			if ( '' !== $text ) {
				$lines[] = ( 'user' === $item['role'] ? 'Visitor: ' : 'Assistant: ' ) . $text;
			}
		}

		$prompt = empty( $lines ) ? '' : "Recent conversation:\n" . implode( "\n", $lines ) . "\n\n";

		return $prompt . 'Latest visitor message: ' . trim( $message );
	}

	/**
	 * Reads the router's answer.
	 *
	 * @param string $answer The router's reply.
	 * @param array  $forms  The agent's forms.
	 * @return string|null The chosen form's ID, '' for none, or null if the answer can't be read.
	 */
	public static function parse_answer( string $answer, array $forms ): ?string {
		$choice = null;
		if ( preg_match( '/\{[^{}]*\}/s', $answer, $matches ) ) {
			$decoded = json_decode( $matches[0], true );
			if ( is_array( $decoded ) && array_key_exists( 'form_id', $decoded ) ) {
				$choice = is_scalar( $decoded['form_id'] ) ? trim( (string) $decoded['form_id'] ) : '';
			}
		} elseif ( preg_match( '/^\W*none\W*$/i', trim( $answer ) ) ) {
			$choice = 'none';
		}

		if ( null === $choice ) {
			return null;
		}

		if ( '' === $choice || 'none' === strtolower( $choice ) ) {
			return '';
		}

		$wanted = sanitize_title( $choice );
		foreach ( $forms as $form ) {
			if ( sanitize_title( (string) $form['id'] ) === $wanted ) {
				return (string) $form['id'];
			}
		}

		// A form the agent doesn't have: no form fits.
		return '';
	}

	/**
	 * Sends the router's question to the agent's AI model.
	 *
	 * @param string $system_prompt Instructions.
	 * @param string $user_prompt   The conversation.
	 * @param int    $agent_id      The agent whose model answers.
	 * @return string|null The reply text, or null on failure.
	 */
	private static function ask( string $system_prompt, string $user_prompt, int $agent_id ): ?string {
		if ( ! class_exists( 'Replyan_AI_Ajax' ) && defined( 'REPLYAN_AI_DIR' ) ) {
			require_once REPLYAN_AI_DIR . 'includes/class-replyan-ai-ajax.php';
		}
		if ( ! class_exists( 'Replyan_AI_Ajax' ) || ! class_exists( 'Replyan_AI_Settings' ) ) {
			return null;
		}

		$settings = Replyan_AI_Settings::get();

		// The agent's model, with only these instructions: no persona, knowledge base or actions.
		$settings['skip_agent_prompt']   = true;
		$settings['skip_prompt_filters'] = true;
		$settings['system_prompt']       = $system_prompt;
		$settings['temperature']         = 0;
		$settings['max_tokens']          = 1024; // A cap, not a cost: the answer is a few words, but reasoning models think first.
		$settings['anthropic_effort']    = 'low';
		$settings['timeout']             = self::TIMEOUT;

		$ajax     = new Replyan_AI_Ajax();
		$response = $ajax->send_to_provider( $settings, $user_prompt, array(), '', $agent_id );

		if ( is_wp_error( $response ) ) {
			self::log( 'request failed: ' . $response->get_error_message() );
			return null;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status > 299 || ! is_array( $body ) ) {
			self::log( 'AI service returned HTTP ' . $status );
			return null;
		}

		$text = '';
		if ( isset( $body['choices'][0]['message']['content'] ) ) {
			$text = (string) $body['choices'][0]['message']['content'];
		} elseif ( isset( $body['content'] ) && is_array( $body['content'] ) && class_exists( 'Replyan_AI_Anthropic' ) ) {
			$text = Replyan_AI_Anthropic::get_text( $body );
		} elseif ( isset( $body['candidates'][0]['content']['parts'][0]['text'] ) ) {
			$text = (string) $body['candidates'][0]['content']['parts'][0]['text'];
		}

		if ( '' === trim( $text ) ) {
			self::log( 'empty answer' );
			return null;
		}

		return $text;
	}

	/**
	 * An earlier message as plain text. A form card is shown as its text plus the form's name.
	 *
	 * @param string $content Stored message content.
	 * @return string
	 */
	private static function history_text( string $content ): string {
		$content = trim( $content );
		$decoded = ( '' !== $content && '{' === $content[0] ) ? json_decode( $content, true ) : null;

		if ( is_array( $decoded ) && isset( $decoded['action'] ) ) {
			$text = isset( $decoded['reply'] ) && is_string( $decoded['reply'] ) ? $decoded['reply'] : '';
			if ( 'show_form' === $decoded['action'] ) {
				$name  = $decoded['form_name'] ?? ( $decoded['form_id'] ?? '' );
				$text .= ' [Showed the form: ' . ( is_scalar( $name ) ? $name : '' ) . ']';
			}
			$content = $text;
		}

		$content = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $content ) ) );
		if ( mb_strlen( $content ) > self::HISTORY_MESSAGE_CHARS ) {
			$content = mb_substr( $content, 0, self::HISTORY_MESSAGE_CHARS ) . '...';
		}

		return $content;
	}

	/**
	 * Logs a router failure. The reply is then written as before, with all the agent's forms.
	 *
	 * @param string $message What went wrong.
	 */
	private static function log( string $message ): void {
		if ( class_exists( 'Replyan_AI_Logs' ) ) {
			Replyan_AI_Logs::log( 'Form router: ' . $message . '. Falling back to the full form list.' );
		}
	}
}
