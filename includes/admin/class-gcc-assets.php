<?php
/**
 * Admin asset registration.
 *
 * @package GCC
 */

namespace GCC\Admin;

use GCC\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues CSS/JS only on the plugin's own screens.
 */
class Assets {

	/**
	 * Current screen slug.
	 *
	 * @var string
	 */
	protected static $screen = '';

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_gcc_issue_card', array( __CLASS__, 'handle_issue' ) );
		add_action( 'admin_post_gcc_adjust_card', array( __CLASS__, 'handle_adjust' ) );
		add_action( 'admin_post_gcc_set_credit', array( __CLASS__, 'handle_set_credit' ) );
	}

	/**
	 * Whether we are on one of the plugin's pages.
	 *
	 * @param string $hook Current admin page hook.
	 * @return bool
	 */
	protected static function is_gcc_page( $hook ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		return in_array( $page, array( 'gcc-cards', 'gcc-ledger', 'gcc-credit', 'gcc-settings' ), true );
	}

	/**
	 * Enqueue assets.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( ! self::is_gcc_page( $hook ) ) {
			return;
		}

		wp_enqueue_style(
			'gcc-admin',
			GCC_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			GCC_VERSION
		);

		wp_enqueue_script(
			'gcc-admin',
			GCC_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			GCC_VERSION,
			true
		);

		wp_localize_script(
			'gcc-admin',
			'gccAdmin',
			array(
				'nonce'      => wp_create_nonce( 'gcc_admin' ),
				'copyLabel'  => __( 'Copy', 'giftcard-credit' ),
				'copied'     => __( 'Copied', 'giftcard-credit' ),
				'confirmDelete' => __( 'Are you sure?', 'giftcard-credit' ),
			)
		);
	}

	/**
	 * Handle a manual card issue from the admin.
	 */
	public static function handle_issue() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'giftcard-credit' ) );
		}

		check_admin_referer( 'gcc_issue_card' );

		$amount = isset( $_POST['amount'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['amount'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$email  = isset( $_POST['recipient_email'] ) ? sanitize_email( wp_unslash( $_POST['recipient_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$name   = isset( $_POST['recipient_name'] ) ? sanitize_text_field( wp_unslash( $_POST['recipient_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$note   = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$type   = isset( $_POST['card_type'] ) ? sanitize_key( wp_unslash( $_POST['card_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		
		if ( ! in_array( $type, \GCC\Card::TYPES, true ) ) {
			$type = (string) \GCC\Settings::get( 'card_type' );
		}

		if ( $amount <= 0 ) {
			wp_die( esc_html__( 'A positive amount is required.', 'giftcard-credit' ) );
		}

		$card = \GCC\Card::create(
			array(
				'type'              => $type,
				'initial_amount'    => $amount,
				'balance'           => $amount,
				'recipient_email'   => $email,
				'recipient_name'    => $name,
				'label'             => $note,
			)
		);

		if ( ! $card ) {
			wp_die( esc_html__( 'The gift card could not be created.', 'giftcard-credit' ) );
		}

		\GCC\Ledger::add(
			array(
				'card_id'       => $card->id,
				'user_id'       => (int) $card->user_id,
				'type'          => 'issued',
				'amount'        => $amount,
				'balance_after' => $amount,
				'created_by'    => get_current_user_id(),
				'notes'         => $note,
			)
		);

		Redirect::back_with( 'gcc_issued', $card->code );
	}

	/**
	 * Handle a manual balance adjustment.
	 */
	public static function handle_adjust() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'giftcard-credit' ) );
		}

		check_admin_referer( 'gcc_adjust_card' );

		$card_id = isset( $_POST['card_id'] ) ? absint( wp_unslash( $_POST['card_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$delta   = isset( $_POST['delta'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['delta'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$note    = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		$card = \GCC\Card::get( $card_id );

		if ( ! $card ) {
			wp_die( esc_html__( 'Gift card not found.', 'giftcard-credit' ) );
		}

		$new = round( $card->balance + $delta, wc_get_rounding_precision() );

		if ( $new < 0 ) {
			$new = 0;
		}

		$card->save(
			array(
				'balance' => $new,
				'status'  => $new <= 0 ? 'redeemed' : 'active',
			)
		);

		\GCC\Ledger::add(
			array(
				'card_id'       => $card->id,
				'user_id'       => (int) $card->user_id,
				'type'          => 'adjusted',
				'amount'        => $delta,
				'balance_after' => $new,
				'created_by'    => get_current_user_id(),
				'notes'         => $note,
			)
		);

		Redirect::back_with( 'gcc_adjusted', $card->code );
	}

	/**
	 * Handle setting a user's store credit directly.
	 */
	public static function handle_set_credit() {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'giftcard-credit' ) );
		}

		check_admin_referer( 'gcc_set_credit' );

		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$delta   = isset( $_POST['delta'] ) ? (float) wc_format_decimal( wp_unslash( $_POST['delta'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$note    = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ( ! $user_id ) {
			wp_die( esc_html__( 'A user is required.', 'giftcard-credit' ) );
		}

		$before = \GCC\Credit::get_balance( $user_id );
		$after  = \GCC\Credit::add(
			$user_id,
			$delta,
			array(
				'type'       => $delta < 0 ? 'credit_used' : 'credit_granted',
				'created_by' => get_current_user_id(),
				'notes'      => $note,
			)
		);

		Redirect::back_with( 'gcc_credit_set', (string) $user_id );
	}
}