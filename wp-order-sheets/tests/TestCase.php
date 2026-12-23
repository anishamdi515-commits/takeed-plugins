<?php
abstract class Takeos_TestCase extends \PHPUnit\Framework\TestCase {

	const SECRET   = '0123456789abcdef0123456789abcdef0123456789abcdef';
	const ENDPOINT = 'https://script.google.com/macros/s/AKfycbxTEST1234567890/exec';
	const NOW      = 1767225600; // 2026-01-01 00:00:00 UTC

	protected function setUp(): void {
		WPStub::reset();
		$GLOBALS['wpdb']      = new WPDB_Fake();
		Takeos_Queue::$now    = self::NOW;
		Takeos_Scheduler::reset();
		Takeos_Queue::install();
		\Automattic\WooCommerce\Utilities\FeaturesUtil::$declared = array();
	}

	protected function tearDown(): void {
		Takeos_Queue::$now = null;
	}

	/** Connected settings. */
	protected function connect( array $more = array() ) {
		WPStub::$options['takeos_settings'] = array_merge( array( 'endpoint' => self::ENDPOINT, 'secret' => self::SECRET, 'sheet' => 'Orders' ), $more );
	}

	/** A fake order, registered for wc_get_order(). */
	protected function order( $id = 101, array $data = array() ) {
		$o                     = new WC_Order( $id, $data );
		WPStub::$orders[ $id ] = $o;
		return $o;
	}

	/** Queue an order and make it due. */
	protected function queued( $id = 101, $event = 'created', array $data = array() ) {
		$this->order( $id, $data );
		$row = Takeos_Queue::enqueue( $id, $event );
		Takeos_Queue::$now += Takeos_Queue::DEBOUNCE;
		return $row;
	}

	/** Decoded body of the n-th HTTP request. */
	protected function sent_body( $n = 0 ) {
		return json_decode( WPStub::$http_log[ $n ]['args']['body'], true );
	}

	/** The upsert events of the n-th request. */
	protected function upserts( $n = 0 ) {
		return array_values( array_filter( $this->sent_body( $n )['events'], function ( $e ) { return 'upsert' === $e['type']; } ) );
	}

	protected function row( $id ) {
		return Takeos_Queue::get( $id );
	}

	protected function scheduled( $hook ) {
		return array_values( array_filter( WPStub::$as, function ( $a ) use ( $hook ) { return $a['hook'] === $hook; } ) );
	}

	protected function fired( $hook ) {
		return array_values( array_filter( WPStub::$fired, function ( $f ) use ( $hook ) { return $f[0] === $hook; } ) );
	}

	/** Runs a form handler; returns the redirect address. */
	protected function post( $action, array $fields = array(), $nonce = true ) {
		$_POST = $fields;
		if ( $nonce ) {
			$_POST['_wpnonce'] = 'nonce-takeos_' . $action;
		}
		$_REQUEST = $_POST;
		try {
			call_user_func( array( 'Takeos_Admin', 'handle_' . $action ) );
		} catch ( Takeos_Redirect $r ) {
			return $r->getMessage();
		}
		return '';
	}
}
