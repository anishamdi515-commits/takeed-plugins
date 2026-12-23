<?php
/**
 * COD packing slip: buttons, bulk action and the print endpoint.
 *
 * @package CodConfirm\WP
 */

namespace CodConfirm\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Admin side of the packing slip. Printing runs on admin_init of /wp-admin/admin.php?codcw_print_slips=1: logged-in
 * users only (WordPress sends the others to the login page), a nonce on every URL, the capability checked for the
 * request and for each order. admin-post.php is not used: the bulk action redirect of the order list removes the
 * "action" argument that admin-post.php needs.
 */
class Slip_Controller {

	const ARG        = 'codcw_print_slips';
	const NONCE      = 'codcw_print_slips';
	const CAPABILITY = 'edit_shop_orders';
	const BULK       = 'codcw_print_slips';
	/** At most this many slips per print, so one request stays small. */
	const MAX_ORDERS = 100;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hooks: the button on the order screen, the bulk action of both order lists, the print endpoint.
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'maybe_print' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'order_button' ) );
		// Classic (posts) order list and HPOS order list.
		add_filter( 'bulk_actions-edit-shop_order', array( $this, 'add_bulk_action' ) );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'add_bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle_bulk_action' ), 10, 3 );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_bulk_action' ), 10, 3 );
	}

	/**
	 * Print URL (nonce included) for some orders.
	 *
	 * @param int[]       $ids  Order IDs.
	 * @param string|null $lang Language override, null for the setting.
	 * @return string
	 */
	public function print_url( array $ids, $lang = null ) {
		$args = array(
			self::ARG  => 1,
			'ids'      => implode( ',', array_map( 'absint', $ids ) ),
			'_wpnonce' => wp_create_nonce( self::NONCE ),
		);
		if ( null !== $lang ) {
			$args['lang'] = Slip_Strings::language( $lang );
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * "Print packing slip" on the order edit screen (classic and HPOS), with the three languages.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function order_button( $order ) {
		if ( ! is_object( $order ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$id   = (int) $order->get_id();
		$name = array(
			'ar' => 'العربية',
			'fr' => 'Français',
			'en' => 'English',
		);
		?>
		<p class="form-field form-field-wide codcw-slip">
			<a class="button" target="_blank" rel="noopener" href="<?php echo esc_url( $this->print_url( array( $id ) ) ); ?>"><?php esc_html_e( 'Print packing slip', 'takeed-cod-order-confirmation' ); ?></a>
			<span class="description">
				<?php foreach ( $name as $code => $label ) : ?>
					<a target="_blank" rel="noopener" href="<?php echo esc_url( $this->print_url( array( $id ), $code ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</span>
		</p>
		<?php
	}

	/**
	 * Adds "Print packing slips" to the bulk actions.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function add_bulk_action( $actions ) {
		$actions               = is_array( $actions ) ? $actions : array();
		$actions[ self::BULK ] = __( 'Print packing slips', 'takeed-cod-order-confirmation' );
		return $actions;
	}

	/**
	 * Bulk action: send the browser to the print page.
	 *
	 * @param string $redirect Redirect URL WooCommerce would use.
	 * @param string $action   Chosen bulk action.
	 * @param array  $ids      Selected order IDs.
	 * @return string
	 */
	public function handle_bulk_action( $redirect, $action, $ids ) {
		if ( self::BULK !== $action ) {
			return $redirect;
		}
		$ids = self::ids( $ids );
		return $ids ? $this->print_url( $ids ) : $redirect;
	}

	/**
	 * Runs on admin_init: prints when the request is a print link, else does nothing.
	 */
	public function maybe_print() {
		// Only looks whether this is a print request; print_slips() verifies the nonce before anything else.
		if ( isset( $_GET[ self::ARG ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->print_slips();
		}
	}

	/**
	 * The print endpoint (/wp-admin/admin.php?codcw_print_slips=1&ids=...&_wpnonce=...).
	 */
	public function print_slips() {
		$query = $this->query();
		$deny  = $this->check( $query );
		if ( $deny ) {
			wp_die( esc_html( $deny[1] ), '', array( 'response' => (int) $deny[0] ) );
		}
		$orders = $this->orders( $query['ids'] );
		if ( ! $orders ) {
			wp_die( esc_html__( 'No order to print. Select orders you are allowed to edit.', 'takeed-cod-order-confirmation' ), '', array( 'response' => 404 ) );
		}
		$lang  = $this->language( $query['lang'] );
		$slips = array();
		foreach ( $orders as $order ) {
			$slips[] = Slip::build( $order, $lang );
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'Referrer-Policy: no-referrer' );
			nocache_headers();
		}
		Slip_Renderer::page( $slips, $lang, $this->logo() );
		$this->finish();
	}

	/**
	 * Ends the request. Overridden in tests.
	 */
	protected function finish() {
		exit;
	}

	/**
	 * The request values, not yet trusted.
	 *
	 * @return array{nonce:string, ids:string, lang:string}
	 */
	private function query() {
		// The nonce is verified in check(), before anything else is done with these values.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		return array(
			'nonce' => isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '',
			'ids'   => isset( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '',
			'lang'  => isset( $_GET['lang'] ) ? sanitize_text_field( wp_unslash( $_GET['lang'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Nonce and capability. Returns array( http status, message ) to refuse, null to go on.
	 *
	 * @param array $query Request values from query().
	 * @return array|null
	 */
	public function check( array $query ) {
		if ( ! wp_verify_nonce( $query['nonce'], self::NONCE ) ) {
			return array( 403, __( 'This print link has expired or is not valid. Open the order again and click "Print packing slip".', 'takeed-cod-order-confirmation' ) );
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return array( 403, __( 'You do not have permission to print orders.', 'takeed-cod-order-confirmation' ) );
		}
		return null;
	}

	/**
	 * Order IDs from "12,15,x,-3,12": positive integers once each, at most MAX_ORDERS.
	 *
	 * @param mixed $raw Comma separated string or array.
	 * @return int[]
	 */
	public static function ids( $raw ) {
		$parts = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		$out   = array();
		foreach ( $parts as $part ) {
			$part = trim( (string) $part );
			if ( '' !== $part && ctype_digit( $part ) && (int) $part > 0 ) {
				$out[ (int) $part ] = (int) $part;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_ORDERS );
	}

	/**
	 * The orders of these IDs that exist, are real orders and that the user may edit; the others are skipped.
	 *
	 * @param string|array $raw IDs.
	 * @return \WC_Order[]
	 */
	public function orders( $raw ) {
		$orders = array();
		foreach ( self::ids( $raw ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order || ! is_a( $order, 'WC_Order' ) || 'shop_order' !== $order->get_type() || ! $this->can_edit( $id ) ) {
				continue;
			}
			$orders[] = $order;
		}
		return $orders;
	}

	/**
	 * Whether the user may edit this order.
	 *
	 * @param int $id Order ID.
	 * @return bool
	 */
	protected function can_edit( $id ) {
		return current_user_can( self::CAPABILITY ) && current_user_can( 'edit_shop_order', $id );
	}

	/**
	 * Language of this print: the "lang" argument when valid, else the setting.
	 *
	 * @param string $override Value of the lang argument.
	 * @return string
	 */
	public function language( $override ) {
		$override = strtolower( trim( (string) $override ) );
		if ( in_array( $override, Slip_Strings::LANGUAGES, true ) ) {
			return $override;
		}
		return Slip_Strings::language( $this->settings->get( 'slip_language' ) );
	}

	/**
	 * The site's own logo URL, '' when the site has none.
	 *
	 * @return string
	 */
	private function logo() {
		$id = (int) get_theme_mod( 'custom_logo' );
		if ( $id <= 0 ) {
			return '';
		}
		$url = wp_get_attachment_image_url( $id, 'medium' );
		return $url ? (string) $url : '';
	}
}
