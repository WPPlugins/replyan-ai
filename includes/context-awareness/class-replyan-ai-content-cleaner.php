<?php
/**
 * Content Cleaner for Context Awareness.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Content_Cleaner {

	/**
	 * Cleans the raw content for embedding generation.
	 *
	 * @param string $content The raw content.
	 * @return string The cleaned content.
	 */
	public function clean( string $content ): string {
		// Strip shortcodes
		$content = strip_shortcodes( $content );

		// Remove scripts and styles
		$content = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $content );

		// Strip HTML tags
		$content = wp_strip_all_tags( $content );

		// Decode HTML entities
		$content = html_entity_decode( $content, ENT_QUOTES, 'UTF-8' );

		// Normalize whitespace (remove multiple spaces, newlines, etc.)
		$content = preg_replace( '/\s+/', ' ', $content );

		return trim( $content );
	}
}
