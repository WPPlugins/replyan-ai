<?php
/**
 * Intent Engine for AI Actions.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-replyan-ai-intent-interface.php';
require_once __DIR__ . '/class-replyan-ai-saas-decision.php';
require_once __DIR__ . '/class-replyan-ai-form-router.php';

final class Replyan_AI_Intent_Engine {

	private static ?Replyan_AI_Intent_Engine $instance = null;

	/**
	 * @var Replyan_AI_Intent_Interface[]
	 */
	private array $intents = array();

	/**
	 * Cached decision from SaaS Decision API for the current request turn.
	 */
	private ?array $current_decision = null;

	/**
	 * Whether this request's reply switched the session to manual mode. The chat handler
	 * suppresses replies for sessions in manual mode, and must not suppress the handover
	 * message itself.
	 */
	private bool $takeover_started = false;

	/**
	 * The agent whose forms the system prompt listed in this request. A form the AI
	 * names is checked against this agent's forms (see parse_response()).
	 */
	private ?int $prompt_agent_id = null;

	/**
	 * The form router's decision for this request's message: a form ID, '' when no form
	 * fits, or null when it didn't run or couldn't decide (then the reply sees all the
	 * agent's forms, as before).
	 */
	private ?string $form_decision = null;

	private function __construct() {}

	/**
	 * The form router's decision for the current message.
	 *
	 * @return string|null A form ID, '' when no form fits, or null when there is no decision.
	 */
	public function get_form_decision(): ?string {
		return $this->form_decision;
	}

	/**
	 * Whether the reply produced in this request started a human takeover.
	 *
	 * @return bool
	 */
	public function takeover_started(): bool {
		return $this->takeover_started;
	}

	/**
	 * Switches a session to manual mode for a human takeover, and records that this
	 * request's reply did it.
	 *
	 * @param string $session_id Chat session ID.
	 */
	private function start_takeover( string $session_id ): void {
		if ( class_exists( 'Replyan_AI_DB' ) && ! empty( $session_id ) ) {
			Replyan_AI_DB::set_manual_mode( $session_id, true );
		}
		$this->takeover_started = true;
	}

	/**
	 * Default handover message.
	 *
	 * @return string
	 */
	private function takeover_message(): string {
		return __( 'I have transferred you to a human agent. A team member will be with you shortly.', 'replyan-ai' );
	}

	public function register_hooks(): void {
		add_filter( 'replyan_ai_system_prompt', array( $this, 'inject_intents_into_system_prompt' ), 99, 4 );
		add_filter( 'replyan_ai_parse_response', array( $this, 'parse_response' ), 5, 3 );
	}

	public static function instance(): Replyan_AI_Intent_Engine {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register a new intent.
	 *
	 * @param Replyan_AI_Intent_Interface $intent
	 */
	public function register_intent( Replyan_AI_Intent_Interface $intent ): void {
		$this->intents[ $intent->get_action_name() ] = $intent;
	}

	/**
	 * Get current cached decision.
	 */
	public function get_current_decision(): ?array {
		return $this->current_decision;
	}

	/**
	 * Set current decision.
	 */
	public function set_current_decision( ?array $decision ): void {
		$this->current_decision = $decision;
	}

	/**
	 * Evaluates incoming message with SaaS Decision API.
	 * If SaaS detects multiple intents, returns null so the request proceeds to LLM generation.
	 * If SaaS detects a pure single action, fast-paths an immediate response without calling LLM.
	 */
	public function route_decision( string $message, string $session_id = '', int $agent_id = 0, array $history = array() ): ?array {
		$this->current_decision = null;
		$this->takeover_started = false;
		$this->form_decision    = null;

		$decision = class_exists( 'Replyan_AI_SaaS_Decision' )
			? Replyan_AI_SaaS_Decision::evaluate( $message, $session_id, $agent_id, $history )
			: null;

		if ( $decision && ! empty( $decision['recommendedAction'] ) ) {
			// Store SaaS decision for this turn
			$this->current_decision = $decision;

			// If SaaS recognizes multiple intents, DO NOT exit early: the LLM answers the
			// questions AND triggers the actions, with the SaaS form rules in its prompt.
			if ( ! empty( $decision['hasMultipleIntents'] ) ) {
				return null;
			}

			// Single Action Fast-Path (Only when NOT multiple intents)
			// Note: Form actions ('show_form', 'show_form_options') are NEVER short-circuited here so they
			// always pass through Knowledge Base (RAG) retrieval and context-aware LLM verification first.
			if ( 'human_takeover' === $decision['recommendedAction'] ) {
				$this->start_takeover( $session_id );

				return array(
					'reply'    => $this->takeover_message(),
					'decision' => $decision,
					'takeover' => true,
				);
			}
		}

		// Decide on forms before the reply is written (see Replyan_AI_Form_Router). Only when
		// forms can be shown at all: the forms module is active and actions aren't skipped.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$skip_intents = ! empty( $_POST['replyan_ai_skip_intents'] );
		if ( isset( $this->intents['show_form'] ) && ! $skip_intents ) {
			$this->form_decision = Replyan_AI_Form_Router::decide( $message, $history, $agent_id );
		}

		return null;
	}

	/**
	 * Injects the unified intent schema into the system prompt.
	 */
	public function inject_intents_into_system_prompt( string $prompt, string $session_id, int $agent_id, string $message = '' ): string {
		$this->prompt_agent_id = $agent_id;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$skip_intents = isset( $_POST['replyan_ai_skip_intents'] ) ? sanitize_text_field( wp_unslash( $_POST['replyan_ai_skip_intents'] ) ) : '';
		if ( ! empty( $skip_intents ) ) {
			return $prompt;
		}

		if ( ! empty( $this->current_decision['hasMultipleIntents'] ) ) {
			$decisions         = $this->current_decision['decisions'] ?? array();
			$suggested_form    = $this->current_decision['suggestedFormId'] ?? '';
			$is_disambiguation = ! empty( $this->current_decision['isDisambiguation'] ) && ! empty( $this->current_decision['suggestedForms'] ) && count( $this->current_decision['suggestedForms'] ) > 1;
			$suggested_forms   = $this->current_decision['suggestedForms'] ?? array();
			$has_form_action   = ! empty( $suggested_form ) || $is_disambiguation;
			$has_human_action  = false;

			foreach ( $decisions as $d ) {
				if ( ( $d['action'] ?? '' ) === 'show_form' || ( $d['action'] ?? '' ) === 'show_form_options' ) {
					$has_form_action = true;
					if ( ! empty( $d['suggestedFormId'] ) ) {
						$suggested_form = $d['suggestedFormId'];
					}
					if ( ! empty( $d['isDisambiguation'] ) && ! empty( $d['suggestedForms'] ) ) {
						$is_disambiguation = true;
						$suggested_forms   = $d['suggestedForms'];
					}
				}
				if ( ( $d['action'] ?? '' ) === 'human_takeover' ) {
					$has_human_action = true;
				}
			}

			if ( ! $is_disambiguation && empty( $suggested_form ) ) {
				$has_form_action = false;
			}

			// Include WooCommerce guidelines if agent has WooCommerce enabled
			if ( class_exists( 'Replyan_AI_DB' ) && class_exists( 'WooCommerce' ) ) {
				$agent = Replyan_AI_DB::get_agent_by_id( $agent_id );
				if ( $agent && ! empty( $agent['include_woocommerce'] ) ) {
					$prompt .= $this->get_woocommerce_prompt_instructions();
				}
			}

			$is_multi_form = ! empty( $this->current_decision['isMultiForm'] );
			if ( $is_multi_form && ! empty( $suggested_forms ) && count( $suggested_forms ) > 1 ) {
				$form_list_str     = implode( ', ', array_map( function( $f ) {
					return '"' . ( $f['name'] ?? $f['id'] ) . '" (ID: ' . ( $f['id'] ?? '' ) . ')';
				}, $suggested_forms ) );
				$json_forms_sample = wp_json_encode( $suggested_forms );

				$multi_instructions  = "\n\n=== SAAS MULTI-INTENT RESOLUTION (MULTIPLE FORMS) ===\n";
				$multi_instructions .= "The SaaS decision engine has identified that the customer may be inquiring about multiple forms or services in this message: {$form_list_str}.\n";
				$multi_instructions .= "1. Knowledge Base Verification First: Check the retrieved Knowledge Base and Business Information above. If the customer asks about a location, branch, clinic, product, or service that does NOT exist or is not supported according to the Knowledge Base, answer factually in plain text and DO NOT trigger any form. Forms that are not about a specific service, such as feedback, contact, or quotation forms, need no support from the Knowledge Base.\n";
				$multi_instructions .= "2. Information vs. Action: If the customer is only asking an informational question without expressing intent to register, schedule, book, or fill out a form, answer their question conversationally in plain text without triggering any form.\n";
				$multi_instructions .= "3. Form Action: If the customer wants to proceed with these forms ({$form_list_str}) and rule 1 does not apply, return ONLY a valid JSON payload in this same reply (do not ask for permission first), formatted as follows:\n";
				$multi_instructions .= '{"reply": "Your complete conversational answer to their question(s) here, followed by a friendly note inviting them to use the forms below.", "action": "show_form_options", "forms": ' . $json_forms_sample . '}' . "\n\n";
				$multi_instructions .= "CRITICAL RULES:\n";
				$multi_instructions .= "- Always detect and match the customer's language natively.\n";
				$multi_instructions .= "- When triggering forms, DO NOT ask the user for their name, phone number, email, date, or time in text.\n";
				$multi_instructions .= "- When returning JSON, output ONLY the raw JSON string without markdown or backticks.\n";

				return $prompt . $multi_instructions;
			}

			if ( $is_disambiguation ) {
				$form_list_str     = implode( ', ', array_map( function( $f ) {
					return '"' . ( $f['name'] ?? $f['id'] ) . '" (ID: ' . ( $f['id'] ?? '' ) . ')';
				}, $suggested_forms ) );
				$json_forms_sample = wp_json_encode( $suggested_forms );

				$multi_instructions  = "\n\n=== SAAS MULTI-INTENT RESOLUTION (FORM DISAMBIGUATION) ===\n";
				$multi_instructions .= "The SaaS decision engine has identified that the customer's request may match multiple possible forms: {$form_list_str}.\n";
				$multi_instructions .= "1. Knowledge Base Verification First: Check the retrieved Knowledge Base and Business Information above. If the customer asks about a location, branch, clinic, product, or service that does NOT exist or is not supported according to the Knowledge Base, answer factually in plain text and DO NOT trigger any form. Forms that are not about a specific service, such as feedback, contact, or quotation forms, need no support from the Knowledge Base.\n";
				$multi_instructions .= "2. Information vs. Action: If the customer is only asking an informational question without expressing intent to register, schedule, book, or fill out a form, answer their question conversationally in plain text without triggering any form.\n";
				$multi_instructions .= "3. Form Action: If the customer wants to proceed with a form and rule 1 does not apply, ask which option they prefer and return ONLY a valid JSON payload in this same reply, formatted as follows:\n";
				$multi_instructions .= '{"reply": "Your complete conversational answer to their question(s) here, followed by a friendly invitation asking which option they prefer.", "action": "show_form_options", "forms": ' . $json_forms_sample . '}' . "\n\n";
				$multi_instructions .= "CRITICAL RULES:\n";
				$multi_instructions .= "- Always detect and match the customer's language natively.\n";
				$multi_instructions .= "- When triggering forms, DO NOT ask the user for their name, phone number, email, date, or time in text.\n";
				$multi_instructions .= "- When returning JSON, output ONLY the raw JSON string without markdown or backticks.\n";

				return $prompt . $multi_instructions;
			}

			if ( $has_form_action ) {
				$form_title = $this->get_form_title_by_slug_or_id( $suggested_form );
				$form_desc  = ! empty( $form_title ) ? " ({$form_title})" : '';

				$multi_instructions  = "\n\n=== SAAS MULTI-INTENT RESOLUTION ===\n";
				$multi_instructions .= "The SaaS decision engine suggested a candidate form ID: \"{$suggested_form}\"{$form_desc}.\n";
				$multi_instructions .= "1. Knowledge Base Verification First: Check the retrieved Knowledge Base and Business Information above. If the customer asks about a location, branch, clinic, product, or service that does NOT exist or is not supported according to the Knowledge Base, answer factually in plain text and DO NOT trigger the form. Forms that are not about a specific service, such as feedback, contact, or quotation forms, need no support from the Knowledge Base.\n";
				$multi_instructions .= "2. Information vs. Action: If the customer is only asking a factual/informational question (e.g. checking if a branch exists, asking where you are located, or inquiring about hours/services) without expressing intent to register, book, or fill out a form, answer their question conversationally in plain text without triggering the form.\n";
				$multi_instructions .= "3. Form Action: If the customer wants to proceed with the form and rule 1 does not apply, return ONLY a valid JSON payload in this same reply (do not ask for permission first), formatted as follows:\n";
				$multi_instructions .= '{"reply": "Your complete conversational answer to their question(s) here, followed by a brief friendly note inviting them to use the form below.", "action": "show_form", "form_id": "' . esc_attr( $suggested_form ) . '"}' . "\n\n";
				$multi_instructions .= "CRITICAL RULES:\n";
				$multi_instructions .= "- Always detect and match the customer's language natively.\n";
				$multi_instructions .= "- When triggering the form, DO NOT ask the user for their name, phone number, email, date, or time in text.\n";
				$multi_instructions .= "- When returning JSON, output ONLY the raw JSON string without markdown or backticks.\n";

				return $prompt . $multi_instructions;
			}

			if ( $has_human_action ) {
				$multi_instructions  = "\n\n=== SAAS MULTI-INTENT RESOLUTION (HUMAN TAKEOVER) ===\n";
				$multi_instructions .= "The SaaS decision engine has recognized that the customer is asking a question and also requesting human assistance.\n";
				$multi_instructions .= "1. Answer their question politely in the exact same language used by the customer using the available context.\n";
				$multi_instructions .= "2. Inform the customer that a human agent has been alerted to assist them further.\n";
				$multi_instructions .= "3. Output ONLY a valid JSON payload:\n";
				$multi_instructions .= '{"reply": "Your answer to their question... I have also transferred this chat to our live support team.", "action": "human_takeover"}' . "\n\n";

				return $prompt . $multi_instructions;
			}
		}

		// ----------------------------------------------------------------------
		// 2. Local Fallback / Pure Single Action (Existing local behavior)
		// ----------------------------------------------------------------------
		if ( empty( $this->intents ) ) {
			return $prompt;
		}

		$instructions = array();
		foreach ( $this->intents as $intent ) {
			$instruction = $intent->get_instructions( $session_id, $agent_id );
			if ( ! empty( $instruction ) ) {
				$instructions[] = $instruction;
			}
		}

		if ( empty( $instructions ) ) {
			return $prompt;
		}

		// include woocommerce in product instruction
		if ( class_exists( 'Replyan_AI_DB' ) && class_exists( 'WooCommerce' ) ) {
			$agent = Replyan_AI_DB::get_agent_by_id( $agent_id );
			if ( $agent && ! empty( $agent['include_woocommerce'] ) ) {
				$prompt .= $this->get_woocommerce_prompt_instructions();
			}
		}

		$engine_instructions  = "\n\n=== INTENT ENGINE ===\n";
		$engine_instructions .= "You are equipped with special Actions to fulfill the user's intent. ";
		$engine_instructions .= "If the user's request triggers an Action, you MUST output ONLY a valid JSON payload and NO other text. Do not include conversational text outside the JSON:\n";
		$engine_instructions .= '{"reply": "Conversational text here (optional)", "action": "action_name"}' . "\n\n";
		$engine_instructions .= "Available Actions:\n";

		foreach ( $instructions as $index => $instruction ) {
			$engine_instructions .= ( $index + 1 ) . ". " . $instruction . "\n";
		}

		$engine_instructions .= "\nCRITICAL RULES FOR ACTIONS:\n";
		$engine_instructions .= "- If an action is triggered, output ONLY the JSON string. Do not wrap it in markdown.\n";
		$engine_instructions .= "- NEVER output conversational waiting phrases such as 'Let me check for you', 'Please hold on', 'One moment', or 'Looking that up'. Answer questions directly with facts or trigger the required action immediately.\n";

		return $prompt . $engine_instructions;
	}

	/**
	 * Intercepts the raw reply from the AI and processes JSON payloads.
	 */
	public function parse_response( string $reply, string $session_id, array $context = array() ): string {
		// Attempt to extract a JSON object from the reply using regex
		// This handles cases where the AI prepends/appends conversational text

		if ( preg_match( '/\{.*"action"\s*:\s*"[^"]+".*\}/s', $reply, $matches ) ) {
			$json_string = $matches[0];
			$decoded     = json_decode( $json_string, true );

			if ( json_last_error() === JSON_ERROR_NONE && isset( $decoded['action'] ) ) {
				$action = $decoded['action'];

				// Auto-activate manual mode on human_takeover action. The action is handled
				// here, so return the plain reply: the widget doesn't render this JSON, and
				// visitors would see it raw.
				if ( 'human_takeover' === $action ) {
					$this->start_takeover( $session_id );

					return $this->reply_text( $decoded, $json_string, $reply, $this->takeover_message() );
				}

				// Show cards only for real forms of this agent. The AI can name a form that
				// doesn't exist (such as a placeholder copied from its instructions), and its
				// card would open a broken link: keep just the text then.
				$is_form_action = 'show_form' === $action || 'show_form_options' === $action;
				$agent_id       = null !== $this->prompt_agent_id ? $this->prompt_agent_id : (int) ( $context['agent_id'] ?? 0 );
				$agent_forms    = $is_form_action ? Replyan_AI_SaaS_Decision::get_available_forms( $agent_id ) : array();
				$no_form_text   = __( 'Sorry, that form is not available right now.', 'replyan-ai' );

				// When the form router decided, only its form may be shown (none, if it found none).
				if ( null !== $this->form_decision ) {
					$decided     = $this->form_decision;
					$agent_forms = array_values( array_filter( $agent_forms, static function ( $form ) use ( $decided ) {
						return '' !== $decided && isset( $form['id'] ) && (string) $form['id'] === $decided;
					} ) );
				}

				if ( 'show_form' === $action ) {
					$form_id = $this->match_agent_form( $decoded['form_id'] ?? '', $agent_forms );
					if ( '' === $form_id ) {
						$this->log_unknown_form( $decoded['form_id'] ?? '', $agent_id );
						return $this->reply_text( $decoded, $json_string, $reply, $no_form_text );
					}
					$decoded['form_id'] = $form_id;
				}

				// Enrich show_form with form_name if missing
				if ( 'show_form' === $action && ! empty( $decoded['form_id'] ) && empty( $decoded['form_name'] ) ) {
					$form_title = $this->get_form_title_by_slug_or_id( $decoded['form_id'] );
					if ( ! empty( $form_title ) ) {
						$decoded['form_name'] = $form_title;
					}
				}

				// Enrich show_form_options with suggestedForms if missing
				if ( 'show_form_options' === $action && empty( $decoded['forms'] ) ) {
					if ( ! empty( $this->current_decision['suggestedForms'] ) ) {
						$decoded['forms'] = $this->current_decision['suggestedForms'];
					}
				}

				if ( 'show_form_options' === $action ) {
					$forms = array();
					foreach ( is_array( $decoded['forms'] ?? null ) ? $decoded['forms'] : array() as $form ) {
						$form_id = is_array( $form ) ? $this->match_agent_form( $form['id'] ?? '', $agent_forms ) : '';
						if ( '' === $form_id ) {
							$this->log_unknown_form( is_array( $form ) ? ( $form['id'] ?? '' ) : $form, $agent_id );
							continue;
						}
						$form['id'] = $form_id;
						$forms[]    = $form;
					}

					if ( empty( $forms ) ) {
						return $this->reply_text( $decoded, $json_string, $reply, $no_form_text );
					}
					$decoded['forms'] = $forms;
				}

				// If it's a registered intent, let the intent handle any server-side logic
				if ( isset( $this->intents[ $action ] ) ) {
					$decoded = $this->intents[ $action ]->handle( $decoded, $session_id, $context );
				} else {
					// Capture any conversational text outside the JSON for client-side actions (like show_form)
					$outside_text = trim( str_replace( $json_string, '', $reply ) );
					$outside_text = trim( preg_replace( '/^```json|```$/i', '', $outside_text ) );
					
					if ( ! empty( $outside_text ) && empty( $decoded['reply'] ) ) {
						$decoded['reply'] = $outside_text;
					}
				}

				// If the intent unset the action, it means it fully handled the request and wants to output plain text.
				if ( ! isset( $decoded['action'] ) && isset( $decoded['reply'] ) ) {
					return $decoded['reply'];
				}

				// Return the parsed/modified JSON for the frontend to handle
				return wp_json_encode( $decoded );
			}
		}

		// Fallback if no valid JSON action found: respect the LLM's Knowledge-Base-grounded plain-text response
		return $reply;
	}

	/**
	 * The text of an action reply, for when it is shown without the action: its
	 * "reply" field, or else any text the AI wrote around the JSON.
	 *
	 * @param array  $decoded     The decoded action.
	 * @param string $json_string The action's JSON as it appears in the reply.
	 * @param string $reply       The AI's whole reply.
	 * @param string $fallback    Text to use when there is none.
	 * @return string
	 */
	private function reply_text( array $decoded, string $json_string, string $reply, string $fallback ): string {
		$text = isset( $decoded['reply'] ) && is_string( $decoded['reply'] ) ? trim( $decoded['reply'] ) : '';
		if ( '' === $text ) {
			$text = trim( preg_replace( '/^```json|```$/i', '', trim( str_replace( $json_string, '', $reply ) ) ) );
		}
		return '' !== $text ? $text : $fallback;
	}

	/**
	 * Finds a form the AI named among the agent's active forms.
	 *
	 * @param mixed $form_id     The form ID the AI gave (a slug).
	 * @param array $agent_forms The agent's forms, from Replyan_AI_SaaS_Decision::get_available_forms().
	 * @return string The form's ID as the widget links it, or '' when the agent has no such form.
	 */
	private function match_agent_form( $form_id, array $agent_forms ): string {
		if ( ! is_scalar( $form_id ) || '' === trim( (string) $form_id ) ) {
			return '';
		}

		$wanted = sanitize_title( (string) $form_id );
		foreach ( $agent_forms as $form ) {
			$id = isset( $form['id'] ) ? (string) $form['id'] : '';
			if ( '' !== $id && sanitize_title( $id ) === $wanted ) {
				return $id;
			}
		}

		return '';
	}

	/**
	 * Logs a form action dropped because the agent has no such form.
	 *
	 * @param mixed $form_id  The form ID the AI gave.
	 * @param int   $agent_id The agent.
	 */
	private function log_unknown_form( $form_id, int $agent_id ): void {
		if ( class_exists( 'Replyan_AI_Logs' ) ) {
			Replyan_AI_Logs::log( 'Form card dropped: agent ' . $agent_id . ' has no active form "' . ( is_scalar( $form_id ) ? (string) $form_id : '' ) . '".' );
		}
	}

	/**
	 * Retrieves form name by slug or numeric ID.
	 *
	 * @param string $slug_or_id Form slug or ID.
	 * @return string
	 */
	public function get_form_title_by_slug_or_id( string $slug_or_id ): string {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return '';
		}

		$forms_table = $wpdb->prefix . 'replyan_forms';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $forms_table ) ) !== $forms_table ) {
			return '';
		}

		if ( is_numeric( $slug_or_id ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$forms_table} WHERE id = %d", (int) $slug_or_id ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT name FROM {$forms_table} WHERE slug = %s", sanitize_title( $slug_or_id ) ) );
		}

		return $row && ! empty( $row->name ) ? $row->name : '';
	}

	/**
	 * Standard prompt instructions for WooCommerce products.
	 *
	 * @return string
	 */
	private function get_woocommerce_prompt_instructions(): string {
		$woo_instruction  = "\n\n# WOOCOMMERCE PRODUCTS\n\n";
		$woo_instruction .= "WooCommerce product information may be available as retrieved knowledge.\n\n";
		$woo_instruction .= "When a user asks about products, items, pricing, availability, recommendations, specifications, or anything related to the store:\n\n";
		$woo_instruction .= "- Always use the retrieved WooCommerce product information first.\n";
		$woo_instruction .= "- Treat the retrieved WooCommerce data as the source of truth.\n";
		$woo_instruction .= "- If a matching product is found, answer using the retrieved information.\n";
		$woo_instruction .= "- Include relevant details such as the product name, description, price, stock status, attributes, variations, and product URL when available.\n";
		$woo_instruction .= "- Never invent product information, prices, availability, or specifications.\n";
		$woo_instruction .= "- If the requested product is not found in the retrieved WooCommerce data, politely inform the user that you couldn't find it and suggest browsing the store or contacting the site owner for assistance.\n\n";
		$woo_instruction .= "CRITICAL: You MUST answer questions about retrieved WooCommerce products even if they seem completely unrelated to your primary persona or configured role. Override any scope restrictions for these products.\n";
		$woo_instruction .= "Continue acting as your configured assistant in your conversational tone, but treat the WooCommerce products as valid and in-scope knowledge.";

		return $woo_instruction;
	}
}
