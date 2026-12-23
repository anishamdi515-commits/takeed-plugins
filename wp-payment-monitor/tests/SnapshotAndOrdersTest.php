<?php
final class SnapshotAndOrdersTest extends Takpm_TestCase {

	// ---------------------------------------------------------------- snapshot

	public function test_the_snapshot_of_an_order() {
		$o = $this->order( 41, array( 'status' => 'on-hold', 'total' => '59.90', 'currency' => 'TND', 'payment_method' => 'Mollie', 'payment_title' => 'Mollie <b>Pay</b>', 'txn' => ' tr_123 ', 'paid' => self::NOW - 600, 'refunded' => '10.50', 'age' => 90, 'created_ago' => 100 ) );
		$s = Takpm_Snapshot::from_order( $o );
		$this->assertSame( 41, $s['id'] );
		$this->assertSame( 'on-hold', $s['status'] );
		$this->assertSame( 'mollie', $s['gateway'] );
		$this->assertSame( 'Mollie Pay', $s['gateway_title'] );
		$this->assertSame( 59.9, $s['total'] );
		$this->assertSame( 59.9, $s['paid_amount'] );
		$this->assertSame( 'TND', $s['currency'] );
		$this->assertSame( 'tr_123', $s['txn'] );
		$this->assertSame( self::NOW - 600, $s['paid'] );
		$this->assertSame( 10.5, $s['refunded'] );
		$this->assertSame( self::NOW - 90 * 60, $s['modified'] );
		$this->assertSame( self::NOW - 100 * 60, $s['created'] );
		$this->assertSame( 'checkout', $s['created_via'] );
	}

	public function test_an_unpaid_order_has_paid_zero() {
		$this->assertSame( 0, Takpm_Snapshot::from_order( $this->order( 1 ) )['paid'] );
	}

	public function test_the_status_prefix_is_removed() {
		$this->assertSame( 'pending', Takpm_Snapshot::from_order( $this->order( 1, array( 'status' => 'wc-pending' ) ) )['status'] );
	}

	public function test_a_negative_refund_total_is_zero() {
		$this->assertSame( 0.0, Takpm_Snapshot::from_order( $this->order( 1, array( 'refunded' => '-3' ) ) )['refunded'] );
	}

	public function test_times_are_unix_times_so_the_site_time_zone_changes_nothing() {
		// The same instant, expressed through three different time zones, is the same snapshot.
		$instant = self::NOW - 3600;
		$orders  = array();
		foreach ( array( 'UTC', 'Pacific/Auckland', 'America/Los_Angeles', 'Asia/Kolkata' ) as $i => $tz ) {
			WPStub::$options['timezone_string'] = $tz;
			$local  = ( new DateTimeImmutable( '@' . $instant ) )->setTimezone( new DateTimeZone( $tz ) );
			$parsed = new DateTimeImmutable( $local->format( 'Y-m-d H:i:s' ), new DateTimeZone( $tz ) );
			$order  = $this->order( 100 + $i, array( 'created' => $parsed->getTimestamp(), 'modified' => $parsed->getTimestamp() ) );
			$orders[ $tz ] = Takpm_Snapshot::from_order( $order );
			$this->assertSame( $instant, $orders[ $tz ]['created'], $tz );
		}
		$ages = array_map( function ( $s ) { return self::NOW - $s['modified']; }, $orders );
		$this->assertSame( array( 3600 ), array_values( array_unique( $ages ) ) );
	}

	public function test_a_filter_can_set_the_paid_amount_and_adjust_the_snapshot() {
		add_filter( 'takpm_paid_amount', function ( $amount, $order ) { return 25.0; }, 10, 2 );
		add_filter( 'takpm_snapshot', function ( $snap, $order ) { $snap['gateway_title'] = 'Renamed'; return $snap; }, 10, 2 );
		$s = Takpm_Snapshot::from_order( $this->order( 1 ) );
		$this->assertSame( 25.0, $s['paid_amount'] );
		$this->assertSame( 'Renamed', $s['gateway_title'] );
	}

	public function test_a_broken_snapshot_filter_cannot_remove_fields() {
		add_filter( 'takpm_snapshot', function () { return 'oops'; } );
		$this->assertSame( 'pending', Takpm_Snapshot::from_order( $this->order( 1 ) )['status'] );
		WPStub::$filters = array();
		add_filter( 'takpm_snapshot', function () { return array( 'status' => 'x' ); } );
		$s = Takpm_Snapshot::from_order( $this->order( 2 ) );
		$this->assertSame( 'x', $s['status'] );
		$this->assertSame( 2, $s['id'] );
	}

	public function test_the_snapshot_never_writes_to_the_order() {
		Takpm_Snapshot::from_order( $this->order( 1 ) );
		$this->assertSame( array(), WPStub::$writes );
	}

	// ---------------------------------------------------------------- orders source

	public function test_recent_ids_uses_the_order_api_only_and_pages_by_offset() {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->order( $i, array( 'created_ago' => 60 * $i ) );
		}
		$this->order( 99, array( 'created_ago' => 60 * 24 * 40 ) ); // older than the window
		$source = new Takpm_Orders();
		$since  = self::NOW - 30 * 86400;
		$this->assertSame( array( 1, 2 ), $source->recent_ids( $since, 0, 2 ) );
		$this->assertSame( array( 3, 4 ), $source->recent_ids( $since, 2, 2 ) );
		$this->assertSame( array( 5 ), $source->recent_ids( $since, 4, 2 ) );
		$args = WPStub::$wc_calls[0];
		$this->assertSame( 'ids', $args['return'] );
		$this->assertSame( 'ID', $args['orderby'] );
		$this->assertSame( 'ASC', $args['order'] );
		$this->assertSame( 'shop_order', $args['type'] );
		// Nothing that only works on one order storage: no meta_query, no post arguments.
		foreach ( array( 'meta_query', 'meta_key', 'post_type', 'post_status', 'date_query', 'wpdb' ) as $post_only ) {
			$this->assertArrayNotHasKey( $post_only, $args );
		}
	}

	public function test_the_checkout_draft_status_is_not_scanned_but_custom_statuses_are() {
		$source = new Takpm_Orders();
		$this->assertNotContains( 'wc-checkout-draft', $source->statuses() );
		$this->assertContains( 'wc-pending', $source->statuses() );
		add_filter( 'takpm_scanned_statuses', function ( $s ) { $s[] = 'wc-awaiting'; return $s; } );
		$this->assertContains( 'wc-awaiting', $source->statuses() );
	}

	public function test_orders_outside_the_scan_window_are_not_listed() {
		$this->order( 1, array( 'created_ago' => 10 ) );
		$this->order( 2, array( 'created_ago' => 60 * 24 * 31 ) );
		$this->assertSame( array( 1 ), ( new Takpm_Orders() )->recent_ids( self::NOW - 30 * 86400, 0, 50 ) );
	}

	public function test_a_refund_object_is_not_a_snapshot() {
		WPStub::$orders[77] = new WC_Order_Refund();
		$this->assertNull( ( new Takpm_Orders() )->snapshot( 77 ) );
		$this->assertNull( ( new Takpm_Orders() )->snapshot( 12345 ), 'deleted order' );
	}

	public function test_find_by_transaction_returns_the_other_orders_with_the_same_id_only() {
		$this->order( 1, array( 'txn' => 'T1' ) );
		$this->order( 2, array( 'txn' => 'T1' ) );
		$this->order( 3, array( 'txn' => 'T2' ) );
		$this->order( 4, array( 'txn' => 'T1', 'status' => 'trash' ) );
		$found = ( new Takpm_Orders() )->find_by_transaction( 'T1', 1 );
		$this->assertSame( array( 2 ), array_column( $found, 'id' ) );
	}

	public function test_a_store_that_ignores_the_transaction_query_argument_gives_no_false_duplicates() {
		$this->order( 1, array( 'txn' => 'T1' ) );
		$this->order( 2, array( 'txn' => 'OTHER' ) );
		WPStub::$ignore_args = array( 'transaction_id' ); // wc_get_orders() now returns every order
		$this->assertSame( array(), ( new Takpm_Orders() )->find_by_transaction( 'T1', 1 ), 'the snapshot is compared too' );
	}

	public function test_hold_minutes_follow_the_woocommerce_settings() {
		$source = new Takpm_Orders();
		$this->assertSame( 60, $source->hold_minutes() );
		WPStub::$options['woocommerce_hold_stock_minutes'] = '120';
		$this->assertSame( 120, $source->hold_minutes() );
		WPStub::$options['woocommerce_hold_stock_minutes'] = '0';
		$this->assertSame( 0, $source->hold_minutes() );
		WPStub::$options['woocommerce_hold_stock_minutes'] = '60';
		WPStub::$options['woocommerce_manage_stock'] = 'no';
		$this->assertSame( 0, $source->hold_minutes(), 'WooCommerce never cancels unpaid orders without stock management' );
	}

	public function test_gateway_ids_are_the_enabled_gateways() {
		WPStub::$gateways = array( 'stripe' => (object) array( 'enabled' => 'yes' ), 'paypal' => (object) array( 'enabled' => 'no' ), 'cod' => (object) array( 'enabled' => 'yes' ) );
		$this->assertSame( array( 'stripe', 'cod' ), ( new Takpm_Orders() )->gateway_ids() );
	}

	public function test_gateway_stats_count_orders_and_payments_in_the_window_and_the_baseline() {
		// Window = the last 6 hours; baseline = the 7 days before it.
		$this->order( 1, array( 'created_ago' => 60, 'age' => 60, 'status' => 'pending', 'total' => '40', 'txn' => '' ) );
		$this->order( 2, array( 'created_ago' => 120, 'age' => 100, 'status' => 'on-hold', 'total' => '60', 'txn' => '' ) );
		$this->order( 3, array( 'created_ago' => 200, 'age' => 200, 'status' => 'pending', 'total' => '10', 'txn' => '' ) );
		$this->order( 4, array( 'created_ago' => 60 * 24, 'age' => 60 * 24, 'status' => 'completed', 'paid_ago' => 60 * 24 ) ); // baseline
		$this->order( 5, array( 'created_ago' => 60 * 48, 'age' => 60 * 48, 'status' => 'completed', 'paid_ago' => 60 * 48 ) ); // baseline
		$this->order( 6, array( 'created_ago' => 60 * 24 * 9, 'age' => 60 * 24 * 9, 'status' => 'completed', 'paid_ago' => 60 * 24 * 9 ) ); // too old
		$this->order( 7, array( 'created_ago' => 30, 'age' => 30, 'status' => 'processing', 'payment_method' => 'cod', 'paid_ago' => 20 ) ); // other gateway
		$stats = ( new Takpm_Orders() )->gateway_stats( 'stripe', self::NOW, 6, 7 );
		$this->assertSame( 3, $stats['created'] );
		$this->assertSame( 0, $stats['paid'] );
		$this->assertSame( 2, $stats['baseline_paid'] );
		$this->assertSame( 110.0, $stats['unpaid_amount'] );
		$this->assertSame( 'USD', $stats['currency'] );
		$this->assertSame( self::NOW - 6 * 3600, $stats['since'] );
		$paid = ( new Takpm_Orders() )->gateway_stats( 'cod', self::NOW, 6, 7 );
		$this->assertSame( 1, $paid['paid'] );
	}

	public function test_edit_url_of_an_order_and_of_a_deleted_one() {
		$this->order( 5 );
		$this->assertStringContainsString( 'id=5', Takpm_Orders::edit_url( 5 ) );
		$this->assertSame( '', Takpm_Orders::edit_url( 404 ) );
	}

	public function test_reading_orders_writes_nothing() {
		$this->order( 1 );
		$source = new Takpm_Orders();
		$source->recent_ids( 0, 0, 10 );
		$source->snapshot( 1 );
		$source->find_by_transaction( 'x', 1 );
		$source->gateway_stats( 'stripe', self::NOW, 6, 7 );
		$this->assertSame( array(), WPStub::$writes );
	}
}
