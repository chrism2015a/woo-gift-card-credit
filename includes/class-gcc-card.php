<?php
/**
 * Gift card entity and repository.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Data object plus CRUD for a single gift card row.
 */
class Card {

	/**
	 * Statuses a card can be in.
	 *
	 * @var string[]
	 */
	const STATUSES = array( 'active', 'redeemed', 'expired', 'disabled', 'refunded' );

	/**
	 * Delivery types a card can be.
	 *
	 * 'digital' cards are emailed; 'physical' cards are printed and posted,
	 * so the code is never sent by email.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'digital', 'physical' );

	/**
	 * Row id.
	 *
	 * @var int
	 */
	public $id = 0;

	/**
	 * Redeemable code.
	 *
	 * @var string
	 */
	public $code = '';

	/**
	 * Delivery type: 'digital' or 'physical'.
	 *
	 * @var string
	 */
	public $type = 'digital';

	/**
	 * Optional secondary code (scratch panel PIN).
	 *
	 * @var string
	 */
	public $pin = '';

	/**
	 * Free text note carried on the card, e.g. a batch or card shape reference.
	 *
	 * @var string
	 */
	public $label = '';

	/**
	 * Owning user id, 0 when unassigned.
	 *
	 * @var int
	 */
	public $user_id = 0;

	/**
	 * User the card was originally issued to.
	 *
	 * @var int
	 */
	public $original_user_id = 0;

	/**
	 * Amount the card started with.
	 *
	 * @var float
	 */
	public $initial_amount = 0.0;

	/**
	 * Remaining balance.
	 *
	 * @var float
	 */
	public $balance = 0.0;

	/**
	 * Currency code.
	 *
	 * @var string
	 */
	public $currency = '';

	/**
	 * Status slug.
	 *
	 * @var string
	 */
	public $status = 'active';

	/**
	 * Order that purchased the card.
	 *
	 * @var int
	 */
	public $purchase_order_id = 0;

	/**
	 * Recipient email.
	 *
	 * @var string
	 */
	public $recipient_email = '';

	/**
	 * Recipient name.
	 *
	 * @var string
	 */
	public $recipient_name = '';

	/**
	 * Sender name.
	 *
	 * @var string
	 */
	public $sender_name = '';

	/**
	 * Gift message.
	 *
	 * @var string
	 */
	public $message = '';

	/**
	 * Expiry timestamp or empty string.
	 *
	 * @var string
	 */
	public $expires_at = '';

	/**
	 * Creation timestamp.
	 *
	 * @var string
	 */
	public $created_at = '';

	/**
	 * Last update timestamp.
	 *
	 * @var string
	 */
	public $updated_at = '';

	/**
	 * Hydrate from a database row.
	 *
	 * @param object|array $row Database row.
	 * @return self
	 */
	public static function from_row( $row ) {
		$card = new self();

		if ( is_array( $row ) ) {
			$row = (object) $row;
		}

		foreach ( array( 'id', 'code', 'type', 'pin', 'label', 'user_id', 'original_user_id', 'initial_amount', 'balance', 'currency', 'status', 'purchase_order_id', 'recipient_email', 'recipient_name', 'sender_name', 'message', 'expires_at', 'created_at', 'updated_at' ) as $field ) {
			if ( isset( $row->$field ) ) {
				$card->$field = $row->$field;
			}
		}

		$card->id               = (int) $card->id;
		$card->user_id          = (int) $card->user_id;
		$card->original_user_id = (int) $card->original_user_id;
		$card->initial_amount   = (float) $card->initial_amount;
		$card->balance          = (float) $card->balance;
		$card->type             = in_array( $card->type, self::TYPES, true ) ? $card->type : 'digital';
		$card->pin              = (string) $card->pin;
		$card->label            = (string) $card->label;

		return $card;
	}

	/**
	 * Load a card by id.
	 *
	 * @param int $id Card id.
	 * @return self|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$table = Install::cards_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB

		return $row ? self::from_row( $row ) : null;
	}

	/**
	 * Load a card by its code. Codes are matched case-insensitively and
	 * ignore any grouping separators the shopper may have typed.
	 *
	 * @param string $code Raw code as entered.
	 * @return self|null
	 */
	public static function find_by_code( $code ) {
		global $wpdb;

		$normalized = self::normalize_code( $code );

		if ( '' === $normalized ) {
			return null;
		}

		$table = Install::cards_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE REPLACE(REPLACE(UPPER(code), ' ', ''), '-', '') = %s",
				$normalized
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ? self::from_row( $row ) : null;
	}

	/**
	 * Strip separators and upper-case a code for comparison.
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	public static function normalize_code( $code ) {
		$code = (string) $code;
		$code = preg_replace( '/[^A-Za-z0-9]/', '', $code );

		return strtoupper( (string) $code );
	}

	/**
	 * Insert a new card and return it with its id set.
	 *
	 * @param array $args Card fields.
	 * @return \GCC\Card|false False on failure.
	 */
	public static function create( array $args ) {
		global $wpdb;

		$now = current_time( 'mysql' );

		$defaults = array(
			'code'               => '',
			'type'               => 'digital',
			'pin'                => '',
			'label'              => '',
			'user_id'            => 0,
			'original_user_id'   => 0,
			'initial_amount'     => 0,
			'balance'            => null,
			'currency'           => '',
			'status'             => 'active',
			'purchase_order_id'  => 0,
			'recipient_email'    => '',
			'recipient_name'     => '',
			'sender_name'        => '',
			'message'            => '',
			'expires_at'         => null,
		);

		$args = wp_parse_args( $args, $defaults );

		if ( '' === $args['code'] ) {
			$args['code'] = Code_Generator::generate();
		}

		if ( null === $args['balance'] ) {
			$args['balance'] = $args['initial_amount'];
		}

		if ( '' === $args['currency'] ) {
			$args['currency'] = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		}

		// phpcs:disable WordPress.DB
		$inserted = $wpdb->insert(
			Install::cards_table(),
			array(
				'code'              => $args['code'],
				'type'              => in_array( $args['type'], self::TYPES, true ) ? $args['type'] : 'digital',
				'pin'               => (string) $args['pin'],
				'label'             => (string) $args['label'],
				'user_id'           => (int) $args['user_id'],
				'original_user_id'  => (int) $args['original_user_id'],
				'initial_amount'    => $args['initial_amount'],
				'balance'           => $args['balance'],
				'currency'          => $args['currency'],
				'status'            => $args['status'],
				'purchase_order_id' => (int) $args['purchase_order_id'],
				'recipient_email'   => $args['recipient_email'],
				'recipient_name'    => $args['recipient_name'],
				'sender_name'       => $args['sender_name'],
				'message'           => $args['message'],
				'expires_at'        => $args['expires_at'],
				'created_at'        => $now,
				'updated_at'        => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%f', '%f', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB

		if ( false === $inserted ) {
			return false;
		}

		return self::get( $wpdb->insert_id );
	}

	/**
	 * Persist scalar changes to this card.
	 *
	 * @param array $fields Columns to update.
	 * @return bool
	 */
	public function save( array $fields = array() ) {
		global $wpdb;

		if ( ! $this->id ) {
			return false;
		}

		$data   = array();
		$format = array();

		foreach ( $fields as $column => $value ) {
			$data[ $column ]   = $value;
			$format[]          = in_array( $column, array( 'user_id', 'original_user_id', 'purchase_order_id' ), true ) ? '%d' : ( in_array( $column, array( 'initial_amount', 'balance' ), true ) ? '%f' : '%s' );

			if ( property_exists( $this, $column ) ) {
				$this->$column = $value;
			}
		}

		if ( empty( $data ) ) {
			return true;
		}

		$data['updated_at'] = current_time( 'mysql' );
		$format[]           = '%s';

		// phpcs:disable WordPress.DB
		return (bool) $wpdb->update( Install::cards_table(), $data, array( 'id' => $this->id ), $format, array( '%d' ) );
		// phpcs:enable WordPress.DB
	}

	/**
	 * Whether the card can currently be spent.
	 *
	 * @return bool
	 */
	public function is_redeemable() {
		if ( 'active' !== $this->status ) {
			return false;
		}

		if ( $this->balance <= 0 ) {
			return false;
		}

		if ( '' !== $this->expires_at && mysql2date( 'U', $this->expires_at, true ) < current_time( 'timestamp' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * The reason the card cannot be used, or an empty string when it can.
	 *
	 * @return string Translated reason.
	 */
	public function get_unusable_reason() {
		if ( 'disabled' === $this->status ) {
			return __( 'This gift card has been disabled.', 'giftcard-credit' );
		}

		if ( 'refunded' === $this->status ) {
			return __( 'This gift card has been refunded.', 'giftcard-credit' );
		}

		if ( 'redeemed' === $this->status ) {
			return __( 'This gift card has already been fully used.', 'giftcard-credit' );
		}

		if ( 'expired' === $this->status ) {
			return __( 'This gift card has expired.', 'giftcard-credit' );
		}

		if ( '' !== $this->expires_at && mysql2date( 'U', $this->expires_at, true ) < current_time( 'timestamp' ) ) {
			return __( 'This gift card has expired.', 'giftcard-credit' );
		}

		if ( $this->balance <= 0 ) {
			return __( 'This gift card has no remaining balance.', 'giftcard-credit' );
		}

		return '';
	}

	/**
	 * Format a money amount for this card's currency.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public function format_amount( $amount ) {
		if ( function_exists( 'wc_price' ) ) {
			return wc_price( $amount, array( 'currency' => $this->currency ) );
		}

		return $this->currency . number_format_i18n( $amount, 2 );
	}

	/**
	 * Amount currently available to spend.
	 *
	 * @return float
	 */
	public function get_available() {
		return $this->is_redeemable() ? (float) $this->balance : 0.0;
	}

	/**
	 * Human readable label for a card type slug.
	 *
	 * @param string $type Card type slug.
	 * @return string Translated label.
	 */
	public static function type_label( $type ) {
		$choices = self::type_choices();

		return isset( $choices[ $type ] ) ? $choices[ $type ] : $choices['digital'];
	}

	/**
	 * Human readable card types keyed by slug, for dropdowns.
	 *
	 * @return array<string,string>
	 */
	public static function type_choices() {
		return array(
			'digital'  => __( 'e-gift card (emailed)', 'giftcard-credit' ),
			'physical' => __( 'Physical card (posted, code hidden from email)', 'giftcard-credit' ),
		);
	}

	/**
	 * Whether this is a physical card that is printed and posted.
	 *
	 * @return bool
	 */
	public function is_physical() {
		return 'physical' === $this->type;
	}

	/**
	 * Whether the code may be emailed to the recipient.
	 *
	 * Physical cards are fulfilled by post, so the code is deliberately
	 * withheld from email and shown only to admins.
	 *
	 * @return bool
	 */
	public function can_email_code() {
		return ! $this->is_physical();
	}

	/**
	 * Human readable delivery type.
	 *
	 * @return string Translated label.
	 */
	public function get_type_label() {
		return $this->is_physical()
			? __( 'Physical card', 'giftcard-credit' )
			: __( 'e-gift card', 'giftcard-credit' );
	}

	/**
	 * Whether the card belongs to a user.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public function belongs_to( $user_id ) {
		return (int) $this->user_id === (int) $user_id;
	}
}