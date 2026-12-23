<?php
/**
 * Instant email for a large finding.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * When a new finding (or one that came back) is at least the amount the owner chose, one plain-text email goes out at
 * once, through wp_mail() and so through the mail setup of the site. Off by default. At most MAX_PER_HOUR emails an
 * hour, so a first scan of an old store cannot flood a mailbox: the daily email still lists everything.
 */
final class Takpm_Alert {

	const LOG_OPTION = 'takpm_alert_log';

	/**
	 * Emails allowed in any 60 minutes.
	 */
	const MAX_PER_HOUR = 5;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'takpm_finding_created', array( __CLASS__, 'maybe_send' ) );
	}

	/**
	 * Called for every new or reopened finding. Returns whether an email was sent.
	 *
	 * @param array|null $finding Finding (decoded by Takpm_Store).
	 * @return bool
	 */
	public static function maybe_send( $finding ) {
		if ( ! is_array( $finding ) || ! Takpm_Settings::get( 'alert_enabled' ) ) {
			return false;
		}
		$to = (string) Takpm_Settings::get( 'alert_email' );
		if ( '' === $to || (float) $finding['amount'] < (float) Takpm_Settings::get( 'alert_amount' ) ) {
			return false;
		}
		$now = Takpm_Clock::now();
		$log = array_values(
			array_filter(
				array_map( 'intval', (array) get_option( self::LOG_OPTION, array() ) ),
				static function ( $ts ) use ( $now ) {
					return $ts > $now - HOUR_IN_SECONDS;
				}
			)
		);
		if ( count( $log ) >= self::MAX_PER_HOUR ) {
			return false;
		}
		$sent = (bool) wp_mail( $to, self::subject( $finding ), self::body( $finding ) );
		if ( $sent ) {
			$log[] = $now;
			update_option( self::LOG_OPTION, $log, false );
		}
		return $sent;
	}

	/**
	 * Subject line.
	 *
	 * @param array $finding Finding.
	 * @return string
	 */
	public static function subject( array $finding ) {
		/* translators: 1: site name, 2: amount with currency, 3: order number or gateway name. */
		return sprintf( __( '[%1$s] Payment Monitor: %2$s at risk (%3$s)', 'takeed-payment-monitor' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), Takpm_Messages::money( $finding['amount'], $finding['currency'] ), $finding['order_id'] ? '#' . $finding['order_id'] : $finding['gateway_title'] );
	}

	/**
	 * Body.
	 *
	 * @param array $finding Finding.
	 * @return string
	 */
	public static function body( array $finding ) {
		$lines   = array();
		$lines[] = __( 'A payment that does not match its order status was just found. Nothing was changed: this plugin only reports.', 'takeed-payment-monitor' );
		$lines[] = '';
		$lines[] = Takpm_Messages::reason( $finding );
		$lines[] = $finding['gateway_title'] . ' | ' . Takpm_Messages::money( $finding['amount'], $finding['currency'] );
		$url     = $finding['order_id'] ? Takpm_Orders::edit_url( $finding['order_id'] ) : '';
		if ( '' !== $url ) {
			$lines[] = $url;
		}
		$lines[] = '';
		$lines[] = __( 'Inbox:', 'takeed-payment-monitor' ) . ' ' . Takpm_Admin::url();
		return implode( "\n", $lines );
	}
}
