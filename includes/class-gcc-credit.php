<?php
/**
 * Store credit held on a customer account.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Balance CRUD plus the reserve/settle/release lifecycle used at checkout.
 */
class Credit {

	/**
	 * Get a user's available balance.
	 *
	 * @param int $user_id User id.
	 * @return float
	 */
	public static function get_balance( $user_id ) {
		$user_id = (int) $user_id;

		if ( ! $user_id ) {
			return 0.0;
		}

		global $wpdb;

		$table = Install::credit_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$balance = $wpdb->get_var( $wpdb->prepare( "SELECT balance FROM {$table} WHERE user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB

		return (float) $balance;
	}

	/**
	 * Read the credit row, creating it when absent.
	 *
	 * @param int $user_id User id.
	 * @return object|null
	 */
	protected static function get_row( $user_id ) {
		global $wpdb;

		$user_id = (int) $user_id;

		if ( ! $user_id ) {
			return null;
		}

		$table = Install::credit_table();

		// phpcs:disable WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d", $user_id ) );

		if ( ! $row ) {
			$wpdb->insert(
				$table,
				array(
					'user_id'    => $user_id,
					'balance'    => 0,
					'currency'   => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
					'updated_at' => current_time( 'mysql' ),
				),
				array( '%d', '%f', '%s', '%s' )
			);

			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d", $user_id ) );
		}
		// phpcs:enable WordPress.DB

		return $row;
	}

	/**
	 * Write a new balance for a user.
	 *
	 * @param int   $user_id User id.
	 * @param float $balance New balance.
	 * @return bool
	 */
	public static function set_balance( $user_id, $balance ) {
		global $wpdb;

		$user_id = (int) $user_id;

		if ( ! $user_id ) {
			return false;
		}

		self::get_row( $user_id );

		$table = Install::credit_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return false !== $wpdb->update(
			$table,
			array(
				'balance'    => $balance,
				'currency'   => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'user_id' => $user_id ),
			array( '%f', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Add to a user's balance, recording a ledger entry.
	 *
	 * @param int    $user_id User id.
	 * @param float  $amount  Amount to add.
	 * @param array  $args    Optional: order_id, reference, notes, created_by, type.
	 * @return float New balance.
	 */
	public static function add( $user_id, $amount, array $args = array() ) {
		$user_id = (int) $user_id;

		if ( ! $user_id || (float) $amount === 0.0 ) {
			return self::get_balance( $user_id );
		}

		$balance = self::get_balance( $user_id ) + (float) $amount;

		self::set_balance( $user_id, $balance );

		Ledger::add(
			array(
				'user_id'       => $user_id,
				'type'          => isset( $args['type'] ) ? $args['type'] : 'credit_granted',
				'amount'        => (float) $amount,
				'balance_after' => $balance,
				'order_id'      => isset( $args['order_id'] ) ? (int) $args['order_id'] : 0,
				'reference'     => isset( $args['reference'] ) ? $args['reference'] : '',
				'created_by'    => isset( $args['created_by'] ) ? (int) $args['created_by'] : 0,
				'notes'         => isset( $args['notes'] ) ? $args['notes'] : '',
			)
		);

		/**
		 * Fires after store credit is added to an account.
		 *
		 * @param float $balance New balance.
		 * @param float $amount  Amount added.
		 * @param int   $user_id User id.
		 * @param array $args    Extra args.
		 */
		do_action( 'gcc_credit_added', $balance, $amount, $user_id, $args );

		return $balance;
	}

	/**
	 * Whether a user can currently cover an amount from store credit.
	 *
	 * Read-only check for callers that must refuse a charge before doing any
	 * bookkeeping. Uses the same tolerance as subtract().
	 *
	 * @param int   $user_id User id.
	 * @param float $amount  Amount required.
	 * @return bool
	 */
	public static function has_balance( $user_id, $amount ) {
		$user_id = (int) $user_id;
		$amount  = (float) $amount;

		if ( ! $user_id || $amount <= 0 ) {
			return $amount <= 0;
		}

		return self::get_balance( $user_id ) >= $amount - self::epsilon();
	}

	/**
	 * Subtract from a user's balance, recording a ledger entry.
	 *
	 * @param int   $user_id User id.
	 * @param float $amount  Amount to remove.
	 * @param array $args    Optional: order_id, reference, notes, created_by.
	 * @return bool False when there is not enough credit.
	 */
	public static function subtract( $user_id, $amount, array $args = array() ) {
		$user_id = (int) $user_id;
		$amount  = (float) $amount;

		if ( ! $user_id || $amount <= 0 ) {
			return false;
		}

		$balance = self::get_balance( $user_id );

		if ( $balance < $amount - self::epsilon() ) {
			return false;
		}

		$new = round( $balance - $amount, wc_get_rounding_precision() );

		self::set_balance( $user_id, $new );

		Ledger::add(
			array(
				'user_id'       => $user_id,
				'type'          => isset( $args['type'] ) ? $args['type'] : 'credit_used',
				'amount'        => -$amount,
				'balance_after' => $new,
				'order_id'      => isset( $args['order_id'] ) ? (int) $args['order_id'] : 0,
				'reference'     => isset( $args['reference'] ) ? $args['reference'] : '',
				'created_by'    => isset( $args['created_by'] ) ? (int) $args['created_by'] : 0,
				'notes'         => isset( $args['notes'] ) ? $args['notes'] : '',
			)
		);

		/**
		 * Fires after store credit is spent.
		 *
		 * @param float $new        Remaining balance.
		 * @param float $amount     Amount spent.
		 * @param int   $user_id    User id.
		 * @param array $args       Extra args.
		 */
		do_action( 'gcc_credit_used', $new, $amount, $user_id, $args );

		return true;
	}

	/**
	 * Move card balance onto the customer's store credit account.
	 *
	 * This is what makes an over-covered gift card leave the remainder on the
	 * account instead of being lost or forcing a second payment method.
	 *
	 * @param \GCC\Card $card     Card to drain.
	 * @param float     $amount   Amount to move.
	 * @param array     $args     Optional: order_id, notes.
	 * @return float Amount actually moved.
	 */
	public static function transfer_from_card( Card $card, $amount, array $args = array() ) {
		$user_id = (int) $card->user_id;

		if ( ! Settings::is( 'credit_enabled' ) || ! $user_id ) {
			return 0.0;
		}

		$amount = round( min( (float) $amount, (float) $card->balance ), wc_get_rounding_precision() );

		if ( $amount <= 0 ) {
			return 0.0;
		}

		$new_card_balance = round( $card->balance - $amount, wc_get_rounding_precision() );

		$card->save(
			array(
				'balance' => $new_card_balance,
				'status'  => $new_card_balance <= 0 ? 'redeemed' : $card->status,
			)
		);

		// The caller has already recorded the spend, so only log the credit
		// side here. Recording both would double-count the redemption.
		$moved = self::add(
			$user_id,
			$amount,
			array(
				'type'      => 'credit_granted',
				'order_id'  => isset( $args['order_id'] ) ? (int) $args['order_id'] : 0,
				'reference' => $card->code,
				'notes'     => isset( $args['notes'] ) ? $args['notes'] : __( 'Transferred from gift card', 'giftcard-credit' ),
			)
		);

		return $amount;
	}

	/**
	 * Total value a user can apply right now: credit plus any redeemable cards.
	 *
	 * @param int $user_id User id.
	 * @return float
	 */
	public static function get_available_total( $user_id ) {
		$total = self::get_balance( $user_id );

		foreach ( self::get_cards_for_user( $user_id ) as $card ) {
			$total += $card->get_available();
		}

		return $total;
	}

	/**
	 * Redeemable cards owned by a user.
	 *
	 * @param int $user_id User id.
	 * @return Card[]
	 */
	public static function get_cards_for_user( $user_id ) {
		global $wpdb;

		$user_id = (int) $user_id;

		if ( ! $user_id ) {
			return array();
		}

		$table = Install::cards_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d AND status = 'active' AND balance > 0 ORDER BY expires_at IS NULL, expires_at ASC, id ASC",
				$user_id
			)
		);

		return array_map( array( 'GCC\Card', 'from_row' ), (array) $rows );
	}

	/**
	 * Rounding tolerance for float comparison.
	 *
	 * @return float
	 */
	protected static function epsilon() {
		return 0.005;
	}
}