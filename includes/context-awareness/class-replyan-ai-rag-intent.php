<?php
/**
 * RAG Intent for searching the Knowledge Base.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_RAG_Intent implements Replyan_AI_Intent_Interface {

	/**
	 * Constructor.
	 */
	public function __construct() {
		// Register with Intent Engine
		if ( class_exists( 'Replyan_AI_Intent_Engine' ) ) {
			Replyan_AI_Intent_Engine::instance()->register_intent( $this );
		}
	}

	public function get_action_name(): string {
		return 'search_kb';
	}

	public function get_instructions( string $session_id, int $agent_id ): string {
		$instructions  = "\"search_kb\": Use this action if the user asks a question about facts, policies, products, contact info, locations, or company information.\n";
		$instructions .= "CRITICAL RULE: Always use search_kb to search the knowledge base BEFORE apologizing or saying you don't know the answer or rejecting a request as out of scope.\n";
		$instructions .= "Even if a requested product or topic seems unrelated to your primary persona, you MUST search the knowledge base first to see if it exists.\n";
		$instructions .= "You MUST output EXACTLY this JSON structure:\n";
		$instructions .= '{"reply": "", "action": "search_kb", "query": "concise search phrase"}' . "\n";
		return $instructions;
	}

	public function handle( array $payload, string $session_id, array $context = array() ): array {
		if ( empty( $payload['query'] ) || empty( $context['settings'] ) ) {
			return $payload;
		}

		$settings = $context['settings'];
		$query    = sanitize_text_field( $payload['query'] );

		// 1. Generate query embedding
		$embedding_service = new Replyan_AI_Embedding_Service( $settings );
		$embedding = $embedding_service->generate( $query );

		if ( is_wp_error( $embedding ) ) {
			$payload['reply'] = "I encountered an error while searching the knowledge base: " . $embedding->get_error_message();
			unset( $payload['action'] );
			return $payload;
		}

		// 2. Perform Vector Search
		$vector_storage = new Replyan_AI_Vector_Storage();
		$limit = 5;
		$top_chunks = $vector_storage->search_similar_chunks( $embedding, $limit );

		// 3. Filter by threshold
		$threshold = (float) ( $settings['similarity_threshold'] ?? 0.75 );
		$filtered_chunks = array_filter( $top_chunks, function( $chunk ) use ( $threshold ) {
			return (float) $chunk['similarity'] >= $threshold;
		});

		// Fallback strategy: try with a lower threshold if default yielded nothing
		if ( empty( $filtered_chunks ) ) {
			$fallback_threshold = 0.60;
			$filtered_chunks = array_filter( $top_chunks, function( $chunk ) use ( $fallback_threshold ) {
				return (float) $chunk['similarity'] >= $fallback_threshold;
			});

			if ( empty( $filtered_chunks ) ) { 
				$fallback_threshold = 0.55;
				$filtered_chunks = array_filter( $top_chunks, function( $chunk ) use ( $fallback_threshold ) {
					return (float) $chunk['similarity'] >= $fallback_threshold;
				});
			}

			if ( ! empty( $filtered_chunks ) ) {
				Replyan_AI_Logs::log( 'FALLBACK THRESHOLD ACTIVATED: ' . $fallback_threshold );
			}
		}

		if ( empty( $filtered_chunks ) ) {
			$context_text = "No relevant information found in the knowledge base.";
		} else {
			// Build context
			$context_blocks = array();
			foreach ( $filtered_chunks as $chunk ) {
				$context_blocks[] = "Source: " . $chunk['title'] . "\n" . $chunk['content'];
			}
			$context_text = implode( "\n\n", $context_blocks );
		}

		// 4. Inject into System Prompt
		$settings['system_prompt'] .= "\n\n=== KNOWLEDGE BASE SEARCH RESULTS ===\n";
		$settings['system_prompt'] .= "You searched the knowledge base for: \"{$query}\".\n";
		$settings['system_prompt'] .= "Here are the results:\n" . $context_text . "\n";
		$settings['system_prompt'] .= "\nUse this context to answer the user's original question. If the context does not contain the answer, you may say you don't know or provide general help. Do NOT output a JSON action this time. Respond with plain text directly to the user.\n";

		// Prevent infinite loops where AI just keeps outputting {"action": "search_kb"} over and over.
		$settings['skip_agent_fetch'] = true; 
		// phpcs:ignore WordPress.Variables.GlobalVariables.OverrideProhibited
		$_POST['replyan_ai_skip_intents'] = true;

		// 5. Call Chat Model Again
		$ajax_handler = new Replyan_AI_Ajax();
		$response = $ajax_handler->send_to_provider( $settings, $context['message'], $context['history'], $session_id, 0 );

		if ( is_wp_error( $response ) ) {
			$payload['reply'] = "I found some information, but encountered an error generating the final response: " . $response->get_error_message();
			unset( $payload['action'] );
			return $payload;
		}

		// Extract text from response
		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 > $status_code || 299 < $status_code ) {
			$error_message = $body['error']['message'] ?? 'API Error';
			$payload['reply'] = "I found some information, but encountered an API error generating the final response: " . sanitize_text_field( $error_message );
			unset( $payload['action'] );
			return $payload;
		}

		$final_reply = '';
		if ( isset( $body['choices'][0]['message']['content'] ) ) {
			$final_reply = $body['choices'][0]['message']['content'];
		} elseif ( isset( $body['content'][0]['text'] ) ) {
			$final_reply = $body['content'][0]['text'];
		} elseif ( isset( $body['candidates'][0]['content']['parts'][0]['text'] ) ) {
			$final_reply = $body['candidates'][0]['content']['parts'][0]['text'];
		}
		
		Replyan_AI_Logs::log( 'RAG INTENT SECOND CALL RAW REPLY: ' . $final_reply );

		if ( '' !== $final_reply ) {
			// Clean up markdown block if the AI wrapped it in ```json by mistake
			$final_reply = trim( preg_replace( '/^```json|```$/i', '', trim( $final_reply ) ) );
			$decoded = json_decode( $final_reply, true );
			if ( json_last_error() === JSON_ERROR_NONE && isset( $decoded['reply'] ) ) {
				$final_reply = $decoded['reply']; // it tried to return JSON again
			}
			$payload['reply'] = $final_reply;
			unset( $payload['action'] );
		}

		return $payload;
	}
}
