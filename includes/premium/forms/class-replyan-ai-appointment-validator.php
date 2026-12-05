<?php
/**
 * Appointment Validator
 *
 * Dates and times entered in appointment forms are wall-clock times in the
 * site's timezone (Settings > General). WordPress keeps PHP's default timezone
 * at UTC, so every date here is built with wp_timezone() instead of
 * strtotime() or new DateTime().
 *
 * @package Replyan_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Replyan_AI_Appointment_Validator {

	private $form_id;

	public function __construct( int $form_id ) {
		$this->form_id = $form_id;
	}

	/**
	 * Check if the submission values are valid for booking.
	 */
	public function validate_submission( int $customer_id, string $session_id, array $values ) {
		$keys = $this->get_field_keys();
		if ( empty( $keys['date'] ) || empty( $keys['time'] ) ) {
			return true; // Missing date/time fields, cannot validate as appointment
		}

		$date = isset( $values[ $keys['date'] ] ) && is_scalar( $values[ $keys['date'] ] ) ? (string) $values[ $keys['date'] ] : '';
		$time = isset( $values[ $keys['time'] ] ) && is_scalar( $values[ $keys['time'] ] ) ? (string) $values[ $keys['time'] ] : '';

		return $this->can_book( $customer_id, $session_id, $date, $time );
	}

	/**
	 * Check if the customer can book an appointment.
	 *
	 * @param string $date Y-m-d, in the site's timezone.
	 * @param string $time H:i, in the site's timezone.
	 */
	public function can_book( int $customer_id, string $session_id, string $date, string $time, int $duration = 60 ) {
		$settings = Replyan_AI_Form_Settings::get_settings( $this->form_id );
		$time     = (string) self::normalize_time( $time );
		$start    = self::local_datetime( $date, $time );

		if ( ! $start ) {
			return new WP_Error( 'invalid_date', 'Invalid date or time format provided.' );
		}

		// 1. Advance notice. Compared as timestamps, so the site's UTC offset can't skew it.
		$notice_seconds = $this->advance_notice_minutes( $settings ) * MINUTE_IN_SECONDS;
		if ( $start->getTimestamp() < time() + $notice_seconds ) {
			if ( 0 === $notice_seconds ) {
				return new WP_Error( 'too_late', 'This time has already passed.' );
			}
			return new WP_Error( 'too_late', 'Booking must be made at least ' . human_time_diff( 0, $notice_seconds ) . ' in advance.' );
		}

		// 2. Within business hours? Wall-clock times of the day; the end time is not bookable.
		// The available slots are always built from the time range, so a submitted time is
		// held to the same range.
		$hours = self::business_hours( $settings );
		if ( $hours ) {
			$minute = self::minutes_of_day( $time );
			if ( $minute < $hours[0] || $minute >= $hours[1] ) {
				return new WP_Error( 'out_of_range', 'Selected time is outside business hours.' );
			}
		}

		// 3. Max daily appointments reached?
		$max_daily = ! empty( $settings['max_appointments_per_day'] ) ? intval( $settings['max_appointments_per_day'] ) : 0;
		if ( $max_daily > 0 ) {
			$daily_count = $this->count_bookings_for_date( $date );
			if ( $daily_count >= $max_daily ) {
				return new WP_Error( 'daily_limit', 'Daily appointment limit reached.' );
			}
		}

		// 4. Max per customer per day?
		$max_per_customer = ! empty( $settings['max_appointments_per_customer'] ) ? intval( $settings['max_appointments_per_customer'] ) : 0;
		if ( $max_per_customer > 0 ) {
			$customer_daily = $this->count_customer_bookings_for_date( $customer_id, $session_id, $date );
			if ( $customer_daily >= $max_per_customer ) {
				return new WP_Error( 'customer_limit', 'You have reached your daily booking limit.' );
			}
		}

		// 5. Slot capacity check
		$max_per_slot = ! empty( $settings['max_appointments_per_slot'] ) ? intval( $settings['max_appointments_per_slot'] ) : 0;
		if ( $max_per_slot > 0 ) {
			$slot_count = $this->count_bookings_for_slot( $date, $time );
			if ( $slot_count >= $max_per_slot ) {
				return new WP_Error( 'slot_full', 'This time slot is fully booked.' );
			}
		}

		// 6. Overlap check (with buffer)
		$overlap_buffer = ! empty( $settings['overlap_time_period'] ) ? intval( $settings['overlap_time_period'] ) : 0;
		$overlap_unit   = ! empty( $settings['overlap_time_unit'] ) ? $settings['overlap_time_unit'] : 'minutes';

		if ( $overlap_unit === 'hours' ) {
			$overlap_buffer = $overlap_buffer * 60;
		}

		if ( $overlap_buffer > 0 ) {
			if ( $this->has_overlap( $date, $time, $duration, $overlap_buffer ) ) {
				return new WP_Error( 'overlap', 'This time conflicts with an existing appointment.' );
			}
		}

		return true;
	}

	/**
	 * Get an array of available time slots for a given date.
	 *
	 * Slots are counted in wall-clock minutes from the start of business hours, so
	 * their labels match the configured hours whatever the site's timezone, and on
	 * daylight-saving change days. A time skipped by a DST change fails can_book().
	 *
	 * @return string[] Times as H:i.
	 */
	public function get_available_slots( int $customer_id, string $session_id, string $date, int $duration = 60 ): array {
		$settings = Replyan_AI_Form_Settings::get_settings( $this->form_id );

		$hours    = self::business_hours( $settings );
		$first    = $hours ? $hours[0] : 0;
		$last     = $hours ? $hours[1] : 24 * 60;
		$interval = ! empty( $settings['time_interval'] ) ? max( 1, intval( $settings['time_interval'] ) ) : 60;

		$available_slots = array();

		for ( $minute = $first; $minute < $last; $minute += $interval ) {
			$time_str = sprintf( '%02d:%02d', intdiv( $minute, 60 ), $minute % 60 );

			// Check if this specific slot can be booked
			$result = $this->can_book( $customer_id, $session_id, $date, $time_str, $duration );

			if ( ! is_wp_error( $result ) ) {
				$available_slots[] = $time_str;
			}
		}

		return $available_slots;
	}

	/**
	 * A date and time in the site's timezone, or null if either is invalid.
	 *
	 * Rejects impossible dates (2026-02-30) and times skipped by a daylight-saving
	 * change, which PHP would otherwise roll over to another time.
	 */
	private static function local_datetime( string $date, string $time ): ?DateTimeImmutable {
		$time = self::normalize_time( $time );
		if ( null === $time || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return null;
		}

		// "!" sets the unspecified fields (seconds) to zero instead of the current time.
		$datetime = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', "{$date} {$time}", wp_timezone() );
		if ( ! $datetime || $datetime->format( 'Y-m-d H:i' ) !== "{$date} {$time}" ) {
			return null;
		}

		return $datetime;
	}

	/**
	 * "9:00", "09:00" or "09:00:00" as "09:00"; null if not a time of day.
	 */
	private static function normalize_time( string $time ): ?string {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim( $time ), $m ) ) {
			return null;
		}
		$hour   = (int) $m[1];
		$minute = (int) $m[2];
		if ( $hour > 23 || $minute > 59 ) {
			return null;
		}
		return sprintf( '%02d:%02d', $hour, $minute );
	}

	/**
	 * Minutes since midnight for an H:i time, or -1 if invalid.
	 */
	private static function minutes_of_day( string $time ): int {
		$time = self::normalize_time( $time );
		if ( null === $time ) {
			return -1;
		}
		return (int) substr( $time, 0, 2 ) * 60 + (int) substr( $time, 3, 2 );
	}

	/**
	 * Business hours from the form's time range, as [start, end) in minutes since
	 * midnight. Null when no valid range is set.
	 */
	private static function business_hours( array $settings ): ?array {
		if ( empty( $settings['time_range'] ) || ! is_array( $settings['time_range'] ) || count( $settings['time_range'] ) < 2 ) {
			return null;
		}

		$range = array_values( $settings['time_range'] );
		$start = is_scalar( $range[0] ) ? self::minutes_of_day( (string) $range[0] ) : -1;
		$end   = is_scalar( $range[1] ) ? self::minutes_of_day( (string) $range[1] ) : -1;
		if ( $start < 0 || $end < 0 ) {
			return null;
		}

		return array( $start, $end );
	}

	/**
	 * The form's advance notice in minutes. The unit is saved separately
	 * (advance_notice_unit) and defaults to minutes.
	 */
	private function advance_notice_minutes( array $settings ): int {
		$notice = ! empty( $settings['advance_notice'] ) ? max( 0, intval( $settings['advance_notice'] ) ) : 0;
		$unit   = isset( $settings['advance_notice_unit'] ) && is_string( $settings['advance_notice_unit'] ) ? strtolower( $settings['advance_notice_unit'] ) : 'minutes';

		if ( in_array( $unit, array( 'hours', 'hour' ), true ) ) {
			return $notice * 60;
		}
		if ( in_array( $unit, array( 'days', 'day' ), true ) ) {
			return $notice * 24 * 60;
		}
		return $notice;
	}

	private function get_field_keys(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$fields = $wpdb->get_results( $wpdb->prepare( "SELECT field_key, type FROM {$wpdb->prefix}replyan_form_fields WHERE form_id = %d", $this->form_id ) );
		$keys   = array( 'date' => '', 'time' => '' );

		if ( $fields ) {
			foreach ( $fields as $field ) {
				if ( $field->type === 'appointment' ) {
					$keys['date'] = $field->field_key . '_date';
					$keys['time'] = $field->field_key . '_time';
					break; // Found the primary appointment field, no need to keep searching
				}
				if ( $field->type === 'date' && empty( $keys['date'] ) ) {
					$keys['date'] = $field->field_key;
				}
				if ( $field->type === 'time' && empty( $keys['time'] ) ) {
					$keys['time'] = $field->field_key;
				}
			}
		}

		return $keys;
	}

	private function get_bookings_for_date( string $date ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'replyan_form_submissions';

		// Pre-filter submissions that contain the date string to optimize
		$like_date = '%' . $wpdb->esc_like( $date ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$results = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, session_id, `values` FROM {$table} WHERE form_id = %d AND `values` LIKE %s", $this->form_id, $like_date ) );

		$keys = $this->get_field_keys();
		if ( empty( $keys['date'] ) || empty( $keys['time'] ) ) {
			return array(); // Cannot validate without date/time fields mapped
		}

		$bookings = array();

		if ( $results ) {
			foreach ( $results as $row ) {
				$values = json_decode( $row->values, true );
				if ( is_array( $values ) && isset( $values[ $keys['date'] ] ) && $values[ $keys['date'] ] === $date ) {
					$bookings[] = array(
						'user_id'          => intval( $row->user_id ),
						'session_id'       => $row->session_id,
						'appointment_time' => isset( $values[ $keys['time'] ] ) && is_scalar( $values[ $keys['time'] ] ) ? (string) $values[ $keys['time'] ] : '',
						'duration'         => 60 // Assuming default duration, this could be dynamic if needed
					);
				}
			}
		}

		return $bookings;
	}

	/**
	 * Overlap in real elapsed time (timestamps), so a daylight-saving change
	 * between two bookings is counted correctly.
	 */
	private function has_overlap( string $date, string $time, int $duration, int $buffer ): bool {
		$requested = self::local_datetime( $date, $time );
		if ( ! $requested ) {
			return false;
		}
		$requested_start = $requested->getTimestamp();
		$requested_end   = $requested_start + ( $duration * MINUTE_IN_SECONDS );

		$bookings = $this->get_bookings_for_date( $date );

		foreach ( $bookings as $b ) {
			$existing = self::local_datetime( $date, $b['appointment_time'] );
			if ( ! $existing ) {
				continue;
			}
			$existing_start = $existing->getTimestamp() - ( $buffer * MINUTE_IN_SECONDS );
			$existing_end   = $existing->getTimestamp() + ( ( $b['duration'] + $buffer ) * MINUTE_IN_SECONDS );

			if ( $requested_start < $existing_end && $requested_end > $existing_start ) {
				return true; // Overlap detected
			}
		}

		return false;
	}

	private function count_bookings_for_date( string $date ): int {
		return count( $this->get_bookings_for_date( $date ) );
	}

	private function count_customer_bookings_for_date( int $customer_id, string $session_id, string $date ): int {
		$bookings = $this->get_bookings_for_date( $date );
		$count    = 0;
		foreach ( $bookings as $b ) {
			if ( $customer_id > 0 && $b['user_id'] === $customer_id ) {
				$count++;
			} elseif ( $customer_id === 0 && ! empty( $b['session_id'] ) && $b['session_id'] === $session_id ) {
				$count++;
			}
		}
		return $count;
	}

	private function count_bookings_for_slot( string $date, string $time ): int {
		$bookings = $this->get_bookings_for_date( $date );
		$time     = self::normalize_time( $time );
		$count    = 0;
		foreach ( $bookings as $b ) {
			if ( null !== $time && self::normalize_time( $b['appointment_time'] ) === $time ) {
				$count++;
			}
		}
		return $count;
	}
}
