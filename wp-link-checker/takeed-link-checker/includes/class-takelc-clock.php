<?php
/**
 * Time source (replaceable in tests).
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * One place to ask "what time is it", so that the three-day rule can be tested without waiting three days.
 */
final class TAKELC_Clock {

	/**
	 * Current time (timestamp).
	 *
	 * @return int
	 */
	public static function now() {
		return (int) apply_filters( 'takelc_now', time() );
	}
}
