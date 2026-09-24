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

	private function __construct() {}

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

		if ( ! class_exists( 'Replyan_AI_SaaS_Decision' ) ) {
			return null;
		}

		$decision = Replyan_AI_SaaS_Decision::evaluate( $message, $session_id, $agent_id, $history );

		if ( ! $decision || empty( $decision['recommendedAction'] ) ) {
			return null;
		}

		// Store SaaS decision for this turn
		$this->current_decision = $decision;

		// If SaaS recognizes multiple intents, DO NOT exit early.
		// Return null to proceed to LLM generation so user questions are answered AND actions are triggered.
		if ( ! empty( $decision['hasMultipleIntents'] ) ) {
			return null;
		}

		// Single Action Fast-Path (Only when NOT multiple intents)
		$action = $decision['recommendedAction'];

		// Single Action Fast-Path: Show Form Options (Disambiguation or Multiple Forms)
		if ( 'show_form_options' === $action || ( ( ! empty( $decision['isDisambiguation'] ) || ! empty( $decision['isMultiForm'] ) ) && ! empty( $decision['suggestedForms'] ) && count( $decision['suggestedForms'] ) > 1 ) ) {
			$suggested_forms = $decision['suggestedForms'] ?? array();
			$is_multi_form   = ! empty( $decision['isMultiForm'] );
			$reply_text      = $is_multi_form
				? __( 'Please find the forms below so we can assist you with your requests:', 'replyan-ai' )
				: __( 'We have a few options available. Which one would you like to choose?', 'replyan-ai' );

			$reply_payload   = array(
				'reply'  => $reply_text,
				'action' => 'show_form_options',
				'forms'  => $suggested_forms,
			);

			return array(
				'reply'    => wp_json_encode( $reply_payload ),
				'decision' => $decision,
			);
		}

		// Single Action: Show Form
		if ( 'show_form' === $action && ! empty( $decision['suggestedFormId'] ) ) {
			$form_id = $decision['suggestedFormId'];

			$reply_payload = array(
				'reply'   => __( 'Please fill out the form below so we can assist you:', 'replyan-ai' ),
				'action'  => 'show_form',
				'form_id' => $form_id,
			);

			$form_title = $this->get_form_title_by_slug_or_id( $form_id );
			if ( ! empty( $form_title ) ) {
				$reply_payload['form_name'] = $form_title;
			}

			// Check if a registered intent handler wants to process it
			if ( isset( $this->intents['show_form'] ) ) {
				$reply_payload = $this->intents['show_form']->handle( $reply_payload, $session_id, array( 'decision' => $decision ) );
			}

			return array(
				'reply'    => wp_json_encode( $reply_payload ),
				'decision' => $decision,
			);
		}

		// Single Action: Human Takeover
		if ( 'human_takeover' === $action ) {
			if ( class_exists( 'Replyan_AI_DB' ) && ! empty( $session_id ) ) {
				Replyan_AI_DB::set_manual_mode( $session_id, true );
			}

			return array(
				'reply'    => __( 'I have transferred you to a human agent. A team member will be with you shortly.', 'replyan-ai' ),
				'decision' => $decision,
			);
		}

		return null;
	}

	/**
	 * Injects the unified intent schema into the system prompt.
	 */
	public function inject_intents_into_system_prompt( string $prompt, string $session_id, int $agent_id, string $message = '' ): string {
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

			// Fallback: If form action requested but form ID was empty, use first active form
			if ( $has_form_action && ! $is_disambiguation && empty( $suggested_form ) && class_exists( 'Replyan_AI_SaaS_Decision' ) ) {
				$available_forms = Replyan_AI_SaaS_Decision::get_available_forms( $agent_id );
				if ( ! empty( $available_forms[0]['id'] ) ) {
					$suggested_form = $available_forms[0]['id'];
				}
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
				$multi_instructions .= "The SaaS decision engine has identified that the customer is requesting multiple forms or services in this message: {$form_list_str}.\n";
				$multi_instructions .= "1. Information Request: Answer the customer's question(s) regarding products, inventory, prices, policies, or FAQs thoroughly in the exact same language used by the customer using the verified context above.\n";
				$multi_instructions .= "2. Required Action: Provide interactive buttons for each of their requested forms: {$form_list_str}.\n\n";
				$multi_instructions .= "CRITICAL OVERRIDES:\n";
				$multi_instructions .= "- Always detect and match the customer's language natively. Never force or restrict responses to any specific language.\n";
				$multi_instructions .= "- DO NOT ask the user for their name, phone number, email, date, or time in text. Interactive buttons will be displayed for each form option.\n";
				$multi_instructions .= "- Override any persona instructions that tell you to ask for client contact or appointment details in text.\n\n";
				$multi_instructions .= "MANDATORY OUTPUT FORMAT:\n";
				$multi_instructions .= "You must answer their question(s) in a helpful, conversational tone, and invite them to fill out the forms below by returning ONLY a valid JSON payload formatted as follows:\n";
				$multi_instructions .= '{"reply": "Your complete conversational answer to their question(s) here, followed by a friendly note inviting them to use the forms below.", "action": "show_form_options", "forms": ' . $json_forms_sample . '}' . "\n\n";
				$multi_instructions .= "CRITICAL RULES:\n";
				$multi_instructions .= "- Do NOT omit the answers to the user's questions.\n";
				$multi_instructions .= "- Output ONLY the raw JSON string. Do not wrap in markdown or backticks.\n";

				return $prompt . $multi_instructions;
			}

			if ( $is_disambiguation ) {
				$form_list_str     = implode( ', ', array_map( function( $f ) {
					return '"' . ( $f['name'] ?? $f['id'] ) . '" (ID: ' . ( $f['id'] ?? '' ) . ')';
				}, $suggested_forms ) );
				$json_forms_sample = wp_json_encode( $suggested_forms );

				$multi_instructions  = "\n\n=== SAAS MULTI-INTENT RESOLUTION (FORM DISAMBIGUATION) ===\n";
				$multi_instructions .= "The SaaS decision engine has identified multiple simultaneous user requests in this message:\n";
				$multi_instructions .= "1. Information Request: Answer the customer's question(s) regarding products, inventory, prices, policies, or FAQs thoroughly in the exact same language used by the customer using the verified context above.\n";
				$multi_instructions .= "2. Required Action: The customer's request matches multiple possible forms: {$form_list_str}. Ask the customer which option they would prefer to proceed with.\n\n";
				$multi_instructions .= "CRITICAL OVERRIDES:\n";
				$multi_instructions .= "- Always detect and match the customer's language natively. Never force or restrict responses to any specific language.\n";
				$multi_instructions .= "- DO NOT ask the user for their name, phone number, email, date, or time in text. Interactive buttons will be displayed for each form option.\n";
				$multi_instructions .= "- Override any persona instructions that tell you to ask for client contact or appointment details in text.\n\n";
				$multi_instructions .= "MANDATORY OUTPUT FORMAT:\n";
				$multi_instructions .= "You must answer their question(s) in a helpful, conversational tone, invite them to choose from the options below, and return ONLY a valid JSON payload formatted as follows:\n";
				$multi_instructions .= '{"reply": "Your complete conversational answer to their question(s) here, followed by a friendly invitation asking which option they prefer.", "action": "show_form_options", "forms": ' . $json_forms_sample . '}' . "\n\n";
				$multi_instructions .= "CRITICAL RULES:\n";
				$multi_instructions .= "- Do NOT omit the answers to the user's questions.\n";
				$multi_instructions .= "- Output ONLY the raw JSON string. Do not wrap in markdown or backticks.\n";

				return $prompt . $multi_instructions;
			}

			if ( $has_form_action ) {
				$form_title = $this->get_form_title_by_slug_or_id( $suggested_form );
				$form_desc  = ! empty( $form_title ) ? " ({$form_title})" : '';

				$multi_instructions  = "\n\n=== SAAS MULTI-INTENT RESOLUTION ===\n";
				$multi_instructions .= "The SaaS decision engine has identified multiple simultaneous user requests in this message:\n";
				$multi_instructions .= "1. Information Request: Answer the customer's question(s) regarding products, inventory, prices, policies, or FAQs thoroughly in the exact same language used by the customer using the verified context above.\n";
				$multi_instructions .= "2. Required Action: Trigger the interactive form with ID: \"{$suggested_form}\"{$form_desc}.\n\n";
				$multi_instructions .= "CRITICAL OVERRIDES:\n";
				$multi_instructions .= "- Always detect and match the customer's language natively. Never force or restrict responses to any specific language.\n";
				$multi_instructions .= "- DO NOT ask the user for their name, phone number, email, date, or time in text. An interactive form will be displayed for them to enter their details.\n";
				$multi_instructions .= "- Override any persona instructions that tell you to ask for client contact or appointment details in text.\n\n";
				$multi_instructions .= "MANDATORY OUTPUT FORMAT:\n";
				$multi_instructions .= "You must answer their question(s) in a helpful, conversational tone, and trigger the form by returning ONLY a valid JSON payload formatted as follows:\n";
				$multi_instructions .= '{"reply": "Your complete conversational answer to their question(s) here, followed by a brief friendly note inviting them to use the form below.", "action": "show_form", "form_id": "' . esc_attr( $suggested_form ) . '"}' . "\n\n";
				$multi_instructions .= "CRITICAL RULES:\n";
				$multi_instructions .= "- Do NOT omit the answers to the user's questions.\n";
				$multi_instructions .= "- Output ONLY the raw JSON string. Do not wrap in markdown or backticks.\n";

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

				// Auto-activate manual mode on human_takeover action
				if ( 'human_takeover' === $action ) {
					if ( class_exists( 'Replyan_AI_DB' ) && ! empty( $session_id ) ) {
						Replyan_AI_DB::set_manual_mode( $session_id, true );
					}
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

		// Multi-Intent Fail-Safe: If SaaS determined form disambiguation or form action was required, but the AI responded in conversational plain text
		if ( ! empty( $this->current_decision['hasMultipleIntents'] ) ) {
			if ( ! empty( $this->current_decision['isDisambiguation'] ) && ! empty( $this->current_decision['suggestedForms'] ) && count( $this->current_decision['suggestedForms'] ) > 1 ) {
				$clean_reply = trim( $reply );
				$clean_reply = trim( preg_replace( '/^```[a-z]*\s*|\s*```$/i', '', $clean_reply ) );

				$wrapped = array(
					'reply'  => $clean_reply,
					'action' => 'show_form_options',
					'forms'  => $this->current_decision['suggestedForms'],
				);

				return wp_json_encode( $wrapped );
			}

			$decisions      = $this->current_decision['decisions'] ?? array();
			$suggested_form = $this->current_decision['suggestedFormId'] ?? '';

			foreach ( $decisions as $d ) {
				if ( ( $d['action'] ?? '' ) === 'show_form' ) {
					if ( ! empty( $d['suggestedFormId'] ) ) {
						$suggested_form = $d['suggestedFormId'];
					}
				}
			}

			if ( empty( $suggested_form ) && class_exists( 'Replyan_AI_SaaS_Decision' ) ) {
				$agent_id = ! empty( $context['agent_id'] ) ? (int) $context['agent_id'] : 0;
				$available_forms = Replyan_AI_SaaS_Decision::get_available_forms( $agent_id );
				if ( ! empty( $available_forms[0]['id'] ) ) {
					$suggested_form = $available_forms[0]['id'];
				}
			}

			if ( ! empty( $suggested_form ) ) {
				$form_title  = $this->get_form_title_by_slug_or_id( $suggested_form );
				$clean_reply = trim( $reply );
				$clean_reply = trim( preg_replace( '/^```[a-z]*\s*|\s*```$/i', '', $clean_reply ) );

				$wrapped = array(
					'reply'     => $clean_reply,
					'action'    => 'show_form',
					'form_id'   => $suggested_form,
					'form_name' => $form_title ?: 'Open Form',
				);

				return wp_json_encode( $wrapped );
			}
		}

		// Fallback if no valid JSON action found
		return $reply;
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
