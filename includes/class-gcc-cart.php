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
	 * Query-string parameter that carries a gift card code into the cart or checkout.
	 *
	 * Makes "apply this card" links and QR codes work: the code is validated and
	 * added to the shopper's wallet on first load.
	 *
	 * @var string
	 */
	const CODE_QUERY_VAR = 'code';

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

		// Label the hidden gift card / store credit coupons on the cart and
		// checkout totals so the shopper can see the discount was accepted, and
		// strip the generic "[Remove]" coupon link (removal is handled by the
		// wallet UI — removing the hidden coupon directly would not refund the
		// card and would leave the wallet out of sync).
		add_filter( 'woocommerce_cart_totals_coupon_label', array( __CLASS__, 'cart_coupon_label' ), 10, 2 );
		add_filter( 'woocommerce_cart_totals_coupon_html', array( __CLASS__, 'cart_coupon_html' ), 10, 3 );

		add_action( 'wp_ajax_gcc_redeem', array( __CLASS__, 'ajax_redeem' ) );
		add_action( 'wp_ajax_nopriv_gcc_redeem', array( __CLASS__, 'ajax_redeem' ) );
		add_action( 'wp_ajax_gcc_remove', array( __CLASS__, 'ajax_remove' ) );
		add_action( 'wp_ajax_nopriv_gcc_remove', array( __CLASS__, 'ajax_remove' ) );
		add_action( 'wp_ajax_gcc_move_to_credit', array( __CLASS__, 'ajax_move_to_credit' ) );

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'checkout_notice' ) );

		// Accept a gift card code from the URL (?code=GC-XXXX-…) on cart and checkout.
		add_filter( 'query_args', array( __CLASS__, 'allow_code_query_arg' ), 20 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_autoload_code' ), 1 );
		add_action( 'woocommerce_before_cart', array( __CLASS__, 'url_result_notice' ) );
	}

	/**
	 * Codes already handled during this request, keyed by normalized code.
	 *
	 * @var array<string,true>
	 */
	protected static $loaded_codes = array();

	/**
	 * Outcome of the URL redemption, for the notice on the page.
	 *
	 * @var array{kind:string,message:string}|null
	 */
	protected static $url_result = null;

	/**
	 * Pull a gift card code out of the URL and add it to the wallet.
	 *
	 * Runs at template_redirect, after the WooCommerce session is loaded, so the
	 * card is in the wallet before the cart is calculated or the checkout renders.
	 */
	public static function maybe_autoload_code() {
		if ( empty( $_GET[ self::CODE_QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, idempotent by design.
			return;
		}

		self::load_code_from_request( sanitize_text_field( wp_unslash( $_GET[ self::CODE_QUERY_VAR ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Validate a code from the URL and, when it is usable, put it on the cart.
	 *
	 * Split out from maybe_autoload_code() so the redemption itself can be exercised
	 * without a live request.
	 *
	 * @param string $raw Raw code as it appeared in the URL.
	 * @return true|\WP_Error True when applied, otherwise the reason it was refused.
	 */
	public static function load_code_from_request( $raw ) {
		if ( ! function_exists( 'WC' ) ) {
			return new \WP_Error( 'gcc_no_woocommerce', __( 'WooCommerce is not available.', 'giftcard-credit' ) );
		}

		if ( '' === $raw ) {
			return new \WP_Error( 'gcc_empty_code', __( 'Please enter a gift card code.', 'giftcard-credit' ) );
		}

		$key = Card::normalize_code( $raw );

		if ( '' === $key || isset( self::$loaded_codes[ $key ] ) ) {
			return new \WP_Error( 'gcc_no_code', __( 'Please enter a gift card code.', 'giftcard-credit' ) );
		}

		self::$loaded_codes[ $key ] = true;

		$applied = Wallet::apply_code( $raw );

		if ( is_wp_error( $applied ) ) {
			self::$url_result = array(
				'kind'    => 'error',
				'message' => $applied->get_error_message(),
			);

			return $applied;
		}

		self::$url_result = array(
			'kind'    => 'success',
			/* translators: %s: gift card code */
			'message' => sprintf( __( 'Gift card %s applied to your order.', 'giftcard-credit' ), $raw ),
		);

		self::sync();

		return true;
	}

	/**
	 * Tell WP_Query that ?code= is a known public query var.
	 *
	 * Without this, redirect_canonical() treats the parameter as unrecognised and
	 * strips it when it canonicalizes the cart/checkout URL, so the card never
	 * reaches the wallet.
	 *
	 * @param array $query_args Query vars.
	 * @return array
	 */
	public static function allow_code_query_arg( $query_args ) {
		if ( is_array( $query_args ) ) {
			$query_args['public']       = array_merge( (array) ( $query_args['public'] ?? array() ), array( self::CODE_QUERY_VAR ) );
			$query_args['canonical'][] = self::CODE_QUERY_VAR;
		}

		return $query_args;
	}

	/**
	 * Notice shown on the cart/checkout after a URL redemption attempt.
	 */
	public static function url_result_notice() {
		if ( empty( self::$url_result ) ) {
			return;
		}

		$kind = 'error' === self::$url_result['kind'] ? 'is-error' : 'is-success';

		printf(
			'<div class="gcc-url-result %1$s" role="status">%2$s</div>',
			esc_attr( $kind ),
			esc_html( self::$url_result['message'] )
		);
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
		// The session is loaded by the time totals are calculated on every kind of
		// request, including the Store API requests the block checkout uses (where
		// woocommerce_init runs before the session is available). Restoring here
		// keeps the wallet in step with the cart on those requests, instead of
		// clearing the coupons and giving up.
		Wallet::restore_session();

		self::clear_coupons();

		// Snapshot the undiscounted total BEFORE any coupon is applied. Each
		// apply_coupon() below recalculates the cart immediately, so anything
		// computed from the live cart afterwards would already include the
		// discounts applied so far and the remaining amount would collapse.
		//
		// The coupon totals are added back because this runs after the totals were
		// already worked out: get_total('edit') still carries this round's
		// gift card / credit discount. Without the add-back a card covering the
		// whole order looks like a £0 order, the early return below fires, and the
		// coupon just applied in the previous request is dropped — the card then
		// flickers off and on as the cart recalculates.
		$order_total = (float) WC()->cart->get_total( 'edit' );
		$order_total += self::applied_gcc_discount_total();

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
	 * Total discount the plugin's own coupons currently carry on the cart.
	 *
	 * Used to recover the undiscounted order total in do_sync(), which runs after
	 * the totals were already calculated.
	 *
	 * @return float
	 */
	protected static function applied_gcc_discount_total() {
		if ( ! WC()->cart ) {
			return 0.0;
		}

		$total = 0.0;

		foreach ( WC()->cart->get_coupons() as $code => $coupon ) {
			if ( 0 !== strpos( $code, self::COUPON_PREFIX ) ) {
				continue;
			}

			$total += (float) WC()->cart->get_coupon_discount_amount( $code, false );
		}

		return round( $total, wc_get_rounding_precision() );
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
			// apply_coupon() is what actually puts the code on the cart, and it
			// refuses when WooCommerce's "Enable the use of coupon codes" setting is
			// off. Reporting success anyway would tell the shopper the card is on the
			// order while the total stays full price.
			if ( ! WC()->cart->apply_coupon( $code ) ) {
				return false;
			}

			$applied = true;
		}

		return $applied;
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

		// The gift card and store credit are applied to the cart as hidden
		// fixed-cart coupons, so by the time the order exists they have already
		// reduced the order total. The amounts to charge through the gateway are
		// therefore the DISCOUNT the coupons carried — not the post-discount
		// grand total. Clamping to the grand total broke both common cases:
		//   - a card that covers the whole order left a $0 total, so the card
		//     was clamped to $0 and the gateway saw "nothing applied";
		//   - a card plus credit on a larger cart summed above the remaining
		//     total and the gateway rejected the payment as "exceeds total".
		//
		// Read the actual coupon amounts off the order's coupon lines instead.
		$card_amount  = 0.0;
		$card_entries = array();
		$seen         = array();

		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$code = (string) $item->get_code();

			if ( 0 !== strpos( $code, self::COUPON_PREFIX ) ) {
				continue;
			}

			// The coupon line's own discount is only populated once
			// WC_Discounts has run against it. Fall back to the coupon object's
			// amount, which is what the hidden coupon was created with, so the
			// capture is correct even when the line discount has not been set
			// (e.g. an order assembled outside the normal checkout flow).
			$discount = round( (float) $item->get_discount(), wc_get_rounding_precision() );

			if ( $discount <= 0 ) {
				$coupon_obj = new \WC_Coupon( $code );

				if ( $coupon_obj->get_id() ) {
					$discount = round( (float) $coupon_obj->get_amount(), wc_get_rounding_precision() );
				}
			}

			if ( $discount <= 0 ) {
				continue;
			}

			if ( self::COUPON_PREFIX . 'credit' === $code ) {
				$card_amount_credit = $discount;
				continue;
			}

			// A card coupon. Resolve it back to the card so the ledger records
			// the right card id and the settle() loop can drain the right row.
			$card = self::card_for_coupon_code( $code );

			if ( $card ) {
				$card_entries[] = array(
					'card_id' => $card->id,
					'code'    => $card->code,
					'spent'   => $discount,
				);
				$seen[ $card->id ] = true;
			}

			$card_amount += $discount;
		}

		// Fall back to the wallet state for any applied card whose coupon line
		// did not carry a discount (e.g. an order built without coupon lines).
		foreach ( Wallet::applied() as $card ) {
			if ( isset( $seen[ $card->id ] ) ) {
				continue;
			}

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
			$credit_amount = isset( $card_amount_credit ) ? $card_amount_credit : 0.0;

			if ( ! $credit_amount ) {
				$credit_amount = (float) $order->get_meta( '_gcc_credit_amount' );
			}

			if ( ! $credit_amount ) {
				$credit_amount = min(
					Credit::get_balance( (int) $order->get_user_id() ),
					max( 0.0, (float) $order->get_total() ) + $card_amount
				);
			}
		}

		$card_amount = round( $card_amount, wc_get_rounding_precision() );
		$credit_amount = round( $credit_amount, wc_get_rounding_precision() );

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
	 * Resolve a hidden card coupon code back to its card.
	 *
	 * @param string $code Coupon code, e.g. "gcc_ABCD…".
	 * @return \GCC\Card|null
	 */
	protected static function card_for_coupon_code( $code ) {
		$normalized = Card::normalize_code( substr( $code, strlen( self::COUPON_PREFIX ) ) );

		if ( '' === $normalized ) {
			return null;
		}

		$card = Card::find_by_code( $normalized );

		return $card ? $card : null;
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
	 * Replace the generic "Coupon: gcc_xxx" label on the cart and checkout
	 * totals with a human-readable gift card / store credit label, so the
	 * shopper can see their gift card was accepted and how much it covered.
	 *
	 * @param string     $label  Default label.
	 * @param \WC_Coupon $coupon Coupon object.
	 * @return string
	 */
	public static function cart_coupon_label( $label, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return $label;
		}

		$code = (string) $coupon->get_code();

		if ( 0 !== strpos( $code, self::COUPON_PREFIX ) ) {
			return $label;
		}

		if ( self::COUPON_PREFIX . 'credit' === $code ) {
			return __( 'Store credit', 'giftcard-credit' );
		}

		return __( 'Gift card', 'giftcard-credit' );
	}

	/**
	 * Clean up the cart/checkout coupon line for our hidden coupons by dropping
	 * the generic "[Remove]" link — removal is handled by the wallet UI, and
	 * removing the hidden coupon directly would not refund the card and would
	 * leave the wallet out of sync.
	 *
	 * @param string     $html     Full coupon HTML (amount + remove link).
	 * @param \WC_Coupon $coupon   Coupon object.
	 * @param string     $amount_html Discount amount HTML.
	 * @return string
	 */
	public static function cart_coupon_html( $html, $coupon, $amount_html = '' ) {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return $html;
		}

		$code = (string) $coupon->get_code();

		if ( 0 !== strpos( $code, self::COUPON_PREFIX ) ) {
			return $html;
		}

		return preg_replace( '/\s*<a\b[^>]*woocommerce-remove-coupon\b[^>]*>.*?<\/a>\s*/s', '', $html );
	}

	/**
	 * Add gift card lines to the order totals display.
	 *
	 * @param array     $totals  Existing totals.
	 * @param \WC_Order $order   Order.
	 * @param string    $context Where the totals render.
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

		// A card is only "applied" once its coupon is actually on the cart. When
		// WooCommerce's "Enable the use of coupon codes" setting is off, apply_coupon()
		// refuses and the total stays full price — telling the shopper the card was
		// applied would be a lie, so report the failure instead.
		if ( ! WC()->cart || ! self::cart_has_gcc_coupons() ) {
			Wallet::remove_code( $code );

			wp_send_json_error(
				array(
					'message' => __( 'Gift cards could not be applied to this order. Please enable coupon codes in WooCommerce settings, or contact the store.', 'giftcard-credit' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'message'   => __( 'Gift card applied.', 'giftcard-credit' ),
				'total'     => WC()->cart ? WC()->cart->get_total( 'edit' ) : '',
				'available' => Wallet::available_to_shopper(),
			)
		);
	}

	/**
	 * Whether the cart currently carries any of the plugin's hidden coupons.
	 *
	 * @return bool
	 */
	protected static function cart_has_gcc_coupons() {
		if ( ! WC()->cart ) {
			return false;
		}

		foreach ( WC()->cart->get_coupons() as $code => $coupon ) {
			if ( 0 === strpos( $code, self::COUPON_PREFIX ) ) {
				return true;
			}
		}

		return false;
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
	 * AJAX: move a gift card's balance into the shopper's store credit.
	 *
	 * Lets a customer consolidate a card they are not ready to spend into the
	 * spendable account credit pool, without redeeming it against an order.
	 */
	public static function ajax_move_to_credit() {
		check_ajax_referer( 'gcc_redeem', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in to move a gift card to store credit.', 'giftcard-credit' ) ) );
		}

		if ( ! Settings::is( 'credit_enabled' ) ) {
			wp_send_json_error( array( 'message' => __( 'Store credit is not enabled.', 'giftcard-credit' ) ) );
		}

		$code = isset( $_REQUEST['code'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['code'] ) ) : '';

		if ( '' === $code ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a gift card code.', 'giftcard-credit' ) ) );
		}

		$user_id = get_current_user_id();
		$card    = Card::find_by_code( Card::normalize_code( $code ) );

		if ( ! $card ) {
			wp_send_json_error( array( 'message' => __( 'That gift card code was not found.', 'giftcard-credit' ) ) );
		}

		// Only the owner of the card (or an unclaimed card being claimed by this
		// shopper) may move its balance.
		if ( $card->user_id && (int) $card->user_id !== $user_id ) {
			wp_send_json_error( array( 'message' => __( 'That gift card belongs to another account.', 'giftcard-credit' ) ) );
		}

		if ( ! $card->is_redeemable() ) {
			wp_send_json_error( array( 'message' => __( 'That gift card is no longer active.', 'giftcard-credit' ) ) );
		}

		$amount = $card->get_available();

		if ( $amount <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'That gift card has no remaining balance.', 'giftcard-credit' ) ) );
		}

		$moved = Credit::transfer_from_card(
			$card,
			$amount,
			array(
				'notes' => __( 'Moved to store credit from the account page.', 'giftcard-credit' ),
			)
		);

		if ( $moved <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'The gift card balance could not be moved.', 'giftcard-credit' ) ) );
		}

		// The card is now drained; drop it from the cart wallet so a stale
		// reference is not offered again.
		Wallet::remove_code( $card->code );

		self::sync();

		wp_send_json_success(
			array(
				'message'   => sprintf(
					/* translators: %s: amount moved */
					__( '%s has been added to your store credit.', 'giftcard-credit' ),
					wp_strip_all_tags( wc_price( $moved ) )
				),
				'credit'    => Credit::get_balance( $user_id ),
				'available' => Wallet::available_to_shopper(),
			)
		);
	}

	/**
	 * Enqueue front-end assets.
	 */
	public static function assets() {
		// The front-end script powers the redeem form, the move-to-credit action
		// and the gift options on the product page, so it is needed on the cart,
		// checkout, my-account wallet endpoint and single product pages too — not
		// just the cart and checkout.
		if ( ! self::needs_front_assets() ) {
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
	 * Whether the current page needs the front-end script and styles.
	 *
	 * @return bool
	 */
	protected static function needs_front_assets() {
		if ( is_cart() || is_checkout() || is_product() ) {
			return true;
		}

		// My Account wallet endpoint.
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return true;
		}

		return false;
	}

	/**
	 * Show the redemption box at the top of checkout.
	 */
	public static function checkout_notice() {
		self::url_result_notice();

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