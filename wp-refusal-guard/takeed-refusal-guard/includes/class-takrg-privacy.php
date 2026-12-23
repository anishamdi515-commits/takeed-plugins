<?php
/**
 * WordPress personal data exporter and eraser.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Privacy tools for the stored refusal records.
 */
final class TAKRG_Privacy {

	const PER_PAGE = 50;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['takeed-refusal-guard'] = array(
			'exporter_friendly_name' => __( 'COD refusal records', 'takeed-refusal-guard' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['takeed-refusal-guard'] = array(
			'eraser_friendly_name' => __( 'COD refusal records', 'takeed-refusal-guard' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Phones known for an e-mail: from its records and from the customer account.
	 *
	 * @param string $email Normalised e-mail.
	 * @return string[]
	 */
	private static function phones_of( $email ) {
		$phones  = array();
		$default = (string) TAKRG_Settings::get( 'default_country' );
		foreach ( TAKRG_Store::for_person( $email, array() ) as $row ) {
			$phones[] = $row['phone'];
		}
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$phones[] = TAKRG_Phone::normalize( (string) get_user_meta( $user->ID, 'billing_phone', true ), TAKRG_Recorder::country_for( (string) get_user_meta( $user->ID, 'billing_country', true ) ) );
		}
		return array_values( array_filter( array_unique( $phones ) ) );
	}

	/**
	 * Exporter callback.
	 *
	 * @param string $email_address E-mail of the person.
	 * @param int    $page          Page, from 1.
	 * @return array
	 */
	public static function export( $email_address, $page = 1 ) {
		$email  = TAKRG_Phone::normalize_email( $email_address );
		$page   = max( 1, (int) $page );
		$rows   = $email ? TAKRG_Store::for_person( $email, self::phones_of( $email ), self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) : array();
		$export = array();
		foreach ( $rows as $row ) {
			$export[] = array(
				'group_id'          => 'takrg-refusals',
				'group_label'       => __( 'COD refusal records', 'takeed-refusal-guard' ),
				'group_description' => __( 'Refused cash-on-delivery orders remembered by Takeed Refusal Guard.', 'takeed-refusal-guard' ),
				'item_id'           => 'takrg-refusal-' . $row['id'],
				'data'              => array(
					array(
						'name'  => __( 'Phone', 'takeed-refusal-guard' ),
						'value' => $row['phone'],
					),
					array(
						'name'  => __( 'E-mail', 'takeed-refusal-guard' ),
						'value' => $row['email'],
					),
					array(
						'name'  => __( 'Order', 'takeed-refusal-guard' ),
						'value' => (string) $row['order_id'],
					),
					array(
						'name'  => __( 'Date (UTC)', 'takeed-refusal-guard' ),
						'value' => $row['created_at'],
					),
				),
			);
		}
		if ( 1 === $page && $email ) { // The person's own allow-list / block-list entries.
			foreach ( TAKRG_Rules::for_person( $email, self::phones_of( $email ) ) as $rule ) {
				$export[] = array(
					'group_id'          => 'takrg-rules',
					'group_label'       => __( 'COD allow-list and block-list entries', 'takeed-refusal-guard' ),
					'group_description' => __( 'Entries added by the shop administrator.', 'takeed-refusal-guard' ),
					'item_id'           => 'takrg-rule-' . $rule['id'],
					'data'              => array(
						array(
							'name'  => __( 'List', 'takeed-refusal-guard' ),
							'value' => $rule['type'],
						),
						array(
							'name'  => __( 'Value', 'takeed-refusal-guard' ),
							'value' => $rule['value'],
						),
						array(
							'name'  => __( 'Date (UTC)', 'takeed-refusal-guard' ),
							'value' => $rule['created_at'],
						),
					),
				);
			}
		}
		return array(
			'data' => $export,
			'done' => count( $rows ) < self::PER_PAGE,
		);
	}

	/**
	 * Eraser callback: removes every record of that e-mail and of the phones tied to it.
	 *
	 * @param string $email_address E-mail of the person.
	 * @param int    $page          Page (unused: everything is erased at once).
	 * @return array
	 */
	public static function erase( $email_address, $page = 1 ) {
		unset( $page );
		$email   = TAKRG_Phone::normalize_email( $email_address );
		$removed = 0;
		if ( $email ) {
			$phones = self::phones_of( $email );
			foreach ( $phones as $phone ) {
				$removed += TAKRG_Store::delete_by_identity( $phone, '' );
			}
			$removed += TAKRG_Store::delete_by_identity( '', $email );
			$removed += TAKRG_Rules::delete_exact( $email, $phones );
			TAKRG_Checkout::reset_cache();
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Suggested privacy policy text.
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Takeed Refusal Guard for WooCommerce',
			wp_kses_post(
				'<p class="privacy-policy-tutorial">' . __( 'Takeed Refusal Guard stores, in your own database, the phone number (digits only), the e-mail address, the order number and the date of each order that was refused at delivery, the entries you add to its allow-list and block-list, and an activity log in which customers appear masked. Nothing is sent to the plugin author or to any third party.', 'takeed-refusal-guard' ) . '</p>' .
				'<p><strong class="privacy-policy-tutorial">' . __( 'Suggested text:', 'takeed-refusal-guard' ) . '</strong> ' . __( 'If you refuse a cash-on-delivery parcel, we keep your phone number and e-mail address together with the order number so that we can offer other payment methods for your next orders. You can ask us to erase this record.', 'takeed-refusal-guard' ) . '</p>'
			)
		);
	}
}
