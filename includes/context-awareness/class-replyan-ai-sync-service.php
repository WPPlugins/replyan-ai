<?php
/**
 * Sync Service for Context Awareness.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Sync_Service {

	private Replyan_AI_Source_Manager    $source_manager;
	private Replyan_AI_Content_Cleaner   $cleaner;
	private Replyan_AI_Content_Chunker   $chunker;
	private Replyan_AI_Embedding_Service $embedding_service;
	private Replyan_AI_Vector_Storage    $storage;

	public function __construct() {
		$this->source_manager    = new Replyan_AI_Source_Manager();
		$this->cleaner           = new Replyan_AI_Content_Cleaner();
		$this->chunker           = new Replyan_AI_Content_Chunker();
		$this->embedding_service = new Replyan_AI_Embedding_Service();
		$this->storage           = new Replyan_AI_Vector_Storage();
	}

	/**
	 * Validates the configuration.
	 *
	 * @throws Exception If validation fails.
	 */
	public function validate(): void {
		$settings = Replyan_AI_Settings::get();

		if ( empty( $settings['knowledge_sources'] ) ) {
			throw new Exception( 'Please select at least one knowledge source.' );
		}

		if ( empty( $settings['embedding_provider'] ) ) {
			throw new Exception( 'Please configure an embedding provider before syncing.' );
		}

		if ( empty( $settings['embedding_model'] ) ) {
			throw new Exception( 'Please configure an embedding model before syncing.' );
		}
	}

	/**
	 * Retrieves all documents to process.
	 *
	 * @return array
	 */
	public function get_documents(): array {
		return array_merge( $this->source_manager->getDocuments(), $this->get_stale_uploaded_documents() );
	}

	/**
	 * Uploaded knowledge documents whose chunks were embedded by another model. Search
	 * leaves those chunks out, so a sync after a model change embeds them again.
	 *
	 * @return array Items in the source provider format, with source_type "document".
	 */
	private function get_stale_uploaded_documents(): array {
		global $wpdb;

		$model_key = $this->embedding_service->get_model_key();
		if ( '' === $model_key ) {
			return array();
		}

		$docs_table   = $wpdb->prefix . 'replyan_ai_agent_documents';
		$chunks_table = $wpdb->prefix . 'replyan_ai_knowledge_chunks';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.id, d.title, d.content FROM {$docs_table} d
				WHERE EXISTS ( SELECT 1 FROM {$chunks_table} c WHERE c.post_type = 'document' AND c.post_id = d.id AND c.embedding_model <> %s )",
				$model_key
			),
			ARRAY_A
		);

		$documents = array();
		foreach ( (array) $rows as $row ) {
			$documents[] = array(
				'source_id'   => (int) $row['id'],
				'source_type' => 'document',
				'title'       => $row['title'],
				'content'     => $row['content'],
				'url'         => '',
			);
		}

		return $documents;
	}

	/**
	 * Processes a single document.
	 *
	 * Every chunk is embedded before anything is written. The old chunks are then
	 * replaced in one transaction, so a failed embedding or insert leaves the previous
	 * version in place and searchable, and the next sync tries again.
	 *
	 * @param array $document The document array from Source Provider.
	 * @return array Process result.
	 */
	public function process_document( array $document ): array {
		try {
			$source_id   = (int) ( $document['source_id'] ?? 0 );
			$source_type = (string) ( $document['source_type'] ?? '' );

			// The type is part of the chunk key: without it, chunks of an uploaded document
			// with the same ID would be overwritten.
			if ( $source_id <= 0 || '' === $source_type ) {
				throw new Exception( 'Invalid document data.' );
			}

			if ( 'document' === $source_type ) {
				$doc_service      = new Replyan_AI_Document_Service();
				$processed_chunks = $doc_service->reindex_document( $source_id, $this->embedding_service );

				return array(
					'status'  => 'success',
					'chunks'  => $processed_chunks,
					'message' => 'Processed ' . $processed_chunks . ' chunks.',
				);
			}

			$clean_content = $this->cleaner->clean( $document['content'] );
			$model_key     = $this->embedding_service->get_model_key();

			// Generate SHA-256 hash of the cleaned content and title
			$checksum = hash( 'sha256', $document['title'] . $clean_content );

			if ( $this->storage->is_unchanged( $source_id, $source_type, $checksum, $model_key ) ) {
				return array(
					'status'  => 'skipped',
					'message' => 'Document unchanged.',
				);
			}

			$chunks  = $this->chunker->chunk( $clean_content );
			$vectors = $this->embedding_service->generate_all( $chunks );

			$rows = array();
			foreach ( $chunks as $index => $chunk_text ) {
				$rows[] = array(
					'post_id'         => $source_id,
					'chunk_index'     => $index,
					'post_type'       => $source_type,
					'title'           => $document['title'],
					'url'             => $document['url'],
					'content'         => $chunk_text,
					'embedding'       => $vectors[ $index ],
					'token_count'     => $this->chunker->estimate_tokens( $chunk_text ),
					'checksum'        => $checksum,
					'embedding_model' => $model_key,
				);
			}

			if ( ! $this->storage->replace_chunks( $source_id, $source_type, $rows ) ) {
				global $wpdb;
				throw new Exception( 'Could not save the chunks. ' . $wpdb->last_error );
			}

			wp_cache_delete( 'replyan_ai_has_chunks', 'replyan_ai' );

			$processed_chunks = count( $rows );

			return array(
				'status'  => 'success',
				'chunks'  => $processed_chunks,
				'message' => 'Processed ' . $processed_chunks . ' chunks.',
			);
		} catch ( Exception $e ) {
			return array(
				'status'  => 'error',
				'message' => $e->getMessage(),
			);
		}
	}
}
