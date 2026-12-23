<?php
/**
 * Weekly e-mail.
 *
 * @package TakeedLinkChecker
 */

defined( 'ABSPATH' ) || exit;

/**
 * One short e-mail a week to the site administrator, and only when there are broken links.
 */
final class TAKELC_Mailer {

	/**
	 * Sends the digest.
	 *
	 * @return bool Whether an e-mail was sent.
	 */
	public static function send_digest() {
		if ( ! TAKELC_Settings::get( 'email' ) ) {
			return false;
		}
		$counts = TAKELC_DB::counts();
		if ( $counts['broken'] < 1 ) {
			return false;
		}
		$lines = array();
		foreach ( TAKELC_DB::page( 'broken', 1, 20 ) as $row ) {
			$first   = TAKELC_DB::instances_of( $row['id'], 1 );
			$lines[] = '- ' . $row['url'] . ( $first ? ' (' . self::source_label( $first[0] ) . ')' : '' );
		}
		$body = sprintf(
			/* translators: 1: number of broken links, 2: site name. */
			_n( '%1$d broken link was found on %2$s:', '%1$d broken links were found on %2$s:', $counts['broken'], 'takeed-link-checker' ),
			$counts['broken'],
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		) . "\n\n" . implode( "\n", $lines ) . "\n\n" . __( 'Review and fix them here:', 'takeed-link-checker' ) . "\n" . admin_url( 'tools.php?page=' . TAKELC_Admin::SLUG . '&tab=broken' ) . "\n";
		/* translators: %s: site name. */
		$subject = sprintf( __( '[%s] Broken links', 'takeed-link-checker' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		return (bool) wp_mail( get_option( 'admin_email' ), $subject, $body );
	}

	/**
	 * Short name of the place that holds a link.
	 *
	 * @param array $instance Instance row.
	 * @return string
	 */
	public static function source_label( array $instance ) {
		if ( 'post' === $instance['source_type'] ) {
			$title = get_the_title( (int) $instance['source_id'] );
			return '' !== $title ? $title : '#' . $instance['source_id'];
		}
		if ( 'menu' === $instance['source_type'] ) {
			return __( 'Menu', 'takeed-link-checker' );
		}
		return __( 'Widget', 'takeed-link-checker' );
	}
}
