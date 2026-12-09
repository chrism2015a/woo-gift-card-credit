<?php
/**
 * Gift card products: issuance on purchase and email delivery.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a purchasable gift card product into issued cards.
 */
class Orders {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'issue_for_order' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'issue_for_order' ), 20 );

		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'register_email' ), 20 );
		add_action( 'woocommerce_email_recipient_gcc_gift_card', array( __CLASS__, 'email_recipient' ), 10, 2 );
		add_action( 'woocommerce_email_heading_gcc_gift_card', array( __CLASS__, 'email_heading' ), 10, 2 );

		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'gift_options_fields' ) );
		add_filter( 'woocommerce_is_sold_individually', array( __CLASS__, 'force_single' ), 10, 2 );
	}

	/**
	 * Whether a product is a gift card.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function is_gift_card_product( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}

		return 'yes' === $product->get_meta( '_gcc_is_gift_card' );
	}

	/**
	 * Mark a product as a gift card from the admin.
	 *
	 * @param int $post_id Post id.
	 */
	public static function maybe_mark_product( $post_id ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! isset( $_POST['gcc_mark_gift_card'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}

		update_post_meta( $post_id, '_gcc_is_gift_card', 'yes' );
	}

	/**
	 * Issue cards when an order containing gift card products completes.
	 *
	 * @param int $order_id Order id.
	 */
	public static function issue_for_order( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		if ( $order->get_meta( '_gcc_cards_issued' ) ) {
			return;
		}

		$issued = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();

			if ( ! self::is_gift_card_product( $product ) ) {
				continue;
			}

			$qty = max( 1, $item->get_quantity() );

			for ( $i = 0; $i < $qty; $i++ ) {
				$amount = (float) $product->get_price();

				if ( ! $amount ) {
					$amount = (float) Settings::get( 'default_card_amount' );
				}

				$card = Card::create(
					array(
						'initial_amount'    => $amount,
						'balance'           => $amount,
						'user_id'           => (int) $order->get_user_id(),
						'original_user_id'  => (int) $order->get_user_id(),
						'purchase_order_id' => $order->get_id(),
						'recipient_email'   => (string) $item->get_meta( '_gcc_recipient_email' ),
						'recipient_name'    => (string) $item->get_meta( '_gcc_recipient_name' ),
						'sender_name'       => (string) $order->get_billing_first_name(),
						'message'           => (string) $item->get_meta( '_gcc_message' ),
						'expires_at'        => self::expiry_date(),
					)
				);

				if ( ! $card ) {
					continue;
				}

				Ledger::add(
					array(
						'card_id'       => $card->id,
						'user_id'       => (int) $card->user_id,
						'type'          => 'issued',
						'amount'        => $amount,
						'balance_after' => $amount,
						'order_id'      => $order->get_id(),
						'reference'     => $card->code,
						'notes'         => __( 'Issued on purchase', 'giftcard-credit' ),
					)
				);

				$issued[] = $card;
			}
		}

		if ( empty( $issued ) ) {
			return;
		}

		$order->update_meta_data( '_gcc_cards_issued', wp_json_encode( wp_list_pluck( $issued, 'code' ) ) );
		$order->save();

		self::send_emails( $order, $issued );
	}

	/**
	 * Compute an expiry datetime from settings.
	 *
	 * @return string|null
	 */
	public static function expiry_date() {
		$days = (int) Settings::get( 'card_validity_days' );

		if ( $days <= 0 ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', time() + ( $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Email the codes to the buyer and/or recipients.
	 *
	 * @param \WC_Order $order  Order.
	 * @param Card[]    $cards  Issued cards.
	 */
	protected static function send_emails( $order, array $cards ) {
		if ( ! Settings::is( 'send_email_to_buyer' ) ) {
			return;
		}

		$by_recipient = array();

		foreach ( $cards as $card ) {
			$key = $card->recipient_email ? $card->recipient_email : $order->get_billing_email();
			$by_recipient[ $key ][] = $card;
		}

		foreach ( $by_recipient as $email => $group ) {
			if ( ! is_email( $email ) ) {
				$email = $order->get_billing_email();
			}

			if ( ! is_email( $email ) ) {
				continue;
			}

			self::send_email( $order, $email, $group );
		}
	}

	/**
	 * Send one gift card email.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $email  Recipient email.
	 * @param Card[]    $cards  Cards for this recipient.
	 */
	protected static function send_email( $order, $email, array $cards ) {
		$subject = Settings::get( 'email_subject' );
		$heading = Settings::get( 'email_heading' );

		/**
		 * Filter the gift card email subject.
		 *
		 * @param string     $subject Subject.
		 * @param \WC_Order  $order   Order.
		 * @param Card[]     $cards   Cards.
		 */
		$subject = apply_filters( 'gcc_email_subject', $subject, $order, $cards );

		$lines = array();

		foreach ( $cards as $card ) {
			$lines[] = sprintf(
				/* translators: 1: code, 2: amount */
				__( '%1$s — value %2$s', 'giftcard-credit' ),
				$card->code,
				wp_strip_all_tags( $card->format_amount( $card->initial_amount ) )
			);
		}

		$message = implode( "\n", $lines );

		/**
		 * Filter the gift card email body.
		 *
		 * @param string     $message Body.
		 * @param \WC_Order  $order   Order.
		 * @param Card[]     $cards   Cards.
		 */
		$message = apply_filters( 'gcc_email_message', $message, $order, $cards );

		$headers = array(
			'Content-Type: text/plain; charset=UTF-8',
			'Reply-To: ' . $order->get_billing_email(),
		);

		wp_mail( $email, $subject, $message, $headers );

		$order->add_order_note(
			sprintf(
				/* translators: 1: email, 2: number of cards */
				__( 'Gift card email sent to %1$s (%2$d card(s)).', 'giftcard-credit' ),
				$email,
				count( $cards )
			)
		);
	}

	/**
	 * Register the custom email class.
	 *
	 * @param array $classes Email classes.
	 * @return array
	 */
	public static function register_email( $classes ) {
		if ( class_exists( 'GCC\Emails\Email_Gift_Card' ) ) {
			$classes['GCC_Gift_Card'] = Email\Email_Gift_Card::class;
		}

		return $classes;
	}

	/**
	 * Recipient for the gift card email.
	 *
	 * @param string   $recipient Current recipient.
	 * @param \WC_Order $order    Order.
	 * @return string
	 */
	public static function email_recipient( $recipient, $order ) {
		return $order ? $order->get_billing_email() : $recipient;
	}

	/**
	 * Heading for the gift card email.
	 *
	 * @param string   $heading Current heading.
	 * @param \WC_Order $order  Order.
	 * @return string
	 */
	public static function email_heading( $heading, $order ) {
		return Settings::get( 'email_heading' );
	}

	/**
	 * Force gift card products to be sold individually.
	 *
	 * @param bool         $sold    Already sold individually.
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function force_single( $sold, $product ) {
		return self::is_gift_card_product( $product ) ? true : $sold;
	}

	/**
	 * Render recipient/message fields on the single product page.
	 */
	public static function gift_options_fields() {
		global $post;

		if ( ! $post ) {
			return;
		}

		$product = wc_get_product( $post->ID );

		if ( ! self::is_gift_card_product( $product ) ) {
			return;
		}

		wc_get_template(
			'gcc/gift-options.php',
			array(),
			'',
			GCC_PLUGIN_DIR . 'templates/'
		);
	}
}