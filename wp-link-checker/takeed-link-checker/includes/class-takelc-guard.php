<?php
/**
 * Limits for one batch: server load, requests per host, time.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers for the batch runner.
 */
final class TAKELC_Guard {

	const BATCH_SIZE    = 20;
	const PER_HOST      = 5;
	const TIMEOUT       = 10;
	const BATCH_SECONDS = 25;
	const MAX_LOAD      = 4.0;

	const OUTAGE_MIN_CHECKS = 5;
	const OUTAGE_RATIO      = 0.8;
	const OUTAGE_DELAY      = 3600;

	/**
	 * Whether the server is too busy for a batch.
	 *
	 * @param float|false $load 1-minute load average, or false when unknown.
	 * @param float       $max  Highest acceptable load.
	 * @return bool
	 */
	public static function is_overloaded( $load, $max = self::MAX_LOAD ) {
		return false !== $load && null !== $load && (float) $load > (float) $max;
	}

	/**
	 * Picks the URLs of one batch from the due candidates (oldest first): at most BATCH_SIZE in total and
	 * PER_HOST per host, so that no site gets hammered.
	 *
	 * @param array[] $candidates Rows with "host".
	 * @param int     $size       Batch size.
	 * @param int     $per_host   Per-host cap.
	 * @return array[]
	 */
	public static function pick( array $candidates, $size = self::BATCH_SIZE, $per_host = self::PER_HOST ) {
		$picked = array();
		$count  = array();
		foreach ( $candidates as $c ) {
			$host = isset( $c['host'] ) ? (string) $c['host'] : '';
			if ( isset( $count[ $host ] ) && $count[ $host ] >= $per_host ) {
				continue;
			}
			$count[ $host ] = isset( $count[ $host ] ) ? $count[ $host ] + 1 : 1;
			$picked[]       = $c;
			if ( count( $picked ) >= $size ) {
				break;
			}
		}
		return $picked;
	}

	/**
	 * Whether a batch looks like a problem of this server's own network instead of dead links: at least 5 checks,
	 * at least 80% of them ended with a transport error (no answer at all), and those errors hit at least two
	 * different sites (one dead site with five links is a dead site, not an outage).
	 *
	 * @param array[] $results Each: code (int), class (string), host (string).
	 * @return bool
	 */
	public static function is_local_outage( array $results ) {
		$total = count( $results );
		if ( $total < self::OUTAGE_MIN_CHECKS ) {
			return false;
		}
		$errors = array();
		foreach ( $results as $r ) {
			if ( 0 === (int) $r['code'] && TAKELC_Classifier::FAIL === $r['class'] ) {
				$errors[] = (string) $r['host'];
			}
		}
		return count( $errors ) / $total >= self::OUTAGE_RATIO && count( array_unique( $errors ) ) >= 2;
	}
}
