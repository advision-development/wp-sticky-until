<?php
/**
 * When a sticky post should unstick: the rule an editor picks, and the moment it works out to.
 *
 * A rule is one of:
 * - `array( 'mode' => 'hours', 'hours' => 18 )`  — that many hours after the clock starts.
 * - `array( 'mode' => 'time', 'time' => '23:00' )` — the next 23:00, site time, after the clock starts.
 *
 * The clock starts when the post is both sticky and published, so a rule set on a draft the night
 * before counts from the morning it goes out, not from when it was written.
 *
 * @package StickyUntil
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rule parsing, timing and wording.
 */
final class Sticky_Until_Rule {

	/** Longest rule allowed, in hours (30 days). */
	const MAX_HOURS = 720;

	/**
	 * A clean rule from untrusted input, or null when it is not one.
	 *
	 * @param mixed $raw Input, e.g. array( 'mode' => 'hours', 'hours' => '18' ).
	 * @return array|null
	 */
	public static function sanitize( $raw ) {
		if ( ! is_array( $raw ) || ! isset( $raw['mode'] ) ) {
			return null;
		}

		if ( 'hours' === $raw['mode'] ) {
			$hours = isset( $raw['hours'] ) && is_numeric( $raw['hours'] ) ? (int) $raw['hours'] : 0;
			if ( $hours < 1 || $hours > self::MAX_HOURS || (string) $hours !== trim( (string) $raw['hours'] ) ) {
				return null;
			}
			return array(
				'mode'  => 'hours',
				'hours' => $hours,
			);
		}

		if ( 'time' === $raw['mode'] ) {
			$time = isset( $raw['time'] ) ? trim( (string) $raw['time'] ) : '';
			if ( ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
				return null;
			}
			return array(
				'mode' => 'time',
				'time' => $time,
			);
		}

		return null;
	}

	/**
	 * The Unix time a rule ends at, counting from $from.
	 *
	 * A time of day is the next one after $from in the site's time zone: 23:00 set at 22:00 is an
	 * hour later, set at 23:30 it is tomorrow. Daylight-saving changes are handled by the time zone.
	 *
	 * @param array $rule A rule from sanitize().
	 * @param int   $from Unix time the clock starts.
	 * @return int
	 */
	public static function resolve( array $rule, $from ) {
		$from = (int) $from;

		if ( 'hours' === $rule['mode'] ) {
			return $from + (int) $rule['hours'] * HOUR_IN_SECONDS;
		}

		list( $hour, $minute ) = array_map( 'intval', explode( ':', $rule['time'] ) );
		$start                 = ( new DateTimeImmutable( '@' . $from ) )->setTimezone( wp_timezone() );
		$end                   = $start->setTime( $hour, $minute );

		if ( $end->getTimestamp() <= $from ) {
			$end = $start->modify( '+1 day' )->setTime( $hour, $minute );
		}

		return $end->getTimestamp();
	}

	/**
	 * A rule in words, for a rule that has not started yet: "18 hours" or "until 11:00 pm".
	 *
	 * @param array $rule A rule from sanitize().
	 * @return string
	 */
	public static function describe( array $rule ) {
		if ( 'hours' === $rule['mode'] ) {
			/* translators: %d: number of hours. */
			return sprintf( _n( '%d hour', '%d hours', $rule['hours'], 'sticky-until' ), $rule['hours'] );
		}

		/* translators: %s: a time of day, e.g. 11:00 pm. */
		return sprintf( __( 'until %s', 'sticky-until' ), self::time_label( $rule['time'] ) );
	}

	/**
	 * A 24-hour "HH:MM" in the site's time format, e.g. "11:00 pm".
	 *
	 * @param string $time "HH:MM".
	 * @return string
	 */
	public static function time_label( $time ) {
		$moment = DateTimeImmutable::createFromFormat( '!H:i', $time, wp_timezone() );
		return $moment ? wp_date( get_option( 'time_format' ), $moment->getTimestamp() ) : $time;
	}

	/**
	 * An end time in words, in the site's formats: "Dec 18, 11:00 pm". The date is left out when
	 * the end is today.
	 *
	 * @param int      $timestamp Unix time.
	 * @param int|null $now       Unix time to compare with; defaults to now.
	 * @return string
	 */
	public static function when( $timestamp, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$time = wp_date( get_option( 'time_format' ), $timestamp );

		if ( wp_date( 'Y-m-d', $timestamp ) === wp_date( 'Y-m-d', $now ) ) {
			/* translators: %s: a time of day. */
			return sprintf( __( 'today, %s', 'sticky-until' ), $time );
		}

		/* translators: 1: a date, 2: a time of day. */
		return sprintf( __( '%1$s, %2$s', 'sticky-until' ), wp_date( 'D M j', $timestamp ), $time );
	}
}
