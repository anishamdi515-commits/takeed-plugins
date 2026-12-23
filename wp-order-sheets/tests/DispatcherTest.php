<?php
/**
 * Payload builder, transport and the send loop.
 */
class DispatcherTest extends Takeos_TestCase {

	public function test_row_has_every_column_in_the_default_order() {
		$this->connect();
		$row = Takeos_Columns::row( $this->order( 101, array( 'note' => 'Appeler avant' ) ) );
		$this->assertSame(
			array( '101', '2026-01-01 00:00:00', 'Processing', 'Amira Ben Ali', '+21620123456', '1 Rue de Marseille, 1000', 'Tunis', "Robe × 2\nSac × 1", '120.500', 'Paiement à la livraison', '120.500', 'Livraison', 'Appeler avant', 'https://shop.test/wp-admin/admin.php?page=wc-orders&action=edit&id=101' ),
			$row
		);
	}

	public function test_headers_follow_the_chosen_columns() {
		$this->connect( array( 'columns' => array( 'phone', 'order_id', 'cod_amount' ) ) );
		$this->assertSame( array( 'Order ID', 'Phone', 'Cash to collect' ), Takeos_Columns::headers() );
		$this->assertSame( array( '101', '+21620123456', '120.500' ), Takeos_Columns::row( $this->order( 101 ) ) );
	}

	public function test_cash_to_collect_is_zero_when_not_cod() {
		$this->connect( array( 'columns' => array( 'cod_amount', 'total' ) ) );
		$this->assertSame( array( '101', '0.000', '99.000' ), Takeos_Columns::row( $this->order( 101, array( 'payment_method' => 'bacs', 'total' => '99' ) ) ) );
	}

	public function test_shipping_address_is_used_when_there_is_one() {
		$this->connect( array( 'columns' => array( 'address', 'city' ) ) );
		$row = Takeos_Columns::row( $this->order( 101, array( 'shipping_address_1' => '5 Av. Habib Bourguiba', 'shipping_city' => 'Sfax', 'shipping_postcode' => '3000' ) ) );
		$this->assertSame( array( '101', '5 Av. Habib Bourguiba, 3000', 'Sfax' ), $row );
	}

	public function test_trashed_orders_show_trash() {
		$this->connect( array( 'columns' => array( 'status' ) ) );
		$this->assertSame( array( '101', 'Trash' ), Takeos_Columns::row( $this->order( 101, array( 'status' => 'trash' ) ), 'trashed' ) );
	}

	public function test_takeos_columns_filter_adds_a_column_and_takeos_row_fills_it() {
		add_filter( 'takeos_columns', function ( $c ) { $c['tracking'] = 'Tracking'; return $c; } );
		add_filter( 'takeos_row', function ( $v, $order ) { $v['tracking'] = 'TRK-' . $order->get_id(); return $v; }, 10, 2 );
		$this->connect( array( 'columns' => array( 'order_id', 'tracking' ) ) );
		$this->assertSame( array( 'Order ID', 'Tracking' ), Takeos_Columns::headers() );
		$this->assertSame( array( '101', 'TRK-101' ), Takeos_Columns::row( $this->order( 101 ) ) );
	}

	public function test_a_filter_cannot_change_the_upsert_key() {
		add_filter( 'takeos_row', function ( $v ) { $v['order_id'] = 'X'; return $v; } );
		$this->connect( array( 'columns' => array( 'order_id' ) ) );
		$this->assertSame( array( '101' ), Takeos_Columns::row( $this->order( 101 ) ) );
	}

	public function test_takeos_routing_picks_the_tab() {
		add_filter( 'takeos_routing', function ( $sheet, $order ) { return 'cod' === $order->get_payment_method() ? 'COD' : $sheet; }, 10, 2 );
		$this->connect();
		$this->assertSame( 'COD', Takeos_Dispatcher::event( $this->order( 101 ), 'created' )['sheet'] );
		$this->assertSame( 'Orders', Takeos_Dispatcher::event( $this->order( 102, array( 'payment_method' => 'bacs' ) ), 'created' )['sheet'] );
	}

	public function test_successful_send_marks_rows_sent_and_records_the_time() {
		$this->connect();
		$id = $this->queued();
		WPStub::ok_sheet();
		$this->assertSame( 1, Takeos_Dispatcher::run() );
		$this->assertSame( 'sent', $this->row( $id )['status'] );
		$this->assertNotEmpty( $this->row( $id )['payload_hash'] );
		$this->assertGreaterThan( 0, get_option( 'takeos_last_success' ) );
	}

	public function test_request_goes_to_the_endpoint_with_a_signed_json_body() {
		$this->connect();
		$this->queued();
		WPStub::ok_sheet();
		Takeos_Dispatcher::run();
		$req = WPStub::$http_log[0];
		$this->assertSame( 'POST', $req['method'] );
		$this->assertSame( self::ENDPOINT, $req['url'] );
		$this->assertSame( 0, $req['args']['redirection'] );
		$this->assertStringContainsString( 'application/json', $req['args']['headers']['Content-Type'] );
		$body = $this->sent_body();
		$this->assertTrue( Takeos_Signer::verify( self::SECRET, $body['ts'], $body['nonce'], Takeos_Signer::events_json( $body['events'] ), $body['sig'] ) );
		$this->assertSame( 'headers', $body['events'][0]['type'] );
		$this->assertSame( 'Orders', $body['events'][0]['sheet'] );
		$up = $this->upserts();
		$this->assertCount( 1, $up );
		$this->assertSame( '101', $up[0]['id'] );
		$this->assertSame( 'created', $up[0]['event'] );
	}

	public function test_http_503_keeps_the_row_for_a_retry_in_one_minute() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( 503, 'Service Unavailable' );
		$this->assertSame( 0, Takeos_Dispatcher::run() );
		$row = $this->row( $id );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( '1', (string) $row['attempts'] );
		$this->assertStringContainsString( '503', $row['last_error'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', Takeos_Queue::$now + 60 ), $row['next_try'] );
		$this->assertStringContainsString( '503', get_option( 'takeos_last_error' )['message'] );
	}

	public function test_http_4xx_is_retried_too() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( 404, 'Not found' );
		Takeos_Dispatcher::run();
		$this->assertSame( 'pending', $this->row( $id )['status'] );
	}

	public function test_timeout_is_retried_then_succeeds() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds' ) );
		Takeos_Dispatcher::run();
		$this->assertStringContainsString( 'timed out', $this->row( $id )['last_error'] );
		Takeos_Queue::$now += 60;
		WPStub::ok_sheet();
		$this->assertSame( 1, Takeos_Dispatcher::run() );
		$this->assertSame( 'sent', $this->row( $id )['status'] );
	}

	public function test_302_is_followed_with_a_get() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( 302, '', array( 'location' => 'https://script.googleusercontent.com/macros/echo?user_content_key=abc' ) );
		WPStub::answer( 200, '{"ok":true,"ids":["101"]}' );
		Takeos_Dispatcher::run();
		$this->assertSame( 'GET', WPStub::$http_log[1]['method'] );
		$this->assertSame( 'https://script.googleusercontent.com/macros/echo?user_content_key=abc', WPStub::$http_log[1]['url'] );
		$this->assertSame( 'sent', $this->row( $id )['status'] );
	}

	public function test_a_redirect_to_http_is_not_followed() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( 302, '', array( 'location' => 'http://insecure.example/x' ) );
		Takeos_Dispatcher::run();
		$this->assertCount( 1, WPStub::$http_log );
		$this->assertSame( 'pending', $this->row( $id )['status'] );
	}

	public function test_ok_false_is_a_failure_with_a_readable_reason() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( 200, '{"ok":false,"error":"bad_signature"}' );
		Takeos_Dispatcher::run();
		$this->assertStringContainsString( 'wrong secret', $this->row( $id )['last_error'] );
	}

	public function test_a_google_sign_in_page_is_explained() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( 200, '<!DOCTYPE html><html><body>Sign in - Google Accounts</body></html>' );
		Takeos_Dispatcher::run();
		$this->assertStringContainsString( 'Who has access: Anyone', $this->row( $id )['last_error'] );
	}

	public function test_invalid_json_is_a_failure() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( 200, 'ok' );
		Takeos_Dispatcher::run();
		$this->assertSame( 'pending', $this->row( $id )['status'] );
		$this->assertStringContainsString( 'not valid data', $this->row( $id )['last_error'] );
	}

	public function test_ok_without_ids_is_a_failure() {
		$this->connect();
		$id = $this->queued();
		WPStub::answer( 200, '{"ok":true}' );
		Takeos_Dispatcher::run();
		$this->assertSame( 'pending', $this->row( $id )['status'] );
	}

	public function test_orders_missing_from_the_answer_are_retried() {
		$this->connect();
		$a = $this->queued( 101 );
		$b = $this->queued( 102 );
		WPStub::answer( 200, '{"ok":true,"ids":["101"]}' );
		$this->assertSame( 1, Takeos_Dispatcher::run() );
		$this->assertSame( 'sent', $this->row( $a )['status'] );
		$this->assertSame( 'pending', $this->row( $b )['status'] );
		$this->assertStringContainsString( 'did not confirm', $this->row( $b )['last_error'] );
	}

	public function test_not_connected_sends_nothing_and_keeps_the_rows() {
		$id = $this->queued();
		$this->assertSame( 0, Takeos_Dispatcher::run() );
		$this->assertSame( array(), WPStub::$http_log );
		$this->assertSame( 'pending', $this->row( $id )['status'] );
		$this->assertSame( '0', (string) $this->row( $id )['attempts'] );
	}

	public function test_a_deleted_order_is_skipped() {
		$this->connect();
		$id = $this->queued();
		unset( WPStub::$orders[101] );
		Takeos_Dispatcher::run();
		$this->assertSame( 'skipped', $this->row( $id )['status'] );
		$this->assertSame( array(), WPStub::$http_log );
	}

	public function test_a_checkout_draft_is_skipped() {
		$this->connect();
		$id = $this->queued( 101, 'edited', array( 'status' => 'checkout-draft' ) );
		Takeos_Dispatcher::run();
		$this->assertSame( 'skipped', $this->row( $id )['status'] );
	}

	public function test_an_unchanged_order_is_not_sent_again() {
		$this->connect();
		$this->queued();
		WPStub::ok_sheet();
		Takeos_Dispatcher::run();
		$id = Takeos_Queue::enqueue( 101, 'edited' );
		Takeos_Queue::$now += 20;
		Takeos_Dispatcher::run();
		$this->assertSame( 'skipped', $this->row( $id )['status'] );
		$this->assertCount( 1, WPStub::$http_log );
	}

	public function test_a_changed_order_is_sent_again() {
		$this->connect();
		$this->queued();
		WPStub::ok_sheet();
		Takeos_Dispatcher::run();
		WPStub::$orders[101]->d['status'] = 'completed';
		$id = Takeos_Queue::enqueue( 101, 'status' );
		Takeos_Queue::$now += 20;
		WPStub::ok_sheet();
		Takeos_Dispatcher::run();
		$this->assertSame( 'sent', $this->row( $id )['status'] );
		$this->assertSame( 'Completed', $this->upserts( 1 )[0]['row'][2] );
	}

	public function test_backfill_and_resend_are_sent_even_when_unchanged() {
		$this->connect();
		$this->queued();
		WPStub::ok_sheet();
		Takeos_Dispatcher::run();
		$id = Takeos_Queue::enqueue( 101, 'backfill' );
		Takeos_Queue::$now += 20;
		WPStub::ok_sheet();
		Takeos_Dispatcher::run();
		$this->assertSame( 'sent', $this->row( $id )['status'] );
		$this->assertCount( 2, WPStub::$http_log );
	}

	public function test_batches_of_50_orders_per_request() {
		$this->connect();
		for ( $i = 1; $i <= 120; $i++ ) {
			$this->order( 1000 + $i );
			Takeos_Queue::enqueue( 1000 + $i, 'backfill' );
		}
		Takeos_Queue::$now += 20;
		WPStub::ok_sheet();
		WPStub::ok_sheet();
		WPStub::ok_sheet();
		$this->assertSame( 120, Takeos_Dispatcher::run() );
		$this->assertCount( 3, WPStub::$http_log );
		$this->assertCount( 50, $this->upserts( 0 ) );
		$this->assertCount( 50, $this->upserts( 1 ) );
		$this->assertCount( 20, $this->upserts( 2 ) );
		$this->assertSame( 120, Takeos_Queue::counts()['sent'] );
	}

	public function test_batch_size_filter() {
		add_filter( 'takeos_batch_size', function () { return 5000; } );
		$this->assertSame( 200, Takeos_Dispatcher::batch_size() );
	}

	public function test_one_header_event_per_tab() {
		add_filter( 'takeos_routing', function ( $sheet, $order ) { return 0 === $order->get_id() % 2 ? 'Even' : 'Odd'; }, 10, 2 );
		$this->connect();
		$this->queued( 101 );
		$this->queued( 102 );
		$this->queued( 103 );
		WPStub::ok_sheet();
		Takeos_Dispatcher::run();
		$headers = array_values( array_filter( $this->sent_body()['events'], function ( $e ) { return 'headers' === $e['type']; } ) );
		$this->assertSame( array( 'Odd', 'Even' ), array_column( $headers, 'sheet' ) );
	}

	public function test_two_rows_of_one_order_in_a_batch_are_sent_once() {
		$this->connect();
		$a = $this->queued( 101 );
		Takeos_Queue::claim_due( 10 );
		$b = Takeos_Queue::enqueue( 101, 'status' );
		Takeos_Queue::$now += 700; // the first claim went stale
		WPStub::ok_sheet();
		Takeos_Dispatcher::run();
		$this->assertCount( 1, $this->upserts() );
		$states = array( $this->row( $a )['status'], $this->row( $b )['status'] );
		sort( $states );
		$this->assertSame( array( 'sent', 'skipped' ), $states );
	}

	public function test_run_schedules_the_next_retry() {
		$this->connect();
		$this->queued();
		WPStub::answer( 503 );
		Takeos_Dispatcher::run();
		$process = $this->scheduled( 'takeos_process_queue' );
		$this->assertNotEmpty( $process );
		$this->assertSame( Takeos_Queue::$now + 60, min( array_column( $process, 'time' ) ) );
	}

	public function test_send_test_writes_the_test_row() {
		$this->connect();
		WPStub::ok_sheet();
		$result = Takeos_Dispatcher::send_test();
		$this->assertTrue( $result['ok'] );
		$up = $this->upserts();
		$this->assertSame( 'TEST', $up[0]['id'] );
		$this->assertSame( 'TEST', $up[0]['row'][0] );
		$this->assertCount( 14, $up[0]['row'] );
	}

	public function test_send_test_reports_the_error() {
		$this->connect();
		WPStub::answer( 200, '{"ok":false,"error":"stale"}' );
		$result = Takeos_Dispatcher::send_test();
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'date and time', $result['error'] );
	}

	public function test_transport_refuses_another_host() {
		$r = Takeos_Transport::send( array(), 'https://evil.example/exec', self::SECRET );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( array(), WPStub::$http_log );
	}

	public function test_explain_unknown_code_is_kept() {
		$this->assertSame( 'something_new', Takeos_Transport::explain( 'something_new' ) );
		$this->assertStringContainsString( 'twice', Takeos_Transport::explain( 'replay' ) );
		$this->assertStringContainsString( 'empty', Takeos_Transport::explain( 'no_secret' ) );
		$this->assertStringContainsString( 'busy', Takeos_Transport::explain( 'busy' ) );
	}

	public function test_connection_sends_a_signed_ping_that_writes_nothing() {
		$this->connect();
		WPStub::answer( 200, '{"ok":true,"ids":[]}' );
		$result = Takeos_Dispatcher::test_connection();
		$this->assertTrue( $result['ok'] );
		$body = $this->sent_body();
		$this->assertSame( array( 'ping' ), array_column( $body['events'], 'type' ) );
		$this->assertTrue( Takeos_Signer::verify( self::SECRET, $body['ts'], $body['nonce'], Takeos_Signer::events_json( $body['events'] ), $body['sig'] ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->queue(), 'no queue row' );
	}

	public function test_connection_follows_the_302_with_a_get() {
		$this->connect();
		WPStub::answer( 302, '', array( 'location' => 'https://script.googleusercontent.com/macros/echo?user_content_key=k' ) );
		WPStub::answer( 200, '{"ok":true,"ids":[]}' );
		$this->assertTrue( Takeos_Dispatcher::test_connection()['ok'] );
		$this->assertSame( array( 'POST', 'GET' ), array_column( WPStub::$http_log, 'method' ) );
	}

	public static function connection_failures() {
		return array(
			'wrong secret'     => array( array( 200, '{"ok":false,"error":"bad_signature"}' ), 'wrong secret' ),
			'stale clock'      => array( array( 200, '{"ok":false,"error":"stale"}' ), 'date and time' ),
			'secret not set'   => array( array( 200, '{"ok":false,"error":"no_secret"}' ), 'first line of the script' ),
			'sign-in page'     => array( array( 200, '<html>Sign in</html>' ), 'Who has access: Anyone' ),
			'not found'        => array( array( 404, 'Not found' ), 'HTTP 404' ),
			'error page'       => array( array( 500, 'x' ), 'HTTP 500' ),
			'redirect to http' => array( array( 302, '', array( 'location' => 'http://x.example/' ) ), 'redirected to an address that could not be read' ),
			'ok without ids'   => array( array( 200, '{"ok":true}' ), 'refused the rows' ),
			'ok as a string'   => array( array( 200, '{"ok":"true","ids":[]}' ), 'refused the rows' ),
			'not json'         => array( array( 200, 'yes' ), 'not valid data' ),
		);
	}

	/**
	 * @dataProvider connection_failures
	 */
	public function test_connection_failures_have_a_clear_message( array $answer, $needle ) {
		$this->connect();
		WPStub::answer( ...$answer );
		$result = Takeos_Dispatcher::test_connection();
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( $needle, $result['error'] );
		$this->assertStringContainsString( $needle, get_option( 'takeos_last_error' )['message'] );
	}

	public function test_connection_timeout_message() {
		$this->connect();
		WPStub::answer( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$result = Takeos_Dispatcher::test_connection();
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'No answer from the web app', $result['error'] );
	}
}
