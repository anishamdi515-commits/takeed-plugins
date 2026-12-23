<?php
/**
 * CSV export of the findings.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the CSV of the findings that match the inbox filters. Read-only: it never changes a finding or an order.
 */
final class Takpm_Export {

	/**
	 * Rows read from the table per round trip.
	 */
	const CHUNK = 200;

	/**
	 * Hard stop, so a very large table cannot exhaust memory or time.
	 */
	const MAX_ROWS = 50000;

	/**
	 * The header row.
	 *
	 * @return array
	 */
	public static function columns() {
		return array(
			__( 'Finding ID', 'takeed-payment-monitor' ),
			__( 'Order', 'takeed-payment-monitor' ),
			__( 'Gateway', 'takeed-payment-monitor' ),
			__( 'Money at risk', 'takeed-payment-monitor' ),
			__( 'Currency', 'takeed-payment-monitor' ),
			__( 'Check', 'takeed-payment-monitor' ),
			__( 'Reason', 'takeed-payment-monitor' ),
			__( 'Status', 'takeed-payment-monitor' ),
			__( 'Since', 'takeed-payment-monitor' ),
			__( 'First seen', 'takeed-payment-monitor' ),
			__( 'Last seen', 'takeed-payment-monitor' ),
		);
	}

	/**
	 * A text cell that a spreadsheet will not run as a formula (CSV injection): a leading = + - @ tab or CR gets a quote.
	 *
	 * @param mixed $value Cell.
	 * @return string
	 */
	public static function safe( $value ) {
		$value = str_replace( array( "\r\n", "\r", "\n" ), ' ', (string) $value );
		if ( '' !== $value && false !== strpos( "=+-@\t", $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * One finding as a CSV row.
	 *
	 * @param array $row    Finding (decoded by Takpm_Store).
	 * @param array $labels Check labels.
	 * @param array $states State labels.
	 * @return array
	 */
	public static function row( array $row, array $labels, array $states ) {
		return array(
			(int) $row['id'],
			$row['order_id'] ? (int) $row['order_id'] : '',
			self::safe( $row['gateway_title'] ),
			number_format( (float) $row['amount'], 2, '.', '' ),
			self::safe( $row['currency'] ),
			self::safe( isset( $labels[ $row['check_id'] ] ) ? $labels[ $row['check_id'] ] : $row['check_id'] ),
			self::safe( Takpm_Messages::reason( $row ) ),
			self::safe( isset( $states[ $row['state'] ] ) ? $states[ $row['state'] ] : $row['state'] ),
			Takpm_Clock::display( $row['since'] ),
			Takpm_Clock::display( $row['first'] ),
			Takpm_Clock::display( $row['last'] ),
		);
	}

	/**
	 * One CSV line.
	 *
	 * @param array $fields Cells.
	 * @return string
	 */
	public static function line( array $fields ) {
		$out = array();
		foreach ( $fields as $field ) {
			$field = (string) $field;
			$out[] = ( false !== strpbrk( $field, ",\"\n\r" ) ) ? '"' . str_replace( '"', '""', $field ) . '"' : $field;
		}
		return implode( ',', $out ) . "\r\n";
	}

	/**
	 * The whole file as a generator of chunks: a UTF-8 mark (so Excel reads Arabic), the header, then the rows.
	 *
	 * @param array $filters state, gateway, check (as Takpm_Admin::filters()).
	 * @return Generator
	 */
	public static function chunks( array $filters ) {
		$labels = Takpm_Checks::labels();
		$states = Takpm_Messages::states();
		yield "\xEF\xBB\xBF" . self::line( self::columns() );
		$page = 1;
		$sent = 0;
		$more = true;
		while ( $more && $sent < self::MAX_ROWS ) {
			$result = Takpm_Store::query(
				array(
					'state'    => isset( $filters['state'] ) ? $filters['state'] : '',
					'gateway'  => isset( $filters['gateway'] ) ? $filters['gateway'] : '',
					'check'    => isset( $filters['check'] ) ? $filters['check'] : '',
					'page'     => $page,
					'per_page' => self::CHUNK,
				)
			);
			$text   = '';
			foreach ( $result['rows'] as $finding ) {
				$text .= self::line( self::row( $finding, $labels, $states ) );
				++$sent;
			}
			if ( '' !== $text ) {
				yield $text;
			}
			$more = count( $result['rows'] ) === self::CHUNK;
			++$page;
		}
	}

	/**
	 * The whole file as one string (tests and small stores).
	 *
	 * @param array $filters Filters.
	 * @return string
	 */
	public static function csv( array $filters ) {
		$out = '';
		foreach ( self::chunks( $filters ) as $chunk ) {
			$out .= $chunk;
		}
		return $out;
	}

	/**
	 * File name: takeed-payment-monitor-findings-YYYY-MM-DD.csv.
	 *
	 * @return string
	 */
	public static function filename() {
		return 'takeed-payment-monitor-findings-' . wp_date( 'Y-m-d', Takpm_Clock::now() ) . '.csv';
	}

	/**
	 * Sends the file to the browser.
	 *
	 * @param array $filters Filters.
	 */
	public static function stream( array $filters ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename() . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		foreach ( self::chunks( $filters ) as $chunk ) {
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV, not HTML; cells are neutralised in safe().
		}
		exit;
	}
}
