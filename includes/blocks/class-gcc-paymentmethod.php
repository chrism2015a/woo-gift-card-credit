<?php
/**
 * Checkout block (Gutenberg) payment method integration.
 *
 * @package GCC
 */

namespace GCC\Blocks;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use GCC\Credit;
use GCC\Settings;
use GCC\Wallet;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes the gift card gateway to the block-based Cart and Checkout.
 *
 * The block checkout renders payment methods from its own JavaScript registry,
 * populated per registered integration. A gateway that is only added to
 * `woocommerce_payment_gateways` is invisible there, so this class is what makes
 * the option appear on stores using the block checkout.
 */
class PaymentMethod extends AbstractPaymentMethodType {

	/**
	 * Payment method name, matching the gateway id.
	 *
	 * @var string
	 */
	protected $name = 'gcc_giftcard';

	/**
	 * Script handle for the front-end registration script.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'gcc-payment-method-giftcard';

	/**
	 * Initialise the integration.
	 *
	 * The gateway keeps its settings in the plugin's own option rather than the
	 * `woocommerce_gcc_giftcard_settings` option the base class assumes.
	 */
	public function initialize() {
		$this->settings = array(
			'enabled'     => Settings::is( 'gateway_enabled' ) ? 'yes' : 'no',
			'title'       => Settings::get( 'gateway_title', __( 'Gift Card / Store Credit', 'giftcard-credit' ) ),
			'description' => Settings::get( 'gateway_description', '' ),
		);
	}

	/**
	 * Whether the payment method is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return Settings::is( 'gateway_enabled' );
	}

	/**
	 * Script handles for the front end.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		return array( self::SCRIPT_HANDLE );
	}

	/**
	 * Features this method supports.
	 *
	 * @return string[]
	 */
	public function get_supported_features() {
		return array( 'products' );
	}

	/**
	 * Data passed to the script.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->get_setting( 'title' ),
			'description' => $this->get_setting( 'description' ),
			'available'   => Wallet::available_to_shopper(),
			'credit'      => Credit::get_balance( get_current_user_id() ),
			'supports'    => $this->get_supported_features(),
		);
	}
}