<?php
/**
 * Installation, custom table schema and uninstall handling.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and drops the plugin's custom tables.
 */
class Install {

	/**
	 * Gift cards table name (without prefix).
	 *
	 * @var string
	 */
	const CARDS_TABLE = 'gcc_gift_cards';

	/**
	 * Ledger table name (without prefix).
	 *
	 * @var string
	 */
	const LEDGER_TABLE = 'gcc_ledger';

	/**
	 * Store credit table name (without prefix).
	 *
	 * @var string
	 */
	const CREDIT_TABLE = 'gcc_store_credit';

	/**
	 * Fully prefixed gift cards table name.
	 *
	 * @return string
	 */
	public static function cards_table() {
		global $wpdb;
		return $wpdb->prefix . self::CARDS_TABLE;
	}

	/**
	 * Fully prefixed ledger table name.
	 *
	 * @return string
	 */
	public static function ledger_table() {
		global $wpdb;
		return $wpdb->prefix . self::LEDGER_TABLE;
	}

	/**
	 * Fully prefixed store credit table name.
	 *
	 * @return string
	 */
	public static function credit_table() {
		global $wpdb;
		return $wpdb->prefix . self::CREDIT_TABLE;
	}

	/**
	 * Run dbDelta for every table.
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		$cards    = self::cards_table();
		$ledger   = self::ledger_table();
		$credit   = self::credit_table();

		dbDelta(
			"CREATE TABLE {$cards} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				code VARCHAR(64) NOT NULL,
				type VARCHAR(20) NOT NULL DEFAULT 'digital',
				pin VARCHAR(64) NOT NULL DEFAULT '',
				label VARCHAR(190) NOT NULL DEFAULT '',
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				original_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				initial_amount DECIMAL(19,4) NOT NULL DEFAULT 0,
				balance DECIMAL(19,4) NOT NULL DEFAULT 0,
				currency VARCHAR(10) NOT NULL DEFAULT '',
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				purchase_order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				recipient_email VARCHAR(190) NOT NULL DEFAULT '',
				recipient_name VARCHAR(190) NOT NULL DEFAULT '',
				sender_name VARCHAR(190) NOT NULL DEFAULT '',
				message TEXT NULL,
				expires_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY code (code),
				KEY user_id (user_id),
				KEY status (status),
				KEY type (type),
				KEY expires_at (expires_at)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$ledger} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				card_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				type VARCHAR(30) NOT NULL,
				amount DECIMAL(19,4) NOT NULL DEFAULT 0,
				balance_after DECIMAL(19,4) NOT NULL DEFAULT 0,
				order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				reference VARCHAR(190) NOT NULL DEFAULT '',
				created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				notes TEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY card_id (card_id),
				KEY user_id (user_id),
				KEY type (type),
				KEY order_id (order_id),
				KEY created_at (created_at)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$credit} (
				user_id BIGINT UNSIGNED NOT NULL,
				balance DECIMAL(19,4) NOT NULL DEFAULT 0,
				currency VARCHAR(10) NOT NULL DEFAULT '',
				updated_at DATETIME NOT NULL,
				PRIMARY KEY  (user_id)
			) {$charset_collate};"
		);

		update_option( 'gcc_db_version', GCC_VERSION );
	}

	/**
	 * Register the gift card post type and flush rewrites.
	 */
	public static function activate() {
		self::create_tables();

		// Post types are registered on init, so force one here.
		if ( ! post_type_exists( 'gcc_card' ) ) {
			Plugin::instance()->register_post_types();
		}

		if ( false === get_option( 'gcc_settings', false ) ) {
			add_option( 'gcc_settings', Settings::defaults() );
		}

		if ( ! wp_next_scheduled( 'gcc_expire_gift_cards' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'gcc_expire_gift_cards' );
		}

		flush_rewrite_rules();
	}

	/**
	 * Remove plugin data. Only runs when the user opts in via a constant or option.
	 */
	public static function uninstall() {
		$purge = apply_filters( 'gcc_purge_data_on_uninstall', false );

		if ( ! $purge ) {
			return;
		}

		global $wpdb;

		$wpdb->query( "DROP TABLE IF EXISTS " . self::cards_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS " . self::ledger_table() ); // phpcs:ignore WordPress.DB
		$wpdb->query( "DROP TABLE IF EXISTS " . self::credit_table() ); // phpcs:ignore WordPress.DB

		delete_option( 'gcc_settings' );
		delete_option( 'gcc_db_version' );
	}

	/**
	 * Compare the stored schema version and migrate when needed.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'gcc_db_version' ) !== GCC_VERSION ) {
			self::create_tables();
		}
	}

	/**
	 * IDs of the hidden fixed-cart coupons 1.7.x created.
	 *
	 * Redemption has travelled on a single negative cart fee since 1.8.0; the
	 * coupon posts are deleted on the next WooCommerce load by
	 * Cart::cleanup_legacy_coupons().
	 *
	 * @return int[] Post ids.
	 */
	public static function legacy_coupon_ids() {
		global $wpdb;

		return array_map(
			'intval',
			$wpdb->get_col(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'shop_coupon' AND post_name LIKE 'gcc\_%%' ESCAPE '\\'" // phpcs:ignore WordPress.DB
			)
		);
	}
}