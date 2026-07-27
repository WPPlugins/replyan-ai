<?php
/**
 * Content Chunker for Context Awareness.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Content_Chunker {

	private const CHUNK_SIZE_TOKENS = 500;
	private const OVERLAP_TOKENS    = 50;
	private const CHARS_PER_TOKEN   = 4;

	/**
	 * Splits the cleaned content into smaller chunks.
	 *
	 * @param string $content The cleaned content.
	 * @return array Array of string chunks.
	 */
	public function chunk( string $content ): array {
		if ( empty( trim( $content ) ) ) {
			return array();
		}

		$chunk_size_chars = self::CHUNK_SIZE_TOKENS * self::CHARS_PER_TOKEN;
		$overlap_chars    = self::OVERLAP_TOKENS * self::CHARS_PER_TOKEN;

		// Wordwrap the string to roughly chunk_size_chars, breaking at spaces
		$wrapped = wordwrap( $content, $chunk_size_chars, "\n", false );
		$lines   = explode( "\n", $wrapped );

		$chunks = array();
		$current_chunk = '';

		foreach ( $lines as $line ) {
			if ( strlen( $current_chunk ) + strlen( $line ) > $chunk_size_chars ) {
				if ( ! empty( $current_chunk ) ) {
					$chunks[] = trim( $current_chunk );
					// Keep overlap
					$overlap_text = substr( $current_chunk, -$overlap_chars );
					$current_chunk = $overlap_text . ' ' . $line;
				} else {
					$current_chunk = $line;
				}
			} else {
				$current_chunk .= ( empty( $current_chunk ) ? '' : ' ' ) . $line;
			}
		}

		if ( ! empty( $current_chunk ) ) {
			$chunks[] = trim( $current_chunk );
		}

		return $chunks;
	}
	
	public function estimate_tokens( string $text ): int {
		return (int) ceil( strlen( $text ) / self::CHARS_PER_TOKEN );
	}
}
