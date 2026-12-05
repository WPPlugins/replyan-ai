<?php
/**
 * License class for Replyan AI.
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_License {

	/**
	 * Stored expiry values that mean the license never expires (lifetime).
	 * The license server may send an empty value, null or a word for these.
	 */
	const NO_EXPIRY = array( '', '0', 'null', 'lifetime', 'never' );

	/**
	 * Pro is on only for an active license that has not expired.
	 */
	public static function isPro(): bool {
		return 'active' === self::get_status();
	}

	/**
	 * The license status with the expiry date applied.
	 *
	 * @return string 'active', 'expired', or the stored status ('inactive', 'disabled', ...).
	 */
	public static function get_status(): string {
		$status = strtolower( trim( (string) get_option( 'replyan_ai_license_status', 'inactive' ) ) );
		if ( 'active' !== $status ) {
			return '' === $status ? 'inactive' : $status;
		}

		$expires = self::get_expiry_timestamp();
		// An expiry date that can't be read counts as expired, so Pro is never on by mistake.
		if ( false === $expires || ( null !== $expires && time() > $expires ) ) {
			return 'expired';
		}

		return 'active';
	}

	/**
	 * The license expiry as a Unix timestamp.
	 *
	 * @return int|null|false Timestamp; null when the license never expires; false when the stored value can't be read.
	 */
	public static function get_expiry_timestamp() {
		$raw = get_option( 'replyan_ai_license_expires_at', '' );
		$raw = is_scalar( $raw ) ? strtolower( trim( (string) $raw ) ) : '';

		if ( in_array( $raw, self::NO_EXPIRY, true ) ) {
			return null;
		}

		// A Unix timestamp (seconds).
		if ( ctype_digit( $raw ) && strlen( $raw ) >= 9 ) {
			return (int) $raw;
		}

		$timestamp = strtotime( $raw );
		return false === $timestamp ? false : $timestamp;
	}
}
