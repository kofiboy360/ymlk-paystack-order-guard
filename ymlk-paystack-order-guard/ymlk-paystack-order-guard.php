<?php
/**
 * Plugin Name: YMLK Paystack Order Guard
 * Description: Stops paid Paystack orders being auto-cancelled. Before WooCommerce cancels an unpaid Paystack order, and every 10 minutes for recent pending orders, it checks with Paystack and marks paid orders as paid. Developed by YMLK Technologies.
 * Version: 1.0.1
 * Author: YMLK Technologies
 * Author URI: https://ymlktechnologies.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-updater.php';
YMLK_POG_GH_Updater::init( __FILE__, '1.0.1' );

/**
 * Secret key for the mode the Paystack gateway is in.
 */
function ymlk_pog_secret_key() {
	$s = get_option( 'woocommerce_paystack_settings', array() );
	$test = isset( $s['testmode'] ) && 'yes' === $s['testmode'];
	return $test ? ( $s['test_secret_key'] ?? '' ) : ( $s['live_secret_key'] ?? '' );
}

/**
 * Ask Paystack whether any reference issued for this order was paid in full.
 * Returns the paid reference, false if not paid, or null if Paystack could not be reached.
 */
function ymlk_pog_paid_reference( $order ) {
	$key = ymlk_pog_secret_key();
	if ( '' === $key ) {
		return null;
	}
	$refs = (array) $order->get_meta( '_paystack_txn_refs' );
	$refs[] = (string) $order->get_meta( '_paystack_txn_ref' );
	$refs = array_values( array_unique( array_filter( array_map( 'strval', $refs ) ) ) );
	if ( empty( $refs ) ) {
		return false;
	}
	$unknown = false;
	foreach ( $refs as $ref ) {
		$r = wp_remote_get( 'https://api.paystack.co/transaction/verify/' . rawurlencode( $ref ), array(
			'headers' => array( 'Authorization' => 'Bearer ' . $key ),
			'timeout' => 20,
		) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			if ( is_wp_error( $r ) || (int) wp_remote_retrieve_response_code( $r ) >= 500 ) {
				$unknown = true;
			}
			continue;
		}
		$body = json_decode( wp_remote_retrieve_body( $r ) );
		if ( isset( $body->data->status ) && 'success' === $body->data->status ) {
			$paid = (float) $body->data->amount / 100;
			if ( round( $paid, 2 ) >= round( (float) $order->get_total(), 2 ) ) {
				return $ref;
			}
		}
	}
	return $unknown ? null : false;
}

/**
 * Mark the order paid if Paystack confirms it. Returns true when the order was paid.
 */
function ymlk_pog_recover( $order ) {
	if ( ! $order || 'paystack' !== $order->get_payment_method() || ! $order->has_status( array( 'pending', 'failed' ) ) ) {
		return false;
	}
	$ref = ymlk_pog_paid_reference( $order );
	if ( is_string( $ref ) && '' !== $ref ) {
		$order->update_meta_data( '_paystack_txn_ref', $ref );
		$order->payment_complete( $ref );
		$order->add_order_note( sprintf( 'Payment confirmed directly with Paystack (reference %s). Paystack had not notified the site, so YMLK Paystack Order Guard marked the order as paid instead of letting it be cancelled.', $ref ) );
		return true;
	}
	return null === $ref ? null : false;
}

/**
 * Before WooCommerce cancels an unpaid order (hold stock time limit), check with Paystack first.
 */
add_filter( 'woocommerce_cancel_unpaid_order', function ( $cancel, $order ) {
	if ( ! $cancel || ! $order || 'paystack' !== $order->get_payment_method() ) {
		return $cancel;
	}
	$result = ymlk_pog_recover( $order );
	if ( true === $result || null === $result ) {
		return false; // Paid, or Paystack unreachable: do not cancel now, try again next run.
	}
	return $cancel;
}, 20, 2 );

/**
 * Every 10 minutes, check recent pending Paystack orders so paid ones are confirmed quickly.
 */
add_filter( 'cron_schedules', function ( $s ) {
	$s['ymlk_pog_10min'] = array( 'interval' => 600, 'display' => 'Every 10 minutes (YMLK Paystack Order Guard)' );
	return $s;
} );

add_action( 'ymlk_pog_check_pending', function () {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return;
	}
	$orders = wc_get_orders( array(
		'status'         => array( 'pending' ),
		'payment_method' => 'paystack',
		'date_created'   => '>' . ( time() - 3 * DAY_IN_SECONDS ),
		'limit'          => 30,
	) );
	foreach ( $orders as $order ) {
		ymlk_pog_recover( $order );
	}
} );

add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'ymlk_pog_check_pending' ) ) {
		wp_schedule_event( time() + 120, 'ymlk_pog_10min', 'ymlk_pog_check_pending' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'ymlk_pog_check_pending' );
} );