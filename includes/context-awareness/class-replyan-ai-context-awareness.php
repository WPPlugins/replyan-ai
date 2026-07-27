<?php
/**
 * Main module class for Context Awareness.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-replyan-ai-context-awareness-db.php';
require_once __DIR__ . '/class-replyan-ai-source-provider-interface.php';
require_once __DIR__ . '/class-replyan-ai-post-source-provider.php';
require_once __DIR__ . '/class-replyan-ai-page-source-provider.php';
require_once __DIR__ . '/class-replyan-ai-product-source-provider.php';
require_once __DIR__ . '/class-replyan-ai-cpt-source-provider.php';
require_once __DIR__ . '/class-replyan-ai-source-manager.php';
require_once __DIR__ . '/class-replyan-ai-content-cleaner.php';
require_once __DIR__ . '/class-replyan-ai-content-chunker.php';
require_once __DIR__ . '/class-replyan-ai-embedding-service.php';
require_once __DIR__ . '/class-replyan-ai-vector-storage.php';
require_once __DIR__ . '/class-replyan-ai-sync-service.php';
require_once __DIR__ . '/class-replyan-ai-rag-intent.php';

final class Replyan_AI_Context_Awareness {

	public function register_hooks(): void {
		new Replyan_AI_RAG_Intent();
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Auto-delete chunks when post is deleted or unpublished
		add_action( 'before_delete_post', array( $this, 'handle_post_deletion' ) );
		add_action( 'transition_post_status', array( $this, 'handle_post_transition' ), 10, 3 );
	}

	public function handle_post_deletion( $post_id ): void {
		$vector_storage = new Replyan_AI_Vector_Storage();
		$vector_storage->delete_chunks( $post_id );
	}

	public function handle_post_transition( $new_status, $old_status, $post ): void {
		if ( 'publish' !== $new_status ) {
			$vector_storage = new Replyan_AI_Vector_Storage();
			$vector_storage->delete_chunks( $post->ID );
		}
	}

	public function register_rest_routes(): void {
		register_rest_route( 'replyan/v1', '/admin/context-awareness/stats', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( $this, 'get_stats' ),
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
		) );

		register_rest_route( 'replyan/v1', '/admin/context-awareness/sync/init', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'sync_init' ),
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
		) );

		register_rest_route( 'replyan/v1', '/admin/context-awareness/sync/process', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'sync_process' ),
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
		) );
		register_rest_route( 'replyan/v1', '/admin/context-awareness/cpt-list', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( $this, 'get_cpt_list' ),
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
		) );
	}

	public function get_stats(): WP_REST_Response {
		$posts = wp_count_posts( 'post' );
		$pages = wp_count_posts( 'page' );

		$post_count = isset( $posts->publish ) ? (int) $posts->publish : 0;
		$page_count = isset( $pages->publish ) ? (int) $pages->publish : 0;
		$product_count = 0;

		if ( class_exists( 'WooCommerce' ) ) {
			$products = wp_count_posts( 'product' );
			$product_count = isset( $products->publish ) ? (int) $products->publish : 0;
		}

		// Calculate CPT counts (only posts with non-empty content)
		$cpts = array();
		$post_types = get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' );
		foreach ( $post_types as $pt ) {
			if ( 'product' === $pt->name ) {
				continue; // Products handled separately
			}
			$cpts[ $pt->name ] = $this->count_posts_with_content( $pt->name );
		}

		return rest_ensure_response( array(
			'posts'    => $post_count,
			'pages'    => $page_count,
			'products' => $product_count,
			'cpts'     => $cpts,
			'total'    => $post_count + $page_count + $product_count + array_sum( $cpts ),
		) );
	}

	public function get_cpt_list(): WP_REST_Response {
		$post_types = get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' );
		$list = array();
		
		foreach ( $post_types as $pt ) {
			if ( 'product' === $pt->name ) {
				continue; // Products handled separately
			}
			
			$list[] = array(
				'slug'  => $pt->name,
				'label' => $pt->label,
				'count' => $this->count_posts_with_content( $pt->name ),
			);
		}

		return rest_ensure_response( $list );
	}

	public function sync_init(): WP_REST_Response|WP_Error {
		try {
			$sync_service = new Replyan_AI_Sync_Service();
			$sync_service->validate();
			$documents = $sync_service->get_documents();

			return rest_ensure_response( array(
				'documents' => $documents,
				'total'     => count( $documents ),
			) );
		} catch ( Exception $e ) {
			return new WP_Error( 'sync_init_failed', $e->getMessage(), array( 'status' => 400 ) );
		}
	}

	public function sync_process( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$document = $request->get_json_params();

			if ( empty( $document['source_id'] ) || empty( $document['content'] ) ) {
				throw new Exception( 'Invalid document data.' );
			}

			$sync_service = new Replyan_AI_Sync_Service();
			$result       = $sync_service->process_document( $document );

			if ( 'error' === $result['status'] ) {
				return new WP_Error( 'sync_process_failed', $result['message'], array( 'status' => 500 ) );
			}

			return rest_ensure_response( $result );
		} catch ( Exception $e ) {
			return new WP_Error( 'sync_process_failed', $e->getMessage(), array( 'status' => 400 ) );
		}
	}

	/**
	 * Count published posts that have non-empty content for a given post type.
	 *
	 * @param string $post_type The post type slug.
	 * @return int
	 */
	private function count_posts_with_content( string $post_type ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND TRIM(post_content) != ''",
			$post_type
		) );
	}
}
