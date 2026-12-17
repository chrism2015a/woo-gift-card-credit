<?php
/**
 * Plugin settings storage and accessors.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the single `gcc_settings` option with typed accessors.
 */
class Settings {

	/**
	 * Option name.
	 *
	 * @var string
	 */
	const OPTION = 'gcc_settings';

	/**
	 * Cached settings for the request.
	 *
	 * @var array|null
	 */
	protected static $cache = null;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// General.
		'card_type'              => 'digital',
			'code_prefix'            => 'GC',
			'code_length'            => 16,
			'code_groups'            => 4,
			'code_separator'         => '-',
			'code_alphabet'          => 'unambiguous',
		'code_checksum'          => 'no',
			'currency_sync'          => 'yes',

			// Redemption rules.
			'redeem_guests'          => 'yes',
			'max_cards_per_order'    => 3,
			'min_order_total'        => 0,
			'allow_partial_redeem'   => 'yes',
			'combine_with_other'     => 'yes',

			// Store credit.
			'credit_enabled'         => 'yes',
			'credit_expiry_days'     => 0,
			'credit_requires_login'  => 'yes',
			'credit_min_redeem'      => 0,
			'credit_max_per_order'   => 0,

			// Gift card products.
			'card_product_id'        => 0,
			'default_card_amount'    => 50,
			'send_email_to_buyer'    => 'yes',
			'email_subject'          => __( 'Your gift card', 'giftcard-credit' ),
			'email_heading'          => __( 'Here is your gift card', 'giftcard-credit' ),

			// Expiry.
			'card_validity_days'     => 0,
			'allow_expired_use'      => 'no',

			// Gateway.
			'gateway_enabled'        => 'yes',
			'gateway_title'          => __( 'Gift Card / Store Credit', 'giftcard-credit' ),
			'gateway_description'    => __( 'Pay with your gift card or store credit balance.', 'giftcard-credit' ),

			// Diagnostics.
			'debug_log'              => 'yes',
		);
	}

	/**
	 * Get the whole settings array merged over the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$saved = get_option( self::OPTION, array() );
			$saved = is_array( $saved ) ? $saved : array();

			/**
			 * Filter the resolved settings.
			 *
			 * @param array $saved Saved settings.
			 */
			self::$cache = wp_parse_args( $saved, self::defaults() );
		}

		return self::$cache;
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when the key is missing.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();

		return isset( $all[ $key ] ) ? $all[ $key ] : $default;
	}

	/**
	 * Whether a boolean-ish setting is enabled.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function is( $key ) {
		return 'yes' === self::get( $key );
	}

	/**
	 * Persist a partial settings update.
	 *
	 * @param array $values Settings to merge.
	 * @return array The full settings after the update.
	 */
	public static function update( array $values ) {
		$merged = wp_parse_args( $values, self::all() );

		update_option( self::OPTION, $merged );

		self::$cache = $merged;

		return $merged;
	}

	/**
	 * Reset the in-memory cache. Useful in tests.
	 */
	public static function flush() {
		self::$cache = null;
	}
}