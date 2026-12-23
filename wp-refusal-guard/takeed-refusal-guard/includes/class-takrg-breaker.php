<?php
/**
 * Safety breaker.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * If more than 50% of the checkout attempts of the last hour were restricted (and there were at least 5 attempts),
 * something is wrong: the plugin falls back to "tag only" by itself, tells the administrator, and stays there until
 * the administrator turns it back on. One customer retrying many times counts once.
 */
final class TAKRG_Breaker {

	const OPTION     = 'takrg_breaker';
	const WINDOW     = 3600;
	const MIN_EVENTS = 5;
	const MAX_RATIO  = 0.5;
	const MAX_KEPT   = 500;

	/**
	 * State of the breaker as of the first read in this request. A trip takes effect from the next request, so that
	 * every decision inside one checkout request is made with the same state.
	 *
	 * @var bool|null
	 */
	private static $snapshot = null;

	/**
	 * The pure decision: should the breaker trip for these attempts?
	 *
	 * @param array[] $events Each: array( 'k' => key, 'f' => restricted?, 't' => time ).
	 * @return bool
	 */
	public static function should_trip( array $events ) {
		$total = count( $events );
		if ( $total < self::MIN_EVENTS ) {
			return false;
		}
		$flagged = 0;
		foreach ( $events as $e ) {
			if ( ! empty( $e['f'] ) ) {
				++$flagged;
			}
		}
		return ( $flagged / $total ) > self::MAX_RATIO;
	}

	/**
	 * State: array( 'events' => array(), 'tripped' => timestamp or 0 ).
	 *
	 * @return array
	 */
	private static function state() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'events'  => isset( $s['events'] ) && is_array( $s['events'] ) ? $s['events'] : array(),
			'tripped' => isset( $s['tripped'] ) ? (int) $s['tripped'] : 0,
		);
	}

	/**
	 * Whether the breaker had tripped (and was not reset) when this request started.
	 *
	 * @return bool
	 */
	public static function is_tripped() {
		if ( null === self::$snapshot ) {
			self::$snapshot = self::state()['tripped'] > 0;
		}
		return self::$snapshot;
	}

	/**
	 * Forgets the state read earlier in this request (a new request starts, or the administrator reset it).
	 */
	public static function new_request() {
		self::$snapshot = null;
	}

	/**
	 * When it tripped (timestamp), 0 if not.
	 *
	 * @return int
	 */
	public static function tripped_at() {
		return self::state()['tripped'];
	}

	/**
	 * Records one checkout attempt and trips the breaker when the rule says so.
	 *
	 * @param string $key        Opaque customer key (hashed).
	 * @param bool   $restricted Whether the plugin restricted (or would restrict) this customer.
	 * @param int    $now        Time, for tests.
	 * @return bool True when this attempt tripped the breaker.
	 */
	public static function record( $key, $restricted, $now = 0 ) {
		self::is_tripped(); // Fix this request's view of the breaker before this attempt can change it.
		$now = $now ? (int) $now : time();
		$s   = self::state();
		if ( $s['tripped'] ) {
			return false;
		}
		$events = array();
		$seen   = false;
		foreach ( $s['events'] as $e ) {
			if ( ! isset( $e['t'], $e['k'] ) || $e['t'] <= $now - self::WINDOW ) {
				continue;
			}
			if ( $e['k'] === $key ) {
				$seen   = true;
				$e['f'] = ! empty( $e['f'] ) || $restricted;
			}
			$events[] = $e;
		}
		if ( ! $seen ) {
			$events[] = array(
				'k' => $key,
				'f' => (bool) $restricted,
				't' => $now,
			);
		}
		$events = array_slice( $events, -self::MAX_KEPT );
		$trip   = self::should_trip( $events );
		update_option(
			self::OPTION,
			array(
				'events'  => $events,
				'tripped' => $trip ? $now : 0,
			),
			false
		);
		if ( $trip ) {
			self::announce( $events );
		}
		return $trip;
	}

	/**
	 * Logs the trip, mails the administrator (a local mail, nothing is sent anywhere else), fires a hook.
	 *
	 * @param array[] $events Attempts of the last hour.
	 */
	private static function announce( array $events ) {
		$flagged = count( array_filter( wp_list_pluck( $events, 'f' ) ) );
		TAKRG_Log::add(
			'breaker',
			array(
				'detail' => sprintf( '%d of %d checkout attempts in the last hour', $flagged, count( $events ) ),
			)
		);
		wp_mail(
			get_option( 'admin_email' ),
			__( 'Takeed Refusal Guard switched itself to "tag only"', 'takeed-refusal-guard' ),
			sprintf(
				/* translators: 1: number of restricted attempts, 2: number of attempts. */
				__( '%1$d of the last %2$d checkout attempts were restricted, which is more than half. To protect your sales the plugin now only tags orders. Review the activity log under WooCommerce > Refusal Guard, then turn the protection back on there.', 'takeed-refusal-guard' ),
				$flagged,
				count( $events )
			)
		);
		do_action( 'takrg_breaker_tripped', $flagged, count( $events ) );
	}

	/**
	 * Turns the protection back on (administrator).
	 */
	public static function reset() {
		self::$snapshot = null;
		update_option(
			self::OPTION,
			array(
				'events'  => array(),
				'tripped' => 0,
			),
			false
		);
	}
}
