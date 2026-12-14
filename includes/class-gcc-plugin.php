<?php
/**
 * Plugin bootstrap and WooCommerce integration points.
 *
 * @package GCC
 */

namespace GCC;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress and WooCommerce.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	protected static $instance = null;

	/**
	 * Get the singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register all hooks.
	 */
	public function init() {
		add_action( 'init', array( __CLASS__, 'register_post_types' ), 5 );
		add_action( 'init', array( __CLASS__, 'register_taxonomies' ), 5 );

		add_filter( 'plugin_action_links_' . plugin_basename( GCC_PLUGIN_FILE ), array( $this, 'action_links' ) );
		add_filter( 'row_actions', array( $this, 'row_actions' ), 10, 2 );

		add_action( 'woocommerce_init', array( $this, 'woocommerce' ) );
		add_action( 'woocommerce_loaded', array( __CLASS__, 'maybe_upgrade' ) );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'blocks' ) );

		add_action( 'gcc_expire_gift_cards', array( $this, 'expire_cards' ) );

		add_filter( 'woocommerce_order_item_meta', array( $this, 'line_item_meta' ), 10, 3 );

		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( Admin\Assets::class, 'register' ) );
		add_action( 'admin_init', array( $this, 'admin_init' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'front_assets' ) );
	}

	/**
	 * Run deferred upgrades.
	 */
	public static function maybe_upgrade() {
		Install::maybe_upgrade();
	}

	/**
	 * Register the Checkout block integration.
	 *
	 * The Blocks package is optional, so this only runs when it is present.
	 */
	public static function blocks() {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry::class ) ) {
			return;
		}

		Blocks::init();
	}

	/**
	 * Where the payment method is registered, for the admin diagnostics screen.
	 *
	 * A gift card is a real WooCommerce payment method: it is added to
	 * `woocommerce_payment_gateways` (which is what makes it appear under
	 * WooCommerce → Settings → Payments and settle orders) and, separately, to the
	 * Blocks `PaymentMethodRegistry` (without which the block checkout never
	 * renders it). Both are reported here so a missing one is visible instead of
	 * looking like a checkout bug.
	 *
	 * @return array<int,array{label:string,registered:bool,detail:string}>
	 */
	public static function registration_status() {
		$rows   = array();
		$id     = Gateways\Gateway::GATEWAY_ID;
		$loaded = array();

		if ( class_exists( \WC_Payment_Gateways::class ) ) {
			$gateways = \WC_Payment_Gateways::instance()->payment_gateways;

			foreach ( (array) $gateways as $gateway ) {
				if ( is_object( $gateway ) && isset( $gateway->id ) ) {
					$loaded[] = $gateway->id;
				}
			}
		}

		$rows[] = array(
			'label'      => __( 'WooCommerce payment gateway', 'giftcard-credit' ),
			'registered' => in_array( $id, $loaded, true ),
			'detail'     => $id,
		);

		if ( class_exists( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry::class ) ) {
			$rows[] = array(
				'label'      => __( 'Checkout block payment method', 'giftcard-credit' ),
				'registered' => Blocks::is_registered(),
				'detail'     => __( 'Required for the block-based Cart and Checkout.', 'giftcard-credit' ),
			);
		}

		return $rows;
	}

	/**
	 * Register WooCommerce hooks.
	 */
	public function woocommerce() {
		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateway' ) );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_gateway_availability' ), 99 );

		Cart::init();
		Cart::hook_sync();

		Orders::init();
		Shortcodes::init();
	}

	/**
	 * Register the payment gateway.
	 *
	 * @param array $gateways Existing gateways.
	 * @return array
	 */
	public function add_gateway( $gateways ) {
		if ( Settings::is( 'gateway_enabled' ) ) {
			$gateways[] = Gateways\Gateway::class;
		}

		return $gateways;
	}

	/**
	 * Hide the gateway when the shopper has nothing to spend.
	 *
	 * @param array $gateways Available gateways.
	 * @return array
	 */
	public function filter_gateway_availability( $gateways ) {
		if ( isset( $gateways['gcc_giftcard'] ) ) {
			$gateway = $gateways['gcc_giftcard'];

			if ( is_object( $gateway ) && method_exists( $gateway, 'is_available' ) && ! $gateway->is_available() ) {
				unset( $gateways['gcc_giftcard'] );
			}
		}

		return $gateways;
	}

	/**
	 * Register the gift card post type.
	 */
	public static function register_post_types() {
		register_post_type(
			'gcc_card',
			array(
				'labels'        => array(
					'name'          => __( 'Gift Cards', 'giftcard-credit' ),
					'singular_name' => __( 'Gift Card', 'giftcard-credit' ),
					'add_new'       => __( 'Add Card', 'giftcard-credit' ),
					'add_new_item'  => __( 'Add Gift Card', 'giftcard-credit' ),
					'edit_item'     => __( 'Edit Gift Card', 'giftcard-credit' ),
					'search_items'  => __( 'Search Gift Cards', 'giftcard-credit' ),
				),
				'public'        => false,
				'show_ui'       => false,
				'show_in_menu'  => false,
				'capability_type' => 'post',
				'supports'      => array( 'title' ),
			)
		);
	}

	/**
	 * Register taxonomies for filtering cards in the admin list.
	 */
	public static function register_taxonomies() {
		register_taxonomy(
			'gcc_card_status',
			'gcc_card',
			array(
				'public' => false,
				'label'  => __( 'Card status', 'giftcard-credit' ),
			)
		);
	}

	/**
	 * Settings link on the plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url  = admin_url( 'admin.php?page=gcc-settings' );
		$self = sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Settings', 'giftcard-credit' ) );

		return array_merge( array( $self ), (array) $links );
	}

	/**
	 * Quick edit links for custom tables.
	 *
	 * @param array  $actions Actions.
	 * @param object $row     Row.
	 * @return array
	 */
	public function row_actions( $actions, $row ) {
		return $actions;
	}

	/**
	 * Show gift card details on order item meta.
	 *
	 * @param array      $meta  Existing meta.
	 * @param \WC_Order_Item_Product $item Item.
	 * @param \WC_Order  $order Order.
	 * @return array
	 */
	public function line_item_meta( $meta, $item, $order ) {
		return $meta;
	}

	/**
	 * Register admin pages.
	 */
	public function admin_menu() {
		Admin\Menu::register();
	}

	/**
	 * Register settings, sections and fields.
	 *
	 * The Settings API reads sections and fields at render time, so they must be
	 * registered before the page body is output.
	 */
	public function admin_init() {
		Admin\Settings_Screen::register();
	}

	/**
	 * Front-end assets.
	 */
	public function front_assets() {
		wp_register_style( 'gcc-front', GCC_PLUGIN_URL . 'assets/css/front.css', array(), GCC_VERSION );

		if ( is_cart() || is_checkout() || is_account_page() ) {
			wp_enqueue_style( 'gcc-front' );
		}
	}

	/**
	 * Mark overdue cards as expired.
	 */
	public function expire_cards() {
		global $wpdb;

		$table = Install::cards_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cards = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at < %s",
				current_time( 'mysql' )
			)
		);

		foreach ( (array) $cards as $row ) {
			$card = Card::from_row( $row );

			if ( $card->balance > 0 ) {
				Ledger::add(
					array(
						'card_id'       => $card->id,
						'user_id'       => (int) $card->user_id,
						'type'          => 'expired',
						'amount'        => -$card->balance,
						'balance_after' => 0,
						'notes'         => __( 'Card expired with remaining balance', 'giftcard-credit' ),
					)
				);
			}

			$card->save(
				array(
					'status'  => 'expired',
					'balance' => 0,
				)
			);
		}
	}
}