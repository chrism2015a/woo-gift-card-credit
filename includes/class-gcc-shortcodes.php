<?php
/**
 * Shortcodes for balance display and redemption.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the shop-facing shortcodes.
 */
class Shortcodes {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_shortcode( 'gcc_balance', array( __CLASS__, 'balance' ) );
		add_shortcode( 'gcc_redeem_form', array( __CLASS__, 'redeem_form' ) );
		add_shortcode( 'gcc_my_cards', array( __CLASS__, 'my_cards' ) );

		add_action( 'woocommerce_after_order_notes', array( __CLASS__, 'checkout_note' ) );
	}

	/**
	 * [gcc_balance] — show the shopper's available balance.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function balance( $atts = array() ) {
		$atts = shortcode_atts(
			array(
				'label' => __( 'Your gift card balance', 'giftcard-credit' ),
			),
			$atts,
			'gcc_balance'
		);

		if ( ! Settings::is( 'credit_enabled' ) && ! Wallet::shopper_cards() ) {
			return '';
		}

		$total = Wallet::available_to_shopper();

		if ( $total <= 0 ) {
			return '';
		}

		$cards_total = 0.0;

		foreach ( Wallet::shopper_cards() as $card ) {
			$cards_total += $card->get_available();
		}

		$credit_total = $total - $cards_total;

		ob_start();
		?>
		<div class="gcc-balance-block">
			<span class="gcc-balance-label"><?php echo esc_html( $atts['label'] ); ?></span>
			<strong class="gcc-balance-amount"><?php echo wp_kses_post( wc_price( $total ) ); ?></strong>

			<?php if ( $cards_total > 0 ) : ?>
				<span class="gcc-balance-part">
					<?php
					printf(
						/* translators: %s: card balance */
						esc_html__( '(%s in gift cards', 'giftcard-credit' ),
						wp_kses_post( wc_price( $cards_total ) )
					);
					?>
					<?php if ( $credit_total > 0 ) : ?>
						<?php
						printf(
							/* translators: %s: credit balance */
							esc_html__( 'and %s in store credit', 'giftcard-credit' ),
							wp_kses_post( wc_price( $credit_total ) )
						);
						?>
					<?php endif; ?>
					)
				</span>
			<?php endif; ?>
		</div>
		<?php

		return ob_get_clean();
	}

	/**
	 * [gcc_redeem_form] — a standalone code entry form.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function redeem_form( $atts = array() ) {
		$atts = shortcode_atts(
			array(
				'title'   => __( 'Redeem a gift card', 'giftcard-credit' ),
				'submit'  => __( 'Apply', 'giftcard-credit' ),
				'redirect' => '',
			),
			$atts,
			'gcc_redeem_form'
		);

		ob_start();
		?>
		<div class="gcc-redeem-form">
			<h3 class="gcc-redeem-title"><?php echo esc_html( $atts['title'] ); ?></h3>

			<?php if ( is_user_logged_in() ) : ?>
				<?php $cards = Wallet::shopper_cards(); ?>
				<?php if ( $cards ) : ?>
					<ul class="gcc-my-cards-list">
						<?php foreach ( $cards as $card ) : ?>
							<li<?php echo Wallet::is_applied( $card ) ? ' class="gcc-card-applied"' : ''; ?>>
								<code><?php echo esc_html( $card->code ); ?></code>
								&mdash;
								<?php echo wp_kses_post( $card->format_amount( $card->get_available() ) ); ?>
								<?php if ( Wallet::is_applied( $card ) ) : ?>
									<span class="gcc-card-applied-label"><?php esc_html_e( 'Applied to your order', 'giftcard-credit' ); ?></span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php endif; ?>

			<form class="gcc-code-form" data-redirect="<?php echo esc_attr( $atts['redirect'] ); ?>">
				<label class="screen-reader-text" for="gcc-code-input"><?php esc_html_e( 'Gift card code', 'giftcard-credit' ); ?></label>
				<input type="text" id="gcc-code-input" name="code" class="input-text" autocomplete="off"
					placeholder="<?php esc_attr_e( 'Enter your code', 'giftcard-credit' ); ?>">
				<button type="submit" class="button"><?php echo esc_html( $atts['submit'] ); ?></button>
			</form>

			<div class="gcc-form-message" role="status" aria-live="polite"></div>
		</div>
		<?php

		return ob_get_clean();
	}

	/**
	 * [gcc_my_cards] — list the shopper's cards.
	 *
	 * @return string
	 */
	public static function my_cards() {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$cards = Wallet::shopper_cards();

		if ( empty( $cards ) ) {
			return '<p class="gcc-empty">' . esc_html__( 'You have no unused gift cards.', 'giftcard-credit' ) . '</p>';
		}

		ob_start();
		?>
		<table class="shop_table gcc-my-cards">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Code', 'giftcard-credit' ); ?></th>
					<th><?php esc_html_e( 'Balance', 'giftcard-credit' ); ?></th>
					<th><?php esc_html_e( 'Expires', 'giftcard-credit' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $cards as $card ) : ?>
					<tr<?php echo Wallet::is_applied( $card ) ? ' class="gcc-card-applied"' : ''; ?>>
						<td><code><?php echo esc_html( $card->code ); ?></code></td>
						<td>
							<?php echo wp_kses_post( $card->format_amount( $card->get_available() ) ); ?>
							<?php if ( Wallet::is_applied( $card ) ) : ?>
								<span class="gcc-card-applied-label"><?php esc_html_e( 'Applied to your order', 'giftcard-credit' ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo $card->expires_at ? esc_html( wc_format_datetime( $card->expires_at ) ) : '&mdash;'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php

		return ob_get_clean();
	}

	/**
	 * Note on the checkout form about available balance.
	 *
	 * @param \WC_Checkout $checkout Checkout.
	 */
	public static function checkout_note( $checkout ) {
		$total = Wallet::available_to_shopper();

		if ( $total <= 0 ) {
			return;
		}

		echo '<div class="gcc-checkout-note">';
		echo '<p>';
		printf(
			/* translators: %s: balance */
			esc_html__( 'You have %s available to spend on this order.', 'giftcard-credit' ),
			'<strong>' . wp_kses_post( wc_price( $total ) ) . '</strong>'
		);
		echo '</p>';
		echo '</div>';
	}
}