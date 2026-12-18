<?php
/**
 * Plugin Name:       Gift Card & Store Credit for WooCommerce
 * Plugin URI:        https://github.com/chrism2015a/woo-gift-card-credit
 * Description:       Sell gift cards, redeem them at checkout, and keep any unused balance as store credit on the customer's account.
 * Version:           1.10.10
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            chrism2015a
 * Text Domain:       giftcard-credit
 * Domain Path:       /languages
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * WC requires at least: 7.0
 * WC tested up to:   11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'GCC_VERSION', '1.10.10' );
define( 'GCC_PLUGIN_FILE', __FILE__ );
define( 'GCC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GCC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GCC_MIN_WC_VERSION', '7.0' );

/**
 * Autoloader for the GCC\ namespace.
 *
 * Maps GCC\Admin\Cards_Screen to includes/admin/class-gcc-cards-screen.php and
 * GCC\Card to includes/class-gcc-card.php.
 *
 * @param string $class Fully qualified class name.
 */
function gcc_autoload( $class ) {
	if ( 0 !== strpos( $class, 'GCC\\' ) ) {
		return;
	}

	$segments = explode( '\\', substr( $class, 4 ) );
	$file     = 'class-gcc-' . str_replace( '_', '-', strtolower( array_pop( $segments ) ) ) . '.php';
	$dir      = $segments ? strtolower( array_shift( $segments ) ) . '/' : '';
	$path     = GCC_PLUGIN_DIR . 'includes/' . $dir . $file;

	if ( file_exists( $path ) ) {
		require_once $path;
	}
}
spl_autoload_register( 'gcc_autoload' );

/**
 * Register the custom tables early so dbDelta can find them on upgrade.
 */
require_once GCC_PLUGIN_DIR . 'includes/class-gcc-install.php';

/**
 * Main plugin instance accessor.
 *
 * @return GCC\Plugin
 */
function gcc() {
	return GCC\Plugin::instance();
}

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'Gift Card & Store Credit for WooCommerce requires WooCommerce to be installed and active.', 'giftcard-credit' );
					echo '</p></div>';
				}
			);
			return;
		}

		$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : '0';
		if ( version_compare( $wc_version, GCC_MIN_WC_VERSION, '<' ) ) {
			add_action(
				'admin_notices',
				function () use ( $wc_version ) {
					echo '<div class="notice notice-error"><p>';
					printf(
						/* translators: 1: required version, 2: installed version */
						esc_html__( 'Gift Card & Store Credit requires WooCommerce %1$s or newer. You are running %2$s.', 'giftcard-credit' ),
						esc_html( GCC_MIN_WC_VERSION ),
						esc_html( $wc_version )
					);
					echo '</p></div>';
				}
			);
			return;
		}

		GCC\Plugin::instance()->init();
	},
	5
);

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

register_activation_hook(
	__FILE__,
	array( 'GCC\Install', 'activate' )
);

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'gcc_expire_gift_cards' );
	}
);

register_uninstall_hook(
	__FILE__,
	array( 'GCC\Install', 'uninstall' )
);