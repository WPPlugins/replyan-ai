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
	 * Sizes are counted in characters, not bytes, and every cut falls between characters:
	 * cutting inside a multi-byte UTF-8 character produced invalid text, which the
	 * database insert rejected, so the chunk was lost. (WordPress provides mb_strlen()
	 * and mb_substr() when the mbstring extension is missing.)
	 *
	 * @param string $content The cleaned content.
	 * @return array Array of string chunks.
	 */
	public function chunk( string $content ): array {
		$content = trim( $content );
		if ( '' === $content ) {
			return array();
		}

		$chunk_size_chars = self::CHUNK_SIZE_TOKENS * self::CHARS_PER_TOKEN;
		$overlap_chars    = self::OVERLAP_TOKENS * self::CHARS_PER_TOKEN;

		// If content comfortably fits within one chunk, preserve entire structure intact
		if ( self::length( $content ) <= $chunk_size_chars ) {
			return array( $content );
		}

		// Split by paragraphs/blocks first
		$blocks  = explode( "\n\n", $content );
		$chunks  = array();
		$current = '';

		foreach ( $blocks as $block ) {
			$block = trim( $block );
			if ( '' === $block ) {
				continue;
			}

			// If a single block exceeds chunk size, split by lines/words
			if ( self::length( $block ) > $chunk_size_chars ) {
				$sub_lines = self::split_long_block( $block, $chunk_size_chars );
			} else {
				$sub_lines = array( $block );
			}

			foreach ( $sub_lines as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}

				if ( self::length( $current ) + self::length( $line ) + 2 > $chunk_size_chars ) {
					if ( '' !== $current ) {
						$chunks[] = trim( $current );
						$overlap_text = trim( mb_substr( $current, -$overlap_chars, null, 'UTF-8' ) );
						$current      = ( '' === $overlap_text ? '' : $overlap_text . "\n\n" ) . $line;
					} else {
						$current = $line;
					}
				} else {
					$current .= ( '' === $current ? '' : "\n\n" ) . $line;
				}
			}
		}

		if ( '' !== $current ) {
			$chunks[] = trim( $current );
		}

		return $chunks;
	}

	/**
	 * Splits a block longer than one chunk into pieces of at most $max characters,
	 * breaking at spaces where it can. A run with no spaces, such as Japanese or Thai
	 * text, is cut every $max characters.
	 *
	 * @param string $block Text without blank lines.
	 * @param int    $max   Maximum piece length in characters.
	 * @return string[]
	 */
	private static function split_long_block( string $block, int $max ): array {
		$pieces  = array();
		$current = '';

		$words = preg_split( '/\s+/u', $block, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $words ) {
			// Not valid UTF-8: split on ASCII whitespace only.
			$words = preg_split( '/[ \t\n\r\f\v]+/', $block, -1, PREG_SPLIT_NO_EMPTY );
		}

		foreach ( (array) $words as $word ) {
			while ( self::length( $word ) > $max ) {
				if ( '' !== $current ) {
					$pieces[] = $current;
					$current  = '';
				}
				$pieces[] = mb_substr( $word, 0, $max, 'UTF-8' );
				$word     = mb_substr( $word, $max, null, 'UTF-8' );
			}

			if ( '' === $current ) {
				$current = $word;
			} elseif ( self::length( $current ) + 1 + self::length( $word ) <= $max ) {
				$current .= ' ' . $word;
			} else {
				$pieces[] = $current;
				$current  = $word;
			}
		}

		if ( '' !== $current ) {
			$pieces[] = $current;
		}

		return $pieces;
	}

	/**
	 * Length in characters.
	 *
	 * @param string $text UTF-8 text.
	 * @return int
	 */
	private static function length( string $text ): int {
		return (int) mb_strlen( $text, 'UTF-8' );
	}

	/**
	 * Rough token estimate. Kept in bytes: one character of Japanese or Thai is close to
	 * one token, and three UTF-8 bytes divided by four is nearer to that than a
	 * character count would be.
	 *
	 * @param string $text Chunk text.
	 * @return int
	 */
	public function estimate_tokens( string $text ): int {
		return (int) ceil( strlen( $text ) / self::CHARS_PER_TOKEN );
	}
}
