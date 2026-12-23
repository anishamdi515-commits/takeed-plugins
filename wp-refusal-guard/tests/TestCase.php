<?php
abstract class TAKRG_TestCase extends \PHPUnit\Framework\TestCase {

	protected function setUp(): void {
		WPStub::reset();
		$GLOBALS['wpdb'] = new WPDB_Fake();
		TAKRG_Store::install();
		TAKRG_Checkout::reset_cache();
		TAKRG_Breaker::new_request();
	}

	protected function set( array $settings ) {
		WPStub::$options['takrg_settings'] = array_merge( array( 'mode' => 'live' ), $settings );
	}

	/** An order that was refused (record stored), phone 20 123 456 (TN) by default. */
	protected function refuse( $id = 1, array $data = array() ) {
		$order                 = new WC_Order( $id, $data );
		WPStub::$orders[ $id ] = $order;
		TAKRG_Recorder::on_status_changed( $id, 'on-hold', 'takeed-refused', $order );
		return $order;
	}

	protected function fired( $hook ) {
		return array_values( array_filter( WPStub::$fired, function ( $f ) use ( $hook ) { return $f[0] === $hook; } ) );
	}
}
