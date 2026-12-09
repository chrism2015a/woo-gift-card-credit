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
		'numeric'     => '0123456789',
	);

	/**
	 * Generate a unique code, retrying on collision.
	 *
	 * @param int $attempts Maximum attempts before giving up.
	 * @return string
	 * @throws \RuntimeException When no unique code could be produced.
	 */
	public static function generate( $attempts = 25 ) {
		// A numeric code is pure digits, so a letter prefix would break it.
		$is_numeric = self::is_numeric_alphabet();

		$prefix   = $is_numeric ? '' : sanitize_text_field( Settings::get( 'code_prefix' ) );
		$length   = max( 4, (int) Settings::get( 'code_length' ) );
		$groups   = max( 0, (int) Settings::get( 'code_groups' ) );
		$sep      = (string) Settings::get( 'code_separator' );
		$alphabet = self::alphabet();

		for ( $i = 0; $i < $attempts; $i++ ) {
			// Reserve the final character for the checksum so mistyped codes
			// fail fast while the code keeps its configured length.
			$raw = self::random_string( self::use_checksum() ? $length - 1 : $length, $alphabet );

			if ( self::use_checksum() ) {
				$raw = self::with_checksum( $raw );
			}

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
	 * Whether the configured character set is digits only.
	 *
	 * @return bool
	 */
	protected static function is_numeric_alphabet() {
		return 'numeric' === (string) Settings::get( 'code_alphabet' );
	}

	/**
	 * Whether generated codes carry a trailing Luhn digit.
	 *
	 * @return bool
	 */
	protected static function use_checksum() {
		return (bool) apply_filters( 'gcc_code_use_checksum', Settings::is( 'code_checksum' ) );
	}

	/**
	 * Append a Luhn check digit so a mistyped code is rejected outright.
	 *
	 * @param string $digits Digits without the check digit.
	 * @return string Digits including the check digit.
	 */
	protected static function with_checksum( $digits ) {
		$check = self::luhn_check_digit( $digits );

		return '' === $check ? $digits : $digits . $check;
	}

	/**
	 * Compute the Luhn check digit for a digit string.
	 *
	 * @param string $digits Digits to checksum.
	 * @return string Single digit, or empty string when not applicable.
	 */
	public static function luhn_check_digit( $digits ) {
		$digits = (string) $digits;

		if ( '' === $digits || preg_match( '/^\d+$/', $digits ) !== 1 ) {
			return '';
		}

		$sum    = 0;
		$alt    = true;
		$len    = strlen( $digits );

		// Walk right to left, doubling every second digit.
		for ( $i = $len - 1; $i >= 0; $i-- ) {
			$digit = (int) $digits[ $i ];

			if ( $alt ) {
				$digit *= 2;

				if ( $digit > 9 ) {
					$digit -= 9;
				}
			}

			$sum += $digit;
			$alt = ! $alt;
		}

		return (string) ( ( 10 - ( $sum % 10 ) ) % 10 );
	}

	/**
	 * Verify a digit string carries a valid Luhn check digit.
	 *
	 * @param string $digits Full digit string.
	 * @return bool
	 */
	public static function luhn_valid( $digits ) {
		$digits = (string) $digits;

		if ( '' === $digits || preg_match( '/^\d+$/', $digits ) !== 1 ) {
			return false;
		}

		$len = strlen( $digits );

		if ( $len < 2 ) {
			return false;
		}

		$body = substr( $digits, 0, $len - 1 );

		return self::luhn_check_digit( $body ) === substr( $digits, -1 );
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