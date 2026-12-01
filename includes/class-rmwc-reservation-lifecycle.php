<?php
/** Reservation, compensation and expiry lifecycle; hooks retain their public API. */
defined( 'ABSPATH' ) || exit;

trait RMWC_Reservation_Lifecycle {
    public function reserve_order_bookings( $order_id, $posted_data = null, $order = null ) {
        $order = $order ?: wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $result = $this->create_bookings_for_order( $order );
        if ( is_wp_error( $result ) ) {
            $order->update_meta_data( '_rmwc_booking_conflict', $result->get_error_code() );
            /* translators: %s: Booking validation error message. */
            $order->add_order_note( sprintf( __( 'Rental booking stopped before payment – %s', 'patsch9-rental-engine' ), $result->get_error_message() ) );
            $order->save();
            throw new Exception( esc_html( $result->get_error_message() ) );
        }
    }

    public function reserve_store_api_order_bookings( $order ) {
        if ( ! $order instanceof WC_Order ) {
            return;
        }
        $result = $this->create_bookings_for_order( $order );
        if ( is_wp_error( $result ) ) {
            $order->update_meta_data( '_rmwc_booking_conflict', $result->get_error_code() );
            /* translators: %s: Booking validation error message. */
            $order->add_order_note( sprintf( __( 'Rental booking stopped before payment – %s', 'patsch9-rental-engine' ), $result->get_error_message() ) );
            $order->save();
            throw new Exception( esc_html( $result->get_error_message() ) );
        }
    }

    private $recovering_reservation = false;

    public function allow_late_rental_payment( $statuses, $order ) {
        if ( $order instanceof WC_Order && $order->get_meta( '_rmwc_expired_unpaid' ) ) {
            $statuses[] = 'cancelled';
        }
        return array_unique( $statuses );
    }

    public function ensure_order_bookings( $order_id ) {
        if ( $this->recovering_reservation ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $order->get_data_store()->read( $order );
        $order->read_meta_data( true );
        $late = $order->has_status( 'cancelled' ) && $order->get_meta( '_rmwc_expired_unpaid' ) && $order->get_date_paid();
        if ( $order->has_status( [ 'cancelled', 'failed', 'refunded' ] ) && ! $late ) {
            return;
        }
        $this->recovering_reservation = true;
        try {
            $result = $this->create_bookings_for_order( $order );
            if ( is_wp_error( $result ) ) {
                $order->update_meta_data( '_rmwc_booking_conflict', $result->get_error_code() );
                /* translators: 1: Booking validation error message. 2: WooCommerce order number. */
                $order->add_order_note( sprintf( __( 'WARNING rental booking: %1$s Please review order %2$s manually.', 'patsch9-rental-engine' ), $result->get_error_message(), $order->get_order_number() ) );
                if ( $order->get_date_paid() ) {
                    $order->set_status( 'on-hold' );
                }
                $order->save();
            } elseif ( $late ) {
                $order->update_status( 'processing' );
            }
        } finally {
            $this->recovering_reservation = false;
        }
    }

    private function create_bookings_for_order( WC_Order $order ) {
        global $wpdb;
        $table  = $this->table();
        $groups = [];

        foreach ( $order->get_items() as $item_id => $item ) {
            // An administrator may deliberately cancel only the rental reservation
            // while keeping the WooCommerce order for documentation/accounting.
            // Persist that decision on the order item so later status changes do
            // not silently recreate the cancelled reservation.
            if ( 'yes' === $item->get_meta( '_rmwc_booking_admin_cancelled', true ) ) {
                continue;
            }
            $r = $item->get_meta( '_rmwc_rental_data', true );
            if ( ! is_array( $r ) || empty( $r['product_id'] ) || empty( $r['start'] ) || empty( $r['end'] ) ) {
                continue;
            }
            $product_id = absint( $r['product_id'] );
            if ( ! $product_id || ! $this->is_rental( $product_id ) ) {
                return new WP_Error( 'rmwc_booking_product', __( 'A rental item is no longer validly configured.', 'patsch9-rental-engine' ) );
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned operational tables require current state; WordPress provides no CRUD API for these tables.
            $exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE order_id = %d AND order_item_id = %d AND status IN ('reserved','blocked') LIMIT 1", $table, $order->get_id(), $item_id ) );
            if ( $exists ) {
                continue;
            }
            $interval = $this->build_interval( $product_id, sanitize_text_field( $r['start'] ), sanitize_text_field( $r['end'] ) );
            if ( is_wp_error( $interval ) ) {
                return new WP_Error( 'rmwc_booking_dates', __( 'A rental period of the order is invalid.', 'patsch9-rental-engine' ) );
            }
            $qty = max( 1, (int) $item->get_quantity() );
            if ( $qty > $this->capacity( $product_id ) ) {
                return new WP_Error( 'rmwc_booking_capacity', __( 'The quantity requested exceeds the available rental stock.', 'patsch9-rental-engine' ) );
            }
            $groups[ $product_id ][] = [
                'item_id'  => (int) $item_id,
                'interval' => $interval,
                'quantity' => $qty,
            ];
        }

        if ( ! $groups ) {
            return true;
        }
        ksort( $groups, SORT_NUMERIC );
        $locks = [];
        $inserted_ids = [];
        $committed = false;
        try {
            foreach ( array_keys( $groups ) as $product_id ) {
                $lock_name = $this->booking_lock_name( $product_id );
                $got_lock  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 8)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Booking advisory locks must reflect current database state and are intentionally not cached.
                if ( 1 !== $got_lock ) {
                    return new WP_Error( 'rmwc_booking_lock', __( 'The rental stock just could not be safely reserved. Please try ordering again.', 'patsch9-rental-engine' ) );
                }
                $locks[] = $lock_name;
            }

            // Re-check everything while all relevant product locks are held.
            foreach ( $groups as $product_id => $entries ) {
                $intervals = [];
                foreach ( $entries as $entry ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned operational tables require current state; WordPress provides no CRUD API for these tables.
                    $exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE order_id = %d AND order_item_id = %d AND status IN ('reserved','blocked') LIMIT 1", $table, $order->get_id(), $entry['item_id'] ) );
                    if ( $exists ) {
                        continue;
                    }
                    $intervals[] = [
                        'start_at' => $entry['interval']['start_at'],
                        'end_at'   => $entry['interval']['end_at'],
                        'quantity' => $entry['quantity'],
                    ];
                }
                if ( $intervals && ! $this->capacity_available( $product_id, $intervals, 0 ) ) {
                    return new WP_Error( 'rmwc_booking_conflict', __( 'The desired rental period has just been booked elsewhere. Please select a new period.', 'patsch9-rental-engine' ) );
                }
            }

            foreach ( $groups as $product_id => $entries ) {
                foreach ( $entries as $entry ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned operational tables require current state; WordPress provides no CRUD API for these tables.
                    $exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE order_id = %d AND order_item_id = %d AND status IN ('reserved','blocked') LIMIT 1", $table, $order->get_id(), $entry['item_id'] ) );
                    if ( $exists ) {
                        continue;
                    }
                    $interval = $entry['interval'];
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned operational tables require current state; WordPress provides no CRUD API for these tables.
                    $ok = $wpdb->insert( $table, [
                        'product_id'     => $product_id,
                        'order_id'       => $order->get_id(),
                        'order_item_id'  => $entry['item_id'],
                        'source'         => 'order',
                        'start_date'     => $interval['start_date'],
                        'end_date'       => $interval['end_date'],
                        'start_at'       => $interval['start_at'],
                        'end_at'         => $interval['end_at'],
                        'quantity'       => $entry['quantity'],
                        'customer_name'  => $this->limit_text( sanitize_text_field( $order->get_formatted_billing_full_name() ), 190 ),
                        'customer_email' => $this->limit_text( sanitize_email( $order->get_billing_email() ), 190 ),
                        'note'           => '',
                        'status'         => 'reserved',
                        'created_at'     => current_time( 'mysql' ),
                    ], [ '%d','%d','%d','%s','%s','%s','%s','%s','%d','%s','%s','%s','%s','%s' ] );
                    if ( false === $ok ) {
                        return new WP_Error( 'rmwc_booking_database', __( 'The rental reservation could not be stored safely. Nothing was charged; please try again.', 'patsch9-rental-engine' ) );
                    }
                    $inserted_ids[] = (int) $wpdb->insert_id;
                }
            }

            $finalized = apply_filters( 'rmwc_finalize_booking_reservation', true, $order, $inserted_ids );
            if ( is_wp_error( $finalized ) || false === $finalized ) {
                return is_wp_error( $finalized )
                    ? $finalized
                    : new WP_Error( 'rmwc_booking_finalize', __( 'The rental reservation could not be fully prepared. Please try again.', 'patsch9-rental-engine' ) );
            }
            do_action( 'rmwc_bookings_created', $order, $inserted_ids );

            if ( $this->order_deposit_total( $order ) > 0 && ! $order->get_meta( '_rmwc_deposit_status', true ) ) {
                $order->update_meta_data( '_rmwc_deposit_status', 'offen' );
            }
            $order->delete_meta_data( '_rmwc_booking_conflict' );
            $order->save();
            $this->schedule_unpaid_expiry( $order );
            $committed = true;
            return true;
        } catch ( Throwable $error ) {
            return new WP_Error( 'rmwc_booking_finalize', __( 'The rental reservation could not be fully prepared. Please try again.', 'patsch9-rental-engine' ) );
        } finally {
            try {
                if ( ! $committed ) {
                    $this->rollback_booking_reservations( $inserted_ids, $order->get_id() );
                }
            } finally {
                foreach ( array_reverse( $locks ) as $lock_name ) {
                    $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the matching booking advisory lock immediately; caching is invalid here.
                }
            }
        }
    }

    private function rollback_booking_reservations( array $ids, $order_id ) {
        global $wpdb;
        foreach ( $ids as $booking_id ) {
            // Clean the owning module even if an earlier third-party hook throws.
            if ( class_exists( 'RMWC_V2_Workflow' ) ) {
                try {
                    RMWC_V2_Workflow::instance()->cancel_booking_assignments( $booking_id, $order_id );
                } catch ( Throwable $error ) {
                    wc_get_logger()->error( 'Reservation assignment rollback failed.', [ 'source' => 'patsch9-rental-engine', 'order_id' => $order_id ] );
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compensate only rows inserted by this reservation attempt while product locks are held.
            $wpdb->delete( $this->table(), [ 'id' => $booking_id, 'order_id' => $order_id ], [ '%d', '%d' ] );
            try {
                do_action( 'rmwc_booking_cancelled', $booking_id, $order_id );
            } catch ( Throwable $error ) {
                wc_get_logger()->error( 'Reservation rollback callback failed.', [ 'source' => 'patsch9-rental-engine', 'order_id' => $order_id ] );
            }
        }
    }

    private function unpaid_hold_minutes() {
        $minutes = (int) get_option( 'rmwc_unpaid_hold_minutes', 60 );
        return max( 5, min( 1440, $minutes ) );
    }

    /**
     * Gateways that intentionally do not confirm payment immediately, e.g.
     * invoice, bank transfer, cheque or cash on delivery. Keep this in sync
     * with the V2 deposit module and expose the same filter so custom invoice
     * gateways only need to be configured once.
     */
    private function offline_gateway_ids() {
        $stored = get_option( 'rmwc_v2_offline_gateway_ids', 'bacs,cheque,cod,p9od_pay_on_pickup' );
        $ids    = array_values( array_filter( array_map( 'sanitize_key', preg_split( '/[\s,;]+/', (string) $stored ) ?: [] ) ) );
        return apply_filters( 'rmwc_offline_gateway_ids', $ids );
    }

    private function order_uses_offline_gateway( WC_Order $order ) {
        $gateway_id = sanitize_key( (string) $order->get_payment_method() );
        return '' !== $gateway_id && in_array( $gateway_id, $this->offline_gateway_ids(), true );
    }

    private function order_has_active_rental_reservation( WC_Order $order ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned operational tables require current state; WordPress provides no CRUD API for these tables.
        return 0 < (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE order_id = %d AND status IN ('reserved','blocked')",
                $this->table(),
                $order->get_id()
            )
        );
    }

    private function unpaid_expiry_applies( WC_Order $order ) {
        if ( $order->is_paid() || $order->get_date_paid() || ! $order->has_status( 'pending' ) ) {
            return false;
        }
        return ! $this->order_uses_offline_gateway( $order );
    }

    private function schedule_unpaid_expiry( WC_Order $order ) {
        if ( ! $this->unpaid_expiry_applies( $order ) ) {
            $this->unschedule_unpaid_expiry( $order->get_id() );
            return;
        }
        $order_id = $order->get_id();
        $run_at   = time() + ( $this->unpaid_hold_minutes() * MINUTE_IN_SECONDS );
        if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_single_action' ) ) {
            if ( ! as_has_scheduled_action( 'rmwc_expire_unpaid_order', [ $order_id ], 'patsch9-rental-engine' ) ) {
                as_schedule_single_action( $run_at, 'rmwc_expire_unpaid_order', [ $order_id ], 'patsch9-rental-engine', true );
            }
            return;
        }
        if ( ! wp_next_scheduled( 'rmwc_expire_unpaid_order', [ $order_id ] ) ) {
            wp_schedule_single_event( $run_at, 'rmwc_expire_unpaid_order', [ $order_id ] );
        }
    }

    private function unschedule_unpaid_expiry( $order_id ) {
        $order_id = absint( $order_id );
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( 'rmwc_expire_unpaid_order', [ $order_id ], 'patsch9-rental-engine' );
        }
        wp_clear_scheduled_hook( 'rmwc_expire_unpaid_order', [ $order_id ] );
    }

    public function handle_order_status_change( $order_id, $from, $to, $order ) {
        unset( $from );
        if ( 'cancelled' === $to && $order instanceof WC_Order && $order->get_meta( '_rmwc_expired_unpaid' ) ) {
            $this->ensure_order_bookings( $order_id );
        }
        if ( 'pending' !== $to ) {
            $this->unschedule_unpaid_expiry( $order_id );
        } elseif ( $order instanceof WC_Order ) {
            $this->schedule_unpaid_expiry( $order );
        }
    }

    public function expire_unpaid_order( $order_id ) {
        $order_id = absint( $order_id );
        if ( ! $order_id ) {
            return;
        }

        global $wpdb;
        $scope     = ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' ) . '|' . $wpdb->prefix . '|' . get_current_blog_id() . '|' . $order_id;
        $lock_name = 'rmwc_exp_' . substr( hash( 'sha256', $scope ), 0, 40 );
        $locked    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 2 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Serializes duplicate expiry workers for one order.
        if ( 1 !== $locked ) {
            return;
        }

        try {
            // Reload only after the lock was acquired so a second scheduled
            // worker cannot act on the same stale order state.
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $order->get_data_store()->read( $order );
                $order->read_meta_data( true );
            }
            if ( ! $order || ! $this->unpaid_expiry_applies( $order ) ) {
                return;
            }
            if ( ! $this->order_has_active_rental_reservation( $order ) ) {
                return;
            }
            // Re-check the payment/status immediately before the state change.
            $order = wc_get_order( $order_id );
            if ( $order ) {
                $order->get_data_store()->read( $order );
                $order->read_meta_data( true );
            }
            if ( ! $order || ! $this->unpaid_expiry_applies( $order ) ) {
                return;
            }
            $order->update_meta_data( '_rmwc_expired_unpaid', time() );
            $order->save_meta_data();
            /* translators: %d: Reservation hold time in minutes. */
            $order->update_status( 'cancelled', sprintf( __( 'Rental: unpaid online reservation automatically released after %d minutes.', 'patsch9-rental-engine' ), $this->unpaid_hold_minutes() ) );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the matching application-level lock.
        }
    }

    /**
     * WooCommerce has its own pending-order cancellation based on the global
     * stock-hold timeout. Do not let that cancel a rental paid through an
     * explicitly configured offline gateway such as invoice/bank transfer.
     * Manual cancellation and gateway-driven failures are not affected.
     */
    public function protect_offline_rental_from_wc_unpaid_cancellation( $should_cancel, $order ) {
        if ( ! $should_cancel || ! $order instanceof WC_Order ) {
            return $should_cancel;
        }
        if ( ! $this->order_uses_offline_gateway( $order ) ) {
            return $should_cancel;
        }
        if ( ! $this->order_has_active_rental_reservation( $order ) ) {
            return $should_cancel;
        }
        return false;
    }

    public function cancel_order_bookings( $order_id ) {
        global $wpdb;
        $order_id = absint( $order_id );
        if ( ! $order_id ) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned operational tables require current state; WordPress provides no CRUD API for these tables.
        $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE order_id = %d AND status <> %s', $this->table(), $order_id, 'cancelled' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned operational tables require current state; WordPress provides no CRUD API for these tables.
        $wpdb->update( $this->table(), [ 'status' => 'cancelled' ], [ 'order_id' => $order_id ], [ '%s' ], [ '%d' ] );
        foreach ( array_map( 'absint', is_array( $ids ) ? $ids : [] ) as $booking_id ) {
            if ( $booking_id ) {
                do_action( 'rmwc_booking_cancelled', $booking_id, $order_id );
            }
        }
    }

}
