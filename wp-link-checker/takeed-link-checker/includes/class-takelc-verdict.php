<?php
/**
 * The "3 failed checks on 3 different days" rule.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure state machine: given the stored state of a link and one classified answer, returns what to store.
 */
final class TAKELC_Verdict {

	const FAIL_DAYS = 3;

	/**
	 * Applies one answer.
	 *
	 * @param array  $row    Stored state: id, fail_days, last_fail_day (Y-m-d or ''), check_count.
	 * @param string $result_class TAKELC_Classifier class.
	 * @param int    $now    Time (timestamp).
	 * @param int    $freq   Check frequency in days.
	 * @return array Columns to store: status, fail_days, last_fail_day, next_check (timestamp), check_count.
	 */
	public static function apply( array $row, $result_class, $now, $freq ) {
		$freq      = max( 1, (int) $freq );
		$fail_days = isset( $row['fail_days'] ) ? (int) $row['fail_days'] : 0;
		$last_day  = isset( $row['last_fail_day'] ) ? (string) $row['last_fail_day'] : '';
		$checks    = isset( $row['check_count'] ) ? (int) $row['check_count'] : 0;
		$id        = isset( $row['id'] ) ? (int) $row['id'] : 0;
		$jitter    = ( $id % 360 ) * 60; // Spreads re-checks over six hours.
		$out       = array(
			'check_count' => $checks + 1,
		);

		if ( TAKELC_Classifier::FAIL !== $result_class ) {
			$out['status']        = ( TAKELC_Classifier::BLOCKED === $result_class ) ? 'blocked' : ( TAKELC_Classifier::REDIRECT === $result_class ? 'redirect' : 'ok' );
			$out['fail_days']     = 0;
			$out['last_fail_day'] = '';
			$out['next_check']    = $now + $freq * DAY_IN_SECONDS + $jitter;
			return $out;
		}

		$today = gmdate( 'Y-m-d', $now );
		if ( $today !== $last_day ) { // A second failure on the same day does not count again.
			++$fail_days;
			$last_day = $today;
		}
		$out['fail_days']     = $fail_days;
		$out['last_fail_day'] = $last_day;
		if ( $fail_days >= self::FAIL_DAYS ) {
			$out['status']     = 'broken';
			$out['next_check'] = $now + $freq * DAY_IN_SECONDS + $jitter;
		} else {
			$out['status'] = 'failing';
			// Look again tomorrow, so that the failures fall on different days.
			$out['next_check'] = (int) strtotime( $today . ' 00:00:00 UTC' ) + DAY_IN_SECONDS + 3600 + ( $id % 5 ) * 3600;
		}
		return $out;
	}
}
