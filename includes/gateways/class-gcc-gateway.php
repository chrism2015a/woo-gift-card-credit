<?php
/**
 * Gift card / store credit payment gateway.
 *
 * @package GCC
 */

namespace GCC\Gateways;

use GCC\Settings;
use GCC\Wallet;
use GCC\Credit;
use GCC\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a shopper pay (in part or in full) with gift cards and store credit.
 */
class Gateway extends \WC_Payment_Gateway {

	/**
	 * Gateway id.
	 *
	 * WooCommerce keys the payment method on this string everywhere it matters:
	 * the `woocommerce_payment_gateways` list, the order's `_payment_method`,
	 * `WC_Payment_Gateways::instance()->gateway_id`, and the name the Checkout
	 * block integration must register under. Changing it orphans every existing
	 * order and hides the block checkout option.
	 *
	 * @var string
	 */
	const GATEWAY_ID = 'gcc_giftcard';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = self::GATEWAY_ID;
		$this->method_title       = __( 'Gift Card / Store Credit', 'giftcard-credit' );
		$this->method_description = __( 'Accept gift cards and store credit. Unused gift card balance stays on the customer account.', 'giftcard-credit' );
		$this->has_fields         = true;
		$this->supports           = array(
			'products',
			'refunds',
		);

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = Settings::get( 'gateway_title', $this->method_title );
		$this->description = Settings::get( 'gateway_description', '' );
		$this->enabled     = Settings::is( 'gateway_enabled' ) ? 'yes' : 'no';

		add_action(
			'woocommerce_update_options_payment_gateways_' . $this->id,
			array( $this, 'process_admin_options' )
		);
	}

	/**
	 * Gateway settings shown under WooCommerce > Settings > Payments.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'giftcard-credit' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable gift card and store credit payments', 'giftcard-credit' ),
				'default' => 'yes',
			),
			'title'       => array(
				'title'       => __( 'Title', 'giftcard-credit' ),
				'type'        => 'text',
				'description' => __( 'Shown at checkout.', 'giftcard-credit' ),
				'default'     => __( 'Gift Card / Store Credit', 'giftcard-credit' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Description', 'giftcard-credit' ),
				'type'        => 'textarea',
				'description' => __( 'Shown at checkout to explain the option.', 'giftcard-credit' ),
				'default'     => __( 'Pay with your gift card or store credit balance.', 'giftcard-credit' ),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Whether the gateway can be used for the current cart.
	 *
	 * This gateway settles the part of the order the applied cards and credit
	 * cover, so it only makes sense as a payment method when there is still a
	 * balance left to pay after the redemption — which is exactly when
	 * WooCommerce's free-payment path does not run. When the cards and credit
	 * cover the whole order WooCommerce skips the payment step entirely and this
	 * method is never offered, and when the shopper has nothing to spend the
	 * method would refuse the payment anyway, so it is hidden in both cases
	 * instead of being selectable and then failing.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}

		// The order-pay endpoint (a pending order being settled from a saved card
		// or a retry) must keep the method available even with no cart.
		if ( ! is_wc_endpoint_url() && ! WC()->cart ) {
			return false;
		}

		if ( is_wc_endpoint_url() ) {
			return parent::is_available();
		}

		// Nothing left to pay once the redemption is applied: the order is fully
		// covered by gift cards and store credit, so WooCommerce takes no payment
		// method at all.
		if ( \GCC\Cart::balance_due() <= 0 ) {
			return false;
		}

		// Nothing to spend: no cards, no credit, no redemption on the cart.
		$available = Wallet::available_to_shopper() + Wallet::applied_total();

		if ( $available <= 0 ) {
			return false;
		}

		$min = (float) Settings::get( 'min_order_total' );

		if ( $min > 0 && WC()->cart && WC()->cart->get_total( 'edit' ) < $min ) {
			return false;
		}

		// The base class only enforces max_amount here, which this gateway does not
		// support, so nothing is left to reject.
		return parent::is_available();
	}

	/**
	 * Checkout fields.
	 */
	public function payment_fields() {
		$cards    = Wallet::shopper_cards();
		$credit   = Credit::get_balance( get_current_user_id() );
		$available = Wallet::available_to_shopper();

		if ( $available <= 0 ) {
			return;
		}

		?>
		<div class="gcc-gateway-fields">
			<?php if ( $this->description ) : ?>
				<p class="gcc-gateway-description"><?php echo wp_kses_post( wpautop( $this->description ) ); ?></p>
			<?php endif; ?>

			<p class="gcc-available">
				<?php
				printf(
					/* translators: %s: available balance */
					esc_html__( 'Available balance: %s', 'giftcard-credit' ),
					wp_kses_post( wc_price( $available ) )
				);
				?>
			</p>

			<?php if ( $credit > 0 ) : ?>
				<p class="gcc-credit-line">
					<?php
					printf(
						/* translators: %s: store credit amount */
						esc_html__( 'Store credit: %s', 'giftcard-credit' ),
						wp_kses_post( wc_price( $credit ) )
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( $cards ) : ?>
				<fieldset class="gcc-cards">
					<legend><?php esc_html_e( 'Gift cards', 'giftcard-credit' ); ?></legend>
					<ul>
						<?php foreach ( $cards as $card ) : ?>
							<li>
								<code><?php echo esc_html( $card->code ); ?></code>
								&mdash;
								<?php echo wp_kses_post( $card->format_amount( $card->get_available() ) ); ?>
								<?php if ( $card->expires_at ) : ?>
									<span class="gcc-expiry">
										<?php
										/* translators: %s: expiry date */
										echo esc_html( sprintf( __( 'expires %s', 'giftcard-credit' ), wc_format_datetime( $card->expires_at ) ) );
										?>
									</span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</fieldset>
			<?php endif; ?>

			<p class="gcc-hint"><?php esc_html_e( 'Gift cards and credit applied in your cart will be used automatically.', 'giftcard-credit' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Handle the payment.
	 *
	 * @param int $order_id Order id.
	 * @return array{result:string,redirect:?string,message:?string}
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return $this->failure( __( 'Order not found.', 'giftcard-credit' ) );
		}

		// "There was an error processing your order" is WooCommerce's generic exception
		// fallback, shown when the payment step throws. The store that reported it had no
		// checkout log, so the exception was never captured. Wrap the whole payment in a
		// try/catch and log anything that escapes, so the next failure carries a stack
		// trace instead of only the generic message. The exception is then converted into
		// a proper 'failure' result: a thrown error reaches neither checkout frontend as
		// JSON — classic checkout shows only the generic message, and block checkout shows
		// a 500 "Payment failed" — while a 'failure' result shows the real reason.
		try {
			return $this->process_payment_inner( $order );
		} catch ( \Throwable $e ) {
			$this->log_payment_failure( $order, $e );
			return $this->failure( __( 'There was an error processing your gift card payment. Please try again or contact the store.', 'giftcard-credit' ) );
		}
	}

	/**
	 * Build a WooCommerce-contract payment failure result.
	 *
	 * WooCommerce only recognises 'success' as a JSON-emitting result; anything else
	 * that reaches the classic checkout AJAX without JSON produces the generic
	 * "There was an error processing your order" fallback. A 'failure' result with a
	 * 'message' is what the block checkout (Store API legacy bridge) converts into a
	 * shopper-visible exception. The singular 'message' key is what both frontends
	 * read, so it is set alongside a 'messages' list for backwards compatibility.
	 *
	 * @param string $message Shopper-visible reason.
	 * @return array{result:string,message:string,messages:array}
	 */
	protected function failure( $message ) {
		$message = (string) $message;

		return array(
			'result'   => 'failure',
			'message'  => $message,
			'messages' => array( $message ),
		);
	}

	/**
	 * Record a process_payment failure to the WooCommerce log.
	 *
	 * @param \WC_Order  $order Order being paid.
	 * @param \Throwable $e     The escaping exception.
	 */
	protected function log_payment_failure( $order, $e ) {
		if ( ! Settings::is( 'debug_log' ) ) {
			return;
		}

		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$logger = wc_get_logger();
		$logger->error(
			sprintf(
				'process_payment failed on order %d: %s',
				$order->get_id(),
				$e->getMessage()
			),
			array(
				'source'  => 'gcc-gift-card',
				'context' => array(
					'order_id'    => $order->get_id(),
					'file'        => $e->getFile(),
					'line'        => $e->getLine(),
					'trace'       => $e->getTraceAsString(),
					'card_amount' => (float) $order->get_meta( '_gcc_card_amount' ),
					'credit'      => (float) $order->get_meta( '_gcc_credit_amount' ),
					'total'       => (float) $order->get_total(),
				),
			)
		);
	}

	/**
	 * The original process_payment body, separated so the wrapper can catch and log.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{result:string,redirect:?string,messages:?string}
	 */
	protected function process_payment_inner( $order ) {
		$card_amount  = (float) $order->get_meta( '_gcc_card_amount' );
		$credit_amount = (float) $order->get_meta( '_gcc_credit_amount' );
		$grand_total  = (float) $order->get_total();

		// Nothing to charge through this gateway.
		if ( $card_amount <= 0 && $credit_amount <= 0 ) {
			return $this->failure( __( 'No gift card or store credit was applied to this order.', 'giftcard-credit' ) );
		}

		// The gift card and store credit were applied to the cart as negative fee
		// lines, so they have already reduced the order total. The amount this
		// gateway is responsible for is the redemption fee's own amount, which
		// can legitimately be larger than the remaining grand total (a card plus
		// credit on a larger cart leaves a smaller remainder). Comparing the
		// charged amount against the post-fee grand total therefore produced
		// false "exceeds the order total" rejections.
		//
		// The ceiling is the larger of the recorded redemption fee and the
		// grand total: a normal redeemed order has fee >= charged, and a hand-
		// built order with no fee line (fee 0, e.g. admin-created or a direct
		// meta-set) still validates against its grand total.
		$fee_total = round( (float) $order->get_meta( \GCC\Cart::FEE_ORDER_META ), wc_get_rounding_precision() );
		$charged   = round( $card_amount + $credit_amount, wc_get_rounding_precision() );
		$ceiling = max( $fee_total, $grand_total );

		if ( $charged > $ceiling + 0.01 ) {
			return $this->failure( __( 'The gift card amount exceeds the order total.', 'giftcard-credit' ) );
		}

		// Refuse the payment when the balances moved under the shopper, rather
		// than charging an amount that no longer exists. settle() performs the
		// actual deduction and reports the real reason when it cannot.
		$settlement = Wallet::settle( $order, $card_amount, $credit_amount );

		if ( ! empty( $settlement['failure'] ) ) {
			return $this->failure( $settlement['failure'] );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: card amount, 2: credit amount */
				__( 'Paid with gift cards (%1$s) and store credit (%2$s).', 'giftcard-credit' ),
				wp_strip_all_tags( wc_price( $card_amount ) ),
				wp_strip_all_tags( wc_price( $credit_amount ) )
			)
		);

		foreach ( $settlement['cards'] as $entry ) {
			if ( ! isset( $entry['remaining'] ) || (float) $entry['remaining'] <= 0 ) {
				continue;
			}

			$order->add_order_note(
				sprintf(
					/* translators: 1: card code, 2: remaining balance */
					__( 'Gift card %1$s keeps a remaining balance of %2$s for the customer\'s next purchase.', 'giftcard-credit' ),
					sanitize_text_field( $entry['code'] ),
					wp_strip_all_tags( wc_price( $entry['remaining'] ) )
				)
			);
		}

		$order->set_transaction_id( 'GCC-' . $order->get_id() . '-' . substr( md5( (string) microtime() ), 0, 8 ) );
		$order->payment_complete();

		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Refund support.
	 *
	 * @param \WC_Order $order      Order.
	 * @param float     $amount     Amount.
	 * @param string    $reason     Reason.
	 * @return bool
	 */
	public function process_refund( $order, $amount = null, $reason = '' ) {
		$card_amount   = (float) $order->get_meta( '_gcc_card_amount' );
		$credit_amount = (float) $order->get_meta( '_gcc_credit_amount' );

		if ( $card_amount <= 0 && $credit_amount <= 0 ) {
			return false;
		}

		Wallet::refund( $order, $card_amount, $credit_amount );

		return true;
	}
}