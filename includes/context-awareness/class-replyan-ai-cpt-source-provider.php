<?php
/**
 * Provider for Custom Post Types.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_CPT_Source_Provider implements Replyan_AI_Source_Provider_Interface {
	private string $post_type;

	public function __construct( string $post_type ) {
		$this->post_type = $post_type;
	}

	public function getDocuments(): array {
		if ( ! post_type_exists( $this->post_type ) ) {
			return array();
		}

		$posts = get_posts( array(
			'post_type'      => $this->post_type,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
		) );

		$documents = array();
		foreach ( $posts as $post ) {
			$content = wp_strip_all_tags( strip_shortcodes( $post->post_content ) );

			// Skip posts with no extractable text content (e.g. page builder templates).
			if ( empty( trim( $content ) ) ) {
				continue;
			}

			$documents[] = array(
				'source_type' => 'cpt:' . $this->post_type,
				'source_id'   => $post->ID,
				'title'       => $post->post_title,
				'url'         => get_permalink( $post->ID ),
				'content'     => $content,
				'modified_at' => get_post_modified_time( 'Y-m-d H:i:s', false, $post->ID ),
			);
		}

		return $documents;
	}
}
