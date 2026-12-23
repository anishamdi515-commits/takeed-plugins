<?php
/**
 * A fake order source for the pure checks: only find_by_transaction() matters there.
 */
final class Takpm_Fake_Source {
	/** @var array[] Snapshots the source knows. */
	public $snaps = array();
	public function __construct( array $snaps = array() ) { $this->snaps = $snaps; }
	public function find_by_transaction( $txn, $exclude_id ) {
		return array_values( array_filter( $this->snaps, function ( $s ) use ( $txn, $exclude_id ) { return $s['txn'] === $txn && $s['id'] !== $exclude_id; } ) );
	}
}

abstract class Takpm_TestCase extends \PHPUnit\Framework\TestCase {

	const NOW = 1800000000; // 2027-01-15 08:00:00 UTC

	protected function setUp(): void {
		WPStub::reset();
		$GLOBALS['wpdb'] = new WPDB_Fake();
		Takpm_Clock::$now = self::NOW;
		Takpm_Scanner::$source = null;
		Takpm_Store::install();
		\Automattic\WooCommerce\Utilities\FeaturesUtil::$declared = array();
	}

	protected function tearDown(): void {
		Takpm_Clock::$now = null;
		Takpm_Scanner::$source = null;
	}

	/** Settings as saved. */
	protected function settings( array $values ) {
		WPStub::$options['takpm_settings'] = $values;
	}

	/** A snapshot (what the pure checks read), $age_min minutes since its last change. */
	protected function snap( array $o = array() ) {
		$age = isset( $o['age'] ) ? $o['age'] : 120;
		unset( $o['age'] );
		$base = array(
			'id'            => 101,
			'status'        => 'pending',
			'gateway'       => 'stripe',
			'gateway_title' => 'Credit card',
			'total'         => 100.0,
			'currency'      => 'USD',
			'txn'           => 'ch_ABC',
			'created'       => self::NOW - $age * 60 - 600,
			'paid'          => 0,
			'modified'      => self::NOW - $age * 60,
			'refunded'      => 0.0,
			'created_via'   => 'checkout',
		);
		$s = array_merge( $base, $o );
		if ( ! isset( $o['paid_amount'] ) ) {
			$s['paid_amount'] = $s['total'];
		}
		return $s;
	}

	/** Context of the pure checks. */
	protected function ctx( array $o = array() ) {
		return array_merge( array( 'now' => self::NOW, 'delay' => 30, 'warn' => 15, 'hold' => 60, 'source' => new Takpm_Fake_Source(), 'disabled' => array() ), $o );
	}

	/**
	 * A fake WooCommerce order, registered for wc_get_order() and wc_get_orders(). Times are minutes ago.
	 * Keys: age (minutes since last change), created_ago (minutes since creation), paid_ago (minutes, null = unpaid).
	 */
	protected function order( $id, array $o = array() ) {
		$now     = Takpm_Clock::now();
		$age     = isset( $o['age'] ) ? $o['age'] : 120;
		$created = isset( $o['created_ago'] ) ? $o['created_ago'] : $age + 10;
		$paid    = isset( $o['paid_ago'] ) ? $now - $o['paid_ago'] * 60 : 0;
		unset( $o['age'], $o['created_ago'], $o['paid_ago'] );
		$order = new WC_Order(
			$id,
			array_merge(
				array(
					'created'  => $now - $created * 60,
					'modified' => $now - $age * 60,
					'paid'     => $paid,
					'txn'      => 'txn_' . $id,
				),
				$o
			)
		);
		WPStub::$orders[ $id ] = $order;
		return $order;
	}

	/** Findings in the table (raw rows), optionally of one check. */
	protected function findings( $check = '' ) {
		return array_values( array_filter( $GLOBALS['wpdb']->findings(), function ( $r ) use ( $check ) { return '' === $check || $r['check_id'] === $check; } ) );
	}

	/** The finding of a check on an order. */
	protected function finding( $check, $order_id ) {
		foreach ( $GLOBALS['wpdb']->findings() as $r ) {
			if ( $r['check_id'] === $check && (int) $r['order_id'] === (int) $order_id ) {
				return $r;
			}
		}
		return null;
	}

	/** A whole scan: the first batch, then the batches the scanner scheduled, until it is idle. */
	protected function scan() {
		Takpm_Scanner::start();
		$guard = 0;
		while ( 'running' === Takpm_Scanner::state()['status'] && $guard++ < 50 ) {
			Takpm_Scanner::run_batch();
		}
		return Takpm_Scanner::state();
	}

	protected function fired( $hook ) {
		return array_values( array_filter( WPStub::$fired, function ( $f ) use ( $hook ) { return $f[0] === $hook; } ) );
	}

	protected function scheduled( $hook ) {
		return array_values( array_filter( WPStub::$as, function ( $a ) use ( $hook ) { return $a['hook'] === $hook; } ) );
	}

	/** Runs an admin-post handler; returns the redirect address ('' when it did not redirect). */
	protected function post( $action, array $fields = array(), $nonce = true, $referer = '' ) {
		$_POST = $fields;
		if ( $nonce ) {
			$_POST['_wpnonce'] = 'nonce-takpm_' . $action;
		}
		$_REQUEST = $_POST;
		WPStub::$referer = $referer;
		try {
			call_user_func( array( 'Takpm_Admin', 'handle_' . $action ) );
		} catch ( Takpm_Redirect $r ) {
			return $r->getMessage();
		}
		return '';
	}

	/** Output of a callable. */
	protected function html( callable $fn ) {
		ob_start();
		try {
			$fn();
		} finally {
			$out = ob_get_clean();
		}
		return $out;
	}

	/** Inserts a finding through the real store, like a scan does. */
	protected function found( $check, $order_id, array $o = array() ) {
		$f = array_merge(
			array(
				'reason'  => $check,
				'order_id' => $order_id,
				'gateway' => 'stripe',
				'gateway_title' => 'Credit card',
				'amount'  => 50.0,
				'currency' => 'USD',
				'since'   => self::NOW - 7200,
				'context' => array( 'status' => 'pending', 'txn' => 'ch_' . $order_id, 'paid' => false ),
			),
			$o
		);
		$n = Takpm_Checks::normalize( $f, $check, array(), $this->ctx() );
		Takpm_Store::reconcile_order( $order_id, array( $n ) );
		return $n;
	}
}
