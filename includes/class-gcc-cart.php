<?php
/**
 * Cart and checkout integration.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the redemption flow into WooCommerce coupons, fees and totals.
 */
class Cart {

	/**
	 * Coupon code used to carry a single card's value.
	 *
	 * @var string
	 */
	const COUPON_PREFIX = 'gcc_';

	/**
	 * Whether a sync is already running, to stop it re-entering itself.
	 *
	 * @var bool
	 */
	protected static $syncing = false;

	/**
	 * Whether the plugin may add/remove cart coupons right now.
	 *
	 * @var bool
	 */
	protected static $mutating = true;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_init', array( __CLASS__, 'register_coupons' ) );
		add_action( 'woocommerce_init', array( __CLASS__, 'restore_wallet' ), 5 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'forget_wallet' ), 30 );

		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'order_totals' ), 20, 3 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'capture_redemption' ), 10, 3 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_handle_status' ), 20, 4 );

		add_action( 'wp_ajax_gcc_redeem', array( __CLASS__, 'ajax_redeem' ) );
		add_action( 'wp_ajax_nopriv_gcc_redeem', array( __CLASS__, 'ajax_redeem' ) );
		add_action( 'wp_ajax_gcc_remove', array( __CLASS__, 'ajax_remove' ) );
		add_action( 'wp_ajax_nopriv_gcc_remove', array( __CLASS__, 'ajax_remove' ) );

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'checkout_notice' ) );
	}

	/**
	 * Load the shopper's saved redemptions from the session on every request.
	 *
	 * Without this the applied cards from the AJAX call are gone by the time
	 * checkout renders or processes the order, so the totals ignore them.
	 */
	public static function restore_wallet() {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		Wallet::restore_session();
	}

	/**
	 * Drop redeemed codes from the session once the order is complete, so a
	 * fully spent card is not re-proposed on the shopper's next visit.
	 */
	public static function forget_wallet() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'gcc_applied', array() );
		}
	}

	/**
	 * Ensure the plugin's hidden coupons exist.
	 */
	public static function register_coupons() {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return;
		}

		foreach ( Wallet::applied() as $card ) {
			self::ensure_coupon( $card );
		}

		if ( Wallet::credit_allowed() ) {
			self::ensure_coupon( null, 'credit' );
		}
	}

	/**
	 * Create or update the fixed-cart coupon backing a card or credit.
	 *
	 * @param \GCC\Card|null $card Card, or null for store credit.
	 * @param string         $kind 'card' or 'credit'.
	 * @return \WC_Coupon|null
	 */
	public static function ensure_coupon( $card, $kind = 'card' ) {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return null;
		}

		$code  = self::coupon_code( $card, $kind );
		$amount = 'credit' === $kind
			? Wallet::apply_credit()
			: ( $card ? $card->get_available() : 0.0 );

		$amount = round( (float) $amount, wc_get_rounding_precision() );

		if ( $amount <= 0 ) {
			return null;
		}

		$existing = new \WC_Coupon( $code );

		if ( $existing->get_id() ) {
			$coupon = $existing;
		} else {
			$coupon = new \WC_Coupon();
			$coupon->set_code( $code );
		}

		$coupon->set_amount( $amount );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_virtual( true );
		$coupon->set_individual_use( false );
		$coupon->set_usage_limit_per_user( 0 );
		$coupon->set_email_restrictions( array() );

		if ( $card ) {
			$coupon->set_usage_limit( 0 );
		}

		// Keep the coupon off public lists and out of coupon emails.
		update_post_meta( $coupon->get_id(), '_gcc_hidden', 'yes' );

		$coupon->save();

		return $coupon;
	}

	/**
	 * Build the coupon code for a card or for credit.
	 *
	 * @param \GCC\Card|null $card Card.
	 * @param string         $kind 'card' or 'credit'.
	 * @return string
	 */
	public static function coupon_code( $card, $kind = 'card' ) {
		if ( 'credit' === $kind || ! $card ) {
			return self::COUPON_PREFIX . 'credit';
		}

		return self::COUPON_PREFIX . Card::normalize_code( $card->code );
	}

	/**
	 * Remove the plugin's coupons from the cart.
	 */
	public static function clear_coupons() {
		if ( ! WC()->cart ) {
			return;
		}

		foreach ( WC()->cart->get_coupons() as $code => $coupon ) {
			if ( 0 === strpos( $code, self::COUPON_PREFIX ) ) {
				if ( ! self::$mutating ) {
					continue;
				}

				WC()->cart->remove_coupon( $code );
			}
		}
	}

	/**
	 * Sync cart coupons with the current redemption state.
	 *
	 * Runs on every cart/checkout update so the totals always reflect the
	 * cards and credit that are actually valid right now.
	 *
	 * WooCommerce recalculates totals whenever a coupon is applied or removed,
	 * so a naive "clear then re-apply" here would remove the coupon it has just
	 * added and trigger the calculation again, forever. Applying and removing
	 * are therefore suppressed while a sync is already running, and the whole
	 * body is guarded by a re-entrancy flag.
	 */
	public static function sync() {
		if ( ! WC()->cart || self::$syncing ) {
			return;
		}

		self::$syncing = true;
		self::$mutating = true;

		try {
			self::do_sync();
		} finally {
			self::$mutating = false;
			self::$syncing = false;
		}
	}

	/**
	 * Replace the cart's plugin coupons so they match the redemption state.
	 *
	 * Coupon mutations are swallowed while syncing so that the recalculations
	 * they trigger do not re-enter sync().
	 */
	protected static function do_sync() {
		self::clear_coupons();

		// Snapshot the undiscounted total BEFORE any coupon is applied. Each
		// apply_coupon() below recalculates the cart immediately, so anything
		// computed from the live cart afterwards would already include the
		// discounts applied so far and the remaining amount would collapse.
		$order_total = (float) WC()->cart->get_total( 'edit' );

		if ( $order_total <= 0 ) {
			return;
		}

		$remaining = $order_total;

		// Store credit first, against the undiscounted total, so a card applied
		// afterwards cannot shrink the pool the credit is measured against.
		if ( Wallet::credit_allowed() && $remaining > 0 ) {
			$balance = Credit::get_balance( get_current_user_id() );
			$cap     = (float) Settings::get( 'credit_max_per_order' );
			$min     = (float) Settings::get( 'credit_min_redeem' );
			$pool    = $cap > 0 ? min( $remaining, $cap ) : $remaining;
			$use     = round( min( $balance, $pool ), wc_get_rounding_precision() );

			if ( $use > 0 && ( $min <= 0 || $use >= $min ) ) {
				if ( self::apply_card_coupon( null, $use, 'credit' ) ) {
					$remaining = round( $remaining - $use, wc_get_rounding_precision() );
				}
			}
		}

		foreach ( Wallet::applied() as $card ) {
			$available = $card->get_available();

			if ( $available <= 0 || $remaining <= 0 ) {
				continue;
			}

			$use = round( min( $available, $remaining ), wc_get_rounding_precision() );

			if ( self::apply_card_coupon( $card, $use ) ) {
				$remaining = round( $remaining - $use, wc_get_rounding_precision() );
			}
		}
	}

	/**
	 * Create or refresh the hidden coupon carrying $use, and put it on the cart.
	 *
	 * @param \GCC\Card|null $card Card, or null for store credit.
	 * @param float          $use  Amount to carry.
	 * @param string         $kind 'card' or 'credit'.
	 * @return bool Whether the coupon was applied.
	 */
	protected static function apply_card_coupon( $card, $use, $kind = 'card' ) {
		if ( ! class_exists( 'WC_Coupon' ) || ! WC()->cart || $use <= 0 ) {
			return false;
		}

		$code = self::coupon_code( $card, $kind );

		$coupon = new \WC_Coupon( $code );

		if ( ! $coupon->get_id() ) {
			$coupon = new \WC_Coupon();
			$coupon->set_code( $code );
		}

		$coupon->set_amount( $use );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_virtual( true );
		$coupon->set_individual_use( false );

		update_post_meta( $coupon->get_id(), '_gcc_hidden', 'yes' );
		$coupon->save();

		$applied = in_array( $code, array_keys( (array) WC()->cart->get_coupons() ), true );

		if ( ! $applied && self::$mutating ) {
			WC()->cart->apply_coupon( $code );
		}

		return $applied || self::$mutating;
	}

	/**
	 * Hook the sync into WooCommerce's cart updates.
	 */
	public static function hook_sync() {
		add_action( 'woocommerce_after_calculate_totals', array( __CLASS__, 'sync' ), 5 );
		add_action( 'woocommerce_mini_cart_update', array( __CLASS__, 'sync' ), 20 );
	}

	/**
	 * Record the redemption amounts on the order before payment.
	 *
	 * @param int        $order_id Order id.
	 * @param array      $posted   Checkout fields.
	 * @param \WC_Order  $order    Order object.
	 */
	public static function capture_redemption( $order_id, $posted = array(), $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$card_amount  = 0.0;
		$card_entries = array();

		foreach ( Wallet::applied() as $card ) {
			$available = $card->get_available();

			if ( $available <= 0 ) {
				continue;
			}

			$card_entries[] = array(
				'card_id' => $card->id,
				'code'    => $card->code,
				'spent'   => $available,
			);

			$card_amount += $available;
		}

		$credit_amount = 0.0;

		if ( Wallet::credit_allowed() ) {
			$credit_amount = (float) $order->get_meta( '_gcc_credit_amount' );

			if ( ! $credit_amount ) {
				$credit_amount = min(
					Credit::get_balance( (int) $order->get_user_id() ),
					max( 0.0, (float) $order->get_total() )
				);
			}
		}

		$card_amount = round( min( $card_amount, max( 0.0, (float) $order->get_total() ) ), wc_get_rounding_precision() );

		$order->update_meta_data( '_gcc_card_amount', $card_amount );
		$order->update_meta_data( '_gcc_credit_amount', $credit_amount );
		$order->update_meta_data(
			'_gcc_redemption',
			array(
				'cards'  => $card_entries,
				'credit' => $credit_amount,
			)
		);
		$order->save();
	}

	/**
	 * Handle order status changes: expire or restore on cancel/refund.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Previous status.
	 * @param string   $to       New status.
	 * @param \WC_Order $order   Order.
	 */
	public static function maybe_handle_status( $order_id, $from, $to, $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$meta = $order->get_meta( '_gcc_redemption', true );

		if ( ! is_array( $meta ) ) {
			return;
		}

		if ( in_array( $to, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			$already = $order->get_meta( '_gcc_restored', true );

			if ( $already ) {
				return;
			}

			Wallet::refund(
				$order,
				(float) $order->get_meta( '_gcc_card_amount' ),
				(float) $order->get_meta( '_gcc_credit_amount' )
			);

			$order->update_meta_data( '_gcc_restored', 'yes' );
			$order->save();

			$order->add_order_note( __( 'Gift card and store credit amounts were returned to the customer.', 'giftcard-credit' ) );
		}
	}

	/**
	 * Add gift card lines to the order totals display.
	 *
	 * @param array    $totals Existing totals.
	 * @param \WC_Order $order  Order.
	 * @param string   $context Where the totals render.
	 * @return array
	 */
	public static function order_totals( $totals, $order, $context = 'view' ) {
		$card_amount = (float) $order->get_meta( '_gcc_card_amount' );

		if ( $card_amount > 0 ) {
			$totals['gcc_card'] = array(
				'label' => __( 'Gift cards', 'giftcard-credit' ),
				'value' => wp_strip_all_tags( wc_price( -$card_amount ) ),
			);
		}

		$credit_amount = (float) $order->get_meta( '_gcc_credit_amount' );

		if ( $credit_amount > 0 ) {
			$totals['gcc_credit'] = array(
				'label' => __( 'Store credit', 'giftcard-credit' ),
				'value' => wp_strip_all_tags( wc_price( -$credit_amount ) ),
			);
		}

		return $totals;
	}

	/**
	 * AJAX: apply a gift card code.
	 */
	public static function ajax_redeem() {
		check_ajax_referer( 'gcc_redeem', 'nonce' );

		$code = isset( $_REQUEST['code'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['code'] ) ) : '';

		if ( '' === $code ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a gift card code.', 'giftcard-credit' ) ) );
		}

		$result = Wallet::apply_code( $code );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		self::sync();

		wp_send_json_success(
			array(
				'message'   => __( 'Gift card applied.', 'giftcard-credit' ),
				'total'     => WC()->cart ? WC()->cart->get_total( 'edit' ) : '',
				'available' => Wallet::available_to_shopper(),
			)
		);
	}

	/**
	 * AJAX: remove an applied gift card.
	 */
	public static function ajax_remove() {
		check_ajax_referer( 'gcc_redeem', 'nonce' );

		$code = isset( $_REQUEST['code'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['code'] ) ) : '';

		Wallet::remove_code( $code );

		self::sync();

		wp_send_json_success(
			array(
				'message' => __( 'Gift card removed.', 'giftcard-credit' ),
				'total'   => WC()->cart ? WC()->cart->get_total( 'edit' ) : '',
			)
		);
	}

	/**
	 * Enqueue front-end assets.
	 */
	public static function assets() {
		if ( ! is_cart() && ! is_checkout() ) {
			return;
		}

		wp_register_style( 'gcc-front', GCC_PLUGIN_URL . 'assets/css/front.css', array(), GCC_VERSION );
		wp_enqueue_style( 'gcc-front' );

		wp_register_script(
			'gcc-front',
			GCC_PLUGIN_URL . 'assets/js/front.js',
			array( 'jquery' ),
			GCC_VERSION,
			true
		);

		wp_localize_script(
			'gcc-front',
			'gccFront',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'gcc_redeem' ),
				'i18n'    => array(
					'applying' => __( 'Applying…', 'giftcard-credit' ),
					'error'    => __( 'Something went wrong. Please try again.', 'giftcard-credit' ),
				),
			)
		);
	}

	/**
	 * Show the redemption box at the top of checkout.
	 */
	public static function checkout_notice() {
		$cards = Wallet::shopper_cards();
		$credit = Credit::get_balance( get_current_user_id() );
		$logged_in = is_user_logged_in();

		// Guests are only offered redemption when the shop allows it. Logged-in
		// shoppers always get at least the code field, even with an empty wallet,
		// because a card may exist that is not in their wallet yet.
		if ( ! $logged_in && ! Settings::is( 'redeem_guests' ) ) {
			return;
		}

		// Cards already committed to this order are being spent by the order
		// itself; the balance line must not count them as still available.
		$card_total = 0.0;

		foreach ( $cards as $card ) {
			if ( Wallet::is_applied( $card ) ) {
				continue;
			}

			$card_total += $card->get_available();
		}

		$total = $credit + $card_total;

		$GLOBALS['gcc_checkout_notice'] = true;

		if ( $total > 0 ) {
			$parts = array();

			if ( $card_total > 0 ) {
				$parts[] = sprintf(
					/* translators: %s: amount */
					__( '%s in gift cards', 'giftcard-credit' ),
					'<strong>' . wc_price( $card_total ) . '</strong>'
				);
			}

			if ( $credit > 0 ) {
				$parts[] = sprintf(
					/* translators: %s: amount */
					__( '%s in store credit', 'giftcard-credit' ),
					'<strong>' . wc_price( $credit ) . '</strong>'
				);
			}

			printf(
				'<p class="gcc-checkout-balance">%s</p>',
				wp_kses_post(
					sprintf(
						/* translators: %s: balances */
						__( 'You have %s available and it will be applied to this order.', 'giftcard-credit' ),
						implode( ' ' . __( 'and', 'giftcard-credit' ) . ' ', $parts )
					)
				)
			);
		}

		// Everyone gets a code field. A logged-in shopper can be redeeming a card that
		// is not in their wallet yet, so gating this on ! $logged_in left members with
		// no way to spend anything.
		echo Shortcodes::redeem_form(
			array(
				'title'    => __( 'Have a gift card?', 'giftcard-credit' ),
				'submit'   => __( 'Apply', 'giftcard-credit' ),
				'redirect' => '',
			)
		);
	}
}