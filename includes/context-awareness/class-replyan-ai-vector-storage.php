<?php
/**
 * Vector Storage for Context Awareness.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Vector_Storage {

	private string $table_name;

	public function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'replyan_ai_knowledge_chunks';
	}

	/**
	 * Maps a WordPress post type to the post_type value its chunks are stored under,
	 * matching the source providers: post, page, product, and "cpt:<slug>" for public
	 * custom post types.
	 *
	 * @param string $wp_post_type WordPress post type.
	 * @return string Empty for types the knowledge base never indexes (revisions,
	 *                attachments, menu items and other non-public types).
	 */
	public static function chunk_type_for( string $wp_post_type ): string {
		if ( in_array( $wp_post_type, array( 'post', 'page', 'product' ), true ) ) {
			return $wp_post_type;
		}

		$object = get_post_type_object( $wp_post_type );
		if ( $object && ! empty( $object->public ) && empty( $object->_builtin ) ) {
			return 'cpt:' . $wp_post_type;
		}

		return '';
	}

	/**
	 * Checks whether an item's stored chunks match its current content and embedding model.
	 *
	 * Uploaded documents and WordPress posts share the post_id column, so the post type is
	 * part of the key.
	 *
	 * @param int    $post_id         Post or document ID.
	 * @param string $post_type       Stored post type (post, page, product, cpt:<slug>, document).
	 * @param string $checksum        Checksum of the current content.
	 * @param string $embedding_model Current embedding model key. A different stored key
	 *                                means the chunks must be embedded again.
	 * @return bool
	 */
	public function is_unchanged( int $post_id, string $post_type, string $checksum, string $embedding_model = '' ): bool {
		global $wpdb;

		// Chunks are replaced as a set inside a transaction, so every chunk of an item
		// carries the same checksum and model.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stored = $wpdb->get_row( $wpdb->prepare( "SELECT checksum, embedding_model FROM {$this->table_name} WHERE post_id = %d AND post_type = %s LIMIT 1", $post_id, $post_type ), ARRAY_A );

		if ( empty( $stored ) || $stored['checksum'] !== $checksum ) {
			return false;
		}

		return '' === $embedding_model || $stored['embedding_model'] === $embedding_model;
	}

	/**
	 * Deletes all chunks for a given post or document.
	 *
	 * @param int    $post_id
	 * @param string $post_type Optional post_type filter. Pass it: without it, chunks of an
	 *                          uploaded document with the same ID are deleted too.
	 * @return bool False on a database error.
	 */
	public function delete_chunks( int $post_id, string $post_type = '' ): bool {
		global $wpdb;

		$where        = array( 'post_id' => $post_id );
		$where_format = array( '%d' );

		if ( ! empty( $post_type ) ) {
			$where['post_type'] = $post_type;
			$where_format[]     = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $wpdb->delete( $this->table_name, $where, $where_format );
	}

	/**
	 * Saves a chunk.
	 *
	 * @param array $data {
	 *     @type int    $post_id
	 *     @type int    $agent_id
	 *     @type int    $chunk_index
	 *     @type string $post_type
	 *     @type string $title
	 *     @type string $url
	 *     @type string $content
	 *     @type array  $embedding
	 *     @type int    $token_count
	 *     @type string $checksum
	 *     @type string $embedding_model
	 *     @type int    $is_active
	 * }
	 * @return bool False when the row was not inserted, for example because WordPress
	 *              rejected invalid UTF-8.
	 */
	public function save_chunk( array $data ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->insert(
			$this->table_name,
			array(
				'post_id'         => $data['post_id'],
				'agent_id'        => $data['agent_id'] ?? 0,
				'chunk_index'     => $data['chunk_index'],
				'post_type'       => $data['post_type'],
				'title'           => $data['title'],
				'url'             => $data['url'],
				'content'         => $data['content'],
				'embedding'       => wp_json_encode( $data['embedding'] ),
				'token_count'     => $data['token_count'],
				'checksum'        => $data['checksum'],
				'embedding_model' => $data['embedding_model'] ?? '',
				'is_active'       => isset( $data['is_active'] ) ? (int) (bool) $data['is_active'] : 1,
			),
			array(
				'%d',
				'%d',
				'%d',
				'%s',
				'%s',
				'%s',
				'%s',
				'%s',
				'%d',
				'%s',
				'%s',
				'%d',
			)
		);

		return false !== $result && $result > 0;
	}

	/**
	 * Inserts chunks in order and stops at the first failure.
	 *
	 * @param array[] $rows Rows for save_chunk().
	 * @return bool
	 */
	public function insert_chunks( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( ! $this->save_chunk( $row ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Replaces an item's chunks in one transaction: if any insert fails, the old chunks
	 * stay in place and searchable.
	 *
	 * @param int     $post_id   Post or document ID.
	 * @param string  $post_type Stored post type.
	 * @param array[] $rows      New rows for save_chunk().
	 * @return bool
	 */
	public function replace_chunks( int $post_id, string $post_type, array $rows ): bool {
		return $this->transaction(
			function () use ( $post_id, $post_type, $rows ) {
				return $this->delete_chunks( $post_id, $post_type ) && $this->insert_chunks( $rows );
			}
		);
	}

	/**
	 * Runs a callback inside a database transaction. Commits when the callback returns
	 * true, rolls back when it returns false or throws.
	 *
	 * Needs InnoDB, the MySQL default. On a MyISAM table the statements are ignored and
	 * each query applies on its own, as before.
	 *
	 * @param callable $callback Returns true on success.
	 * @return bool The callback's result.
	 * @throws Throwable Whatever the callback throws, after rolling back.
	 */
	public function transaction( callable $callback ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'START TRANSACTION' );
		try {
			$ok = (bool) $callback();
		} catch ( Throwable $e ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );

		return $ok;
	}

	/**
	 * Search for similar chunks using cosine similarity (dot product).
	 *
	 * Only active chunks embedded by the current model are compared: vectors from another
	 * model live in a different space, so their scores would be meaningless.
	 *
	 * @param array  $query_embedding Unit-length query vector.
	 * @param int    $limit
	 * @param int    $agent_id        Optional agent ID to filter chunks for (0 = global only, >0 = global + agent-specific).
	 * @param string $embedding_model Model key of the query vector. Empty compares every chunk.
	 * @return array
	 */
	public function search_similar_chunks( array $query_embedding, int $limit = 5, int $agent_id = 0, string $embedding_model = '' ): array {
		global $wpdb;

		$where  = 'is_active = 1';
		$params = array();

		if ( $agent_id > 0 ) {
			$where   .= ' AND ( agent_id = 0 OR agent_id = %d )';
			$params[] = $agent_id;
		} else {
			$where .= ' AND agent_id = 0';
		}

		if ( '' !== $embedding_model ) {
			$where   .= ' AND embedding_model = %s';
			$params[] = $embedding_model;
		}

		$sql = "SELECT id, embedding FROM {$this->table_name} WHERE {$where}";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( empty( $params ) ? $sql : $wpdb->prepare( $sql, ...$params ), ARRAY_A );

		if ( empty( $rows ) ) {
			return array();
		}

		$scores    = array();
		$dimension = count( $query_embedding );

		foreach ( $rows as $row ) {
			$chunk_embedding = json_decode( $row['embedding'], true );
			if ( ! is_array( $chunk_embedding ) || count( $chunk_embedding ) !== $dimension ) {
				continue;
			}

			// Calculate dot product (cosine similarity since embeddings are normalized)
			$score = 0;
			for ( $i = 0; $i < $dimension; $i++ ) {
				$score += $query_embedding[ $i ] * $chunk_embedding[ $i ];
			}

			$scores[ $row['id'] ] = $score;
		}

		arsort( $scores );

		$top_ids = array_slice( array_keys( $scores ), 0, $limit );

		if ( empty( $top_ids ) ) {
			return array();
		}

		$ids_placeholder = implode( ',', array_fill( 0, count( $top_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$top_chunks = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table_name} WHERE id IN ($ids_placeholder)", ...$top_ids ), ARRAY_A );

		// Attach scores and re-sort since IN() doesn't preserve order
		foreach ( $top_chunks as &$chunk ) {
			$chunk['similarity'] = $scores[ $chunk['id'] ];
		}
		unset( $chunk );

		usort( $top_chunks, function( $a, $b ) {
			return $b['similarity'] <=> $a['similarity'];
		} );

		return $top_chunks;
	}
}
