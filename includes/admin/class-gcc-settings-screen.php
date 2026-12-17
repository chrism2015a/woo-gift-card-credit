<?php
/**
 * Admin screen: plugin settings.
 *
 * @package GCC
 */

namespace GCC\Admin;

use GCC\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings form rendered with the WordPress Settings API.
 */
class Settings_Screen {

	/**
	 * Option group name.
	 *
	 * @var string
	 */
	const GROUP = 'gcc_settings_group';

	/**
	 * Render the screen.
	 */
	public static function render() {
		?>
		<div class="wrap gcc-wrap">
			<h1><?php esc_html_e( 'Gift Card & Store Credit Settings', 'giftcard-credit' ); ?></h1>

			<?php self::render_registration_status(); ?>

			<form method="post" action="options.php">
				<?php
				settings_fields( self::GROUP );
				do_settings_sections( 'gcc-settings' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Show where the payment method is registered.
	 *
	 * A gift card has to be registered in two independent places to work
	 * everywhere: WooCommerce's gateway list (classic checkout, order payment,
	 * refunds) and the Blocks payment method registry (block Cart and Checkout).
	 * Surfacing both turns "the gift card is not an option at checkout" into a
	 * diagnosable state.
	 */
	protected static function render_registration_status() {
		$rows = \GCC\Plugin::registration_status();

		if ( ! $rows ) {
			return;
		}

		$ok = true;

		foreach ( $rows as $row ) {
			$ok = $ok && $row['registered'];
		}

		printf(
			'<div class="notice %s"><p><strong>%s</strong></p>',
			$ok ? 'notice-success is-dismissible' : 'notice-warning',
			esc_html( $ok ? __( 'Payment method registered.', 'giftcard-credit' ) : __( 'Payment method registration is incomplete.', 'giftcard-credit' ) )
		);

		echo '<ul style="margin:4px 0 0 20px;list-style:disc">';

		foreach ( $rows as $row ) {
			printf(
				'<li>%s <code>%s</code></li>',
				esc_html( $row['registered'] ? '✓' : '✗' ),
				esc_html( $row['label'] . ( $row['detail'] ? ' — ' . $row['detail'] : '' ) )
			);
		}

		echo '</ul>';

		if ( ! $ok ) {
			echo '<p>';
			echo esc_html__( 'Enable the checkout gateway below and make sure WooCommerce and WooCommerce Blocks are active. The method is added to WooCommerce’s payment gateways through the woocommerce_payment_gateways filter, and to the block checkout through the Blocks payment method registry.', 'giftcard-credit' );
			echo '</p>';
		}

		echo '</div>';
	}

	/**
	 * Register settings, sections and fields.
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);

		add_settings_section(
			'gcc_codes',
			__( 'Code generation', 'giftcard-credit' ),
			'__return_false',
			'gcc-settings'
		);

		add_settings_section(
			'gcc_rules',
			__( 'Redemption rules', 'giftcard-credit' ),
			'__return_false',
			'gcc-settings'
		);

		add_settings_section(
			'gcc_credit',
			__( 'Store credit', 'giftcard-credit' ),
			'__return_false',
			'gcc-settings'
		);

		add_settings_section(
			'gcc_expiry',
			__( 'Expiry', 'giftcard-credit' ),
			'__return_false',
			'gcc-settings'
		);

		add_settings_section(
			'gcc_gateway',
			__( 'Checkout', 'giftcard-credit' ),
			'__return_false',
			'gcc-settings'
		);

		add_settings_section(
			'gcc_debug',
			__( 'Diagnostics', 'giftcard-credit' ),
			'__return_false',
			'gcc-settings'
		);

		self::field( 'code_prefix', __( 'Code prefix', 'giftcard-credit' ), 'gcc_codes', 'text' );
		self::field( 'code_length', __( 'Code length', 'giftcard-credit' ), 'gcc_codes', 'number' );
		self::field( 'code_groups', __( 'Characters per group', 'giftcard-credit' ), 'gcc_codes', 'number' );
		self::field( 'code_separator', __( 'Separator', 'giftcard-credit' ), 'gcc_codes', 'text' );
		self::field( 'code_alphabet', __( 'Character set', 'giftcard-credit' ), 'gcc_codes', 'select', \GCC\Code_Generator::alphabets() );
		self::field( 'code_checksum', __( 'Luhn check digit', 'giftcard-credit' ), 'gcc_codes', 'checkbox' );
		self::field( 'card_type', __( 'Default card type', 'giftcard-credit' ), 'gcc_codes', 'select', \GCC\Card::type_choices() );

		self::field( 'redeem_guests', __( 'Allow guests to redeem unassigned cards', 'giftcard-credit' ), 'gcc_rules', 'checkbox' );
		self::field( 'max_cards_per_order', __( 'Max cards per order (0 = unlimited)', 'giftcard-credit' ), 'gcc_rules', 'number' );
		self::field( 'min_order_total', __( 'Minimum order total (0 = none)', 'giftcard-credit' ), 'gcc_rules', 'number' );
		self::field( 'allow_partial_redeem', __( 'Allow partial redemption', 'giftcard-credit' ), 'gcc_rules', 'checkbox' );
		self::field( 'allow_expired_use', __( 'Allow expired cards to be used', 'giftcard-credit' ), 'gcc_rules', 'checkbox' );

		self::field( 'credit_enabled', __( 'Enable store credit', 'giftcard-credit' ), 'gcc_credit', 'checkbox' );
		self::field( 'credit_requires_login', __( 'Require login to use store credit', 'giftcard-credit' ), 'gcc_credit', 'checkbox' );
		self::field( 'credit_min_redeem', __( 'Minimum credit per order (0 = none)', 'giftcard-credit' ), 'gcc_credit', 'number' );
		self::field( 'credit_max_per_order', __( 'Max credit per order (0 = unlimited)', 'giftcard-credit' ), 'gcc_credit', 'number' );

		self::field( 'card_validity_days', __( 'Card validity in days (0 = never)', 'giftcard-credit' ), 'gcc_expiry', 'number' );

		self::field( 'gateway_enabled', __( 'Enable the checkout gateway', 'giftcard-credit' ), 'gcc_gateway', 'checkbox' );
		self::field( 'gateway_title', __( 'Gateway title', 'giftcard-credit' ), 'gcc_gateway', 'text' );
		self::field( 'gateway_description', __( 'Gateway description', 'giftcard-credit' ), 'gcc_gateway', 'textarea' );

		self::field( 'debug_log', __( 'Log checkout failures', 'giftcard-credit' ), 'gcc_debug', 'checkbox' );
	}

	/**
	 * Add one settings field.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Field label.
	 * @param string $section Section id.
	 * @param string $type    Field type.
	 * @param array  $choices Options for a select.
	 */
	protected static function field( $key, $label, $section, $type = 'text', $choices = array() ) {
		add_settings_field(
			'gcc_' . $key,
			$label,
			function () use ( $key, $type, $choices ) {
				self::render_field( $key, $type, $choices );
			},
			'gcc-settings',
			$section
		);
	}

	/**
	 * Render a single field.
	 *
	 * @param string $key     Setting key.
	 * @param string $type    Field type.
	 * @param array  $choices Options for a select.
	 */
	protected static function render_field( $key, $type, $choices = array() ) {
		$name  = Settings::OPTION . '[' . $key . ']';
		$value = Settings::get( $key );

		switch ( $type ) {
			case 'checkbox':
				printf(
					'<label><input type="checkbox" name="%s" value="yes" %s> %s</label>',
					esc_attr( $name ),
					checked( Settings::is( $key ), true, false ),
					esc_html__( 'Enabled', 'giftcard-credit' )
				);
				break;

			case 'number':
				printf(
					'<input type="number" step="any" class="small-text" name="%s" value="%s">',
					esc_attr( $name ),
					esc_attr( $value )
				);
				break;

			case 'select':
				printf( '<select name="%s">', esc_attr( $name ) );

				foreach ( $choices as $slug => $label ) {
					printf(
						'<option value="%s" %s>%s</option>',
						esc_attr( $slug ),
						selected( $value, $slug, false ),
						esc_html( is_string( $label ) ? $label : $slug )
					);
				}

				echo '</select>';
				break;

			case 'textarea':
				printf(
					'<textarea class="large-text" rows="3" name="%s">%s</textarea>',
					esc_attr( $name ),
					esc_textarea( $value )
				);
				break;

			default:
				printf(
					'<input type="text" class="regular-text" name="%s" value="%s">',
					esc_attr( $name ),
					esc_attr( $value )
				);
		}
	}

	/**
	 * Sanitize the submitted settings.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$defaults = Settings::defaults();
		$input    = is_array( $input ) ? $input : array();
		$clean    = array();

		foreach ( $defaults as $key => $default ) {
			if ( ! isset( $input[ $key ] ) ) {
				// Checkboxes submit nothing when unchecked.
				$clean[ $key ] = is_string( $default ) && in_array( $default, array( 'yes', 'no' ), true ) ? 'no' : $default;
				continue;
			}

			$value = $input[ $key ];

			if ( is_string( $default ) && in_array( $default, array( 'yes', 'no' ), true ) ) {
				$clean[ $key ] = 'yes' === $value ? 'yes' : 'no';
				continue;
			}

			if ( is_int( $default ) || is_float( $default ) ) {
				$clean[ $key ] = (float) wc_format_decimal( (string) $value );
				continue;
			}

			$clean[ $key ] = sanitize_text_field( (string) $value );
		}

		$clean['code_length'] = max( 4, min( 64, (int) $clean['code_length'] ) );
		$clean['code_groups'] = max( 0, min( 16, (int) $clean['code_groups'] ) );

		return $clean;
	}
}