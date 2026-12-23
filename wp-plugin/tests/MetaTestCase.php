<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Meta_Admin;
use CodConfirm\WP\Meta_Client;
use CodConfirm\WP\Meta_Log;
use CodConfirm\WP\Meta_Settings;
use CodConfirm\WP\Meta_Signal;
use WPStub;

/** Base of the Meta Signal tests: module on, fake HTTP, Action Scheduler jobs run by hand. */
abstract class MetaTestCase extends TestCase {

	const PIXEL = '1234567890123';
	const TOKEN = 'EAABsbCS1iHgBO-FAKE-TOKEN-1234';

	/** @var Meta_Settings */
	protected $meta;
	/** @var Meta_Log */
	protected $log;
	/** @var Meta_Client */
	protected $mclient;
	/** @var Meta_Signal */
	protected $signal;
	/** @var Meta_Admin */
	protected $admin;

	protected function setUp(): void {
		parent::setUp();
		WPStub::$options['codcw_meta'] = array(
			'enabled'          => '1',
			'pixel_id'         => self::PIXEL,
			'access_token'     => self::TOKEN,
			'stage'            => 'confirmed',
			'delivered_status' => 'completed',
		);
		// The tests' buyers accepted the "marketing" category of a consent plugin (see MetaConsentTest for the other cases).
		add_filter(
			'codcw_meta_consent',
			function () {
				return true;
			}
		);
		$this->meta    = new Meta_Settings();
		$this->log     = new Meta_Log();
		$this->mclient = new Meta_Client( $this->meta );
		$this->signal  = new Meta_Signal( $this->meta, $this->log, $this->mclient );
		$this->admin   = new Meta_Admin( $this->meta, $this->log, $this->mclient );
		$this->signal->register();
		$_COOKIE = array();
	}

	/** The site has no consent plugin and no filter. */
	protected function no_consent_signal() {
		unset( WPStub::$filters['codcw_meta_consent'] );
	}

	protected function set_meta( $key, $value ) {
		WPStub::$options['codcw_meta'][ $key ] = $value;
	}

	/** A COD order (not yet placed). */
	protected function order( $id = 7, array $data = array() ) {
		$o                     = new \WC_Order( $id, $data );
		WPStub::$orders[ $id ] = $o;
		return $o;
	}

	/** The order goes through checkout (classic hook), with the browser cookies of a real buyer. */
	protected function place( \WC_Order $order, array $cookies = array() ) {
		$_COOKIE = $cookies + array(
			'_fbp'      => 'fb.1.1700000000000.1098115397',
			'_fbc'      => 'fb.1.1700000000001.AbCdEfGhIjKlMn',
			'codcw_eid' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
		);
		do_action( 'woocommerce_checkout_order_processed', $order->get_id(), array(), $order );
	}

	/** The buyer answers 1 on WhatsApp (through the real webhook and state machine). */
	protected function buyer_replies( $text, $id = 7, $msg = null ) {
		return $this->post( array( self::text( $msg ? $msg : 'wamid.IN' . $id . '.' . md5( $text . microtime() ), $text, '21620123456', 'wamid.T' . $id ) ) );
	}

	/** An order that the WhatsApp flow already asked (state pending), placed under Meta Signal. */
	protected function placed_order( $id = 7, array $data = array() ) {
		$o = $this->sent_order( $id );
		if ( $data ) {
			$o->data = array_merge( $o->data, $data );
		}
		$this->place( $o );
		return $o;
	}

	protected function ok_response( $trace = 'AbC123' ) {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"events_received":1,"messages":[],"fbtrace_id":"' . $trace . '"}',
		);
	}

	protected function error_response( $code, $graph_code = 0, $message = 'Boom', array $extra = array() ) {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => json_encode( array( 'error' => array( 'message' => $message, 'type' => 'OAuthException', 'code' => $graph_code, 'fbtrace_id' => 'TRACE9' ) + $extra ) ),
		);
	}

	protected function queue_http( ...$responses ) {
		foreach ( $responses as $r ) {
			WPStub::$capi_queue[] = $r;
		}
	}

	/** Meta calls only (the WhatsApp client also uses wp_remote_post). */
	protected function capi_calls() {
		return array_values(
			array_filter(
				WPStub::$http,
				function ( $h ) {
					return false !== strpos( $h['url'], '/events' ) || ( isset( $h['method'] ) && 'GET' === $h['method'] );
				}
			)
		);
	}

	/** The event (data[0]) of the n-th Meta POST. */
	protected function capi_event( $n = 0 ) {
		$posts = array_values(
			array_filter(
				$this->capi_calls(),
				function ( $h ) {
					return ! isset( $h['method'] );
				}
			)
		);
		$data = json_decode( $posts[ $n ]['args']['body']['data'], true );
		return $data[0];
	}

	protected function rows() {
		return array_values( $this->log->recent() );
	}

	protected function row( $order_id, $event ) {
		return $this->log->find( $order_id, $event );
	}
}
