<?php
/**
 * Document Service for Agent Knowledge Base (PDF / TXT / MD).
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Document_Service {

	private Replyan_AI_Vector_Storage $vector_storage;

	public function __construct() {
		$this->vector_storage = new Replyan_AI_Vector_Storage();
	}

	/**
	 * Extract text from an uploaded file using AI or direct reading.
	 *
	 * @param array $file $_FILES item.
	 * @return array Extracted document data.
	 * @throws Exception If file is invalid or extraction fails.
	 */
	public function extract_text_from_file( array $file, string $provider = '', string $model = '' ): array {
		@ini_set( 'max_execution_time', '300' );
		@set_time_limit( 300 );

		if ( empty( $file ) || ! isset( $file['tmp_name'] ) || UPLOAD_ERR_OK !== $file['error'] ) {
			throw new Exception( __( 'File upload error or file is missing.', 'replyan-ai' ) );
		}

		$max_size = 10 * 1024 * 1024; // 10 MB limit
		if ( $file['size'] > $max_size ) {
			throw new Exception( __( 'File exceeds the maximum allowed size of 10MB.', 'replyan-ai' ) );
		}

		$filename  = sanitize_file_name( $file['name'] );
		$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		$raw_title = pathinfo( $filename, PATHINFO_FILENAME );
		$title     = sanitize_text_field( ucwords( str_replace( array( '-', '_' ), ' ', $raw_title ) ) );

		if ( ! in_array( $extension, array( 'pdf', 'txt', 'md' ), true ) ) {
			throw new Exception( __( 'Only PDF, TXT, and Markdown (.md) files are supported.', 'replyan-ai' ) );
		}

		// 1. Direct text reading for TXT and Markdown files
		if ( in_array( $extension, array( 'txt', 'md' ), true ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFileSystemReading.file_get_contents_file_get_contents
			$content = file_get_contents( $file['tmp_name'] );
			if ( false === $content ) {
				throw new Exception( __( 'Could not read text file contents.', 'replyan-ai' ) );
			}

			$clean_content = sanitize_textarea_field( $content );
			return array(
				'title'      => $title,
				'file_name'  => $filename,
				'file_size'  => (int) $file['size'],
				'content'    => $clean_content,
				'word_count' => str_word_count( $clean_content ),
			);
		}

		// 2. Multimodal AI extraction for PDF files
		// phpcs:ignore WordPress.WP.AlternativeFileSystemReading.file_get_contents_file_get_contents
		$pdf_bytes = file_get_contents( $file['tmp_name'] );
		if ( false === $pdf_bytes ) {
			throw new Exception( __( 'Failed to read PDF file.', 'replyan-ai' ) );
		}

		$extracted_text = $this->extract_via_ai( $pdf_bytes, $filename, $provider, $model );

		return array(
			'title'      => $title,
			'file_name'  => $filename,
			'file_size'  => (int) $file['size'],
			'content'    => $extracted_text,
			'word_count' => str_word_count( $extracted_text ),
		);
	}

	/**
	 * Extract text from PDF bytes using selected AI provider and model.
	 *
	 * @param string $pdf_bytes Raw binary PDF content.
	 * @param string $filename  Original file name.
	 * @param string $provider  Selected provider (openrouter, gemini, anthropic, openai).
	 * @param string $model     Selected model identifier.
	 * @return string Extracted Markdown text.
	 * @throws Exception If API key is missing or extraction fails.
	 */
	private function extract_via_ai( string $pdf_bytes, string $filename, string $provider = '', string $model = '' ): string {
		$settings = Replyan_AI_Settings::get();
		$prompt   = "You are a precise document extraction engine for a customer support AI knowledge base.\n"
			. "Extract all key text, sections, specifications, data, numbers, policies, and instructions from this document.\n"
			. "Follow these critical rules:\n"
			. "1. Copy exact facts, numbers, policies, and details without hallucinating or inventing anything.\n"
			. "2. Convert all tables, pricing grids, and schedules into clean GitHub-flavored Markdown tables.\n"
			. "3. Use Markdown headings (#, ##, ###) for clear section structure.\n"
			. "4. Omit repeated page headers, footers, watermarks, disclaimers, and page numbers.\n"
			. "5. Do not wrap output in introductory text or chat greetings. Output clean Markdown directly.";

		// Auto-detect provider if none specified
		if ( empty( $provider ) ) {
			if ( ! empty( $settings['openrouter_api_key'] ) ) {
				$provider = 'openrouter';
			} elseif ( ! empty( $settings['gemini_api_key'] ) ) {
				$provider = 'gemini';
			} elseif ( ! empty( $settings['anthropic_api_key'] ) ) {
				$provider = 'anthropic';
			} elseif ( ! empty( $settings['api_key'] ) ) {
				$provider = 'openai';
			}
		}

		switch ( $provider ) {
			case 'openrouter':
				if ( empty( $settings['openrouter_api_key'] ) ) {
					throw new Exception( __( 'Please configure your OpenRouter API Key in AI Connection settings.', 'replyan-ai' ) );
				}
				$target_model = ! empty( $model ) ? $model : 'google/gemini-2.5-flash';
				return $this->call_openrouter_api( $settings['openrouter_api_key'], $pdf_bytes, $prompt, $filename, $target_model );

			case 'gemini':
				if ( empty( $settings['gemini_api_key'] ) ) {
					throw new Exception( __( 'Please configure your Google Gemini API Key in AI Connection settings.', 'replyan-ai' ) );
				}
				$target_model = ! empty( $model ) ? $model : 'gemini-2.5-flash';
				return $this->call_gemini_api( $settings['gemini_api_key'], $pdf_bytes, $prompt, $target_model );

			case 'anthropic':
				if ( empty( $settings['anthropic_api_key'] ) ) {
					throw new Exception( __( 'Please configure your Anthropic API Key in AI Connection settings.', 'replyan-ai' ) );
				}
				$target_model = ! empty( $model ) ? $model : Replyan_AI_Anthropic::MODEL_HAIKU;
				return $this->call_anthropic_api( $settings['anthropic_api_key'], $pdf_bytes, $prompt, $target_model );

			case 'openai':
				// If OpenRouter key is available, use OpenRouter with OpenAI model
				if ( ! empty( $settings['openrouter_api_key'] ) ) {
					$target_model = ! empty( $model ) ? $model : 'openai/gpt-4o-mini';
					return $this->call_openrouter_api( $settings['openrouter_api_key'], $pdf_bytes, $prompt, $filename, $target_model );
				}
				// Forward to SaaS backend if available
				if ( defined( 'REPLYAN_AI_SAAS_URL' ) && ! empty( REPLYAN_AI_SAAS_URL ) ) {
					$saas_result = $this->call_saas_extract( $pdf_bytes, $filename );
					if ( ! empty( $saas_result ) ) {
						return $saas_result;
					}
				}
				throw new Exception(
					__( 'PDF extraction with OpenAI requires OpenRouter or Google Gemini configured for multimodal vision reading.', 'replyan-ai' )
				);

			default:
				// Fallback to SaaS if available
				if ( defined( 'REPLYAN_AI_SAAS_URL' ) && ! empty( REPLYAN_AI_SAAS_URL ) ) {
					$saas_result = $this->call_saas_extract( $pdf_bytes, $filename );
					if ( ! empty( $saas_result ) ) {
						return $saas_result;
					}
				}
				throw new Exception(
					__( 'Please configure an active AI provider (OpenRouter, Google Gemini, or Anthropic) in AI Connection settings.', 'replyan-ai' )
				);
		}
	}

	/**
	 * Direct call to Google Gemini Flash API with inline PDF data.
	 *
	 * @param string $api_key   Gemini API Key.
	 * @param string $pdf_bytes Binary PDF.
	 * @param string $prompt    Extraction instructions.
	 * @param string $model     Model identifier.
	 * @return string
	 * @throws Exception
	 */
	private function call_gemini_api( string $api_key, string $pdf_bytes, string $prompt, string $model = 'gemini-2.5-flash' ): string {
		$clean_model = str_replace( 'gemini/', '', $model );
		if ( empty( $clean_model ) ) {
			$clean_model = 'gemini-2.5-flash';
		}

		$url = add_query_arg(
			'key',
			$api_key,
			'https://generativelanguage.googleapis.com/v1beta/models/' . $clean_model . ':generateContent'
		);

		$base64_data = base64_encode( $pdf_bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$payload = array(
			'contents'         => array(
				array(
					'role'  => 'user',
					'parts' => array(
						array( 'text' => $prompt ),
						array(
							'inline_data' => array(
								'mime_type' => 'application/pdf',
								'data'      => $base64_data,
							),
						),
					),
				),
			),
			'generationConfig' => array(
				'temperature'     => 0.1,
				'maxOutputTokens' => 8192,
			),
		);

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 300,
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Exception( 'Gemini API connection error: ' . $response->get_error_message() );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( 200 !== $status || empty( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
			$err_msg = $data['error']['message'] ?? 'Unexpected Gemini API response (' . $status . ')';
			throw new Exception( 'Gemini Extraction Error: ' . $err_msg );
		}

		return trim( (string) $data['candidates'][0]['content']['parts'][0]['text'] );
	}

	/**
	 * Call OpenRouter API with multimodal PDF support.
	 *
	 * @param string $api_key   OpenRouter API Key.
	 * @param string $pdf_bytes Binary PDF.
	 * @param string $prompt    Extraction instructions.
	 * @param string $filename  Original filename.
	 * @param string $model     Model identifier.
	 * @return string
	 * @throws Exception
	 */
	private function call_openrouter_api( string $api_key, string $pdf_bytes, string $prompt, string $filename, string $model = 'google/gemini-2.5-flash' ): string {
		$clean_model = str_replace( 'openrouter/', '', $model );
		if ( empty( $clean_model ) ) {
			$clean_model = 'google/gemini-2.5-flash';
		}

		$base64_data = base64_encode( $pdf_bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$data_uri    = 'data:application/pdf;base64,' . $base64_data;

		$payload = array(
			'model'       => $clean_model,
			'provider'    => array(
				'sort' => 'throughput',
			),
			'messages'    => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type' => 'text',
							'text' => $prompt,
						),
						array(
							'type'      => 'image_url', // OpenRouter standard for base64 file data
							'image_url' => array(
								'url' => $data_uri,
							),
						),
					),
				),
			),
			'temperature' => 0.1,
			'max_tokens'  => 16384,
		);

		$response = wp_remote_post(
			'https://openrouter.ai/api/v1/chat/completions',
			array(
				'timeout' => 300,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
					'HTTP-Referer'  => home_url(),
					'X-Title'       => 'Replyan AI Knowledge Base',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Exception( 'OpenRouter API connection error: ' . $response->get_error_message() );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( 200 !== $status || empty( $data['choices'][0]['message']['content'] ) ) {
			$err_msg = $data['error']['message'] ?? 'OpenRouter extraction failed with HTTP ' . $status;
			throw new Exception( 'OpenRouter Error: ' . $err_msg );
		}

		return trim( (string) $data['choices'][0]['message']['content'] );
	}

	/**
	 * Call Anthropic API with multimodal PDF support.
	 *
	 * @param string $api_key   Anthropic API Key.
	 * @param string $pdf_bytes Binary PDF.
	 * @param string $prompt    Extraction instructions.
	 * @param string $model     Model identifier.
	 * @return string
	 * @throws Exception
	 */
	private function call_anthropic_api( string $api_key, string $pdf_bytes, string $prompt, string $model = Replyan_AI_Anthropic::MODEL_HAIKU ): string {
		$clean_model = Replyan_AI_Anthropic::normalize_model( str_replace( 'anthropic/', '', $model ) );
		if ( empty( $clean_model ) ) {
			$clean_model = Replyan_AI_Anthropic::MODEL_HAIKU;
		}

		$base64_data = base64_encode( $pdf_bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		// max_tokens leaves room for thinking, which counts toward the limit.
		$payload = array(
			'model'         => $clean_model,
			'max_tokens'    => 16000,
			'output_config' => array( 'effort' => 'low' ),
			'messages'      => array(
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type'   => 'document',
							'source' => array(
								'type'       => 'base64',
								'media_type' => 'application/pdf',
								'data'       => $base64_data,
							),
						),
						array(
							'type' => 'text',
							'text' => $prompt,
						),
					),
				),
			),
		);

		$response = Replyan_AI_Anthropic::post( $api_key, $payload, 300 );

		if ( is_wp_error( $response ) ) {
			throw new Exception( 'Anthropic API connection error: ' . $response->get_error_message() );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );
		$text   = is_array( $data ) ? trim( Replyan_AI_Anthropic::get_text( $data ) ) : '';

		if ( 200 !== $status || '' === $text ) {
			$err_msg = $data['error']['message'] ?? ( is_array( $data ) ? Replyan_AI_Anthropic::get_error( $data ) : '' );
			if ( '' === $err_msg ) {
				$err_msg = 'Anthropic extraction failed with HTTP ' . $status;
			}
			throw new Exception( 'Anthropic Error: ' . $err_msg );
		}

		return $text;
	}

	/**
	 * Call SaaS backend extraction endpoint if configured.
	 *
	 * @param string $pdf_bytes Binary PDF.
	 * @param string $filename  File name.
	 * @return string|null
	 */
	private function call_saas_extract( string $pdf_bytes, string $filename ): ?string {
		$endpoint = rtrim( REPLYAN_AI_SAAS_URL, '/' ) . '/knowledge/extract';
		$boundary = wp_generate_password( 24, false );

		$body  = "--{$boundary}\r\n";
		$body .= "Content-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n";
		$body .= "Content-Type: application/pdf\r\n\r\n";
		$body .= $pdf_bytes . "\r\n";
		$body .= "--{$boundary}--\r\n";

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 300,
				'headers' => array(
					'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return $data['text'] ?? null;
	}

	/**
	 * Save reviewed document and generate vector chunks.
	 *
	 * @param int   $agent_id Agent ID.
	 * @param array $data     Document data (title, file_name, file_size, content, id).
	 * @return array Saved document record.
	 * @throws Exception If saving or embedding fails.
	 */
	public function save_document( int $agent_id, array $data ): array {
		global $wpdb;

		@ini_set( 'max_execution_time', '300' );
		@set_time_limit( 300 );

		if ( $agent_id <= 0 ) {
			throw new Exception( __( 'Please save the agent before adding knowledge documents.', 'replyan-ai' ) );
		}

		$title     = sanitize_text_field( $data['title'] ?? 'Document' );
		$file_name = sanitize_file_name( $data['file_name'] ?? 'document.pdf' );
		$file_size = (int) ( $data['file_size'] ?? 0 );
		$content   = sanitize_textarea_field( $data['content'] ?? '' );
		$doc_id    = (int) ( $data['id'] ?? 0 );

		if ( empty( trim( $content ) ) ) {
			throw new Exception( __( 'Document content cannot be empty.', 'replyan-ai' ) );
		}

		$docs_table = $wpdb->prefix . 'replyan_ai_agent_documents';

		if ( $doc_id > 0 && ! $this->agent_owns_document( $agent_id, $doc_id ) ) {
			throw new Exception( __( 'Document not found.', 'replyan-ai' ) );
		}

		// 1. Chunk and embed everything before writing anything. If an embedding call
		// fails, the saved document and its chunks stay as they were.
		$settings        = Replyan_AI_Settings::get();
		$custom_provider = ! empty( $data['embedding_provider'] ) ? sanitize_text_field( $data['embedding_provider'] ) : '';
		$custom_model    = ! empty( $data['embedding_model'] ) ? sanitize_text_field( $data['embedding_model'] ) : '';

		if ( ! empty( $custom_provider ) ) {
			$settings['embedding_provider'] = $custom_provider;
		}
		if ( ! empty( $custom_model ) ) {
			$settings['embedding_model'] = $custom_model;
		}

		$embedding_service = new Replyan_AI_Embedding_Service( $settings );
		$texts             = $this->chunk_texts( $content );

		try {
			$vectors = $embedding_service->generate_all( $texts );
		} catch ( Exception $e ) {
			error_log( 'Replyan AI Document Embedding Error: ' . $e->getMessage() );
			throw new Exception( __( 'Embedding failed: ', 'replyan-ai' ) . $e->getMessage() );
		}

		// 2. Write the document row and swap its chunks in one transaction.
		$saved = $this->vector_storage->transaction(
			function () use ( $wpdb, $docs_table, $agent_id, $title, $file_name, $file_size, $content, $texts, $vectors, $embedding_service, &$doc_id ) {
				if ( $doc_id > 0 ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$written = $wpdb->update(
						$docs_table,
						array(
							'title'      => $title,
							'content'    => $content,
							'status'     => 'ready',
							'updated_at' => current_time( 'mysql' ),
						),
						array(
							'id'       => $doc_id,
							'agent_id' => $agent_id,
						),
						array( '%s', '%s', '%s', '%s' ),
						array( '%d', '%d' )
					);
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$written = $wpdb->insert(
						$docs_table,
						array(
							'agent_id'    => $agent_id,
							'title'       => $title,
							'file_name'   => $file_name,
							'file_size'   => $file_size,
							'content'     => $content,
							'status'      => 'ready',
							'chunk_count' => 0,
							'created_at'  => current_time( 'mysql' ),
							'updated_at'  => current_time( 'mysql' ),
						),
						array( '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' )
					);

					$doc_id = (int) $wpdb->insert_id;
				}

				if ( false === $written || $doc_id <= 0 ) {
					return false;
				}

				// Saving sets the document to "ready", so its chunks are active.
				$rows = $this->build_rows( $doc_id, $agent_id, $title, $texts, $vectors, $embedding_service->get_model_key(), 1 );

				return $this->vector_storage->delete_chunks( $doc_id, 'document' )
					&& $this->vector_storage->insert_chunks( $rows )
					&& $this->set_chunk_count( $doc_id, count( $rows ) );
			}
		);

		if ( ! $saved ) {
			error_log( 'Replyan AI Document Save Error: ' . $wpdb->last_error );
			throw new Exception( __( 'The document could not be saved. Nothing was changed.', 'replyan-ai' ) );
		}

		// Keep the embedding provider chosen for this upload, now that it has worked.
		if ( ! empty( $custom_provider ) || ! empty( $custom_model ) ) {
			update_option( Replyan_AI_Settings::OPTION_NAME, $settings );
		}

		wp_cache_delete( 'replyan_ai_has_chunks', 'replyan_ai' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$docs_table} WHERE id = %d", $doc_id ), ARRAY_A );
	}

	/**
	 * Embeds a saved document again with the current embedding model, keeping its agent
	 * and active state. The knowledge base sync uses this after the model changes.
	 *
	 * @param int                               $doc_id            Document ID.
	 * @param Replyan_AI_Embedding_Service|null $embedding_service Service to use; defaults to the saved settings.
	 * @return int Number of chunks saved.
	 * @throws Exception If the document is missing, or embedding or saving fails. The old
	 *                   chunks are then kept.
	 */
	public function reindex_document( int $doc_id, ?Replyan_AI_Embedding_Service $embedding_service = null ): int {
		global $wpdb;

		$docs_table = $wpdb->prefix . 'replyan_ai_agent_documents';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$doc = $wpdb->get_row( $wpdb->prepare( "SELECT id, agent_id, title, content, status FROM {$docs_table} WHERE id = %d", $doc_id ), ARRAY_A );
		if ( empty( $doc ) ) {
			throw new Exception( __( 'Document not found.', 'replyan-ai' ) );
		}

		$embedding_service = $embedding_service ?? new Replyan_AI_Embedding_Service();
		$texts             = $this->chunk_texts( (string) $doc['content'] );
		$vectors           = $embedding_service->generate_all( $texts );
		$is_active         = 'inactive' === $doc['status'] ? 0 : 1;
		$rows              = $this->build_rows( $doc_id, (int) $doc['agent_id'], (string) $doc['title'], $texts, $vectors, $embedding_service->get_model_key(), $is_active );

		$saved = $this->vector_storage->transaction(
			function () use ( $doc_id, $rows ) {
				return $this->vector_storage->delete_chunks( $doc_id, 'document' )
					&& $this->vector_storage->insert_chunks( $rows )
					&& $this->set_chunk_count( $doc_id, count( $rows ) );
			}
		);

		if ( ! $saved ) {
			throw new Exception( 'Could not save the chunks. ' . $wpdb->last_error );
		}

		return count( $rows );
	}

	/**
	 * Cleans and chunks document text, dropping empty chunks.
	 *
	 * @param string $content Document text.
	 * @return string[] Chunk texts, keyed by chunk index.
	 */
	private function chunk_texts( string $content ): array {
		$cleaner = new Replyan_AI_Content_Cleaner();
		$chunker = new Replyan_AI_Content_Chunker();
		$texts   = array();

		foreach ( $chunker->chunk( $cleaner->clean( $content ) ) as $i => $chunk ) {
			$chunk_text = is_array( $chunk ) ? ( $chunk['content'] ?? '' ) : (string) $chunk;
			if ( '' !== trim( $chunk_text ) ) {
				$texts[ $i ] = $chunk_text;
			}
		}

		return $texts;
	}

	/**
	 * Builds chunk rows for a document.
	 *
	 * @param int      $doc_id    Document ID.
	 * @param int      $agent_id  Owning agent (0 = all agents).
	 * @param string   $title     Document title.
	 * @param string[] $texts     Chunk texts, keyed by chunk index.
	 * @param array[]  $vectors   Vectors with the same keys.
	 * @param string   $model_key Embedding model key.
	 * @param int      $is_active 1 for active, 0 for inactive.
	 * @return array[]
	 */
	private function build_rows( int $doc_id, int $agent_id, string $title, array $texts, array $vectors, string $model_key, int $is_active ): array {
		$chunker = new Replyan_AI_Content_Chunker();
		$rows    = array();

		foreach ( $texts as $i => $chunk_text ) {
			$rows[] = array(
				'post_id'         => $doc_id,
				'agent_id'        => $agent_id,
				'chunk_index'     => $i,
				'post_type'       => 'document',
				'title'           => $title,
				'url'             => '',
				'content'         => $chunk_text,
				'embedding'       => $vectors[ $i ],
				'token_count'     => $chunker->estimate_tokens( $chunk_text ),
				'checksum'        => hash( 'sha256', $title . $chunk_text ),
				'embedding_model' => $model_key,
				'is_active'       => $is_active,
			);
		}

		return $rows;
	}

	/**
	 * Stores a document's chunk count.
	 *
	 * @param int $doc_id Document ID.
	 * @param int $count  Number of chunks.
	 * @return bool False on a database error.
	 */
	private function set_chunk_count( int $doc_id, int $count ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $wpdb->update(
			$wpdb->prefix . 'replyan_ai_agent_documents',
			array( 'chunk_count' => $count ),
			array( 'id' => $doc_id ),
			array( '%d' ),
			array( '%d' )
		);
	}

	/**
	 * Whether a document belongs to an agent.
	 *
	 * @param int $agent_id Agent ID (0 = documents shared by all agents).
	 * @param int $doc_id   Document ID.
	 * @return bool
	 */
	private function agent_owns_document( int $agent_id, int $doc_id ): bool {
		global $wpdb;

		$docs_table = $wpdb->prefix . 'replyan_ai_agent_documents';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$docs_table} WHERE id = %d AND agent_id = %d", $doc_id, $agent_id ) );
	}

	/**
	 * Retrieve all documents for an agent.
	 *
	 * @param int $agent_id
	 * @return array
	 */
	public function get_documents( int $agent_id ): array {
		global $wpdb;
		$docs_table = $wpdb->prefix . 'replyan_ai_agent_documents';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$docs_table} WHERE agent_id = %d ORDER BY created_at DESC", $agent_id ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Toggle document active/inactive status.
	 *
	 * @param int    $agent_id
	 * @param int    $doc_id
	 * @param string $new_status 'ready' or 'inactive'.
	 * @return bool False if the document isn't the agent's or the update failed.
	 */
	public function toggle_status( int $agent_id, int $doc_id, string $new_status ): bool {
		global $wpdb;

		if ( ! $this->agent_owns_document( $agent_id, $doc_id ) ) {
			return false;
		}

		$docs_table   = $wpdb->prefix . 'replyan_ai_agent_documents';
		$chunks_table = $wpdb->prefix . 'replyan_ai_knowledge_chunks';

		$valid_status = in_array( $new_status, array( 'ready', 'inactive' ), true ) ? $new_status : 'ready';

		// Search skips chunks with is_active = 0. The chunks keep their agent_id: the old
		// approach of writing a negative agent_id into the unsigned column stored 0,
		// which shared the document with every agent.
		return $this->vector_storage->transaction(
			function () use ( $wpdb, $docs_table, $chunks_table, $agent_id, $doc_id, $valid_status ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$doc_updated = $wpdb->update(
					$docs_table,
					array( 'status' => $valid_status ),
					array(
						'id'       => $doc_id,
						'agent_id' => $agent_id,
					),
					array( '%s' ),
					array( '%d', '%d' )
				);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$chunks_updated = $wpdb->update(
					$chunks_table,
					array( 'is_active' => 'inactive' === $valid_status ? 0 : 1 ),
					array(
						'post_id'   => $doc_id,
						'post_type' => 'document',
					),
					array( '%d' ),
					array( '%d', '%s' )
				);

				return false !== $doc_updated && false !== $chunks_updated;
			}
		);
	}

	/**
	 * Delete a document and all its vector chunks.
	 *
	 * @param int $agent_id
	 * @param int $doc_id
	 * @return bool
	 */
	public function delete_document( int $agent_id, int $doc_id ): bool {
		global $wpdb;

		// Without this check, a wrong agent ID deleted another agent's chunks and left
		// its document row behind.
		if ( ! $this->agent_owns_document( $agent_id, $doc_id ) ) {
			return false;
		}

		$docs_table = $wpdb->prefix . 'replyan_ai_agent_documents';

		return $this->vector_storage->transaction(
			function () use ( $wpdb, $docs_table, $agent_id, $doc_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$deleted = $wpdb->delete(
					$docs_table,
					array(
						'id'       => $doc_id,
						'agent_id' => $agent_id,
					),
					array( '%d', '%d' )
				);

				return false !== $deleted && $this->vector_storage->delete_chunks( $doc_id, 'document' );
			}
		);
	}
}
