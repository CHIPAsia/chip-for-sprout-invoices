<?php
/**
 * CHIP refund handling for Sprout Invoices payments.
 *
 * @package ChipForSproutInvoices
 */

if ( ! defined( 'ABSPATH' ) ) {
	die; // Cannot access directly.
}

/**
 * Refunds a CHIP payment from the Sprout Invoices payments screen.
 *
 * Sprout Invoices' own "Refund" row action only writes a local status; it
 * never talks to a gateway. Money movement therefore has to be an explicit
 * action of its own, offered on CHIP payments that the gateway will still
 * accept a refund for.
 */
class Chip_Sprout_Invoices_Refund {

	const NONCE = 'si_chip_refund_payment';

	/**
	 * Registers the admin hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		add_action( 'wp_ajax_si_chip_refund', array( __CLASS__, 'handle_refund' ) );
	}

	/**
	 * Enqueues the refund script on the payments screen.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function enqueue_scripts( $hook ) {
		if ( 'sa_invoice_page_sprout-apps/invoice_payments' !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'si-chip-refund',
			SA_ADDON_CHIP_URL . 'assets/refund.js',
			array( 'jquery' ),
			SA_ADDON_CHIP_VERSION,
			true
		);

		wp_localize_script(
			'si-chip-refund',
			'siChipRefund',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'action'      => 'si_chip_refund',
				'confirm'     => __(
					'Refund this payment at CHIP? This cannot be undone.',
					'chip-for-sprout-invoices'
				),
				'partialHint' => __(
					'Leave empty to refund the full amount, or enter an amount in minor units (sen).',
					'chip-for-sprout-invoices'
				),
				'working'     => __( 'Refunding...', 'chip-for-sprout-invoices' ),
				'failed'      => __( 'Refund failed. Check the logs for details.', 'chip-for-sprout-invoices' ),
			)
		);
	}

	/**
	 * Performs the refund.
	 *
	 * @return void
	 */
	public static function handle_refund() {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! current_user_can( 'manage_sprout_invoices_payments' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'You are not allowed to refund payments.', 'chip-for-sprout-invoices' ) ),
				403
			);
		}

		$payment_id = isset( $_POST['payment_id'] ) ? absint( wp_unslash( $_POST['payment_id'] ) ) : 0;
		$amount     = isset( $_POST['amount'] ) ? absint( wp_unslash( $_POST['amount'] ) ) : 0;

		if ( ! $payment_id ) {
			wp_send_json_error( array( 'message' => __( 'No payment was given.', 'chip-for-sprout-invoices' ) ), 400 );
		}

		$payment = SI_Payment::get_instance( $payment_id );

		if ( ! is_a( $payment, 'SI_Payment' ) ) {
			wp_send_json_error( array( 'message' => __( 'Payment not found.', 'chip-for-sprout-invoices' ) ), 404 );
		}

		$result = self::refund_payment( $payment, $amount );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( array( 'message' => $result ) );
	}

	/**
	 * Refunds a payment at CHIP and updates the local record.
	 *
	 * The local status only changes once CHIP confirms the refund, mirroring
	 * how the rest of this plugin treats the gateway as the source of truth.
	 *
	 * @param SI_Payment $payment Payment.
	 * @param int        $amount  Amount in minor units; 0 means the full amount.
	 * @return string|WP_Error Success message, or an error.
	 */
	public static function refund_payment( SI_Payment $payment, $amount = 0 ) {
		$purchase_id = $payment->get_post_meta( SI_Chip_EC::PURCHASE_ID_META );

		if ( ! $purchase_id ) {
			return new WP_Error(
				'si_chip_no_purchase',
				__( 'This payment has no CHIP purchase attached.', 'chip-for-sprout-invoices' )
			);
		}

		if ( SI_Payment::STATUS_COMPLETE !== $payment->get_status() ) {
			return new WP_Error(
				'si_chip_not_refundable',
				__( 'Only completed payments can be refunded.', 'chip-for-sprout-invoices' )
			);
		}

		$refund_marker   = 'si_chip_refund_pending_' . $payment->get_id();
		$refund_meta_key = '_chip_refund_pending';
		$refundable_meta = '_chip_refund_pending_refundable';
		$api             = SI_Chip_EC::api();

		$pending_since = (int) $payment->get_post_meta( $refund_meta_key, true );

		if ( $pending_since > 0 ) {
			$current_purchase = $api->get_payment( $purchase_id );

			if ( ! is_array( $current_purchase ) ) {
				return new WP_Error(
					'si_chip_refund_lookup_failed',
					__( 'Could not read the payment from CHIP; no refund was sent.', 'chip-for-sprout-invoices' )
				);
			}

			$current_status = isset( $current_purchase['status'] )
				? sanitize_text_field( (string) $current_purchase['status'] )
				: '';

			if ( 'pending_refund' === $current_status ) {
				return new WP_Error(
					'si_chip_refund_in_progress',
					__( 'A refund for this payment is already in progress.', 'chip-for-sprout-invoices' )
				);
			}

			if ( 'refunded' === $current_status ) {
				delete_post_meta( $payment->get_id(), $refund_meta_key );
				delete_post_meta( $payment->get_id(), $refundable_meta );
				delete_option( $refund_marker );
				$payment->set_status( SI_Payment::STATUS_REFUND );

				return __( 'This payment has already been refunded at CHIP.', 'chip-for-sprout-invoices' );
			}

			// If the gateway reports another status, a pending attempt that
			// actually moved money (refundable amount dropped) must still block.
			$refundable_before = (int) $payment->get_post_meta( $refundable_meta, true );
			$refundable_now    = isset( $current_purchase['refundable_amount'] )
				? (int) $current_purchase['refundable_amount']
				: null;

			if ( $refundable_before > 0 && null !== $refundable_now && $refundable_now < $refundable_before ) {
				if ( 0 === $refundable_now ) {
					delete_post_meta( $payment->get_id(), $refund_meta_key );
					delete_post_meta( $payment->get_id(), $refundable_meta );
					delete_option( $refund_marker );
					$payment->set_status( SI_Payment::STATUS_REFUND );

					return __( 'This payment has been refunded at CHIP.', 'chip-for-sprout-invoices' );
				}

				return new WP_Error(
					'si_chip_refund_in_progress',
					__( 'A refund for this payment is still in progress.', 'chip-for-sprout-invoices' )
						. ' ' . __( 'Check the CHIP dashboard before retrying.', 'chip-for-sprout-invoices' )
				);
			}

			// The gateway reports neither pending_refund nor refunded and the
			// refundable amount did not drop, so the earlier attempt did not
			// settle; allow a new refund.
			delete_post_meta( $payment->get_id(), $refund_meta_key );
			delete_post_meta( $payment->get_id(), $refundable_meta );
			delete_option( $refund_marker );
		}

		// The gateway decides whether a purchase can be refunded, and asking
		// anyway earns an opaque `invalid enum for type Acquirer: None`. A
		// purchase settled without an acquirer (marked as paid, or a direct
		// debit that has not cleared) reports a refund_availability that is not
		// `all`, and the merchant gets the real reason instead of a gateway
		// error they cannot act on.
		$purchase = $api->get_payment( $purchase_id );

		if ( ! is_array( $purchase ) ) {
			return new WP_Error(
				'si_chip_refund_lookup_failed',
				__( 'Could not read the payment from CHIP; no refund was sent.', 'chip-for-sprout-invoices' )
			);
		}

		$availability = isset( $purchase['refund_availability'] ) ? (string) $purchase['refund_availability'] : '';

		if ( 'all' !== $availability ) {
			return new WP_Error(
				'si_chip_not_refundable_here',
				sprintf(
					/* translators: %s: the gateway's refund availability value */
					__(
						'CHIP cannot refund this payment (refund availability: %s). Refund at the CHIP dashboard.',
						'chip-for-sprout-invoices'
					),
					'' !== $availability ? $availability : __( 'unknown', 'chip-for-sprout-invoices' )
				)
			);
		}

		$paid_in_sen = Chip_Sprout_Invoices_Helper::to_minor_units( $payment->get_amount() );

		if ( $amount < 0 || $amount > $paid_in_sen ) {
			return new WP_Error(
				'si_chip_bad_amount',
				sprintf(
					/* translators: %s: the amount the payment was for */
					__( 'The refund cannot exceed the payment amount of %s.', 'chip-for-sprout-invoices' ),
					sa_get_formatted_money( $payment->get_amount() )
				)
			);
		}

		$params = array();

		// A full refund is asked for by sending no amount at all: sending the
		// exact total is the same thing but leaves no room for the gateway to
		// treat it as a partial refund of a marginally different total.
		if ( $amount > 0 && $amount < $paid_in_sen ) {
			$params['amount'] = $amount;
		} elseif ( $amount <= 0 ) {
			$amount = $paid_in_sen;
		}

		$marker_now = time();
		$claimed    = self::claim_refund_marker( $refund_marker, $marker_now );

		if ( ! $claimed ) {
			$started = (int) get_option( $refund_marker );

			if ( $started > 0 && ( $marker_now - $started ) > 15 * MINUTE_IN_SECONDS ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$deleted = $wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
						$refund_marker,
						(string) $started
					)
				);

				if ( $deleted ) {
					wp_cache_delete( $refund_marker, 'options' );
					$claimed = self::claim_refund_marker( $refund_marker, $marker_now );
				}
			}
		}

		if ( ! $claimed ) {
			return new WP_Error(
				'si_chip_refund_in_progress',
				__( 'A refund for this payment is already in progress.', 'chip-for-sprout-invoices' )
			);
		}

		$pending_refundable = isset( $purchase['refundable_amount'] ) ? (int) $purchase['refundable_amount'] : 0;

		$result = $api->refund_payment( $purchase_id, $params );

		if ( ! is_array( $result ) ) {
			$response_code = (int) $api->get_last_response_code();
			$ambiguous     = ( 0 === $response_code || $response_code >= 500 );

			if ( $ambiguous ) {
				// No response, a timeout or a 5xx can mean the gateway accepted
				// the refund; keep the pending marker and reconcile against the
				// purchase status before allowing another attempt.
				update_post_meta( $payment->get_id(), $refund_meta_key, time() );
				update_post_meta( $payment->get_id(), $refundable_meta, $pending_refundable );
			} else {
				delete_option( $refund_marker );
			}

			Chip_Sprout_Invoices_Helper::log(
				'refund failed',
				array(
					'payment_id'  => $payment->get_id(),
					'purchase_id' => $purchase_id,
					'error'       => $api->get_last_error(),
				)
			);

			return new WP_Error( 'si_chip_refund_failed', $api->get_last_error() );
		}

		// `pending_refund` means the acquirer has not finished yet. Recording
		// the payment as refunded here would be a lie, so it is left alone and
		// the persistent pending marker blocks another refund until the
		// gateway purchase reports refunded or the earlier attempt failed.
		$refund_status = isset( $result['status'] ) ? sanitize_text_field( (string) $result['status'] ) : '';

		if ( 'pending_refund' === $refund_status ) {
			update_post_meta( $payment->get_id(), $refund_meta_key, time() );
			update_post_meta( $payment->get_id(), $refundable_meta, $pending_refundable );

			Chip_Sprout_Invoices_Helper::log(
				'refund pending at the acquirer',
				array(
					'payment_id'  => $payment->get_id(),
					'purchase_id' => $purchase_id,
					'refund_id'   => isset( $result['id'] ) ? $result['id'] : '',
				)
			);

			return __( 'CHIP accepted the refund and is waiting on the acquirer.', 'chip-for-sprout-invoices' )
				. ' ' . __( 'The payment will show as refunded once it completes.', 'chip-for-sprout-invoices' );
		}

		delete_option( $refund_marker );
		delete_post_meta( $payment->get_id(), $refund_meta_key );
		delete_post_meta( $payment->get_id(), $refundable_meta );

		$payment->set_status( SI_Payment::STATUS_REFUND );
		$payment->set_data(
			wp_parse_args(
				array(
					'chip_refund' => $result,
					'updated'     => sprintf(
						/* translators: %1$s: user ID, %2$s: date and time, %3$s: refunded amount */
						__( 'Refunded %3$s at CHIP by User #%1$s on %2$s', 'chip-for-sprout-invoices' ),
						get_current_user_id(),
						date_i18n( get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' ) ),
						sa_get_formatted_money( Chip_Sprout_Invoices_Helper::from_minor_units( $amount ) )
					),
				),
				$payment->get_data()
			)
		);

		do_action( 'si_chip_payment_refunded', $payment, $result );

		Chip_Sprout_Invoices_Helper::log(
			'refunded',
			array(
				'payment_id'  => $payment->get_id(),
				'purchase_id' => $purchase_id,
				'amount_sen'  => $amount,
				'refund_id'   => isset( $result['id'] ) ? $result['id'] : '',
			)
		);

		return sprintf(
			/* translators: %s: refunded amount */
			__( 'Refunded %s at CHIP.', 'chip-for-sprout-invoices' ),
			sa_get_formatted_money( Chip_Sprout_Invoices_Helper::from_minor_units( $amount ) )
		);
	}

	/**
	 * Atomically inserts the refund marker using a plain INSERT IGNORE.
	 *
	 * WordPress add_option() is not a reliable lock: it falls back to INSERT ... ON
	 * DUPLICATE KEY UPDATE and returns success when another request inserted
	 * the option in between.
	 *
	 * @param string $marker Option name.
	 * @param int    $now    Claim timestamp.
	 * @return bool True when this request inserted the marker.
	 */
	private static function claim_refund_marker( $marker, $now ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$marker,
				(string) $now
			)
		);

		wp_cache_delete( $marker, 'options' );

		return 1 === (int) $inserted;
	}
}
