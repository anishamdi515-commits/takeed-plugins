<?php
/**
 * Public functions for other plugins.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records one refusal signal (what Takeed confirmation results can use).
 *
 * @param string $phone    Phone as typed.
 * @param string $email    E-mail.
 * @param int    $order_id Order id or 0.
 * @param string $source   Short source key, for example "takeed".
 * @return int Record id, 0 when nothing was stored.
 */
function takrg_record_refusal( $phone, $email = '', $order_id = 0, $source = 'api' ) {
	return TAKRG_Store::add( TAKRG_Phone::normalize( $phone, (string) TAKRG_Settings::get( 'default_country' ) ), $email, $order_id, $source );
}

/**
 * Number of refusals known for a phone and/or e-mail.
 *
 * @param string $phone Phone as typed.
 * @param string $email E-mail.
 * @return int
 */
function takrg_get_refusal_count( $phone, $email = '' ) {
	return TAKRG_Store::count( TAKRG_Phone::normalize( $phone, (string) TAKRG_Settings::get( 'default_country' ) ), TAKRG_Phone::normalize_email( $email ) );
}
