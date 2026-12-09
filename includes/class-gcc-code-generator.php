<?php
/**
 * Gift card code generation.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Generates unique, human friendly gift card codes.
 */
class Code_Generator {

	/**
	 * Character sets.
	 *
	 * @var array
	 */
	const ALPHABETS = array(
		'unambiguous' => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789',
		'alnum'       => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
		'hex'         => '0123456789ABCDEF',
	);

	/**
	 * Generate a unique code, retrying on collision.
	 *
	 * @param int $attempts Maximum attempts before giving up.
	 * @return string
	 * @throws \RuntimeException When no unique code could be produced.
	 */
	public static function generate( $attempts = 25 ) {
		$prefix   = sanitize_text_field( Settings::get( 'code_prefix' ) );
		$length   = max( 4, (int) Settings::get( 'code_length' ) );
		$groups   = max( 0, (int) Settings::get( 'code_groups' ) );
		$sep      = (string) Settings::get( 'code_separator' );
		$alphabet = self::alphabet();

		for ( $i = 0; $i < $attempts; $i++ ) {
			$raw    = self::random_string( $length, $alphabet );
			$code   = $prefix ? $prefix . $sep . self::group( $raw, $groups, $sep ) : self::group( $raw, $groups, $sep );
			$exists = self::code_exists( $code );

			/**
			 * Filter whether a generated code is acceptable.
			 *
			 * @param bool   $exists Whether the code already exists.
			 * @param string $code   The generated code.
			 */
			if ( ! $exists && apply_filters( 'gcc_code_is_acceptable', true, $code ) ) {
				return $code;
			}
		}

		/* translators: %d: number of attempts */
		throw new \RuntimeException( sprintf( __( 'Could not generate a unique gift card code after %d attempts.', 'giftcard-credit' ), $attempts ) );
	}

	/**
	 * Build a single raw random string.
	 *
	 * @param int    $length   Number of characters.
	 * @param string $alphabet Character set.
	 * @return string
	 */
	protected static function random_string( $length, $alphabet ) {
		$max = strlen( $alphabet ) - 1;
		$out = '';

		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ random_int( 0, $max ) ];
		}

		return $out;
	}

	/**
	 * Split a raw string into readable groups.
	 *
	 * @param string $raw    Raw code.
	 * @param int    $groups Characters per group, 0 disables grouping.
	 * @param string $sep    Separator.
	 * @return string
	 */
	protected static function group( $raw, $groups, $sep ) {
		if ( $groups < 2 || '' === $sep ) {
			return $raw;
		}

		return implode( $sep, str_split( $raw, $groups ) );
	}

	/**
	 * Resolve the configured alphabet.
	 *
	 * @return string
	 */
	protected static function alphabet() {
		$key = (string) Settings::get( 'code_alphabet' );

		$alphabets = self::alphabets();

		return isset( $alphabets[ $key ] ) ? $alphabets[ $key ] : $alphabets['unambiguous'];
	}

	/**
	 * Available alphabets, filterable by other code.
	 *
	 * @return array
	 */
	public static function alphabets() {
		/**
		 * Filter the available code alphabets.
		 *
		 * @param array $alphabets Map of slug => characters.
		 */
		return apply_filters( 'gcc_code_alphabets', self::ALPHABETS );
	}

	/**
	 * Check whether a code is already taken.
	 *
	 * @param string $code Code to check.
	 * @return bool
	 */
	public static function code_exists( $code ) {
		global $wpdb;

		$table = Install::cards_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE REPLACE(REPLACE(UPPER(code), ' ', ''), '-', '') = %s LIMIT 1",
				Card::normalize_code( $code )
			)
		);
	}
}