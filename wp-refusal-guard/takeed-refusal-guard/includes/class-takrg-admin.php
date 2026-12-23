<?php
/**
 * Admin: settings page, list management, CSV, orders column.
 *
 * @package TakeedRefusalGuard
 */

defined( 'ABSPATH' ) || exit;

/**
 * Everything under WooCommerce > Refusal Guard, plus the "COD risk" orders column.
 */
final class TAKRG_Admin {

	const SLUG         = 'takrg-settings';
	const CAP          = 'manage_woocommerce';
	const MAX_CSV_ROWS = 5000;
	const MAX_CSV_SIZE = 1048576;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'option_page_capability_takrg_settings_group', array( __CLASS__, 'capability' ) );
		add_action( 'admin_post_takrg_add', array( __CLASS__, 'handle_add' ) );
		add_action( 'admin_post_takrg_remove', array( __CLASS__, 'handle_remove' ) );
		add_action( 'admin_post_takrg_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_takrg_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_takrg_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_takrg_rule_add', array( __CLASS__, 'handle_rule_add' ) );
		add_action( 'admin_post_takrg_rule_delete', array( __CLASS__, 'handle_rule_delete' ) );
		add_action( 'admin_post_takrg_scan', array( __CLASS__, 'handle_scan' ) );
		add_action( 'admin_post_takrg_breaker_reset', array( __CLASS__, 'handle_breaker_reset' ) );
		add_action( 'admin_notices', array( __CLASS__, 'breaker_notice' ) );
		// Orders list: legacy (posts) screen and HPOS screen.
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'legacy_column' ), 10, 2 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'hpos_column' ), 10, 2 );
	}

	/**
	 * Capability that may save the settings through options.php.
	 *
	 * @return string
	 */
	public static function capability() {
		return self::CAP;
	}

	/**
	 * WooCommerce submenu.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Refusal Guard', 'takeed-refusal-guard' ), __( 'Refusal Guard', 'takeed-refusal-guard' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Small layout rules for the settings screen: the forms wrap on narrow screens and the wide tables
	 * scroll inside their box instead of pushing the whole page sideways.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function assets( $hook ) {
		if ( 'woocommerce_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_add_inline_style(
			'common',
			'.takrg-inline{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px}.takrg-inline input.regular-text{max-width:100%}.takrg-scroll{max-width:100%;overflow-x:auto}.takrg-scroll table{min-width:520px}'
		);
	}

	/**
	 * Settings API registration.
	 */
	public static function register_settings() {
		register_setting(
			'takrg_settings_group',
			TAKRG_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'TAKRG_Settings', 'sanitize' ),
				'default'           => TAKRG_Settings::defaults(),
			)
		);
	}

	/**
	 * Column "COD risk".
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function add_column( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out['takrg_risk'] = __( 'COD risk', 'takeed-refusal-guard' );
			}
		}
		if ( ! isset( $out['takrg_risk'] ) ) {
			$out['takrg_risk'] = __( 'COD risk', 'takeed-refusal-guard' );
		}
		return $out;
	}

	/**
	 * Legacy orders screen cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order id.
	 */
	public static function legacy_column( $column, $post_id ) {
		if ( 'takrg_risk' === $column ) {
			self::print_cell( wc_get_order( $post_id ) );
		}
	}

	/**
	 * HPOS orders screen cell.
	 *
	 * @param string          $column Column key.
	 * @param WC_Order|object $order  Order.
	 */
	public static function hpos_column( $column, $order ) {
		if ( 'takrg_risk' === $column ) {
			self::print_cell( $order );
		}
	}

	/**
	 * Prints the refusal count of an order's customer.
	 *
	 * @param WC_Order|false $order Order.
	 */
	private static function print_cell( $order ) {
		if ( ! $order ) {
			return;
		}
		list( $phone, $email ) = TAKRG_Recorder::identity( $order );
		$count                 = TAKRG_Store::count( $phone, $email );
		if ( $count > 0 ) {
			echo '<strong class="takrg-risk-count">' . esc_html( (string) $count ) . '</strong>';
		} else {
			echo '<span aria-hidden="true">&ndash;</span><span class="screen-reader-text">' . esc_html__( 'No refusals', 'takeed-refusal-guard' ) . '</span>';
		}
	}

	/**
	 * Common guard for every admin-post action.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'takeed-refusal-guard' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirects back to the settings page with a message key.
	 *
	 * @param string $msg  Message key (see messages()).
	 * @param int    $num  Optional number shown in the message.
	 */
	private static function back( $msg, $num = 0 ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::SLUG,
					'takrg_msg' => $msg,
					'takrg_num' => (int) $num,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Manual add: one or more records for a phone number and/or an e-mail.
	 */
	public static function handle_add() {
		self::guard( 'takrg_add' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$country = TAKRG_Recorder::country_for( isset( $_POST['takrg_country'] ) ? sanitize_text_field( wp_unslash( $_POST['takrg_country'] ) ) : '' );
		$phone   = TAKRG_Phone::normalize( isset( $_POST['takrg_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['takrg_phone'] ) ) : '', $country );
		$email   = TAKRG_Phone::normalize_email( isset( $_POST['takrg_email'] ) ? sanitize_text_field( wp_unslash( $_POST['takrg_email'] ) ) : '' );
		$times   = max( 1, min( 20, isset( $_POST['takrg_times'] ) ? absint( $_POST['takrg_times'] ) : 1 ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' === $phone && '' === $email ) {
			self::back( 'invalid' );
		}
		$added = 0;
		for ( $i = 0; $i < $times; $i++ ) {
			$added += TAKRG_Store::add( $phone, $email, 0, 'manual' ) ? 1 : 0;
		}
		self::back( 'added', $added );
	}

	/**
	 * Manual remove: every record of a phone number and/or an e-mail.
	 */
	public static function handle_remove() {
		self::guard( 'takrg_remove' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$country = TAKRG_Recorder::country_for( isset( $_POST['takrg_country'] ) ? sanitize_text_field( wp_unslash( $_POST['takrg_country'] ) ) : '' );
		$phone   = TAKRG_Phone::normalize( isset( $_POST['takrg_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['takrg_phone'] ) ) : '', $country );
		$email   = TAKRG_Phone::normalize_email( isset( $_POST['takrg_email'] ) ? sanitize_text_field( wp_unslash( $_POST['takrg_email'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' === $phone && '' === $email ) {
			self::back( 'invalid' );
		}
		self::back( 'removed', TAKRG_Store::delete_by_identity( $phone, $email ) );
	}

	/**
	 * Delete one record.
	 */
	public static function handle_delete() {
		self::guard( 'takrg_delete' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		TAKRG_Store::delete( isset( $_POST['takrg_id'] ) ? absint( $_POST['takrg_id'] ) : 0 );
		self::back( 'removed', 1 );
	}

	/**
	 * CSV export: phone;email;order_id;source;date (comma separated, formula characters neutralised).
	 */
	public static function handle_export() {
		self::guard( 'takrg_export' );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="takeed-refusal-guard-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$lines   = array( 'phone,email,order_id,source,date' );
		$total   = TAKRG_Store::total();
		$batches = (int) ceil( $total / 500 );
		for ( $i = 0; $i < $batches; $i++ ) {
			foreach ( TAKRG_Store::all( 500, $i * 500 ) as $r ) {
				$lines[] = implode( ',', array_map( array( __CLASS__, 'csv_cell' ), array( $r['phone'], $r['email'], $r['order_id'], $r['source'], $r['created_at'] ) ) );
			}
		}
		echo implode( "\n", $lines ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV (not HTML): every cell is quoted by csv_cell().
		exit;
	}

	/**
	 * One safe CSV cell.
	 *
	 * @param string|int $value Cell value.
	 * @return string
	 */
	public static function csv_cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && false !== strpos( '=+-@', $value[0] ) ) {
			$value = "'" . $value;
		}
		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/**
	 * Parses CSV text into rows of array( phone, email ). A header row is recognised and skipped; a row with
	 * one column is a phone number or an e-mail address.
	 *
	 * @param string $text CSV text.
	 * @return array[]
	 */
	public static function parse_csv( $text ) {
		$rows = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $i => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$cells = str_getcsv( $line, ',', '"', '\\' );
			if ( 0 === count( $rows ) && 'phone' === strtolower( trim( (string) $cells[0] ) ) ) {
				continue;
			}
			$phone = isset( $cells[0] ) ? trim( (string) $cells[0] ) : '';
			$email = isset( $cells[1] ) ? trim( (string) $cells[1] ) : '';
			if ( 1 === count( $cells ) && false !== strpos( $phone, '@' ) ) {
				$email = $phone;
				$phone = '';
			}
			$rows[] = array( ltrim( $phone, "'" ), $email );
			if ( count( $rows ) >= self::MAX_CSV_ROWS ) {
				break;
			}
		}
		return $rows;
	}

	/**
	 * Imports CSV text. Rows already imported (same phone and e-mail) are skipped.
	 *
	 * @param string $text    CSV text.
	 * @param string $country Country for numbers without a country code.
	 * @return int Records added.
	 */
	public static function import_text( $text, $country ) {
		$added = 0;
		foreach ( self::parse_csv( $text ) as $row ) {
			$phone = TAKRG_Phone::normalize( $row[0], $country );
			$email = TAKRG_Phone::normalize_email( $row[1] );
			if ( ( '' === $phone && '' === $email ) || TAKRG_Store::import_exists( $phone, $email ) ) {
				continue;
			}
			$added += TAKRG_Store::add( $phone, $email, 0, 'import' ) ? 1 : 0;
		}
		return $added;
	}

	/**
	 * CSV import. Rows already imported (same phone and e-mail) are skipped.
	 */
	public static function handle_import() {
		self::guard( 'takrg_import' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified in guard(); the file is validated below.
		$file = isset( $_FILES['takrg_csv'] ) ? $_FILES['takrg_csv'] : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$tmp  = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		$name = isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : '';
		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) || 'csv' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) || $size <= 0 || $size > self::MAX_CSV_SIZE ) {
			self::back( 'badfile' );
		}
		$text  = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the uploaded temporary file.
		$added = self::import_text( $text, TAKRG_Recorder::country_for( '' ) );
		self::back( 'imported', $added );
	}

	/**
	 * Add an allow-list or block-list rule (exact value or wildcard pattern).
	 */
	public static function handle_rule_add() {
		self::guard( 'takrg_rule_add' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$type    = isset( $_POST['takrg_type'] ) && TAKRG_Rules::BLOCK === sanitize_key( wp_unslash( $_POST['takrg_type'] ) ) ? TAKRG_Rules::BLOCK : TAKRG_Rules::ALLOW;
		$value   = isset( $_POST['takrg_value'] ) ? sanitize_text_field( wp_unslash( $_POST['takrg_value'] ) ) : '';
		$country = TAKRG_Recorder::country_for( isset( $_POST['takrg_country'] ) ? sanitize_text_field( wp_unslash( $_POST['takrg_country'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$id = TAKRG_Rules::add( $type, $value, $country );
		TAKRG_Checkout::reset_cache();
		self::back( $id ? 'rule_added' : 'rule_invalid' );
	}

	/**
	 * Delete a rule.
	 */
	public static function handle_rule_delete() {
		self::guard( 'takrg_rule_delete' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		TAKRG_Rules::delete( isset( $_POST['takrg_id'] ) ? absint( $_POST['takrg_id'] ) : 0 );
		TAKRG_Checkout::reset_cache();
		self::back( 'removed', 1 );
	}

	/**
	 * Turns the protection back on after the safety breaker tripped.
	 */
	public static function handle_breaker_reset() {
		self::guard( 'takrg_breaker_reset' );
		TAKRG_Breaker::reset();
		self::back( 'breaker_reset' );
	}

	/**
	 * Adds the refusals of orders that are already in a counted status (500 orders per click, newest page first).
	 * Safe to repeat: an order that already has a record is skipped.
	 */
	public static function handle_scan() {
		self::guard( 'takrg_scan' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
		$page  = isset( $_POST['takrg_page'] ) ? max( 1, absint( $_POST['takrg_page'] ) ) : 1;
		$added = 0;
		$more  = false;
		for ( $i = 0; $i < 5; $i++, $page++ ) {
			$orders = wc_get_orders(
				array(
					'status'  => TAKRG_Settings::counted_statuses(),
					'limit'   => 100,
					'paged'   => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'objects',
				)
			);
			foreach ( $orders as $order ) {
				list( $phone, $email ) = TAKRG_Recorder::identity( $order );
				$added                += TAKRG_Store::add( $phone, $email, $order->get_id(), 'scan' ) ? 1 : 0;
			}
			if ( count( $orders ) < 100 ) {
				break;
			}
			$more = true;
		}
		TAKRG_Checkout::reset_cache();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::SLUG,
					'takrg_msg' => ( $more && count( $orders ) >= 100 ) ? 'scan_more' : 'scanned',
					'takrg_num' => $added,
					'takrg_pg'  => $page,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Admin notice when the safety breaker has tripped (every admin screen, for shop managers).
	 */
	public static function breaker_notice() {
		if ( ! current_user_can( self::CAP ) || ! TAKRG_Breaker::is_tripped() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Takeed Refusal Guard switched itself to "tag only".', 'takeed-refusal-guard' ) . '</strong> '
			. esc_html__( 'More than half of the recent checkout attempts were restricted, so the plugin stopped restricting Cash on Delivery to protect your sales.', 'takeed-refusal-guard' )
			. ' <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Review and turn it back on', 'takeed-refusal-guard' ) . '</a></p></div>';
	}

	/**
	 * Notice texts by key.
	 *
	 * @param string $key Message key.
	 * @param int    $num Number.
	 * @return array array( class, text ) or empty.
	 */
	public static function message( $key, $num ) {
		switch ( $key ) {
			case 'added':
				/* translators: %d: number of records. */
				return array( 'success', sprintf( _n( '%d record added.', '%d records added.', $num, 'takeed-refusal-guard' ), $num ) );
			case 'removed':
				/* translators: %d: number of records. */
				return array( 'success', sprintf( _n( '%d record removed.', '%d records removed.', $num, 'takeed-refusal-guard' ), $num ) );
			case 'imported':
				/* translators: %d: number of records. */
				return array( 'success', sprintf( _n( '%d record imported.', '%d records imported.', $num, 'takeed-refusal-guard' ), $num ) );
			case 'rule_added':
				return array( 'success', __( 'Rule added.', 'takeed-refusal-guard' ) );
			case 'rule_invalid':
				return array( 'error', __( 'Enter an e-mail address, a phone number, or a pattern such as *@example.com or +21620* (not already in the list).', 'takeed-refusal-guard' ) );
			case 'breaker_reset':
				return array( 'success', __( 'Protection turned back on.', 'takeed-refusal-guard' ) );
			case 'scanned':
				/* translators: %d: number of records. */
				return array( 'success', sprintf( _n( 'Scan finished: %d record added.', 'Scan finished: %d records added.', $num, 'takeed-refusal-guard' ), $num ) );
			case 'scan_more':
				/* translators: %d: number of records. */
				return array( 'success', sprintf( _n( '%d record added. More orders remain: press "Continue scan".', '%d records added. More orders remain: press "Continue scan".', $num, 'takeed-refusal-guard' ), $num ) );
			case 'invalid':
				return array( 'error', __( 'Enter a valid phone number or e-mail address.', 'takeed-refusal-guard' ) );
			case 'badfile':
				return array( 'error', __( 'Choose a .csv file of 1 MB or less.', 'takeed-refusal-guard' ) );
		}
		return array();
	}

	/**
	 * Country select options.
	 *
	 * @param string $selected Selected ISO code.
	 */
	private static function country_options( $selected ) {
		$names = array(
			'TN' => __( 'Tunisia (+216)', 'takeed-refusal-guard' ),
			'MA' => __( 'Morocco (+212)', 'takeed-refusal-guard' ),
			'DZ' => __( 'Algeria (+213)', 'takeed-refusal-guard' ),
			'EG' => __( 'Egypt (+20)', 'takeed-refusal-guard' ),
			'SA' => __( 'Saudi Arabia (+966)', 'takeed-refusal-guard' ),
			'AE' => __( 'United Arab Emirates (+971)', 'takeed-refusal-guard' ),
			'KW' => __( 'Kuwait (+965)', 'takeed-refusal-guard' ),
			'QA' => __( 'Qatar (+974)', 'takeed-refusal-guard' ),
			'OM' => __( 'Oman (+968)', 'takeed-refusal-guard' ),
			'BH' => __( 'Bahrain (+973)', 'takeed-refusal-guard' ),
		);
		foreach ( $names as $iso => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $iso ), selected( $selected, $iso, false ), esc_html( $label ) );
		}
	}

	/**
	 * Settings page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'takeed-refusal-guard' ), '', array( 'response' => 403 ) );
		}
		$s = TAKRG_Settings::all();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only: a fixed message key and a page number.
		$msg   = isset( $_GET['takrg_msg'] ) ? self::message( sanitize_key( wp_unslash( $_GET['takrg_msg'] ) ), isset( $_GET['takrg_num'] ) ? absint( $_GET['takrg_num'] ) : 0 ) : array();
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$per_page = 50;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only: a page number.
		$scan_page = isset( $_GET['takrg_pg'] ) ? max( 1, absint( $_GET['takrg_pg'] ) ) : 1;
		$total     = TAKRG_Store::total();
		$rows      = TAKRG_Store::all( $per_page, ( $paged - 1 ) * $per_page );
		$statuses  = TAKRG_Settings::selectable_statuses();
		$post_url  = admin_url( 'admin-post.php' );
		$actions   = array(
			'tag'    => array( __( 'Tag only (default)', 'takeed-refusal-guard' ), __( 'Adds an order note and the meta "_takrg_risk". Nothing is blocked.', 'takeed-refusal-guard' ) ),
			'hide'   => array( __( 'Hide Cash on Delivery', 'takeed-refusal-guard' ), __( 'Cash on Delivery is not offered to this customer; other payment methods stay available.', 'takeed-refusal-guard' ) ),
			'notice' => array( __( 'Show a notice', 'takeed-refusal-guard' ), __( 'Shows a neutral message asking the customer to choose another payment method, and refuses Cash on Delivery on submit.', 'takeed-refusal-guard' ) ),
		);
		?>
		<div class="wrap takrg-wrap">
			<h1><?php esc_html_e( 'Refusal Guard', 'takeed-refusal-guard' ); ?></h1>
			<?php if ( $msg ) : ?>
				<div class="notice notice-<?php echo esc_attr( $msg[0] ); ?> is-dismissible"><p><?php echo esc_html( $msg[1] ); ?></p></div>
			<?php endif; ?>

			<?php if ( TAKRG_Breaker::is_tripped() ) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php esc_html_e( 'The safety breaker switched the plugin to "tag only".', 'takeed-refusal-guard' ); ?></strong>
						<?php esc_html_e( 'More than half of the checkout attempts in an hour were restricted. Check the activity log below, then turn the protection back on.', 'takeed-refusal-guard' ); ?></p>
					<form method="post" action="<?php echo esc_url( $post_url ); ?>">
						<input type="hidden" name="action" value="takrg_breaker_reset" />
						<?php wp_nonce_field( 'takrg_breaker_reset' ); ?>
						<p><button type="submit" class="button"><?php esc_html_e( 'Turn protection back on', 'takeed-refusal-guard' ); ?></button></p>
					</form>
				</div>
			<?php endif; ?>
			<?php if ( 'live' !== $s['mode'] ) : ?>
				<div class="notice notice-info inline"><p><strong><?php esc_html_e( 'Test mode is on.', 'takeed-refusal-guard' ); ?></strong>
					<?php esc_html_e( 'Nothing is hidden or refused: orders are only tagged, and the activity log below shows what the plugin would have done. When the log looks right, switch to Live.', 'takeed-refusal-guard' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'takrg_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Mode', 'takeed-refusal-guard' ); ?></th>
						<td>
							<fieldset>
								<label><input type="radio" name="takrg_settings[mode]" value="test" <?php checked( $s['mode'], 'test' ); ?> /> <strong><?php esc_html_e( 'Test mode (default)', 'takeed-refusal-guard' ); ?></strong></label>
								<p class="description"><?php esc_html_e( 'Only tags orders and writes what it would have done to the activity log.', 'takeed-refusal-guard' ); ?></p>
								<label><input type="radio" name="takrg_settings[mode]" value="live" <?php checked( $s['mode'], 'live' ); ?> /> <strong><?php esc_html_e( 'Live', 'takeed-refusal-guard' ); ?></strong></label>
								<p class="description"><?php esc_html_e( 'Applies the action below. A safety breaker returns to "tag only" if more than 50% of the checkout attempts in an hour (at least 5) are restricted.', 'takeed-refusal-guard' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="takrg_threshold"><?php esc_html_e( 'Refusals before acting', 'takeed-refusal-guard' ); ?></label></th>
						<td>
							<input type="number" min="1" max="100" id="takrg_threshold" name="takrg_settings[threshold]" value="<?php echo esc_attr( (string) $s['threshold'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( 'A customer (same phone number or same e-mail) with at least this many refusals is treated as a risk.', 'takeed-refusal-guard' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Action at checkout', 'takeed-refusal-guard' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( $actions as $key => $info ) : ?>
									<label><input type="radio" name="takrg_settings[action]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $s['action'], $key ); ?> /> <strong><?php echo esc_html( $info[0] ); ?></strong></label>
									<p class="description"><?php echo esc_html( $info[1] ); ?></p>
								<?php endforeach; ?>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Statuses that count as a refusal', 'takeed-refusal-guard' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( $statuses as $slug => $label ) : ?>
									<?php $plain = 0 === strpos( $slug, 'wc-' ) ? substr( $slug, 3 ) : $slug; ?>
									<label><input type="checkbox" name="takrg_settings[statuses][]" value="<?php echo esc_attr( $plain ); ?>" <?php checked( in_array( $plain, (array) $s['statuses'], true ) ); ?> /> <?php echo esc_html( $label ); ?></label><br />
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Default: only "Refused at delivery". Be careful with statuses such as Cancelled: customers cancel for many reasons.', 'takeed-refusal-guard' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="takrg_default_country"><?php esc_html_e( 'Default country', 'takeed-refusal-guard' ); ?></label></th>
						<td>
							<select id="takrg_default_country" name="takrg_settings[default_country]"><?php self::country_options( (string) $s['default_country'] ); ?></select>
							<p class="description"><?php esc_html_e( 'Used to read phone numbers typed without a country code.', 'takeed-refusal-guard' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="takrg_retention"><?php esc_html_e( 'Forget refusals after (months)', 'takeed-refusal-guard' ); ?></label></th>
						<td>
							<input type="number" min="0" max="120" id="takrg_retention" name="takrg_settings[retention]" value="<?php echo esc_attr( (string) $s['retention'] ); ?>" class="small-text" />
							<p class="description"><?php esc_html_e( '0 keeps them until you delete them. Older records and log entries are removed once a day.', 'takeed-refusal-guard' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<hr />
			<h2><?php esc_html_e( 'Add or remove a number', 'takeed-refusal-guard' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="takrg_add" />
				<?php wp_nonce_field( 'takrg_add' ); ?>
				<p class="takrg-inline">
					<label for="takrg_phone"><?php esc_html_e( 'Phone', 'takeed-refusal-guard' ); ?></label>
					<input type="text" id="takrg_phone" name="takrg_phone" class="regular-text" dir="ltr" />
					<select name="takrg_country" aria-label="<?php esc_attr_e( 'Country', 'takeed-refusal-guard' ); ?>"><?php self::country_options( (string) $s['default_country'] ); ?></select>
					<label for="takrg_email"><?php esc_html_e( 'E-mail', 'takeed-refusal-guard' ); ?></label>
					<input type="email" id="takrg_email" name="takrg_email" class="regular-text" dir="ltr" />
					<label for="takrg_times"><?php esc_html_e( 'Refusals', 'takeed-refusal-guard' ); ?></label>
					<input type="number" min="1" max="20" id="takrg_times" name="takrg_times" value="1" class="small-text" />
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Add', 'takeed-refusal-guard' ); ?></button>
				</p>
			</form>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="takrg_remove" />
				<?php wp_nonce_field( 'takrg_remove' ); ?>
				<p class="takrg-inline">
					<label for="takrg_rphone"><?php esc_html_e( 'Phone', 'takeed-refusal-guard' ); ?></label>
					<input type="text" id="takrg_rphone" name="takrg_phone" class="regular-text" dir="ltr" />
					<select name="takrg_country" aria-label="<?php esc_attr_e( 'Country', 'takeed-refusal-guard' ); ?>"><?php self::country_options( (string) $s['default_country'] ); ?></select>
					<label for="takrg_remail"><?php esc_html_e( 'E-mail', 'takeed-refusal-guard' ); ?></label>
					<input type="email" id="takrg_remail" name="takrg_email" class="regular-text" dir="ltr" />
					<button type="submit" class="button"><?php esc_html_e( 'Remove all records of this number or e-mail', 'takeed-refusal-guard' ); ?></button>
				</p>
			</form>

			<h2><?php esc_html_e( 'Allow-list and block-list', 'takeed-refusal-guard' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Allow: never act on this customer, whatever the refusals. Block: always treat this customer as having reached the threshold. Use an e-mail, a phone number, or a pattern with * such as *@example.com or +21620*.', 'takeed-refusal-guard' ); ?></p>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="takrg_rule_add" />
				<?php wp_nonce_field( 'takrg_rule_add' ); ?>
				<p class="takrg-inline">
					<select name="takrg_type" aria-label="<?php esc_attr_e( 'List', 'takeed-refusal-guard' ); ?>">
						<option value="allow"><?php esc_html_e( 'Allow', 'takeed-refusal-guard' ); ?></option>
						<option value="block"><?php esc_html_e( 'Block', 'takeed-refusal-guard' ); ?></option>
					</select>
					<input type="text" name="takrg_value" class="regular-text" dir="ltr" aria-label="<?php esc_attr_e( 'Value', 'takeed-refusal-guard' ); ?>" />
					<select name="takrg_country" aria-label="<?php esc_attr_e( 'Country', 'takeed-refusal-guard' ); ?>"><?php self::country_options( (string) $s['default_country'] ); ?></select>
					<button type="submit" class="button"><?php esc_html_e( 'Add rule', 'takeed-refusal-guard' ); ?></button>
				</p>
			</form>
			<?php $rules = TAKRG_Rules::all( 100 ); ?>
			<?php if ( $rules ) : ?>
				<div class="takrg-scroll"><table class="widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'List', 'takeed-refusal-guard' ); ?></th>
						<th><?php esc_html_e( 'Value', 'takeed-refusal-guard' ); ?></th>
						<th><?php esc_html_e( 'Date (UTC)', 'takeed-refusal-guard' ); ?></th>
						<th></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $rules as $r ) : ?>
						<tr>
							<td><?php echo 'block' === $r['type'] ? esc_html__( 'Block', 'takeed-refusal-guard' ) : esc_html__( 'Allow', 'takeed-refusal-guard' ); ?></td>
							<td dir="ltr"><?php echo esc_html( 'phone' === $r['kind'] ? '+' . $r['value'] : $r['value'] ); ?></td>
							<td><?php echo esc_html( $r['created_at'] ); ?></td>
							<td>
								<form method="post" action="<?php echo esc_url( $post_url ); ?>">
									<input type="hidden" name="action" value="takrg_rule_delete" />
									<input type="hidden" name="takrg_id" value="<?php echo esc_attr( (string) $r['id'] ); ?>" />
									<?php wp_nonce_field( 'takrg_rule_delete' ); ?>
									<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Delete', 'takeed-refusal-guard' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Count refusals from existing orders', 'takeed-refusal-guard' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="takrg_scan" />
				<input type="hidden" name="takrg_page" value="<?php echo esc_attr( (string) $scan_page ); ?>" />
				<?php wp_nonce_field( 'takrg_scan' ); ?>
				<p>
					<button type="submit" class="button"><?php echo $scan_page > 1 ? esc_html__( 'Continue scan', 'takeed-refusal-guard' ) : esc_html__( 'Scan existing orders', 'takeed-refusal-guard' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Adds a record for every order that is already in a counted status. Orders that already have a record are skipped, so it is safe to repeat.', 'takeed-refusal-guard' ); ?></p>
			</form>

			<h2><?php esc_html_e( 'Import and export', 'takeed-refusal-guard' ); ?></h2>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="takrg_import" />
				<?php wp_nonce_field( 'takrg_import' ); ?>
				<p>
					<input type="file" name="takrg_csv" accept=".csv,text/csv" />
					<button type="submit" class="button"><?php esc_html_e( 'Import CSV', 'takeed-refusal-guard' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'One row per refusal: phone,email (a header row is optional). Numbers without a country code use the default country.', 'takeed-refusal-guard' ); ?></p>
			</form>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="action" value="takrg_export" />
				<?php wp_nonce_field( 'takrg_export' ); ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Export CSV', 'takeed-refusal-guard' ); ?></button></p>
			</form>

			<h2>
				<?php
				/* translators: %d: number of stored refusal records. */
				echo esc_html( sprintf( __( 'Stored refusals (%d)', 'takeed-refusal-guard' ), $total ) );
				?>
			</h2>
			<div class="takrg-scroll"><table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Phone', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'E-mail', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Order', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Source', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Date (UTC)', 'takeed-refusal-guard' ); ?></th>
					<th></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No refusals recorded yet.', 'takeed-refusal-guard' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td dir="ltr"><?php echo '' !== $r['phone'] ? esc_html( '+' . $r['phone'] ) : '&ndash;'; ?></td>
						<td dir="ltr"><?php echo '' !== $r['email'] ? esc_html( $r['email'] ) : '&ndash;'; ?></td>
						<td><?php echo $r['order_id'] ? esc_html( '#' . $r['order_id'] ) : '&ndash;'; ?></td>
						<td><?php echo esc_html( $r['source'] ); ?></td>
						<td><?php echo esc_html( $r['created_at'] ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( $post_url ); ?>">
								<input type="hidden" name="action" value="takrg_delete" />
								<input type="hidden" name="takrg_id" value="<?php echo esc_attr( (string) $r['id'] ); ?>" />
								<?php wp_nonce_field( 'takrg_delete' ); ?>
								<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Delete', 'takeed-refusal-guard' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php
			$pages = (int) ceil( $total / $per_page );
			if ( $pages > 1 ) {
				echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
					paginate_links(
						array(
							'base'    => add_query_arg( 'paged', '%#%' ),
							'format'  => '',
							'current' => $paged,
							'total'   => $pages,
						)
					)
				) . '</div></div>';
			}
			?>

			<h2><?php esc_html_e( 'Activity log', 'takeed-refusal-guard' ); ?></h2>
			<p class="description"><?php esc_html_e( 'The last events. Customers are masked. In test mode, "Would apply" is what Live mode would have done.', 'takeed-refusal-guard' ); ?></p>
			<div class="takrg-scroll"><table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Date (UTC)', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Event', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Action', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Customer', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Refusals', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Order', 'takeed-refusal-guard' ); ?></th>
					<th><?php esc_html_e( 'Details', 'takeed-refusal-guard' ); ?></th>
				</tr></thead>
				<tbody>
				<?php $events = TAKRG_Log::all( 50 ); ?>
				<?php if ( ! $events ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'Nothing yet.', 'takeed-refusal-guard' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $events as $e ) : ?>
					<tr>
						<td><?php echo esc_html( $e['created_at'] ); ?></td>
						<td><?php echo esc_html( self::event_label( $e['event'] ) ); ?></td>
						<td><?php echo esc_html( $e['action'] ); ?></td>
						<td dir="ltr"><?php echo esc_html( $e['who'] ); ?></td>
						<td><?php echo esc_html( (string) $e['refusals'] ); ?></td>
						<td><?php echo $e['order_id'] ? esc_html( '#' . $e['order_id'] ) : '&ndash;'; ?></td>
						<td><?php echo esc_html( $e['detail'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table></div>
		</div>
		<?php
	}

	/**
	 * Readable name of a log event.
	 *
	 * @param string $event Event key.
	 * @return string
	 */
	private static function event_label( $event ) {
		$labels = array(
			'tagged'      => __( 'Order tagged', 'takeed-refusal-guard' ),
			'would_apply' => __( 'Would apply (test mode)', 'takeed-refusal-guard' ),
			'applied'     => __( 'Applied', 'takeed-refusal-guard' ),
			'breaker'     => __( 'Safety breaker', 'takeed-refusal-guard' ),
			'error'       => __( 'Error (order allowed)', 'takeed-refusal-guard' ),
		);
		return isset( $labels[ $event ] ) ? $labels[ $event ] : $event;
	}
}
