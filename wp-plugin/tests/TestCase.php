<?php
namespace CodConfirm\WP\Tests;

use CodConfirm\WP\Order_Flow;
use CodConfirm\WP\Scheduler;
use CodConfirm\WP\Settings;
use CodConfirm\WP\Webhook_Controller;
use CodConfirm\WP\WhatsApp_Client;
use WPStub;

abstract class TestCase extends \PHPUnit\Framework\TestCase {

	const SECRET = 'app-secret-placeholder';

	/** @var Settings */
	protected $settings;
	/** @var WhatsApp_Client */
	protected $client;
	/** @var Order_Flow */
	protected $flow;
	/** @var Webhook_Controller */
	protected $webhook;
	/** @var Scheduler */
	protected $scheduler;

	protected function setUp(): void {
		WPStub::reset();
		WPStub::$options['codcw_settings'] = array(
			'access_token'      => 'TOKEN_PLACEHOLDER',
			'phone_number_id'   => '1111',
			'app_secret'        => self::SECRET,
			'verify_token'      => 'verify-me',
			'template_confirm'  => 'cod_confirm',
			'template_reminder' => 'cod_reminder',
			'reminder_hours'    => 6,
			'language'          => 'ar',
		);
		$this->settings  = new Settings();
		$this->client    = new WhatsApp_Client( $this->settings );
		$this->flow      = new Order_Flow( $this->settings, $this->client );
		$this->webhook   = new Webhook_Controller( $this->settings, $this->flow );
		$this->scheduler = new Scheduler( $this->settings, $this->client, $this->flow );
	}

	/** No test path may use an order-query argument the legacy order store ignores. */
	protected function assertPostConditions(): void {
		$this->assertSame( array(), WPStub::$doing_it_wrong, 'wc_get_orders() was called with meta_query, which the legacy order store ignores' );
	}

	protected function set( $key, $value ) {
		WPStub::$options['codcw_settings'][ $key ] = $value;
	}

	/** An order that already got the confirmation template. */
	protected function sent_order( $id = 7, $state = 'pending', $wamid = 'wamid.T7', $sent_at = 1000 ) {
		$o                        = new \WC_Order( $id );
		$o->meta['_codcw_state']   = $state;
		$o->meta['_codcw_phone']   = '21620123456';
		$o->meta['_codcw_sent_at'] = $sent_at;
		$o->meta['_codcw_wamid']   = $wamid;
		WPStub::$orders[ $id ]     = $o;
		return $o;
	}

	/** Signed webhook POST carrying one text message. */
	protected function post( array $messages, $secret = self::SECRET, $pnid = '1111' ) {
		$payload       = array(
			'object' => 'whatsapp_business_account',
			'entry'  => array(
				array(
					'changes' => array(
						array(
							'field' => 'messages',
							'value' => array(
								'metadata' => array( 'phone_number_id' => $pnid ),
								'messages' => $messages,
							),
						),
					),
				),
			),
		);
		$r             = new \WP_REST_Request();
		$r->method     = 'POST';
		$r->body       = json_encode( $payload );
		$r->headers    = array( 'x_hub_signature_256' => 'sha256=' . hash_hmac( 'sha256', $r->body, $secret ) );
		return $this->webhook->receive( $r );
	}

	/** A non-text message (audio, image, sticker, …) as Meta sends it. */
	protected static function media( $id, $type, $from = '21620123456' ) {
		return array( 'id' => $id, 'from' => $from, 'type' => $type, $type => array( 'id' => 'media-' . $id ), 'timestamp' => '1700000000' );
	}

	protected static function text( $id, $body, $from = '21620123456', $context = null ) {
		$m = array( 'id' => $id, 'from' => $from, 'type' => 'text', 'text' => array( 'body' => $body ), 'timestamp' => '1700000000' );
		if ( $context ) {
			$m['context'] = array( 'id' => $context );
		}
		return $m;
	}
}
