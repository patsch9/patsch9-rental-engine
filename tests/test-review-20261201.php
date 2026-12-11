<?php
/** Deterministic exception and payment/expiry interleavings on a real database. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'RMWC_RUN_UPGRADE_TESTS' ) ) {
    throw new RuntimeException( 'Disposable database required.' );
}
global $wpdb;
$checks = 0;
$check = static function ( $ok, $message ) use ( &$checks ) {
    if ( ! $ok ) { throw new RuntimeException( $message ); }
    ++$checks;
};
$plugin = RMWC_Plugin::instance();
$product = new WC_Product_Simple();
$product->set_name( 'Reservation review fixture' );
$product->set_status( 'publish' );
$product->set_regular_price( 10 );
$product->save();
$product_id = $product->get_id();
foreach ( array( '_rmwc_rental_enabled' => 'yes', '_rmwc_capacity' => 1, '_rmwc_allow_pickup' => 'yes', '_rmwc_pickup_time' => '12:00', '_rmwc_return_time' => '10:00' ) as $key => $value ) {
    update_post_meta( $product_id, $key, $value );
}
$orders = array();
$make_order = static function () use ( $product, $product_id, &$orders ) {
    $order = wc_create_order();
    $orders[] = $order;
    $order->set_payment_method( 'review_online_gateway' );
    $order->set_status( 'pending' );
    $item = new WC_Order_Item_Product();
    $item->set_product( $product );
    $item->set_quantity( 1 );
    $item->set_total( 10 );
    $item->add_meta_data( '_rmwc_rental_data', array( 'product_id' => $product_id, 'start' => current_datetime()->modify( '+10 days' )->format( 'Y-m-d' ), 'end' => current_datetime()->modify( '+12 days' )->format( 'Y-m-d' ) ), true );
    $order->add_item( $item );
    $order->calculate_totals();
    $order->save();
    return $order;
};
$count = static fn( $id ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE order_id=%d AND status='reserved'", $wpdb->prefix . 'rmwc_bookings', $id ) );
$create = new ReflectionMethod( $plugin, 'create_bookings_for_order' );
$explode = static function ( $result, $order, $ids ) use ( $wpdb ) {
    foreach ( $ids as $id ) {
        $wpdb->insert( $wpdb->prefix . 'rmwc_asset_assignments', array( 'asset_id' => 999999, 'booking_id' => $id, 'order_id' => $order->get_id(), 'status' => 'reserved', 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) );
    }
    throw new RuntimeException( 'Injected finalizer failure.' );
};
$mail = static fn() => true;
add_filter( 'pre_wp_mail', $mail );
try {
    $order = $make_order();
    add_filter( 'rmwc_finalize_booking_reservation', $explode, 99, 3 );
    $result = $create->invoke( $plugin, $order );
    remove_filter( 'rmwc_finalize_booking_reservation', $explode, 99 );
    $check( is_wp_error( $result ) && 0 === $count( $order->get_id() ), 'Exception after insertion rolls back reservations.' );
    $assignments = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE order_id=%d AND status='reserved'", $wpdb->prefix . 'rmwc_asset_assignments', $order->get_id() ) );
    $check( 0 === $assignments, 'Assignments created before a throwing finalizer are cancelled.' );
    $check( true === $create->invoke( $plugin, $order ), 'A failed reservation can retry without leaked capacity/locks.' );
    $plugin->expire_unpaid_order( $order->get_id() );
    $check( wc_get_order( $order->get_id() )->has_status( 'cancelled' ) && 0 === $count( $order->get_id() ), 'Expiry releases an unpaid reservation.' );
    $other = $make_order();
    $check( true === $create->invoke( $plugin, $other ), 'A competing order can reserve the released last unit.' );
    wc_get_order( $order->get_id() )->payment_complete( 'review-late-payment' );
    $fresh = wc_get_order( $order->get_id() );
    $check( $fresh->has_status( 'on-hold' ) && $fresh->get_date_paid() && $fresh->get_meta( '_rmwc_booking_conflict' ), 'Late paid booking without capacity is held for manual review.' );
    $check( 0 === $count( $order->get_id() ) && 1 === $count( $other->get_id() ), 'Late payment never steals a competing reservation.' );
    $plugin->cancel_order_bookings( $other->get_id() );
    $race = $make_order();
    $create->invoke( $plugin, $race );
    $injected = false;
    $pay_during_cancel = static function ( $saving ) use ( &$injected, $race ) {
        if ( ! $injected && $saving instanceof WC_Order && $saving->get_id() === $race->get_id() && $saving->has_status( 'cancelled' ) ) {
            $injected = true;
            wc_get_order( $race->get_id() )->payment_complete( 'review-simultaneous-payment' );
        }
    };
    add_action( 'woocommerce_before_order_object_save', $pay_during_cancel, 1 );
    $plugin->expire_unpaid_order( $race->get_id() );
    remove_action( 'woocommerce_before_order_object_save', $pay_during_cancel, 1 );
    $fresh = wc_get_order( $race->get_id() );
    $check( $injected && $fresh->get_date_paid() && $fresh->has_status( 'processing' ), 'Payment during cancellation is reconciled to a paid active order.' );
    $check( 1 === $count( $race->get_id() ), 'Concurrent payment recovery restores exactly one valid reservation.' );
} finally {
    remove_filter( 'rmwc_finalize_booking_reservation', $explode, 99 );
    remove_action( 'woocommerce_before_order_object_save', $pay_during_cancel ?? '__return_false', 1 );
    remove_filter( 'pre_wp_mail', $mail );
    foreach ( $orders as $cleanup ) {
        $plugin->cancel_order_bookings( $cleanup->get_id() );
        $wpdb->delete( $wpdb->prefix . 'rmwc_bookings', array( 'order_id' => $cleanup->get_id() ), array( '%d' ) );
        $wpdb->delete( $wpdb->prefix . 'rmwc_asset_assignments', array( 'order_id' => $cleanup->get_id() ), array( '%d' ) );
        $cleanup->delete( true );
    }
    $product->delete( true );
}
WP_CLI::success( "Reservation review: $checks checks passed." );
