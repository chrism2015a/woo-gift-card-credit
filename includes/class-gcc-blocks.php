<?php
/**
 * Registration glue for the WooCommerce Checkout block.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the gateway with the block-based Cart and Checkout.
 *
 * Two separate things are needed for a gateway to show up there:
 *
 *  1. An integration in the Blocks `PaymentMethodRegistry`, which WooCommerce
 *     turns into `paymentMethodData` for the checkout scripts.
 *  2. A script that calls `registerPaymentMethod()` on the Blocks registry with
 *     a matching name, which actually renders the option.
 *
 * Without (1) and (2) the gateway is silently absent on block checkouts, even
 * though `woocommerce_payment_gateways` contains it.
 */
class Blocks {

	/**
	 * Hook the registration.
	 */
	public static function init() {
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_payment_method' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_scripts' ), 5 );
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', array( __CLASS__, 'enqueue_scripts' ) );

		// The "Have a gift card?" box hangs off woocommerce_before_checkout_form,
		// which only exists on the classic checkout shortcode. The block checkout
		// never fires it, so new installs — where the Checkout block is the default
		// — get no way to enter a code that is not already on the account. Rather
		// than silently dropping redemption, serve those checkouts with the classic
		// shortcode checkout, which the plugin renders the box into.
		add_filter( 'render_block_woocommerce/checkout', array( __CLASS__, 'fallback_to_classic_checkout' ), 10, 2 );
	}

	/**
	 * Swap the Checkout block for the classic shortcode checkout.
	 *
	 * The block checkout has no server-rendered slot this plugin can put the
	 * redeem form into, and the form is the only way a shopper applies a code that
	 * is not already on their account. When the Checkout block is in use, render
	 * the classic checkout instead so redemption keeps working; on the classic
	 * checkout this filter never runs and nothing changes.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function fallback_to_classic_checkout( $block_content, $block = array() ) {
		if ( ! is_checkout() ) {
			return $block_content;
		}

		// Only when the Checkout block is actually serving the page — a cart page
		// or an unrelated template containing the block must be left alone.
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::class )
			|| ! \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default() ) {
			return $block_content;
		}

		return do_shortcode( '[woocommerce_checkout]' );
	}

	/**
	 * Add the integration to the Blocks payment method registry.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Registry instance.
	 */
	public static function register_payment_method( $registry ) {
		if ( ! $registry || ! Settings::is( 'gateway_enabled' ) ) {
			return;
		}

		$registry->register( new Blocks\PaymentMethod() );
	}

	/**
	 * The gateway id, so the block integration and the gateway cannot drift apart.
	 *
	 * @return string
	 */
	public static function gateway_id() {
		return Gateways\Gateway::GATEWAY_ID;
	}

	/**
	 * Whether the Checkout block integration is live.
	 *
	 * True when the plugin added the integration to the Blocks registry, which is
	 * the only way a payment method reaches a block-based checkout.
	 *
	 * @return bool
	 */
	public static function is_registered() {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry::class ) ) {
			return false;
		}

		$registry = \Automattic\WooCommerce\Blocks\Package::container()->get(
			\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry::class
		);

		if ( ! $registry ) {
			return false;
		}

		foreach ( $registry->get_all_registered() as $integration ) {
			if ( self::gateway_id() === $integration->get_name() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Register the script that renders the payment method.
	 *
	 * Registered rather than enqueued here: WooCommerce pulls the handles of all
	 * active integrations into the Cart and Checkout block scripts, and drops them
	 * with a console error when a dependency is missing.
	 */
	public static function register_scripts() {
		if ( ! Settings::is( 'gateway_enabled' ) ) {
			return;
		}

		$deps = array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' );

		wp_register_script(
			Blocks\PaymentMethod::SCRIPT_HANDLE,
			GCC_PLUGIN_URL . 'assets/js/blocks/giftcard.js',
			$deps,
			GCC_VERSION,
			true
		);
	}

	/**
	 * Enqueue the script on the Cart and Checkout blocks.
	 */
	public static function enqueue_scripts() {
		if ( ! Settings::is( 'gateway_enabled' ) ) {
			return;
		}

		wp_enqueue_script( Blocks\PaymentMethod::SCRIPT_HANDLE );
	}
}