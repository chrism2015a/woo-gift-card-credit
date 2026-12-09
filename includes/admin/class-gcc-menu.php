<?php
/**
 * Admin menu registration.
 *
 * @package GCC
 */

namespace GCC\Admin;

use GCC\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the plugin's admin pages.
 */
class Menu {

	/**
	 * Capability required to manage gift cards.
	 *
	 * @var string
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Register the menu and submenus.
	 */
	public static function register() {
		add_menu_page(
			__( 'Gift Cards', 'giftcard-credit' ),
			__( 'Gift Cards', 'giftcard-credit' ),
			self::CAPABILITY,
			'gcc-cards',
			array( __CLASS__, 'render_cards' ),
			'dashicons-gift',
			56
		);

		add_submenu_page(
			'gcc-cards',
			__( 'Gift Cards', 'giftcard-credit' ),
			__( 'All Cards', 'giftcard-credit' ),
			self::CAPABILITY,
			'gcc-cards',
			array( __CLASS__, 'render_cards' )
		);

		add_submenu_page(
			'gcc-cards',
			__( 'Ledger', 'giftcard-credit' ),
			__( 'Ledger', 'giftcard-credit' ),
			self::CAPABILITY,
			'gcc-ledger',
			array( __CLASS__, 'render_ledger' )
		);

		add_submenu_page(
			'gcc-cards',
			__( 'Store Credit', 'giftcard-credit' ),
			__( 'Store Credit', 'giftcard-credit' ),
			self::CAPABILITY,
			'gcc-credit',
			array( __CLASS__, 'render_credit' )
		);

		add_submenu_page(
			'gcc-settings',
			__( 'Gift Card Settings', 'giftcard-credit' ),
			__( 'Settings', 'giftcard-credit' ),
			self::CAPABILITY,
			'gcc-settings',
			array( __CLASS__, 'render_settings' )
		);
	}

	/**
	 * Render the cards list screen.
	 */
	public static function render_cards() {
		\GCC\Admin\Cards_Screen::render();
	}

	/**
	 * Render the ledger screen.
	 */
	public static function render_ledger() {
		\GCC\Admin\Ledger_Screen::render();
	}

	/**
	 * Render the store credit screen.
	 */
	public static function render_credit() {
		\GCC\Admin\Credit_Screen::render();
	}

	/**
	 * Render the settings screen.
	 */
	public static function render_settings() {
		\GCC\Admin\Settings_Screen::render();
	}
}