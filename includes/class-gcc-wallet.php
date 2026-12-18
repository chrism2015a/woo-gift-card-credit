<?php
/**
 * Redemption engine: turns codes and credit into an order discount.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Validates codes and applies them to a cart or order.
 */
class Wallet {

	/**
	 * Codes applied to the current cart, keyed by normalized code.
	 *
	 * @var array
	 */
	protected static $applied = array();

	/**
	 * Reset per-request state.
	 */
	public static function clear() {
		self::$applied = array();
	}

	/**
	 * Codes currently applied to the cart.
	 *
	 * @return array
	 */
	public static function applied() {
		return array_values( self::$applied );
	}

	/**
	 * Whether store credit may be used for the current shopper.
	 *
	 * @return bool
	 */
	public static function credit_allowed() {
		if ( ! Settings::is( 'credit_enabled' ) ) {
			return false;
		}

		if ( Settings::is( 'credit_requires_login' ) && ! is_user_logged_in() ) {
			return false;
		}

		return Credit::get_balance( get_current_user_id() ) > 0;
	}

	/**
	 * Balance available to the current shopper, credit plus cards.
	 *
	 * @return float
	 */
	public static function available_to_shopper() {
		$cards = self::shopper_cards();
		$total = 0.0;

		foreach ( $cards as $card ) {
			$total += $card->get_available();
		}

		if ( self::credit_allowed() ) {
			$total += Credit::get_balance( get_current_user_id() );
		}

		// Cards already committed to the current cart are being spent on this
		// very order, so they must not also appear as spendable balance. Only
		// the order's share is actually taken at settlement; the rest returns
		// to the card once the order is paid.
		$pending = 0.0;

		foreach ( self::$applied as $card ) {
			$pending += (float) $card->get_available();
		}

		return round( max( 0.0, $total - $pending ), wc_get_rounding_precision() );
	}

	/**
	 * Cards the current shopper may redeem.
	 *
	 * Guests may only use cards that are not tied to an account, and only when
	 * the shop allows guest redemption.
	 *
	 * @return Card[]
	 */
	public static function shopper_cards() {
		$user_id = get_current_user_id();

		if ( $user_id ) {
			return Credit::get_cards_for_user( $user_id );
		}

		if ( ! Settings::is( 'redeem_guests' ) ) {
			return array();
		}

		global $wpdb;

		$table = Install::cards_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = 0 AND status = 'active' AND balance > 0 AND ( recipient_email = '' OR recipient_email = %s ) ORDER BY id ASC",
				self::current_email()
			)
		);

		return array_map( array( 'GCC\Card', 'from_row' ), (array) $rows );
	}

	/**
	 * Current shopper email, if any.
	 *
	 * @return string
	 */
	protected static function current_email() {
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			return $user && $user->user_email ? $user->user_email : '';
		}

		return isset( $_POST['billing_email'] ) ? sanitize_email( wp_unslash( $_POST['billing_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Validate a code for the current shopper.
	 *
	 * @param string $code Raw code.
	 * @return \GCC\Card|\WP_Error Card on success.
	 */
	public static function validate_code( $code ) {
		$card = Card::find_by_code( $code );

		if ( ! $card ) {
			return new \WP_Error(
				'gcc_invalid_code',
				__( 'That gift card code was not recognised.', 'giftcard-credit' )
			);
		}

		// A card owned by a logged-in account can only be used by that account.
		if ( $card->user_id && (int) $card->user_id !== get_current_user_id() ) {
			return new \WP_Error(
				'gcc_not_yours',
				__( 'This gift card belongs to a different account.', 'giftcard-credit' )
			);
		}

		if ( ! $card->user_id && ! Settings::is( 'redeem_guests' ) ) {
			return new \WP_Error(
				'gcc_guest_disabled',
				__( 'This gift card cannot be used right now.', 'giftcard-credit' )
			);
		}

		$reason = $card->get_unusable_reason();

		if ( $reason && ! Settings::is( 'allow_expired_use' ) ) {
			return new \WP_Error( 'gcc_unusable', $reason );
		}

		if ( isset( self::$applied[ Card::normalize_code( $card->code ) ] ) ) {
			return new \WP_Error(
				'gcc_already_applied',
				__( 'That gift card is already applied to your order.', 'giftcard-credit' )
			);
		}

		$limit = (int) Settings::get( 'max_cards_per_order' );

		if ( $limit > 0 && count( self::$applied ) >= $limit ) {
			/* translators: %d: maximum number of cards */
			return new \WP_Error( 'gcc_limit', sprintf( __( 'You can only use %d gift cards per order.', 'giftcard-credit' ), $limit ) );
		}

		// Only refuse when the order actually falls below the minimum. The old check
		// refused every code whenever a minimum was set, comparing nothing.
		$min = (float) Settings::get( 'min_order_total' );

		if ( $min > 0 && WC()->cart && (float) WC()->cart->get_total( 'edit' ) < $min ) {
			/* translators: 1: minimum amount, 2: current total */
			return new \WP_Error(
				'gcc_min_total',
				sprintf(
					__( 'Gift cards require a minimum order of %1$s. Your order is %2$s.', 'giftcard-credit' ),
					wc_price( $min ),
					wc_price( WC()->cart->get_total( 'edit' ) )
				)
			);
		}

		return $card;
	}

	/**
	 * Add a code to the cart.
	 *
	 * @param string $code Raw code.
	 * @return true|\WP_Error
	 */
	public static function apply_code( $code ) {
		$card = self::validate_code( $code );

		if ( is_wp_error( $card ) ) {
			return $card;
		}

		self::$applied[ Card::normalize_code( $card->code ) ] = $card;
		self::remember_session();

		return true;
	}

	/**
	 * Remove a code from the cart.
	 *
	 * @param string $code Raw code.
	 * @return bool
	 */
	public static function remove_code( $code ) {
		$key = Card::normalize_code( $code );

		if ( ! isset( self::$applied[ $key ] ) ) {
			return false;
		}

		unset( self::$applied[ $key ] );
		self::remember_session();

		return true;
	}

	/**
	 * Persist the applied codes in the WooCommerce session.
	 *
	 * The in-memory $applied array only lives for one request, so without this
	 * the redemption vanishes the moment the page reloads or checkout submits,
	 * and the order is taken in full. Codes are stored, never balances: the
	 * card is always re-validated from the database on the next request.
	 */
	protected static function remember_session() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$codes = array();

		foreach ( self::$applied as $card ) {
			$codes[] = $card->code;
		}

		WC()->session->set( 'gcc_applied', $codes );
	}

	/**
	 * Restore applied codes from the session.
	 *
	 * Runs on every request so cart sync, order capture and the checkout UI
	 * all see the same redemption state the shopper built up.
	 */
	public static function restore_session() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$codes = WC()->session->get( 'gcc_applied' );

		if ( ! is_array( $codes ) || ! $codes ) {
			return;
		}

		foreach ( $codes as $code ) {
			if ( isset( self::$applied[ Card::normalize_code( $code ) ] ) ) {
				continue;
			}

			$card = self::validate_code( $code );

			if ( ! is_wp_error( $card ) ) {
				self::$applied[ Card::normalize_code( $card->code ) ] = $card;
			}
		}
	}

	/**
	 * Whether a card is already committed to the current cart.
	 *
	 * @param \GCC\Card $card Card to check.
	 * @return bool
	 */
	public static function is_applied( $card ) {
		return isset( self::$applied[ Card::normalize_code( $card->code ) ] );
	}

	/**
	 * Total the applied codes would cover.
	 *
	 * @return float
	 */
	public static function applied_total() {
		$total = 0.0;

		foreach ( self::$applied as $card ) {
			$total += $card->get_available();
		}

		return round( $total, wc_get_rounding_precision() );
	}

	/**
	 * How much of the order the applied codes can actually cover.
	 *
	 * @return float
	 */
	public static function applied_against_order() {
		if ( ! WC()->cart ) {
			return 0.0;
		}

		$order_total = (float) WC()->cart->get_total( 'edit' );

		if ( $order_total <= 0 ) {
			return 0.0;
		}

		return round( min( self::applied_total(), $order_total ), wc_get_rounding_precision() );
	}

	/**
	 * Apply store credit to the cart, returning the amount used.
	 *
	 * @param float $requested Amount the shopper wants to spend.
	 * @return float Amount actually applied.
	 */
	public static function apply_credit( $requested = 0.0 ) {
		if ( ! self::credit_allowed() ) {
			return 0.0;
		}

		$balance = Credit::get_balance( get_current_user_id() );

		if ( $balance <= 0 ) {
			return 0.0;
		}

		$remaining = self::applied_against_order() < self::order_total()
			? self::order_total() - self::applied_against_order()
			: 0.0;

		if ( $remaining <= 0 ) {
			return 0.0;
		}

		$cap = (float) Settings::get( 'credit_max_per_order' );

		if ( $cap > 0 ) {
			$remaining = min( $remaining, $cap );
		}

		$use = round( min( $balance, $remaining ), wc_get_rounding_precision() );

		if ( $use <= 0 ) {
			return 0.0;
		}

		$min = (float) Settings::get( 'credit_min_redeem' );

		if ( $min > 0 && $use < $min ) {
			return 0.0;
		}

		return $use;
	}

	/**
	 * Cart total before gift cards.
	 *
	 * @return float
	 */
	public static function order_total() {
		return WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0.0;
	}

	/**
	 * Whether any gift card or credit activity applies to the cart.
	 *
	 * @return bool
	 */
	public static function has_activity() {
		return ! empty( self::$applied ) || self::credit_allowed();
	}

	/**
	 * How much one card should contribute at settle time.
	 *
	 * Prefers the capture entry recorded for this card; otherwise spreads the
	 * recorded card total across the cards the capture never mentioned, so the
	 * order never charges more than the fee it carries.
	 *
	 * @param array $cards       Capture entries from _gcc_redemption.
	 * @param int   $card_id     Card id being settled.
	 * @param float $card_amount Total recorded for cards on the order.
	 * @return float
	 */
	protected static function captured_card_spend( array $cards, $card_id, $card_amount ) {
		$remaining = round( max( 0.0, (float) $card_amount ), wc_get_rounding_precision() );

		foreach ( $cards as $entry ) {
			if ( (int) ( isset( $entry['card_id'] ) ? $entry['card_id'] : 0 ) === (int) $card_id ) {
				return round( min( (float) ( isset( $entry['spent'] ) ? $entry['spent'] : 0 ), $remaining ), wc_get_rounding_precision() );
			}
		}

		// The capture never mentioned this card (a fee line without a kind
		// breakdown): the whole recorded card total still belongs to it, capped
		// at whatever card total is left to settle. The caller clamps to the
		// card's own balance.
		return $remaining;
	}

	/**
	 * Commit the redemption for a paid order: take the spent share from each
	 * applied card. Anything beyond the spend stays on the card; it becomes
	 * store credit only when the shopper explicitly moves it.
	 *
	 * The result carries a 'failure' key when the settlement could not be taken
	 * in full — a card that can no longer be charged, or a credit balance that
	 * moved under the order. Callers show the reason to the shopper instead of
	 * failing with a generic message.
	 *
	 * @param \WC_Order $order        Order being processed.
	 * @param float     $card_amount  Total taken from gift cards.
	 * @param float     $credit_amount Total taken from store credit.
	 * @return array{cards:array,credit:float,leftover:float,failure:string}
	 */
	public static function settle( \WC_Order $order, $card_amount, $credit_amount ) {
		$result = array(
			'cards'    => array(),
			'credit'   => 0.0,
			'leftover' => 0.0,
			'failure'  => '',
		);

		$user_id = (int) $order->get_user_id();

		// A repeated process_payment() — the block checkout retries, or a shopper
		// double-submits — must not take from the cards a second time. The first
		// settlement already moved each card's share; draining again would destroy
		// the remainder and make a partially used card read as fully used.
		if ( $order->get_meta( '_gcc_settled', true ) ) {
			return $result;
		}

		// The credit must still be there before anything is taken: settling the
		// cards first and then refusing the credit would leave the order half
		// paid with the card already drained.
		if ( $credit_amount > 0 ) {
			if ( ! $user_id ) {
				$result['failure'] = __( 'Store credit can only be used on your own account. Please log in and try again.', 'giftcard-credit' );

				return $result;
			}

			if ( ! Credit::has_balance( $user_id, $credit_amount ) ) {
				$result['failure'] = __( 'Your store credit balance changed. Please try again.', 'giftcard-credit' );

				return $result;
			}
		}

		// What capture_redemption() earmarked for cards on this order. Settle must
		// consume the fee's share, never the card's whole balance: draining more
		// than the order actually spent destroys the shopper's remaining balance
		// (e.g. a £50 card used for £3.80 of goods used to be drained to zero).
		$capture = $order->get_meta( '_gcc_redemption', true );

		if ( ! is_array( $capture ) || ! isset( $capture['cards'] ) || ! is_array( $capture['cards'] ) ) {
			$capture = null;
		}

		// Cards applied at cart time are charged here — only the amount the
		// order actually spent, never more than the card holds.
		$due_from_cards = round( max( 0.0, (float) $card_amount ), wc_get_rounding_precision() );

		foreach ( self::$applied as $card ) {
			$fresh = Card::get( $card->id );

			if ( ! $fresh || ! $fresh->is_redeemable() ) {
				continue;
			}

			// How much of this card the order actually spent: the capture entry for
			// the card, or — when the capture never broke the fee down by card —
			// the card's share of the total card amount. Never more than the card
			// holds.
			$card_spend = $capture ? self::captured_card_spend( $capture['cards'], $fresh->id, $card_amount ) : round( max( 0.0, $card_amount ), wc_get_rounding_precision() );
			$card_spend = round( min( $card_spend, max( 0.0, $fresh->balance ) ), wc_get_rounding_precision() );

			if ( $card_spend <= 0 ) {
				continue;
			}

			$spend           = $card_spend;
			$remaining_after = round( $fresh->balance - $card_spend, wc_get_rounding_precision() );
			$card_amount     = round( max( 0.0, $card_amount - $card_spend ), wc_get_rounding_precision() );

			// Make sure the remainder lands on the right account.
			if ( ! $fresh->user_id && $user_id ) {
				$fresh->save(
					array(
						'user_id'          => $user_id,
						'original_user_id' => $fresh->original_user_id ? $fresh->original_user_id : $user_id,
					)
				);
				$fresh->user_id = $user_id;
			}

			$fresh->save(
				array(
					'balance' => $remaining_after,
					'status'  => $remaining_after <= 0 ? 'redeemed' : 'active',
				)
			);

			Ledger::add(
				array(
					'card_id'       => $fresh->id,
					'user_id'       => (int) $fresh->user_id,
					'type'          => 'redeemed',
					'amount'        => -$spend,
					'balance_after' => $remaining_after,
					'order_id'      => $order->get_id(),
					'reference'     => $fresh->code,
					'notes'         => __( 'Redeemed at checkout', 'giftcard-credit' ),
				)
			);

			$result['cards'][] = array(
				'card_id'     => $fresh->id,
				'code'        => $fresh->code,
				'spent'       => $spend,
				'remaining'   => $remaining_after,
			);

			if ( $card_amount <= 0 ) {
				break;
			}
		}

		// Persist what was actually taken so a later refund can put it back.
		$spent_from_cards = 0.0;

		foreach ( $result['cards'] as $entry ) {
			$spent_from_cards += (float) $entry['spent'];
		}

		// A card that could not be charged (expired or drained between the cart
		// and the payment) leaves the order short. Refuse instead of completing
		// the order on a partial settlement, and tell the shopper why.
		if ( $due_from_cards > 0 && $spent_from_cards < $due_from_cards - 0.005 ) {
			$result['failure'] = __( 'A gift card on this order can no longer be used. Please remove it or contact the store.', 'giftcard-credit' );

			return $result;
		}

		$order->update_meta_data( '_gcc_card_amount', round( $spent_from_cards, wc_get_rounding_precision() ) );
		$order->update_meta_data( '_gcc_credit_amount', (float) $credit_amount );
		$order->update_meta_data( '_gcc_leftover', round( (float) $result['leftover'], wc_get_rounding_precision() ) );
		$order->update_meta_data( '_gcc_redemption', $result );
		$order->update_meta_data( '_gcc_settled', 'yes' );
		$order->save();

		// Store credit spend.
		if ( $credit_amount > 0 && $user_id ) {
			$ok = Credit::subtract(
				$user_id,
				$credit_amount,
				array(
					'type'      => 'credit_used',
					'order_id'  => $order->get_id(),
					'reference' => $order->get_order_number(),
					'notes'     => sprintf(
						/* translators: %s: order number */
						__( 'Applied to order %s', 'giftcard-credit' ),
						$order->get_order_number()
					),
				)
			);

			if ( $ok ) {
				$result['credit'] = $credit_amount;
			}
		}

		return $result;
	}

	/**
	 * Refund a settled order: put spent amounts back on the card and credit.
	 *
	 * @param \WC_Order $order       Order being refunded.
	 * @param float     $card_amount Amount to restore to cards.
	 * @param float     $credit_amount Amount to restore to store credit.
	 * @return void
	 */
	public static function refund( \WC_Order $order, $card_amount = 0.0, $credit_amount = 0.0 ) {
		$user_id = (int) $order->get_user_id();

		$meta = $order->get_meta( '_gcc_redemption', true );

		// Nothing to put back when no redemption was ever recorded. An empty card
		// list is NOT a reason to skip: a credit-only order must still refund.
		if ( ! is_array( $meta ) ) {
			return;
		}

		foreach ( (array) $meta['cards'] as $entry ) {
			$card = Card::get( (int) $entry['card_id'] );

			if ( ! $card ) {
				continue;
			}

			$restore = round( (float) $entry['spent'], wc_get_rounding_precision() );

			if ( $restore <= 0 ) {
				continue;
			}

			$new = round( $card->balance + $restore, wc_get_rounding_precision() );

			$card->save(
				array(
					'balance' => $new,
					'status'  => 'active',
				)
			);

			Ledger::add(
				array(
					'card_id'       => $card->id,
					'user_id'       => (int) $card->user_id,
					'type'          => 'refunded',
					'amount'        => $restore,
					'balance_after' => $new,
					'order_id'      => $order->get_id(),
					'reference'     => $card->code,
					'notes'         => __( 'Refunded to gift card', 'giftcard-credit' ),
				)
			);
		}

		// Undo any credit that settle() banked from these cards, otherwise the
		// shopper would keep both the restored card and the transferred credit.
		$leftover = round( (float) $order->get_meta( '_gcc_leftover', true ), wc_get_rounding_precision() );

		if ( $leftover > 0 && $user_id ) {
			Credit::subtract(
				$user_id,
				$leftover,
				array(
					'type'      => 'credit_used',
					'order_id'  => $order->get_id(),
					'reference' => $order->get_order_number(),
					'notes'     => __( 'Reversed: gift card refund', 'giftcard-credit' ),
				)
			);
		}

		if ( $credit_amount > 0 && $user_id ) {
			Credit::add(
				$user_id,
				$credit_amount,
				array(
					'type'      => 'credit_granted',
					'order_id'  => $order->get_id(),
					'reference' => $order->get_order_number(),
					'notes'     => __( 'Refund of order store credit', 'giftcard-credit' ),
				)
			);
		}
	}
}