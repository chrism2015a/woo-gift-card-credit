<?php
/**
 * Append-only ledger of every balance movement.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Records and reports balance changes.
 *
 * The ledger is never updated or deleted: balances are derived from it, so a
 * correct audit trail is what lets us safely reconcile a dispute.
 */
class Ledger {

	/**
	 * Entry types.
	 *
	 * @var string[]
	 */
	const TYPES = array(
		'issued',        // Card created with a balance.
		'redeemed',      // Spent against an order.
		'refunded',      // Returned to the card after a refund.
		'adjusted',      // Manual admin correction.
		'expired',       // Balance written off at expiry.
		'credit_granted', // Store credit added to an account.
		'credit_used',   // Store credit spent on an order.
		'credit_expired',
	);

	/**
	 * Append an entry.
	 *
	 * @param array $args Entry fields.
	 * @return int Ledger row id, or 0 on failure.
	 */
	public static function add( array $args ) {
		global $wpdb;

		$defaults = array(
			'card_id'     => 0,
			'user_id'     => 0,
			'type'        => 'adjusted',
			'amount'      => 0,
			'balance_after' => 0,
			'order_id'    => 0,
			'reference'   => '',
			'created_by'  => 0,
			'notes'       => '',
		);

		$args = wp_parse_args( $args, $defaults );

		if ( ! in_array( $args['type'], self::TYPES, true ) ) {
			$args['type'] = 'adjusted';
		}

		// phpcs:disable WordPress.DB
		$inserted = $wpdb->insert(
			Install::ledger_table(),
			array(
				'card_id'       => (int) $args['card_id'],
				'user_id'       => (int) $args['user_id'],
				'type'          => $args['type'],
				'amount'        => $args['amount'],
				'balance_after' => $args['balance_after'],
				'order_id'      => (int) $args['order_id'],
				'reference'     => (string) $args['reference'],
				'created_by'    => (int) $args['created_by'],
				'notes'         => (string) $args['notes'],
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%f', '%f', '%d', '%s', '%d', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB

		return false === $inserted ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Query ledger entries.
	 *
	 * @param array $args {
	 *     @type int    $card_id  Limit to a card.
	 *     @type int    $user_id  Limit to a user.
	 *     @type int    $order_id Limit to an order.
	 *     @type string $type     Limit to a type.
	 *     @type int    $per_page Row limit, -1 for all.
	 *     @type int    $page     1-based page.
	 *     @type string $order    'ASC' or 'DESC'.
	 * }
	 * @return object[]
	 */
	public static function query( array $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'card_id'  => 0,
				'user_id'  => 0,
				'order_id' => 0,
				'type'     => '',
				'per_page' => 50,
				'page'     => 1,
				'order'    => 'DESC',
			)
		);

		$table = Install::ledger_table();
		$where = array( '1=1' );
		$vars  = array();

		if ( $args['card_id'] ) {
			$where[] = 'card_id = %d';
			$vars[]  = (int) $args['card_id'];
		}

		if ( $args['user_id'] ) {
			$where[] = 'user_id = %d';
			$vars[]  = (int) $args['user_id'];
		}

		if ( $args['order_id'] ) {
			$where[] = 'order_id = %d';
			$vars[]  = (int) $args['order_id'];
		}

		if ( $args['type'] ) {
			$where[] = 'type = %s';
			$vars[]  = (string) $args['type'];
		}

		$clause = implode( ' AND ', $where );
		$dir    = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';

		if ( (int) $args['per_page'] > 0 ) {
			$limit  = (int) $args['per_page'];
			$offset = ( (int) $args['page'] - 1 ) * $limit;

			$sql = "SELECT * FROM {$table} WHERE {$clause} ORDER BY id {$dir} LIMIT %d OFFSET %d";
			$vars[] = $limit;
			$vars[] = $offset;
		} else {
			$sql = "SELECT * FROM {$table} WHERE {$clause} ORDER BY id {$dir}";
		}

		// phpcs:disable WordPress.DB.PreparedSQL
		if ( $vars ) {
			return (array) $wpdb->get_results( $wpdb->prepare( $sql, $vars ) );
		}

		return (array) $wpdb->get_results( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL
	}

	/**
	 * Sum of amounts for a set of criteria.
	 *
	 * @param array $args Same shape as query().
	 * @return float
	 */
	public static function sum( array $args = array() ) {
		global $wpdb;

		$table = Install::ledger_table();
		$where = array( '1=1' );
		$vars  = array();

		if ( ! empty( $args['card_id'] ) ) {
			$where[] = 'card_id = %d';
			$vars[]  = (int) $args['card_id'];
		}

		if ( ! empty( $args['user_id'] ) ) {
			$where[] = 'user_id = %d';
			$vars[]  = (int) $args['user_id'];
		}

		if ( ! empty( $args['type'] ) ) {
			$where[] = 'type IN (' . implode( ',', array_fill( 0, count( (array) $args['type'] ), '%s' ) ) . ')';
			$vars    = array_merge( $vars, array_values( (array) $args['type'] ) );
		}

		$clause = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL
		$sql    = "SELECT COALESCE(SUM(amount),0) FROM {$table} WHERE {$clause}";
		$result = $vars ? $wpdb->get_var( $wpdb->prepare( $sql, $vars ) ) : $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL

		return (float) $result;
	}

	/**
	 * Human label for an entry type.
	 *
	 * @param string $type Entry type.
	 * @return string
	 */
	public static function label( $type ) {
		$labels = array(
			'issued'         => __( 'Issued', 'giftcard-credit' ),
			'redeemed'       => __( 'Redeemed', 'giftcard-credit' ),
			'refunded'       => __( 'Refunded', 'giftcard-credit' ),
			'adjusted'       => __( 'Adjusted', 'giftcard-credit' ),
			'expired'        => __( 'Expired', 'giftcard-credit' ),
			'credit_granted' => __( 'Store credit granted', 'giftcard-credit' ),
			'credit_used'    => __( 'Store credit used', 'giftcard-credit' ),
			'credit_expired' => __( 'Store credit expired', 'giftcard-credit' ),
		);

		return isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
	}
}