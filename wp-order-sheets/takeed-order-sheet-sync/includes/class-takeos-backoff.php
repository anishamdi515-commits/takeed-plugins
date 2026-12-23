<?php
/**
 * Retry schedule.
 *
 * @package TakeedOrderSheetSync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exponential back-off: 1 minute, 5 minutes, 30 minutes, 2 hours, then every 12 hours, 8 tries in all.
 */
final class Takeos_Backoff {

	const MAX_TRIES = 8;

	/**
	 * Delays in seconds after the 1st, 2nd, 3rd, 4th failure; every later failure waits the last one.
	 */
	const DELAYS = array( 60, 300, 1800, 7200, 43200 );

	/**
	 * Seconds to wait after a failed try.
	 *
	 * @param int $attempts Tries made so far, the failed one included (1 after the first failure).
	 * @return int
	 */
	public static function delay( $attempts ) {
		$attempts = max( 1, (int) $attempts );
		$i        = min( $attempts, count( self::DELAYS ) ) - 1;
		return self::DELAYS[ $i ];
	}

	/**
	 * Whether a failed event gets another try.
	 *
	 * @param int $attempts Tries made so far, the failed one included.
	 * @return bool
	 */
	public static function should_retry( $attempts ) {
		return (int) $attempts < self::MAX_TRIES;
	}

	/**
	 * Every delay of a full run of failures, for the screens and the tests.
	 *
	 * @return int[]
	 */
	public static function schedule() {
		$out = array();
		for ( $n = 1; $n < self::MAX_TRIES; $n++ ) {
			$out[] = self::delay( $n );
		}
		return $out;
	}
}
