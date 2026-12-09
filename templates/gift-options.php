<?php
/**
 * Gift card recipient options shown on the product page.
 *
 * Override by copying to yourtheme/giftcard-credit/gift-options.php
 *
 * @package GCC
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="gcc-gift-options">
	<p class="gcc-gift-toggle">
		<label>
			<input type="checkbox" id="gcc-is-gift" name="gcc_is_gift" value="1">
			<?php esc_html_e( 'This is a gift', 'giftcard-credit' ); ?>
		</label>
	</p>

	<div id="gcc-gift-fields" hidden>
		<p>
			<label for="gcc-recipient-name"><?php esc_html_e( 'Recipient name', 'giftcard-credit' ); ?></label><br>
			<input type="text" class="input-text" id="gcc-recipient-name" name="gcc_recipient_name" value="">
		</p>

		<p>
			<label for="gcc-recipient-email"><?php esc_html_e( 'Recipient email', 'giftcard-credit' ); ?></label><br>
			<input type="email" class="input-text" id="gcc-recipient-email" name="gcc_recipient_email" value="">
		</p>

		<p>
			<label for="gcc-message"><?php esc_html_e( 'Message', 'giftcard-credit' ); ?></label><br>
			<textarea class="input-text" id="gcc-message" name="gcc_message" rows="3"></textarea>
		</p>
	</div>
</div>