<?php
/**
 * Gift card email.
 *
 * @package GCC
 */

namespace GCC\Emails;

use GCC\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Notifies a recipient that a gift card is available.
 */
class Email_Gift_Card extends \WC_Email {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = 'gcc_gift_card';
		$this->customer_email = true;
		$this->title          = __( 'Gift card details', 'giftcard-credit' );
		$this->description    = __( 'Sent when a gift card is issued.', 'giftcard-credit' );
		$this->heading        = Settings::get( 'email_heading' );
		$this->subject        = Settings::get( 'email_subject' );
		$this->email_type     = 'plain';

		$this->init();

		$this->enabled = 'yes' === get_option( 'woocommerce_gcc_gift_card_enabled', 'yes' );
	}

	/**
	 * Trigger the email for an order.
	 *
	 * @param int $order_id Order id.
	 */
	public function trigger( $order_id ) {
		if ( ! $order_id ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$codes = $order->get_meta( '_gcc_cards_issued', true );
		$codes = $codes ? json_decode( $codes, true ) : array();

		if ( empty( $codes ) ) {
			return;
		}

		$this->object     = $order;
		$this->recipients = array( $order->get_billing_email() => array() );

		$this->placeholders = array(
			'{gcc_codes}' => implode( ', ', (array) $codes ),
			'{gcc_order}' => $order->get_order_number(),
		);

		$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
	}

	/**
	 * Plain text body.
	 *
	 * @return string
	 */
	public function get_content() {
		return sprintf(
			/* translators: 1: codes, 2: order number */
			__( "Your gift card codes are: %1\$s\n\nThank you for your order #%2\$s.", 'giftcard-credit' ),
			isset( $this->placeholders['{gcc_codes}'] ) ? $this->placeholders['{gcc_codes}'] : '',
			isset( $this->placeholders['{gcc_order}'] ) ? $this->placeholders['{gcc_order}'] : ''
		);
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_sanitize_text( $this->get_content() );
	}
}