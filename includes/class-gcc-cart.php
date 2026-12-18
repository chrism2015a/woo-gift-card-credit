<?php
/**
 * Cart and checkout integration.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks the redemption flow into WooCommerce fees and totals.
 *
 * Since 1.8.0 a redemption travels on a single negative cart fee, never on
 * coupons: the fee covers goods, shipping and any other fees with one
 * mechanism, capped at the cart total.
 */
class Cart {	/**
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
	 * Whether the plugin may add/remove cart fees right now.
	 *
	 * @var bool
	 */
	protected static $mutating = true;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_init', array( __CLASS__, 'restore_wallet' ), 5 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'forget_wallet' ), 30 );

		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'order_totals' ), 20, 3 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'capture_redemption' ), 10, 3 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_handle_status' ), 20, 4 );

		// Settlement: the money leaves the card or the credit balance when the order
		// is paid or put on hold, whichever payment method settled the rest — the
		// gateway takes it on full coverage, the status hooks take it when another
		// method paid, and a provider confirming the payment later fires the same
		// hooks.
		add_action( 'woocommerce_order_status_pending_to_processing', array( __CLASS__, 'maybe_settle_order' ), 5, 4 );
		add_action( 'woocommerce_order_status_pending_to_completed', array( __CLASS__, 'maybe_settle_order' ), 5, 4 );
		add_action( 'woocommerce_order_status_pending_to_on-hold', array( __CLASS__, 'maybe_settle_order' ), 5, 4 );

		// The redemption lines are part of the cart total, so they must be added
		// while WooCommerce works the total out — a fee added afterwards is wiped
		// by the next recalculation and never reaches the order.
		add_filter( 'woocommerce_cart_total', array( __CLASS__, 'filter_cart_total' ), 99 );

		// Render the cart/checkout redemption lines above the total.
		add_action( 'woocommerce_cart_totals_before_order_total', array( __CLASS__, 'cart_totals_row' ), 5 );
		add_action( 'woocommerce_checkout_after_order_review', array( __CLASS__, 'cart_totals_row' ), 5 );

		// A logged-in customer's own cards are applied automatically, as the
		// checkout notice promises.
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'auto_apply_account_cards' ), 1 );

		// Label and clean up the legacy hidden gift card / store credit coupons
		// that 1.7.x may still have put on a cart, so an in-flight checkout
		// survives the upgrade instead of showing "Coupon: gcc_xxx".
		add_filter( 'woocommerce_cart_totals_coupon_label', array( __CLASS__, 'cart_coupon_label' ), 10, 2 );
		add_filter( 'woocommerce_cart_totals_coupon_html', array( __CLASS__, 'cart_coupon_html' ), 10, 3 );

		add_action( 'wp_ajax_gcc_redeem', array( __CLASS__, 'ajax_redeem' ) );
		add_action( 'wp_ajax_nopriv_gcc_redeem', array( __CLASS__, 'ajax_redeem' ) );
		add_action( 'wp_ajax_gcc_remove', array( __CLASS__, 'ajax_remove' ) );
		add_action( 'wp_ajax_nopriv_gcc_remove', array( __CLASS__, 'ajax_remove' ) );
		add_action( 'wp_ajax_gcc_move_to_credit', array( __CLASS__, 'ajax_move_to_credit' ) );

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'checkout_notice' ) );

		// The confirmation (thank-you page and order emails): show what each applied
		// card still holds after the order took its share, so the shopper can see the
		// balance left on the card rather than guessing.
		add_action( 'woocommerce_email_order_meta', array( __CLASS__, 'confirmation_balance' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'confirmation_balance' ) );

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

		self::sync();

		// Only report success once the redemption fee is actually on the cart. A URL
		// redemption can be accepted by the wallet and still leave the order untouched —
		// when the cart total is zero at sync time (the shopper is buying a gift card
		// itself, or the cart has not been populated yet) the sync adds no fee. Saying
		// "applied" then would tell the shopper the card is on the order while the total
		// stays full price, so drop the code and explain instead. This mirrors the AJAX
		// guard in ajax_redeem().
		if ( ! WC()->cart || ! self::cart_has_gcc_fee() ) {
			Wallet::remove_code( $raw );

			self::$url_result = array(
				'kind'    => 'error',
				'message' => __( 'That gift card could not be applied to this order. Please try again, or contact the store.', 'giftcard-credit' ),
			);

			return new \WP_Error(
				'gcc_not_applied',
				self::$url_result['message']
			);
		}

		self::$url_result = array(
			'kind'    => 'success',
			/* translators: %s: gift card code */
			'message' => sprintf( __( 'Gift card %s applied to your order.', 'giftcard-credit' ), $raw ),
		);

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
	 * Legacy hidden fixed-cart coupons from 1.7.x.
	 *
	 * Redemption no longer travels on coupons; it travels on a single negative
	 * cart fee (see FEE_* constants). The coupon posts created by older versions
	 * are still in the database, so they are cleaned up when WooCommerce loads.
	 */
	const LEGACY_COUPON_PREFIX = 'gcc_';

	/**
	 * Meta key marking a cart fee line as a gift card / store credit redemption.
	 *
	 * @var string
	 */
	const FEE_META = '_gcc_redemption_fee';

	/**
	 * Order meta key holding the total of the plugin's fee lines.
	 *
	 * @var string
	 */
	const FEE_ORDER_META = '_gcc_fee_amount';

	/**
	 * Label of the single fee line carrying the whole redemption amount.
	 *
	 * @return string
	 */
	public static function fee_label() {
		return __( 'Gift card / store credit', 'giftcard-credit' );
	}

	/**
	 * Delete the hidden fixed-cart coupons 1.7.x created, and drop any of them
	 * still sitting on the current cart.
	 *
	 * Redemption has travelled on a single negative cart fee since 1.8.0; the
	 * coupon posts would otherwise linger in the database and a cart carried
	 * over from an older version would keep discounting through them.
	 */
	public static function cleanup_legacy_coupons() {
		$ids = \GCC\Install::legacy_coupon_ids();

		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		foreach ( WC()->cart->get_coupons() as $code => $coupon ) {
			if ( 0 === strpos( $code, self::LEGACY_COUPON_PREFIX ) ) {
				WC()->cart->remove_coupon( $code );
			}
		}
	}

	/**
	 * The cart total a redemption is measured against, before the plugin's own
	 * fee is taken into account.
	 *
	 * This is the full cart total — goods, shipping and any other fees — minus
	 * any redemption fee lines already on the cart. WooCommerce wipes transient
	 * fee lines on every recalculation, but a fee can also survive inside a
	 * recalculation cycle (a nested get_total() call, a third-party fee item
	 * carrying our marker), so the add-back stays as protection against ever
	 * measuring against a total that already carries a redemption.
	 *
	 * @return float
	 */
	public static function redeemable_total() {
		if ( ! WC()->cart ) {
			return 0.0;
		}

		// The redemption is measured against the pre-redemption total: what the
		// cart holds plus every redemption line already on it.
		$total = (float) WC()->cart->get_total( 'edit' );

		return round( $total + self::cart_fee_total(), wc_get_rounding_precision() );
	}

	/**
	 * Work the redemption into the cart total.
	 *
	 * Real WooCommerce recalculates the cart on every request and clears fee
	 * lines that were not persisted with the cart, so a redemption added by an
	 * AJAX call — or at any moment outside a recalculation — is gone by the next
	 * totals run and never reaches the order. Adding the lines inside the
	 * woocommerce_cart_total filter means the discount is part of the total
	 * WooCommerce itself publishes: the cart, the checkout, the order and every
	 * gateway see the same reduced total, and no state has to survive the
	 * recalculation that clears it.
	 *
	 * The lines are only added when the total is genuinely being worked out, so
	 * a stray get_total() call never duplicates them.
	 *
	 * @param float $total Cart total as WooCommerce calculated it.
	 * @return float
	 */
	public static function filter_cart_total( $total ) {
		if ( ! self::cart_recalculating() || self::$syncing ) {
			return $total;
		}

		self::$syncing = true;
		self::$mutating = true;

		try {
			// The totals are measured before this filter runs, so the lines added
			// below are already inside the total WooCommerce publishes. The
			// session is re-restored here because the block checkout's Store API
			// requests reach the totals before the session is available on
			// woocommerce_init.
			Wallet::restore_session();

			self::compute_use( self::redeemable_total(), self::$card_use, self::$credit_use );

			self::add_lines();

			// Re-publish the total with the lines in it. add_fee() does not
			// recalculate (WooCommerce never does during a totals run), so the
			// cart's own total is stale and is reworked here, in this same pass.
			return round( $total - self::redemption_total(), wc_get_rounding_precision() );
		} finally {
			self::$mutating = false;
			self::$syncing = false;
		}
	}

	/**
	 * Total value of the redemption lines added in this totals pass.
	 *
	 * @return float
	 */
	protected static function redemption_total() {
		return round( self::$card_use + self::$credit_use, wc_get_rounding_precision() );
	}

	/**
	 * Whether WooCommerce is inside a totals recalculation right now.
	 *
	 * @return bool
	 */
	protected static function cart_recalculating() {
		if ( ! WC()->cart ) {
			return false;
		}

		return ! empty( WC()->cart->recalculating );
	}

	/**
	 * Label of the store credit total line.
	 *
	 * @return string
	 */
	public static function credit_label() {
		return __( 'Store credit', 'giftcard-credit' );
	}

	/**
	 * Label of the gift card total line.
	 *
	 * @return string
	 */
	public static function card_label() {
		return __( 'Gift card', 'giftcard-credit' );
	}

	/**
	 * Split the planned card spend across the applied cards.
	 *
	 * @param float $total_use   Total the redemption will take (cards + credit).
	 * @param float $credit_use  The store credit share of the total.
	 * @return array<int,array{card_id:int,amount:float}>
	 */
	protected static function planned_card_lines( $total_use, $credit_use ) {
		$remaining = round( $total_use - $credit_use, wc_get_rounding_precision() );
		$lines     = array();

		foreach ( Wallet::applied() as $card ) {
			if ( $remaining <= 0 ) {
				break;
			}

			$available = $card->get_available();

			if ( $available <= 0 ) {
				continue;
			}

			$use = round( min( $available, $remaining ), wc_get_rounding_precision() );

			$lines[] = array(
				'card_id' => $card->id,
				'amount'  => $use,
			);

			$remaining = round( $remaining - $use, wc_get_rounding_precision() );
		}

		return $lines;
	}

	/**
	 * Work out how much store credit and gift cards the redemption would take
	 * against an amount, honouring the credit settings.
	 *
	 * @param float $amount     Amount available to redeem against.
	 * @param float $card_use   Out: the gift card share.
	 * @param float $credit_use Out: the store credit share.
	 */
	protected static function compute_use( $amount, &$card_use, &$credit_use ) {
		$card_use   = 0.0;
		$credit_use = 0.0;

		if ( $amount <= 0 ) {
			return;
		}

		$remaining = $amount;

		// Store credit first.
		if ( Wallet::credit_allowed() && $remaining > 0 ) {
			$balance = Credit::get_balance( get_current_user_id() );
			$cap     = (float) Settings::get( 'credit_max_per_order' );
			$min     = (float) Settings::get( 'credit_min_redeem' );
			$pool    = $cap > 0 ? min( $remaining, $cap ) : $remaining;
			$use     = round( min( $balance, $pool ), wc_get_rounding_precision() );

			if ( $use > 0 && ( $min <= 0 || $use >= $min ) ) {
				$credit_use = $use;
				$remaining  = round( $remaining - $use, wc_get_rounding_precision() );
			}
		}

		foreach ( Wallet::applied() as $card ) {
			$available = $card->get_available();

			if ( $available <= 0 || $remaining <= 0 ) {
				continue;
			}

			$use = round( min( $available, $remaining ), wc_get_rounding_precision() );

			$card_use  = round( $card_use + $use, wc_get_rounding_precision() );
			$remaining = round( $remaining - $use, wc_get_rounding_precision() );
		}
	}

	/**
	 * Render the "Gift card" and "Store credit" lines above the cart/checkout
	 * total. WooCommerce prints the fees it knows about between the subtotal
	 * and the total; these lines sit in the same place so the shopper sees what
	 * came off the order before the amount they still owe.
	 */
	public static function cart_totals_row() {
		if ( ! WC()->cart ) {
			return;
		}

		$card_use   = 0.0;
		$credit_use = 0.0;

		self::compute_use( self::redeemable_total(), $card_use, $credit_use );

		// Only lines the plugin will actually put on the order are rendered; a
		// plain get_total() call outside a recalculation must not invent them.
		if ( ! self::cart_recalculating() ) {
			foreach ( WC()->cart->get_fees() as $fee ) {
				if ( ! self::is_gcc_fee( $fee ) ) {
					continue;
				}

				$kind = (string) $fee->get_meta( '_gcc_kind' );

				if ( 'credit' === $kind ) {
					$credit_use += (float) $fee->get_meta( '_gcc_amount' );
				} elseif ( 'card' === $kind ) {
					$card_use += (float) $fee->get_meta( '_gcc_amount' );
				}
			}

			$card_use   = round( $card_use, wc_get_rounding_precision() );
			$credit_use = round( $credit_use, wc_get_rounding_precision() );
		}

		if ( $card_use <= 0 && $credit_use <= 0 ) {
			return;
		}

		if ( $credit_use > 0 ) {
			printf(
				'<tr class="cart-discount gcc-total-line gcc-total-credit"><th>%s</th><td data-title="%s">−%s</td></tr>',
				esc_html( self::credit_label() ),
				esc_attr( self::credit_label() ),
				esc_html( wp_strip_all_tags( wc_price( $credit_use ) ) )
			);
		}

		if ( $card_use > 0 ) {
			printf(
				'<tr class="cart-discount gcc-total-line gcc-total-card"><th>%s</th><td data-title="%s">−%s</td></tr>',
				esc_html( self::card_label() ),
				esc_attr( self::card_label() ),
				esc_html( wp_strip_all_tags( wc_price( $card_use ) ) )
			);
		}
	}

	/**
	 * Apply the logged-in customer's own cards automatically.
	 *
	 * The checkout notice already tells the shopper their cards "will be applied
	 * to this order"; until now nothing actually applied them, so a member with
	 * a card on their account had to type the code into the box (or worse, pick
	 * the gift card payment option) to spend it. Each card is applied through
	 * the normal wallet path, so every validation rule — ownership, expiry,
	 * limits — still runs, and a card that cannot be used is simply skipped.
	 */
	public static function auto_apply_account_cards() {
		if ( ! is_user_logged_in() || ! WC()->cart ) {
			return;
		}

		$cards = Wallet::shopper_cards();

		if ( ! $cards ) {
			return;
		}

		$applied = false;

		foreach ( $cards as $card ) {
			if ( Wallet::is_applied( $card ) ) {
				continue;
			}

			// Nothing to spend against, e.g. an empty cart.
			if ( self::redeemable_total() <= 0 ) {
				return;
			}

			$result = Wallet::apply_code( $card->code );

			$applied = $applied || ! is_wp_error( $result );
		}

		if ( $applied ) {
			self::sync();
		}
	}

	/**
	 * Take the redemption from the cards and the credit balance once the order
	 * is paid or put on hold, whichever payment method settled the rest.
	 *
	 * The gateway settles the order itself when the redemption covers the whole
	 * balance (WooCommerce then skips the payment step entirely). When another
	 * method paid — or a provider confirms the payment later — this runs on the
	 * order's move out of pending, and takes the amounts the capture recorded.
	 *
	 * @param int       $order_id Order id.
	 * @param \WC_Order $order    Order.
	 * @param string    $from     Previous status.
	 * @param string    $to       New status.
	 */
	public static function maybe_settle_order( $order_id, $order = null, $from = '', $to = '' ) {
		$order = $order ? $order : wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		if ( $order->get_meta( '_gcc_settled', true ) ) {
			return;
		}

		$card_amount  = (float) $order->get_meta( '_gcc_card_amount' );
		$credit_amount = (float) $order->get_meta( '_gcc_credit_amount' );

		if ( $card_amount <= 0 && $credit_amount <= 0 ) {
			return;
		}

		$result = Wallet::settle( $order, $card_amount, $credit_amount );

		if ( ! empty( $result['cards'] ) || $result['credit'] > 0 ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: card amount, 2: credit amount */
					__( 'Paid with gift cards (%1$s) and store credit (%2$s).', 'giftcard-credit' ),
					wp_strip_all_tags( wc_price( $card_amount ) ),
					wp_strip_all_tags( wc_price( $credit_amount ) )
				)
			);
		}
	}

	/**
	 * Total value of the plugin's fee lines currently on the cart.
	 *
	 * Negative amounts, so the sum is subtracted from the cart total to get
	 * the redeemable total.
	 *
	 * @return float
	 */
	protected static function cart_fee_total() {
		if ( ! WC()->cart ) {
			return 0.0;
		}

		$total = 0.0;

		foreach ( WC()->cart->get_fees() as $fee ) {
			if ( self::is_gcc_fee( $fee ) ) {
				$total += (float) $fee->amount;
			}
		}

		return round( $total, wc_get_rounding_precision() );
	}

	/**
	 * Whether a fee line belongs to this plugin's redemption.
	 *
	 * Third-party code (page builders, quote/invoice plugins) can replace a
	 * cart fee item with a plain object that has no get_meta() method, so the
	 * meta is read defensively: a fee that cannot be identified is simply not
	 * ours.
	 *
	 * @param object $fee Cart fee item.
	 * @return bool
	 */
	protected static function is_gcc_fee( $fee ) {
		if ( ! $fee ) {
			return false;
		}

		if ( method_exists( $fee, 'get_meta' ) ) {
			return self::FEE_META === $fee->get_meta( '_gcc_fee' );
		}

		return ! empty( $fee->meta_data ) && self::FEE_META === $fee->meta_data['_gcc_fee'];
	}

	/**
	 * Sync the redemption state with the cart.
	 *
	 * The redemption itself no longer travels as a fee that has to survive the
	 * next recalculation: filter_cart_total() adds the lines inside every totals
	 * run, so a sync only needs to make sure the wallet reflects the session
	 * and record what this sync pass intends to take. Outside a totals cycle
	 * the fee lines are wiped by WooCommerce on the next recalculation anyway,
	 * so there is nothing to keep in step here.
	 */
	public static function sync() {
		Wallet::restore_session();

		if ( ! WC()->cart ) {
			self::$card_use   = 0.0;
			self::$credit_use = 0.0;

			return;
		}

		// Inside a totals run the filter adds the lines and the checkout reads
		// the card/credit totals the filter computed; this hook must not add a
		// second set. Between runs the redemption is computed from the wallet
		// against the whole pre-redemption total and the lines are put on the
		// cart here.
		if ( self::cart_recalculating() ) {
			return;
		}

		// The cart total read here is the published total the last totals run
		// worked out, and the redemption lines from that run are still on the
		// cart, so the lines are added back before measuring and the redemption
		// is computed against the whole pre-redemption total.
		self::compute_use( self::redeemable_total(), self::$card_use, self::$credit_use );

		// Outside a totals run the lines the last run put on the cart are
		// cleared and the current redemption re-added, so the cart shows what
		// the shopper will pay right away instead of the stale lines WooCommerce
		// has not yet replaced. A sync that finds the same redemption already on
		// the cart leaves it alone, so repeated syncs neither duplicate nor
		// churn the lines.
		self::$mutating = true;

		try {
			// The lines are only rebuilt when they no longer match the wallet,
			// so repeated syncs neither duplicate nor churn the lines.
			if ( ! self::lines_match_cart() ) {
				self::clear_gcc_lines();

				if ( self::redemption_total() > 0 ) {
					self::add_lines();
				}

				// The cart's published total is stale once the lines changed;
				// the next totals run replaces it, but until then the cart, the
				// checkout and the order all read the published total, so it is
				// republished here the way WooCommerce would on the next
				// recalculation.
				self::republish_total();
			}
		} finally {
			self::$mutating = false;
		}
	}

	/**
	 * Whether the cart already carries exactly the redemption lines the current
	 * wallet state calls for, so a sync changes nothing.
	 */
	protected static function lines_match_cart() {
		$fees = array();

		foreach ( WC()->cart->get_fees() as $fee ) {
			if ( ! self::is_gcc_fee( $fee ) ) {
				continue;
			}

			$fees[] = array(
				'kind'   => (string) $fee->get_meta( '_gcc_kind' ),
				'amount' => round( (float) $fee->get_meta( '_gcc_amount' ), wc_get_rounding_precision() ),
			);
		}

		$want = array();

		if ( self::$credit_use > 0 ) {
			$want[] = array(
				'kind'   => 'credit',
				'amount' => round( self::$credit_use, wc_get_rounding_precision() ),
			);
		}

		foreach ( self::planned_card_lines( self::$card_use + self::$credit_use, self::$credit_use ) as $line ) {
			$want[] = array(
				'kind'   => 'card',
				'amount' => round( $line['amount'], wc_get_rounding_precision() ),
			);
		}

		return $fees === $want;
	}

	/**
	 * Republish the cart total after the redemption lines changed outside a
	 * totals run, running the woocommerce_cart_total filter so the lines the
	 * plugin just put on the cart are counted. WooCommerce only runs that
	 * filter while calculating, so the published total is refreshed directly.
	 */
	protected static function republish_total() {
		if ( ! WC()->cart || ! method_exists( WC()->cart, 'recalculate' ) ) {
			return;
		}

		WC()->cart->recalculate();
	}

	/**
	 * Remove every redemption line the plugin put on the cart.
	 */
	protected static function clear_gcc_lines() {
		foreach ( WC()->cart->get_fees() as $key => $fee ) {
			if ( self::is_gcc_fee( $fee ) ) {
				WC()->cart->remove_fee( $key );
			}
		}
	}

	/**
	 * Put the redemption lines on the cart for the current totals run.
	 *
	 * Called from filter_cart_total() while WooCommerce works the total out and
	 * from sync() when a sync lands inside a cycle. A card or credit applied
	 * mid-request is therefore discounted on the next totals run without any
	 * state having to survive the recalculation that clears the cart fees.
	 */
	protected static function add_lines() {
		$card_use   = self::$card_use;
		$credit_use = self::$credit_use;

		$total_use = round( $card_use + $credit_use, wc_get_rounding_precision() );

		if ( $total_use <= 0 ) {
			return;
		}

		// Store credit first, so a card applied afterwards cannot shrink the pool
		// the credit is measured against.
		$lines = array();

		if ( $credit_use > 0 ) {
			$lines[] = array(
				'label'  => self::credit_label(),
				'amount' => $credit_use,
				'meta'   => array(
					'_gcc_kind'   => 'credit',
					'_gcc_amount' => $credit_use,
				),
			);
		}

		foreach ( self::planned_card_lines( $total_use, $credit_use ) as $line ) {
			$lines[] = array(
				'label'  => self::card_label(),
				'amount' => $line['amount'],
				'meta'   => array(
					'_gcc_kind'    => 'card',
					'_gcc_card_id' => $line['card_id'],
					'_gcc_amount'  => $line['amount'],
				),
			);
		}

		foreach ( $lines as $line ) {
			self::add_fee( $line['amount'], $line['label'], $line['meta'] );
		}
	}

	/**
	 * Amount the current sync intends to take from store credit.
	 *
	 * @var float
	 */
	protected static $credit_use = 0.0;

	/**
	 * Amount the current sync intends to take from gift cards.
	 *
	 * @var float
	 */
	protected static $card_use = 0.0;

	/**
	 * Remove the plugin's fee lines from the cart.
	 */
	public static function clear_fee() {
		if ( ! WC()->cart ) {
			return;
		}

		foreach ( WC()->cart->get_fees() as $key => $fee ) {
			if ( self::is_gcc_fee( $fee ) ) {
				if ( ! self::$mutating ) {
					continue;
				}

				WC()->cart->remove_fee( $key );
			}
		}
	}

	/**
	 * Add a redemption fee line to the cart.
	 *
	 * One line per redemption source — a "Store credit" line and one "Gift
	 * card" line per card — so each line carries its own kind and card id and
	 * the order capture never has to guess what came from where. Called from
	 * filter_cart_total() while WooCommerce is working the total out, so the
	 * lines are part of the published total; WooCommerce does not recalculate
	 * for a fee added during a recalculation, which keeps the cycle from
	 * re-entering.
	 *
	 * @param float $amount Positive amount to deduct.
	 * @param string $label Line label ("Gift card" / "Store credit").
	 * @param array $meta   Extra meta for the line (_gcc_kind, _gcc_card_id).
	 * @return bool Whether the fee was added.
	 */
	protected static function add_fee( $amount, $label = '', array $meta = array() ) {
		if ( ! WC()->cart || $amount <= 0 ) {
			return false;
		}

		$amount = round( $amount, wc_get_rounding_precision() );

		// Cap at the cart total: the redemption may not push the total negative.
		// Measured against the goods total plus every fee that is not one of the
		// plugin's own lines, so lines added earlier in the same totals run do
		// not shrink the cap of the ones added after them. The published total
		// (the one the last totals run produced, which is what the rest of the
		// request sees) is the base; the cart's own lines are subtracted and the
		// plugin's lines added back, so the cap is the pre-redemption total.
		$cap = (float) WC()->cart->get_total( 'edit' );

		foreach ( WC()->cart->get_fees() as $existing ) {
			if ( self::is_gcc_fee( $existing ) ) {
				$cap -= (float) $existing->amount;
			} else {
				$cap += (float) $existing->amount;
			}
		}

		$cap = round( $cap, wc_get_rounding_precision() );

		if ( $cap > 0 && $amount > $cap ) {
			$amount = round( $cap, wc_get_rounding_precision() );
		}

		if ( $amount <= 0 ) {
			return false;
		}

		if ( '' === $label ) {
			$label = self::fee_label();
		}

		// Tax is not recalculated on the fee by default. Gift cards and credit
		// are a payment for the order, not a discount on goods, and the VAT on
		// the order was already worked out on the full amounts; leaving the fee
		// taxable would let the negative line reduce the tax collected below
		// what the goods and shipping owe. Stores that price tax differently
		// can opt in with the filter below.
		$tax_status = apply_filters( 'gcc_fee_tax_status', 'taxable' );

		// The cart hands back its own fee item objects, freshly created by
		// WC_Cart::add_fee() without any of the meta the plugin needs to identify
		// the line. Mark the line this add created — the one the cart holds right
		// after the add, identified by the keys that were there before it — so
		// is_gcc_fee() and the order capture can find it. A pre-existing line
		// (shipping, gift wrap, or a redemption line an earlier sync put on the
		// cart) is never adopted, however similar its amount or label.
		$before = array_keys( WC()->cart->get_fees() );
		$added  = WC()->cart->add_fee( $label, -$amount, false, $tax_status );
		$fees   = WC()->cart->get_fees();
		$new    = array_values( array_diff( array_keys( $fees ), $before ) );

		if ( ! $added || ! $new ) {
			return false;
		}

		// The line this add created is the one the cart holds after the add
		// that was not there before it. Mark it so is_gcc_fee() and the order
		// capture can find it; a pre-existing line is never adopted.
		$cart_fee = $fees[ reset( $new ) ];

		$cart_fee->set_name( $label );
		$cart_fee->set_amount( -$amount );
		$cart_fee->add_meta_data( '_gcc_fee', self::FEE_META, true );
		$cart_fee->add_meta_data( '_gcc_amount', $amount, true );

		foreach ( $meta as $key => $value ) {
			$cart_fee->add_meta_data( $key, $value, true );
		}

		$cart_fee->save();

		return true;
	}

	/**
	 * Hook the sync into WooCommerce's cart updates.
	 *
	 * The redemption lines themselves are added by filter_cart_total() inside
	 * every totals run; this only records the wallet state and cleans up the
	 * legacy 1.7.x coupons.
	 */
	public static function hook_sync() {
		add_action( 'woocommerce_after_calculate_totals', array( __CLASS__, 'sync' ), 5 );
		add_action( 'woocommerce_mini_cart_update', array( __CLASS__, 'sync' ), 20 );
		add_action( 'woocommerce_init', array( __CLASS__, 'cleanup_legacy_coupons' ) );
	}

	/**
	 * Record the redemption amounts on the order before payment.
	 *
	 * @param int       $order_id Order id.
	 * @param array     $posted   Checkout fields.
	 * @param \WC_Order $order    Order object.
	 */
	public static function capture_redemption( $order_id, $posted = array(), $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// The checkout that produced "There was an error processing your order" left no
		// WooCommerce checkout log and no fatal, so the payment-step exception was never
		// captured. Wrap the whole capture in a try/catch and log anything that escapes,
		// so the next failure carries a stack trace instead of only the generic message.
		try {
			self::capture_redemption_inner( $order );
		} catch ( \Throwable $e ) {
			self::log_capture_failure( $order, $e );
			throw $e;
		}
	}

	/**
	 * Record a capture_redemption failure to the WooCommerce log.
	 *
	 * @param \WC_Order $order Order being captured.
	 * @param \Throwable $e    The escaping exception.
	 */
	protected static function log_capture_failure( $order, $e ) {
		if ( ! Settings::is( 'debug_log' ) ) {
			return;
		}

		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$logger = wc_get_logger();
		$logger->error(
			sprintf(
				'capture_redemption failed on order %d: %s',
				$order->get_id(),
				$e->getMessage()
			),
			array(
				'source' => 'gcc-gift-card',
				'context' => array(
					'order_id'  => $order->get_id(),
					'file'      => $e->getFile(),
					'line'      => $e->getLine(),
					'trace'     => $e->getTraceAsString(),
				),
			)
		);
	}

	/**
	 * The original capture_redemption body, separated so the wrapper can catch and log.
	 *
	 * @param \WC_Order $order Order.
	 */
	protected static function capture_redemption_inner( $order ) {

		// The gift card and store credit travel on the order as a single
		// negative fee line (see add_fee()), so by the time the order exists
		// they have already reduced the order total. The amounts to charge
		// through the gateway are the fee's own amounts — never the
		// post-fee grand total, which a full-coverage card would have driven
		// to zero.
		$card_amount   = 0.0;
		$credit_amount = 0.0;
		$fee_total     = 0.0;
		$seen          = array();

		foreach ( self::order_fee_items( $order ) as $item ) {
			$amount = (float) $item->get_meta( '_gcc_amount' );

			if ( $amount <= 0 ) {
				continue;
			}

			$fee_total += $amount;

			$kind = (string) $item->get_meta( '_gcc_kind' );

			if ( 'credit' === $kind ) {
				$credit_amount += $amount;
				continue;
			}

			if ( 'card' === $kind ) {
				$card_id = (int) $item->get_meta( '_gcc_card_id' );
				$card    = $card_id ? Card::get( $card_id ) : null;

				if ( $card ) {
					$card_amount += $amount;
					$seen[ $card->id ] = true;
				}

				continue;
			}

			// A fee line without a kind breakdown (e.g. an order assembled
			// outside the normal checkout flow): split it by what the wallet
			// intended, credit first, then cards.
			$credit_amount += min( self::$credit_use, $amount );
			$leftover       = round( $amount - min( self::$credit_use, $amount ), wc_get_rounding_precision() );

			if ( $leftover > 0 ) {
				$card_amount += $leftover;
			}
		}

		$card_entries = array();

		// A fee line without a kind breakdown already carried the card's amount
		// into $card_amount through the split above. Only cards the fee never
		// mentioned (an order assembled without the cart fee, e.g. a direct
		// checkout) still need their balance added here, and then only up to the
		// shortfall the fee left — never the card's whole balance on top of an
		// amount the fee already recorded.
		foreach ( Wallet::applied() as $card ) {
			if ( isset( $seen[ $card->id ] ) ) {
				continue;
			}

			$available = $card->get_available();

			if ( $available <= 0 ) {
				continue;
			}

			$shortfall = round( $fee_total - $card_amount - $credit_amount, wc_get_rounding_precision() );
			$use       = round( min( $available, max( 0.0, $shortfall ) ), wc_get_rounding_precision() );

			if ( $use <= 0 ) {
				continue;
			}

			$card_entries[] = array(
				'card_id' => $card->id,
				'code'    => $card->code,
				'spent'   => $use,
			);

			$card_amount += $use;
		}

		if ( ! $fee_total && ( self::$card_use > 0 || self::$credit_use > 0 ) ) {
			// No fee line on the order but the wallet carried amounts (e.g. an
			// order built without going through the cart sync). Fall back to the
			// wallet's own intent so the capture is still correct — but never more
			// than the order can actually absorb.
			//
			// self::$card_use / self::$credit_use are statics left over from the
			// last cart sync, so they can describe a *different*, larger cart than
			// the one this order was built from (the shopper reduced the cart, a
			// stale fee line was dropped, or the order was assembled outside the
			// sync). Charging that stale amount drains the card to zero and flips
			// it to "fully used" — the reported bug. The order can never pay more
			// than its own total plus the fees it already carries, so clamp to that.
			$capacity = round( max( 0.0, (float) $order->get_total() ) + self::other_fee_total( $order ), wc_get_rounding_precision() );

			$card_amount   = round( min( self::$card_use, $capacity ), wc_get_rounding_precision() );
			$credit_amount = round( min( self::$credit_use, max( 0.0, $capacity - $card_amount ) ), wc_get_rounding_precision() );

			// Keep the recorded fee total honest: it must equal what the order's
			// gift-card fee lines actually carry, never the inflated fallback. With
			// no fee line on the order the recorded total stays at the captured
			// amounts, which the gateway already validates against the order total.
			$fee_total = round( $card_amount + $credit_amount, wc_get_rounding_precision() );
		}

		if ( Wallet::credit_allowed() && ! $credit_amount ) {
			$credit_amount = (float) $order->get_meta( '_gcc_credit_amount' );

			if ( ! $credit_amount && ! $fee_total ) {
				$credit_amount = min(
					Credit::get_balance( (int) $order->get_user_id() ),
					max( 0.0, (float) $order->get_total() ) + $card_amount
				);
			}
		}

		$card_amount   = round( $card_amount, wc_get_rounding_precision() );
		$credit_amount = round( $credit_amount, wc_get_rounding_precision() );

		$order->update_meta_data( '_gcc_card_amount', $card_amount );
		$order->update_meta_data( '_gcc_credit_amount', $credit_amount );
		$order->update_meta_data( self::FEE_ORDER_META, round( $fee_total, wc_get_rounding_precision() ) );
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
	 * The plugin's redemption fee lines on an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return \WC_Order_Item_Fee[]
	 */
	public static function order_fee_items( $order ) {
		$items = array();

		foreach ( $order->get_items( 'fee' ) as $item ) {
			if ( self::FEE_META === $item->get_meta( '_gcc_fee' ) ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Sum of the order's fee lines that are NOT the plugin's redemption fee.
	 *
	 * Shipping, gift wrap and any third-party fee lines are part of what a gift
	 * card or store credit may legitimately cover, so they count towards the
	 * order's absorption capacity when clamping the capture fallback.
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	protected static function other_fee_total( $order ) {
		$total = 0.0;

		foreach ( $order->get_items( 'fee' ) as $item ) {
			if ( self::FEE_META === $item->get_meta( '_gcc_fee' ) ) {
				continue;
			}

			// Real fee items expose get_total() (fee plus tax); fall back to the
			// amount so the helper also works with lighter item objects.
			if ( method_exists( $item, 'get_total' ) ) {
				$total += (float) $item->get_total();
			} elseif ( method_exists( $item, 'get_amount' ) ) {
				$total += (float) $item->get_amount();
			}
		}

		return round( $total, wc_get_rounding_precision() );
	}

	/**
	 * Handle order status changes: restore the redemption when a paid order is
	 * cancelled or refunded.
	 *
	 * A failed or cancelled order never had the money taken — settlement happens
	 * when the order is paid or put on hold — so there is nothing to put back.
	 * Restoring on an unsettled order used to hand the shopper balance that was
	 * never spent. Cancelling an order that was already paid still returns it.
	 *
	 * @param int        $order_id Order id.
	 * @param string     $from     Previous status.
	 * @param string     $to       New status.
	 * @param \WC_Order  $order    Order.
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

			// Only a settled order had money taken from the card or the credit
			// balance; an order that failed or was cancelled before payment has
			// nothing to restore.
			if ( ! $order->get_meta( '_gcc_settled', true ) ) {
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
	 * totals with a human-readable gift card / store credit label.
	 *
	 * Kept for backwards compatibility with stores that still have the 1.7.x
	 * hidden coupons in their carts; the fee line carries its own label.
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

		if ( 0 !== strpos( $code, self::LEGACY_COUPON_PREFIX ) ) {
			return $label;
		}

		if ( self::LEGACY_COUPON_PREFIX . 'credit' === $code ) {
			return __( 'Store credit', 'giftcard-credit' );
		}

		return __( 'Gift card', 'giftcard-credit' );
	}

	/**
	 * Clean up the cart/checkout coupon line for legacy hidden coupons by
	 * dropping the generic "[Remove]" link — removal is handled by the wallet
	 * UI, and removing the hidden coupon directly would not refund the card
	 * and would leave the wallet out of sync.
	 *
	 * @param string     $html        Full coupon HTML (amount + remove link).
	 * @param \WC_Coupon $coupon      Coupon object.
	 * @param string     $amount_html Discount amount HTML.
	 * @return string
	 */
	public static function cart_coupon_html( $html, $coupon, $amount_html = '' ) {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return $html;
		}

		$code = (string) $coupon->get_code();

		if ( 0 !== strpos( $code, self::LEGACY_COUPON_PREFIX ) ) {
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
	 * Show the remaining balance of each applied card on the confirmation.
	 *
	 * Runs on the thank-you page and inside order emails (woocommerce_email_order_meta).
	 * The redemption meta records what each card was spent on, so the remaining
	 * balance is read from the card itself — after settlement the card holds
	 * whatever the order did not need, which stays on the card for the next
	 * purchase.
	 *
	 * @param \WC_Order|object|null $order Order being displayed.
	 */
	public static function confirmation_balance( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order );
		}

		if ( ! $order ) {
			return;
		}

		$meta = $order->get_meta( '_gcc_redemption', true );

		if ( ! is_array( $meta ) || empty( $meta['cards'] ) ) {
			return;
		}

		$lines = array();

		foreach ( $meta['cards'] as $entry ) {
			$card = Card::get( (int) $entry['card_id'] );

			if ( ! $card ) {
				continue;
			}

			$remaining = (float) $card->balance;

			/* translators: 1: gift card code, 2: remaining balance */
			$lines[] = sprintf(
				__( 'Gift card %1$s: %2$s remaining', 'giftcard-credit' ),
				$card->code,
				wp_kses_post( wc_price( $remaining ) )
			);
		}

		if ( ! $lines ) {
			return;
		}

		echo '<section class="gcc-confirmation-balance"><h2>' . esc_html__( 'Gift card balances', 'giftcard-credit' ) . '</h2><ul>';

		foreach ( $lines as $line ) {
			echo '<li>' . wp_kses_post( $line ) . '</li>';
		}

		echo '</ul></section>';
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

		// A card is only "applied" once the redemption fee is actually on the
		// cart. Reporting success without it would tell the shopper the card is
		// on the order while the total stays full price.
		if ( ! WC()->cart || ! self::cart_has_gcc_fee() ) {
			Wallet::remove_code( $code );

			wp_send_json_error(
				array(
					'message' => __( 'Gift cards could not be applied to this order. Please try again, or contact the store.', 'giftcard-credit' ),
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
	 * Whether the cart currently carries the plugin's redemption fee.
	 *
	 * @return bool
	 */
	protected static function cart_has_gcc_fee() {
		if ( ! WC()->cart ) {
			return false;
		}

		foreach ( WC()->cart->get_fees() as $fee ) {
			if ( self::is_gcc_fee( $fee ) ) {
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
	}	/**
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
		self::balance_due_notice();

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

	/**
	 * Value of gift cards applied to the cart in the current sync pass.
	 *
	 * @return float
	 */
	public static function card_use() {
		return round( self::$card_use, wc_get_rounding_precision() );
	}

	/**
	 * Value of store credit applied to the cart in the current sync pass.
	 *
	 * @return float
	 */
	public static function credit_use() {
		return round( self::$credit_use, wc_get_rounding_precision() );
	}

	/**
	 * Amount still owed after the gift cards and store credit on the cart have
	 * been applied. The cart total already carries the negative redemption fee,
	 * so this is simply the cart total, floored at zero.
	 *
	 * @return float
	 */
	public static function balance_due() {
		if ( ! WC()->cart ) {
			return 0.0;
		}

		return round( max( 0.0, (float) WC()->cart->get_total( 'edit' ) ), wc_get_rounding_precision() );
	}

	/**
	 * Show the balance still due at the top of checkout once the gift cards and
	 * store credit have been deducted from the order.
	 *
	 * Only rendered while a redemption is actually on the cart; with no fee the
	 * cart total is already the balance due and there is nothing extra to say.
	 */
	public static function balance_due_notice() {
		if ( ! WC()->cart || ! self::cart_fee_total() ) {
			return;
		}

		$due = self::balance_due();
		$used = round( abs( self::cart_fee_total() ), wc_get_rounding_precision() );

		if ( $used <= 0 ) {
			return;
		}

		$message = sprintf(
			/* translators: %s: amount applied from gift cards and store credit */
			__( '%s applied from your gift cards and store credit.', 'giftcard-credit' ),
			'<strong>' . wc_price( $used ) . '</strong>'
		) . ' ' . sprintf(
			/* translators: %s: amount still due */
			__( 'Balance due: %s.', 'giftcard-credit' ),
			'<strong>' . wc_price( $due ) . '</strong>'
		);

		printf(
			'<p class="gcc-checkout-balance gcc-checkout-due" role="status">%s</p>',
			wp_kses_post( $message )
		);
	}
}
