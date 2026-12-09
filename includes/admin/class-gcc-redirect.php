<?php
/**
 * Redirect helper for admin form submissions.
 *
 * @package GCC
 */

namespace GCC\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the user back where they came from with a status message.
 */
class Redirect {

	/**
	 * Redirect back to the referring admin page with a query flag.
	 *
	 * @param string $key   Query key.
	 * @param string $value Query value.
	 */
	public static function back_with( $key, $value = '' ) {
		$fallback = admin_url( 'admin.php?page=gcc-cards' );
		$referer  = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : $fallback; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		$target = add_query_arg(
			rawurlencode( $key ),
			rawurlencode( (string) $value ),
			$referer
		);

		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Print a notice for a query flag, if present.
	 *
	 * @param string $key     Query key to look for.
	 * @param string $message Message template.
	 */
	public static function notice( $key, $message ) {
		if ( ! isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		$value = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html( str_replace( '{code}', $value, $message ) )
		);
	}
}