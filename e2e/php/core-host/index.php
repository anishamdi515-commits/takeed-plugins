<?php
/**
 * Core target: a minimal HTTP host around /core (no WordPress), for `php -S`.
 * Only /core decides: Webhook (verify token, signature, message extraction),
 * StateMachine (on_reply / on_timer), Phone, GraphRequest, Messages.
 * Harness glue: JSON-file storage, message-id dedupe, order lookup, Action → message mapping
 * (the same mapping as wp-plugin Order_Flow / Scheduler: forwarded messages become order notes,
 * seller notifications become recorded e-mails).
 */

use CodConfirm\Core\Action;
use CodConfirm\Core\GraphRequest;
use CodConfirm\Core\Messages;
use CodConfirm\Core\OrderState;
use CodConfirm\Core\Phone;
use CodConfirm\Core\StateMachine;
use CodConfirm\Core\Webhook;

require dirname( __DIR__ ) . '/lib/host.php';
require rtrim( getenv( 'COD_CORE_DIR' ), '/' ) . '/autoload.php';

function cfg( $k ) {
	$c = e2e_store()->get( 'config', array() );
	return isset( $c[ $k ] ) ? $c[ $k ] : '';
}

function send( array $body ) {
	list( $code, $raw ) = e2e_http_post( GraphRequest::url( cfg( 'phoneNumberId' ) ), GraphRequest::headers( cfg( 'accessToken' ) ), json_encode( $body ) );
	return ( $code >= 200 && $code < 300 ) ? GraphRequest::message_id( json_decode( $raw, true ) ) : '';
}

function load_order( $id ) {
	return e2e_store()->get( 'order:' . $id );
}

function save_order( array $o ) {
	e2e_store()->set( 'order:' . $o['id'], $o );
}

// By replied-to message id first, else the newest non-final order of that phone (as Order_Flow::find_order).
function find_order( $from, $context_id ) {
	if ( '' !== $context_id && ( $id = e2e_store()->get( 'wamid:' . $context_id ) ) ) {
		return load_order( $id );
	}
	$ids = e2e_store()->get( 'phone:' . $from, array() );
	foreach ( array_reverse( $ids ) as $id ) {
		$o = load_order( $id );
		if ( $o && ! OrderState::is_final( $o['state'] ) ) {
			return $o;
		}
	}
	return null;
}

function handle_message( array $m ) {
	$o = find_order( $m['from'], $m['context_id'] );
	if ( ! $o ) {
		return;
	}
	$t          = ( new StateMachine() )->on_reply( $o['state'], $m['text'], ! empty( $o['help_sent'] ), ! empty( $o['slot_reasked'] ) );
	$o['state'] = $t->to;
	$lang       = cfg( 'language' );
	$vars       = array( 'order' => $o['id'] );
	foreach ( $t->actions as $a ) {
		if ( Action::ASK_SLOT === $a ) {
			send( GraphRequest::text( $o['phone'], Messages::get( 'ask_slot', $lang, $vars ) ) );
		} elseif ( Action::SAVE_SLOT === $a ) {
			$o['slot'] = $t->slot;
			send( GraphRequest::text( $o['phone'], Messages::get( 'slot_saved', $lang, $vars + array( 'slot' => Messages::slot_label( $t->slot, $lang ) ) ) ) );
		} elseif ( Action::CANCEL_ORDER === $a ) {
			send( GraphRequest::text( $o['phone'], Messages::get( 'cancelled', $lang, $vars ) ) );
		} elseif ( Action::NOTIFY_SELLER_ADDRESS === $a ) {
			send( GraphRequest::text( $o['phone'], Messages::get( 'address', $lang, $vars ) ) );
			e2e_store()->push( 'mail', array( 'to' => 'seller@example.test', 'subject' => 'Address change ' . $o['id'], 'body' => 'Order ' . $o['id'] . ': call +' . $o['phone'] ) );
		} elseif ( Action::REPROMPT_MENU === $a ) {
			$o['help_sent'] = true;
			send( GraphRequest::text( $o['phone'], Messages::get( 'reprompt_menu', $lang ) ) );
		} elseif ( Action::REPROMPT_SLOT === $a ) {
			$o['slot_reasked'] = true;
			send( GraphRequest::text( $o['phone'], Messages::get( 'reprompt_slot', $lang ) ) );
		} elseif ( Action::FORWARD_TO_SELLER === $a ) {
			$o['notes'][] = 'Buyer wrote on WhatsApp: ' . $m['text'];
		} elseif ( Action::NOTIFY_SELLER_CANCEL === $a ) {
			e2e_store()->push( 'mail', array( 'to' => 'seller@example.test', 'subject' => 'Cancelled after confirming ' . $o['id'], 'body' => 'Order ' . $o['id'] . ': buyer +' . $o['phone'] . ' cancelled after confirming' ) );
		}
	}
	save_order( $o );
}

e2e_host_routes(
	array(
		'POST /configure' => function ( $j ) {
			e2e_store()->set( 'config', $j + array( 'language' => 'ar', 'reminderHours' => 6 ) );
			e2e_store()->set( 'graph_base_url', $j['graphBaseUrl'] );
			return array( 'ok' => true, 'states' => OrderState::all() );
		},
		'POST /order'     => function ( $j ) {
			$id    = (string) ( 1000 + count( e2e_store()->keys( 'order:' ) ) + 1 );
			$phone = Phone::normalize( $j['phone'], '216' );
			$wamid = send( GraphRequest::template( $phone, 'cod_order_confirmation', cfg( 'language' ), array( $j['name'], $id, $j['total'] . ' ' . $j['currency'] ) ) );
			if ( '' === $wamid ) {
				return array( 'error' => 'confirmation not sent' );
			}
			save_order( array( 'id' => $id, 'phone' => $phone, 'name' => $j['name'], 'address' => $j['address'], 'state' => OrderState::PENDING, 'sent_at' => e2e_now(), 'reminded_at' => null, 'slot' => null ) );
			e2e_store()->set( 'wamid:' . $wamid, $id );
			e2e_store()->tx(
				function ( array &$d ) use ( $phone, $id ) {
					$d[ 'phone:' . $phone ][] = $id;
				}
			);
			return array( 'id' => $id );
		},
		'GET /order'      => function ( $j, $q ) {
			$o = load_order( $q['id'] );
			return array( 'status' => $o['state'], 'slot' => $o['slot'], 'address' => $o['address'], 'notes' => isset( $o['notes'] ) ? $o['notes'] : array() );
		},
		'GET /mail'       => function () {
			return e2e_store()->get( 'mail', array() );
		},
		'POST /clock'     => function ( $j ) {
			e2e_store()->set( 'clock_offset', (int) e2e_store()->get( 'clock_offset', 0 ) + (int) $j['advanceSeconds'] );
			return array( 'ok' => true );
		},
		'POST /tick'      => function () {
			$machine = new StateMachine();
			$delay   = (int) cfg( 'reminderHours' ) * 3600;
			foreach ( e2e_store()->keys( 'order:' ) as $k ) {
				$o = e2e_store()->get( $k );
				$t = $machine->on_timer( $o['state'], $o['sent_at'], $o['reminded_at'], e2e_now(), $delay );
				if ( ! $t->changed() ) {
					continue;
				}
				$o['state'] = $t->to;
				if ( $t->has( Action::SEND_REMINDER ) ) {
					$o['reminded_at'] = e2e_now();
				}
				save_order( $o ); // saved before sending, as wp-plugin Scheduler::tick
				if ( $t->has( Action::SEND_REMINDER ) ) {
					send( GraphRequest::template( $o['phone'], 'cod_order_reminder', cfg( 'language' ), array( $o['name'], $o['id'] ) ) );
				}
			}
			return array( 'ok' => true );
		},
	)
);

// Webhook: /webhook (GET = subscription check, POST = buyer messages).
if ( '/webhook' !== parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) ) {
	http_response_code( 404 );
	exit;
}
if ( 'GET' === $_SERVER['REQUEST_METHOD'] ) {
	// PHP turns "hub.mode" into "hub_mode".
	$g         = function ( $k ) {
		return isset( $_GET[ $k ] ) ? (string) $_GET[ $k ] : '';
	};
	$challenge = Webhook::verify_subscription( $g( 'hub_mode' ), $g( 'hub_verify_token' ), $g( 'hub_challenge' ), cfg( 'verifyToken' ) );
	http_response_code( null === $challenge ? 403 : 200 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	echo null === $challenge ? 'Forbidden' : $challenge;
	exit;
}
$raw = (string) file_get_contents( 'php://input' );
$sig = isset( $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ) ? $_SERVER['HTTP_X_HUB_SIGNATURE_256'] : '';
if ( ! Webhook::verify_signature( $raw, $sig, cfg( 'appSecret' ) ) ) {
	e2e_json( array( 'error' => 'invalid signature' ), 401 );
}
foreach ( Webhook::messages( json_decode( $raw, true ) ) as $m ) {
	if ( '' !== $m['phone_number_id'] && cfg( 'phoneNumberId' ) !== $m['phone_number_id'] ) {
		continue;
	}
	if ( '' !== $m['id'] && ! e2e_store()->add( 'seen:' . $m['id'], e2e_now() ) ) {
		continue; // duplicate delivery
	}
	handle_message( $m );
}
e2e_json( array( 'ok' => true ) );
