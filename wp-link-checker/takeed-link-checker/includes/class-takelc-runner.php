<?php
/**
 * One batch of work.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs from Action Scheduler or WP-Cron, never from a page view. One batch = one discovery step + at most
 * TAKELC_Guard::BATCH_SIZE checks, one request at a time, within a time budget, and only when the server is not busy.
 */
final class TAKELC_Runner {

	const LOCK = 'takelc_lock';

	/**
	 * Takes the lock (one batch at a time; it expires, so a crashed batch cannot block the next one).
	 *
	 * @return bool
	 */
	private static function acquire() {
		$until = time() + 120;
		if ( add_option( self::LOCK, $until, '', false ) ) {
			return true;
		}
		if ( (int) get_option( self::LOCK ) < time() ) {
			delete_option( self::LOCK );
			return add_option( self::LOCK, $until, '', false );
		}
		return false;
	}

	/**
	 * Releases the lock.
	 */
	private static function release() {
		delete_option( self::LOCK );
	}

	/**
	 * Current load average, or false when the system does not tell.
	 *
	 * @return float|false
	 */
	private static function load() {
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return false;
		}
		$l = sys_getloadavg();
		return is_array( $l ) && isset( $l[0] ) ? (float) $l[0] : false;
	}

	/**
	 * Runs one batch.
	 *
	 * @return array Summary: skipped (reason or ''), phase, checked, remaining.
	 */
	public static function run_batch() {
		$summary = array(
			'skipped'   => '',
			'phase'     => '',
			'checked'   => 0,
			'remaining' => 0,
			'outage'    => false,
		);
		if ( ! self::acquire() ) {
			$summary['skipped'] = 'locked';
			return $summary;
		}
		try {
			$now              = TAKELC_Clock::now();
			$summary['phase'] = TAKELC_Scanner::step( $now );
			$load             = apply_filters( 'takelc_load', self::load() );
			if ( TAKELC_Guard::is_overloaded( $load, (float) apply_filters( 'takelc_max_load', TAKELC_Guard::MAX_LOAD ) ) ) {
				$summary['skipped'] = 'load';
			} else {
				$started = microtime( true );
				$batch   = TAKELC_Guard::pick( TAKELC_DB::due( $now, 60 ) );
				$done    = array();
				foreach ( $batch as $row ) {
					if ( microtime( true ) - $started >= (float) apply_filters( 'takelc_batch_seconds', TAKELC_Guard::BATCH_SECONDS ) ) {
						break;
					}
					$done[] = array(
						'row'    => $row,
						'result' => TAKELC_Checker::check( $row['url'], (bool) $row['is_internal'] ),
					);
				}
				$summary['checked'] = count( $done );
				// Decide once the whole batch is known: if our own network was down, nothing in it proves a link dead.
				$outage            = TAKELC_Guard::is_local_outage(
					array_map(
						static function ( $d ) {
							return array(
								'code'  => $d['result']['code'],
								'class' => $d['result']['class'],
								'host'  => $d['row']['host'],
							);
						},
						$done
					)
				);
				$summary['outage'] = $outage;
				foreach ( $done as $d ) {
					if ( $outage && 0 === (int) $d['result']['code'] && TAKELC_Classifier::FAIL === $d['result']['class'] ) {
						self::postpone( $d['row'], $now );
					} else {
						self::store( $d['row'], $d['result'], $now );
					}
				}
			}
			$summary['remaining'] = TAKELC_DB::count_due( $now );
		} finally {
			self::release();
		}
		if ( $summary['remaining'] > 0 && '' === $summary['skipped'] ) {
			TAKELC_Scheduler::soon();
		}
		return $summary;
	}

	/**
	 * Checks one stored link now (the "Recheck" button).
	 *
	 * @param int $id Link id.
	 * @return array|null The stored row after the check.
	 */
	public static function check_now( $id ) {
		$row = TAKELC_DB::get( $id );
		if ( ! $row ) {
			return null;
		}
		$now = TAKELC_Clock::now();
		self::store( $row, TAKELC_Checker::check( $row['url'], (bool) $row['is_internal'] ), $now );
		return TAKELC_DB::get( $id );
	}

	/**
	 * Stores the verdict of one check.
	 *
	 * @param array $row    Link row.
	 * @param array $result Result of TAKELC_Checker::check().
	 * @param int   $now    Timestamp.
	 */
	private static function store( array $row, array $result, $now ) {
		$cols                 = TAKELC_Verdict::apply( $row, $result['class'], $now, (int) TAKELC_Settings::get( 'frequency' ) );
		$cols['http_code']    = $result['code'];
		$cols['reason']       = substr( $result['reason'], 0, 40 );
		$final                = TAKELC_Url::strip_userinfo( $result['final_url'] );
		$cols['final_url']    = ( $final !== $row['url'] ) ? $final : null;
		$cols['redirects']    = min( 255, $result['redirects'] );
		$cols['last_checked'] = $now;
		TAKELC_DB::update_link( $row['id'], $cols );
	}

	/**
	 * Local outage: the result is not counted (status and failed days stay as they were) and the link is looked at
	 * again in an hour.
	 *
	 * @param array $row Link row.
	 * @param int   $now Timestamp.
	 */
	private static function postpone( array $row, $now ) {
		TAKELC_DB::update_link(
			$row['id'],
			array(
				'reason'     => 'local-outage',
				'next_check' => $now + TAKELC_Guard::OUTAGE_DELAY,
			)
		);
	}
}
