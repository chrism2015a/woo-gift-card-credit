<?php
/**
 * Standalone verification suite for the Gift Card & Store Credit plugin.
 *
 * Boots a minimal WordPress/WooCommerce simulation — hooks, options, an
 * in-memory $wpdb, WC_Coupon / WC_Order / WC_Order_Item_Fee / cart /
 * payment-gateway fakes — loads the real plugin classes unmodified, and
 * exercises the redemption flow end to end: applying codes, cart sync,
 * the single negative redemption fee, order capture, gateway settlement,
 * credit transfer, refunds and the ledger.
 *
 * Run from the plugin root:
 *
 *     php verify_all.php
 *
 * Exit code 0 means every assertion passed.
 *
 * @package GCC
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

define( 'GCC_TESTING', true );

// ---------------------------------------------------------------------------
// Test registry.
// ---------------------------------------------------------------------------

$GLOBALS['gcc_tests']   = array();
$GLOBALS['gcc_passed']  = 0;
$GLOBALS['gcc_failed']  = 0;
$GLOBALS['gcc_failures'] = array();

/**
 * Register a test.
 *
 * @param string   $name Human readable name.
 * @param callable $fn   Test body.
 */
function gcc_test( $name, $fn ) {
	$GLOBALS['gcc_tests'][] = array( $name, $fn );
}

/**
 * Assert a condition.
 *
 * @param bool   $cond Condition.
 * @param string $msg  Description.
 */
function ok( $cond, $msg ) {
	if ( $cond ) {
		$GLOBALS['gcc_passed']++;
		return;
	}

	$GLOBALS['gcc_failed']++;
	$GLOBALS['gcc_failures'][] = $msg;
	echo "  FAIL: {$msg}\n";
}

/**
 * Assert two values are equal (==).
 *
 * @param mixed  $expected Expected.
 * @param mixed  $actual   Actual.
 * @param string $msg      Description.
 */
function is_same( $expected, $actual, $msg ) {
	ok( $expected == $actual, $msg . " (expected " . var_export( $expected, true ) . ", got " . var_export( $actual, true ) . ")" );
}

/**
 * Assert two floats are equal within a cent.
 *
 * @param float  $expected Expected.
 * @param float  $actual   Actual.
 * @param string $msg      Description.
 */
function is_money( $expected, $actual, $msg ) {
	ok( abs( $expected - $actual ) < 0.005, $msg . " (expected {$expected}, got {$actual})" );
}

// ---------------------------------------------------------------------------
// Minimal WordPress simulation.
// ---------------------------------------------------------------------------

class GCC_Fake_Action {
	public static $filters = array();
	public static $actions = array();
}

function add_action( $tag, $callback, $priority = 10, $args = 1 ) {
	GCC_Fake_Action::$actions[ $tag ][ $priority ][] = $callback;
	return true;
}

function add_filter( $tag, $callback, $priority = 10, $args = 1 ) {
	GCC_Fake_Action::$filters[ $tag ][ $priority ][] = $callback;
	return true;
}

function apply_filters( $tag, $value ) {
	$args = array_slice( func_get_args(), 2 );

	if ( empty( GCC_Fake_Action::$filters[ $tag ] ) ) {
		return $value;
	}

	$by_priority = GCC_Fake_Action::$filters[ $tag ];
	ksort( $by_priority );

	foreach ( $by_priority as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$value = call_user_func_array( $callback, array_merge( array( $value ), $args ) );
		}
	}

	return $value;
}

function do_action( $tag ) {
	$args = array_slice( func_get_args(), 1 );

	if ( empty( GCC_Fake_Action::$actions[ $tag ] ) ) {
		return;
	}

	$by_priority = GCC_Fake_Action::$actions[ $tag ];
	ksort( $by_priority );

	foreach ( $by_priority as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			call_user_func_array( $callback, $args );
		}
	}
}

function has_action( $tag, $callback ) {
	foreach ( array( 'actions' => GCC_Fake_Action::$actions, 'filters' => GCC_Fake_Action::$filters ) as $set ) {
		foreach ( $set as $by_priority ) {
			foreach ( $by_priority as $callbacks ) {
				foreach ( $callbacks as $registered ) {
					if ( $registered === $callback ) {
						return true;
					}
				}
			}
		}
	}

	return false;
}

$GLOBALS['gcc_options'] = array();

function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['gcc_options'] ) ? $GLOBALS['gcc_options'][ $key ] : $default;
}

function update_option( $key, $value ) {
	$GLOBALS['gcc_options'][ $key ] = $value;
	return true;
}

function add_option( $key, $value ) {
	if ( ! array_key_exists( $key, $GLOBALS['gcc_options'] ) ) {
		$GLOBALS['gcc_options'][ $key ] = $value;
	}
	return true;
}

function delete_option( $key ) {
	unset( $GLOBALS['gcc_options'][ $key ] );
	return true;
}

$GLOBALS['gcc_posts'] = array();

function wp_delete_post( $id, $force = false ) {
	unset( $GLOBALS['gcc_posts'][ $id ] );
	return true;
}

function post_type_exists( $type ) {
	return false;
}

function plugin_dir_path( $file ) {
	return rtrim( dirname( $file ), '/' ) . '/';
}

function plugin_dir_url( $file ) {
	return 'https://example.com/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
}

function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function register_activation_hook( $file, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}
function register_uninstall_hook( $file, $callback ) {}

function wp_next_scheduled( $hook ) {
	return false;
}

function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	return true;
}

function wp_clear_scheduled_hook( $hook ) {}

function flush_rewrite_rules() {}

function admin_url( $path = '' ) {
	return 'https://example.com/wp-admin/' . $path;
}

function wp_create_nonce( $action ) {
	return 'nonce';
}

function check_ajax_referer( $action, $query_arg = false ) {
	return true;
}

function wp_register_style( $handle, $src = '', $deps = array(), $ver = false ) {}
function wp_enqueue_style( $handle ) {}
function wp_register_script( $handle, $src = '', $deps = array(), $ver = false, $in_footer = false ) {}
function wp_enqueue_script( $handle ) {}
function wp_localize_script( $handle, $name, $data ) {}

function is_cart() {
	return true;
}

function is_checkout() {
	return true;
}

function is_product() {
	return false;
}

function is_account_page() {
	return false;
}

function is_wc_endpoint_url( $endpoint = '' ) {
	return false;
}

function sanitize_text_field( $text ) {
	return is_string( $text ) ? trim( strip_tags( $text ) ) : '';
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function sanitize_email( $email ) {
	return filter_var( $email, FILTER_SANITIZE_EMAIL );
}

function wp_unslash( $value ) {
	return $value;
}

function wp_kses_post( $text ) {
	return $text;
}

function wp_strip_all_tags( $text ) {
	return strip_tags( (string) $text );
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function __( $text, $domain = '' ) {
	return $text;
}

function _e( $text, $domain = '' ) {
	echo $text;
}

function esc_html__( $text, $domain = '' ) {
	return $text;
}

function esc_html_e( $text, $domain = '' ) {
	echo $text;
}

function esc_attr__( $text, $domain = '' ) {
	return $text;
}

function esc_attr_e( $text, $domain = '' ) {
	echo $text;
}

function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	$atts = (array) $atts;
	$out  = array();

	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}

	return $out;
}

function wp_parse_args( $args, $defaults = array() ) {
	if ( is_object( $args ) ) {
		$args = get_object_vars( $args );
	}

	return array_merge( (array) $defaults, (array) $args );
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

function wc_format_decimal( $value, $args = array() ) {
	// A light stub: strip thousands separators and keep the decimal point.
	return str_replace( array( ',', ' ' ), '', (string) $value );
}

function esc_textarea( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function checked( $checked, $current = true, $display = true ) {
	$result = (string) $checked === (string) $current ? ' checked="checked"' : '';
	if ( $display ) {
		echo $result;
	}
	return $result;
}

function selected( $selected, $current = true, $display = true ) {
	$result = (string) $selected === (string) $current ? ' selected="selected"' : '';
	if ( $display ) {
		echo $result;
	}
	return $result;
}

function register_setting( $group, $name, $args = array() ) {
	$GLOBALS['gcc_registered_settings'][ $name ] = $args;
}

function add_settings_section( $id, $title, $callback, $page ) {
	$GLOBALS['gcc_settings_sections'][ $page ][ $id ] = $title;
}

function add_settings_field( $id, $title, $callback, $page, $section = 'default', $args = array() ) {
	$GLOBALS['gcc_settings_fields'][ $page ][ $section ][ $id ] = $title;
}

function wp_list_pluck( $list, $field ) {
	$out = array();

	foreach ( $list as $key => $item ) {
		if ( is_object( $item ) && isset( $item->$field ) ) {
			$out[ $key ] = $item->$field;
		} elseif ( is_array( $item ) && isset( $item[ $field ] ) ) {
			$out[ $key ] = $item[ $field ];
		}
	}

	return $out;
}

function number_format_i18n( $number, $decimals = 0 ) {
	return number_format( (float) $number, $decimals );
}

function current_time( $type ) {
	if ( 'mysql' === $type ) {
		return gmdate( 'Y-m-d H:i:s' );
	}

	if ( 'timestamp' === $type ) {
		return time();
	}

	return gmdate( $type );
}

function mysql2date( $format, $date, $translate = true ) {
	$ts = strtotime( $date );
	return false === $ts ? false : gmdate( $format, $ts );
}

function date_i18n( $format, $timestamp = false ) {
	return gmdate( $format, $timestamp ? $timestamp : time() );
}

function get_woocommerce_currency() {
	return 'GBP';
}

function wc_get_rounding_precision() {
	return 2;
}

function wp_get_order( $order_id ) {
	if ( $order_id instanceof WC_Order ) {
		return $order_id;
	}

	return isset( WC_Order::$store[ $order_id ] ) ? WC_Order::$store[ $order_id ] : false;
}

function wc_price( $price, $args = array() ) {
	return '£' . number_format( (float) $price, 2 );
}

function wc_format_datetime( $date ) {
	return $date;
}

class GCC_Test_Logger {
	public $entries = array();

	public function error( $message, $args = array() ) {
		$this->entries[] = array(
			'message' => $message,
			'args'    => $args,
		);
	}

	public function debug( $message, $args = array() ) {
		$this->entries[] = array(
			'message' => $message,
			'args'    => $args,
		);
	}
}

function wc_get_logger() {
	global $gcc_test_logger;

	if ( ! isset( $gcc_test_logger ) ) {
		$gcc_test_logger = new GCC_Test_Logger();
	}

	return $gcc_test_logger;
}

function gcc_test_reset_logger() {
	global $gcc_test_logger;
	$gcc_test_logger = new GCC_Test_Logger();
	return $gcc_test_logger;
}

function add_shortcode( $tag, $callback ) {}
function add_rewrite_endpoint( $name, $flags ) {}
function settings_fields( $group ) {}
function do_settings_sections( $page ) {}
function submit_button() {}
function wp_nonce_field( $action, $name ) {}
function wp_safe_redirect( $location ) {}
function wp_mail( $to, $subject, $message ) {
	$GLOBALS['gcc_mails'][] = array(
		'to'      => $to,
		'subject' => $subject,
		'message' => $message,
	);
	return true;
}

function wp_die( $message = '' ) {
	throw new RuntimeException( is_string( $message ) ? $message : 'wp_die' );
}

$GLOBALS['gcc_json'] = null;

class GCC_Json_Response_Exception extends RuntimeException {
	public $data;

	public function __construct( $data ) {
		parent::__construct( 'json response' );
		$this->data = $data;
	}
}

function wp_send_json_success( $data = null ) {
	$GLOBALS['gcc_json'] = array( 'success' => true, 'data' => $data );
	throw new GCC_Json_Response_Exception( $GLOBALS['gcc_json'] );
}

function wp_send_json_error( $data = null ) {
	$GLOBALS['gcc_json'] = array( 'success' => false, 'data' => $data );
	throw new GCC_Json_Response_Exception( $GLOBALS['gcc_json'] );
}

// Users.

$GLOBALS['gcc_current_user'] = 0;
$GLOBALS['gcc_users']        = array();

function is_user_logged_in() {
	return $GLOBALS['gcc_current_user'] > 0;
}

function get_current_user_id() {
	return (int) $GLOBALS['gcc_current_user'];
}

function wp_get_current_user() {
	$id = get_current_user_id();
	return isset( $GLOBALS['gcc_users'][ $id ] ) ? $GLOBALS['gcc_users'][ $id ] : null;
}

class WP_Error {
	public $code;
	public $message;

	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_code() {
		return $this->code;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

// ---------------------------------------------------------------------------
// In-memory $wpdb.
// ---------------------------------------------------------------------------

class GCC_Fake_WPDB {
	public $prefix = 'wp_';
	public $posts = 'wp_posts';
	public $insert_id = 0;
	public $last_error = '';

	/** @var array<string,array> table => rows */
	public $tables = array();
	public $auto = array();

	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	public function prepare( $query, ...$args ) {
		// Only the placeholder shapes the plugin uses.
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}

		$query = str_replace( "'%'", "'%'", $query );

		foreach ( $args as $arg ) {
			$pos = strpos( $query, '%d' );
			$pos_s = strpos( $query, '%s' );
			$pos_f = strpos( $query, '%f' );

			// Replace the first placeholder in order of appearance.
			$positions = array_filter( array( $pos, $pos_s, $pos_f ), function ( $p ) { return false !== $p; } );

			if ( ! $positions ) {
				break;
			}

			$first = min( $positions );

			if ( '%d' === substr( $query, $first, 2 ) ) {
				$replacement = (string) (int) $arg;
			} elseif ( '%f' === substr( $query, $first, 2 ) ) {
				$replacement = (string) (float) $arg;
			} else {
				$replacement = "'" . str_replace( "'", "''", (string) $arg ) . "'";
			}

			$query = substr_replace( $query, $replacement, $first, 2 );
		}

		return $query;
	}

	public function query( $sql ) {
		return 0;
	}

	public function get_var( $sql ) {
		$sql = trim( $sql );

		if ( preg_match( '/^SELECT\s+(\w+)\s+FROM\s+(\S+?)(?:\s+WHERE\s+(.*?))?(?:\s+LIMIT\s+\d+)?\s*$/is', $sql, $m ) ) {
			$col = $m[1];
			$where = isset( $m[3] ) ? trim( $m[3] ) : '';

			foreach ( $this->all_rows( $m[2], $where ) as $row ) {
				return isset( $row->$col ) ? $row->$col : null;
			}

			return null;
		}

		$rows = $this->run_select( $sql );

		if ( ! isset( $rows[0] ) ) {
			return null;
		}

		if ( ! is_array( $rows[0] ) ) {
			$rows[0] = (array) $rows[0];
		}

		return reset( $rows[0] );
	}

	public function get_col( $sql ) {
		$sql = trim( $sql );

		if ( preg_match( '/^SELECT\s+(\w+)\s+FROM\s+(\S+?)(?:\s+WHERE\s+(.*?))?\s*$/is', $sql, $m ) ) {
			$col = $m[1];
			$where = isset( $m[3] ) ? trim( $m[3] ) : '';
			$out = array();

			foreach ( $this->all_rows( $m[2], $where ) as $row ) {
				if ( isset( $row->$col ) ) {
					$out[] = $row->$col;
				}
			}

			return $out;
		}

		$rows = $this->run_select( $sql );
		$out = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				$row = (array) $row;
			}

			$out[] = reset( $row );
		}

		return $out;
	}

	/**
	 * Raw rows for a table, after the WHERE filter.
	 */
	public function all_rows( $table, $where = '' ) {
		if ( ! isset( $this->tables[ $table ] ) ) {
			$this->tables[ $table ] = array();
		}

		$rows = $this->tables[ $table ];

		if ( '1=1' === $where ) {
			$where = '';
		}

		if ( '' !== $where ) {
			$matches = array();

			foreach ( $rows as $row ) {
				if ( $this->matches_where( $row, $where ) ) {
					$matches[] = $row;
				}
			}

			$rows = $matches;
		}

		return $rows;
	}

	public function get_row( $sql ) {
		$rows = $this->run_select( $sql );
		return isset( $rows[0] ) ? $rows[0] : null;
	}

	public function get_results( $sql ) {
		return $this->run_select( $sql );
	}

	public function insert( $table, $data, $format = null ) {
		if ( ! isset( $this->tables[ $table ] ) ) {
			$this->tables[ $table ] = array();
		}

		$row = (object) $data;

		if ( ! isset( $row->id ) && in_array( $table, array( $this->prefix . 'gcc_gift_cards', $this->prefix . 'gcc_ledger' ), true ) ) {
			$this->insert_id++;
			$row->id = $this->insert_id;
		}

		$this->tables[ $table ][] = $row;

		return 1;
	}

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		if ( ! isset( $this->tables[ $table ] ) ) {
			return 0;
		}

		$updated = 0;

		foreach ( $this->tables[ $table ] as $i => $row ) {
			$match = true;

			foreach ( $where as $column => $value ) {
				if ( ! isset( $row->$column ) || $row->$column != $value ) {
					$match = false;
					break;
				}
			}

			if ( $match ) {
				foreach ( $data as $column => $value ) {
					$row->$column = $value;
				}

				$this->tables[ $table ][ $i ] = $row;
				$updated++;
			}
		}

		return $updated;
	}

	public function delete( $table, $where ) {
		return 0;
	}

	/**
	 * Very small SQL reader for the shapes the plugin issues.
	 */
	protected function run_select( $sql ) {
		$sql = trim( $sql );

		if ( ! preg_match( '/^SELECT\s+(.*?)\s+FROM\s+(\S+?)(?:\s+WHERE\s+(.*?))?(?:\s+ORDER\s+BY\s+(.*?))?(?:\s+LIMIT\s+(\d+))?(?:\s+OFFSET\s+(\d+))?\s*$/is', $sql, $m ) ) {
			return array();
		}

		$fields = trim( $m[1] );
		$table  = trim( $m[2] );
		$where  = isset( $m[3] ) ? trim( $m[3] ) : '';
		$order  = isset( $m[4] ) ? trim( $m[4] ) : '';
		$limit  = isset( $m[5] ) ? (int) $m[5] : null;
		$offset = isset( $m[6] ) ? (int) $m[6] : 0;

		if ( ! isset( $this->tables[ $table ] ) ) {
			$this->tables[ $table ] = array();
		}

		$rows = $this->tables[ $table ];

		if ( '1=1' === $where ) {
			$where = '';
		}

		if ( '' !== $where ) {
			$matches = array();

			foreach ( $rows as $row ) {
				if ( $this->matches_where( $row, $where ) ) {
					$matches[] = $row;
				}
			}

			$rows = $matches;
		}

		if ( '' !== $order && preg_match( '/^(\w+)(?:\s+(ASC|DESC))?$/i', $order, $om ) ) {
			$col = $om[1];
			$dir = isset( $om[2] ) ? strtoupper( $om[2] ) : 'ASC';

			usort( $rows, function ( $a, $b ) use ( $col, $dir ) {
				$av = isset( $a->$col ) ? $a->$col : 0;
				$bv = isset( $b->$col ) ? $b->$col : 0;
				$cmp = $av <=> $bv;
				return 'DESC' === $dir ? -$cmp : $cmp;
			} );
		}

		if ( null !== $limit || $offset > 0 ) {
			$rows = array_slice( $rows, $offset, null === $limit ? null : $limit );
		}

		if ( '*' === $fields ) {
			return array_values( $rows );
		}

		$wanted = array_map( 'trim', explode( ',', $fields ) );
		$out = array();

		foreach ( $rows as $row ) {
			if ( 1 === count( $wanted ) ) {
				// Could be a single column name or an expression; take the column if present.
				$col = preg_replace( '/[^a-zA-Z0-9_].*$/', '', $wanted[0] );
				$out[] = isset( $row->$col ) ? $row->$col : null;
			} else {
				$out[] = $row;
			}
		}

		return $out;
	}

	protected function matches_where( $row, $where ) {
		$where = trim( $where );

		// The tautology the plugin's queries seed their clauses with.
		if ( '' === $where || '1=1' === $where ) {
			return true;
		}

		// Split on AND, keeping quoted strings intact.
		$conditions = preg_split( '/\s+AND\s+/i', $where );

		foreach ( $conditions as $condition ) {
			$condition = trim( $condition );

			if ( '' === $condition || '1=1' === $condition ) {
				continue;
			}

			if ( preg_match( '/^(\w+)\s*=\s*(.+)$/i', $condition, $m ) ) {
				$column = $m[1];
				$value  = trim( $m[2] );

				if ( preg_match( '/^\'(.*)\'$/s', $value, $vm ) ) {
					$value = str_replace( "''", "'", $vm[1] );
				}

				if ( ! isset( $row->$column ) ) {
					return false;
				}

				// Compare numerically when the column holds a number and the value
				// is numeric, so 15 == '15' and 15 > '0' do not trip a string cast.
				if ( is_numeric( $row->$column ) && is_numeric( $value ) ) {
					if ( (float) $row->$column != (float) $value ) {
						return false;
					}
				} elseif ( $row->$column != $value ) {
					return false;
				}

				continue;
			}

			if ( preg_match( '/^(\w+)\s*>\s*(\d+(?:\.\d+)?)$/i', $condition, $m ) ) {
				// Braces are required: $row->$m[1] would parse as ($row->$m)[1].
				if ( ! isset( $row->{$m[1]} ) || ! ( (float) $row->{$m[1]} > (float) $m[2] ) ) {
					return false;
				}

				continue;
			}

			if ( preg_match( '/^(\w+)\s+LIKE\s+(.+)$/i', $condition, $m ) ) {
				$column = $m[1];
				$rest   = trim( $m[2] );

				// Extract the quoted pattern, tolerating a trailing ESCAPE clause:
				// LIKE 'gcc\_%' ESCAPE '\' — the pattern is the first quoted run,
				// the ESCAPE clause (if any) follows it and is dropped.
				if ( preg_match( '/^\'((?:[^\']|\'\')*)\'/s', $rest, $vm ) ) {
					$pattern = str_replace( "''", "'", $vm[1] );
				} else {
					$pattern = preg_replace( '/\s+ESCAPE\s+.\S.$/i', '', $rest );
				}

				// Only the 'gcc\_%' shape the plugin uses needs handling: an
				// escaped underscore followed by any run of wildcards ('%' or
				// '%%', the latter being a prepare()-escaped literal percent).
				if ( preg_match( '/^([%\w]*)\\\\_(%+)$/i', $pattern, $pm ) ) {
					$pattern = $pm[1] . '_' . $pm[2];
				}

				$regex = '/^' . str_replace( '%', '.*', preg_quote( $pattern, '/' ) ) . '$/i';

				if ( ! isset( $row->$column ) || ! preg_match( $regex, (string) $row->$column ) ) {
					return false;
				}

				continue;
			}

			if ( preg_match( '/^REPLACE\(REPLACE\(UPPER\(code\), \' \', \'\'\), \'-\', \'\'\)\s*=\s*(.+)$/i', $condition, $m ) ) {
				$value = trim( $m[1] );

				if ( preg_match( '/^\'(.*)\'$/s', $value, $vm ) ) {
					$value = str_replace( "''", "'", $vm[1] );
				}

				$normalized = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $row->code ) );

				if ( $normalized !== $value ) {
					return false;
				}

				continue;
			}

			// Unknown shape: accept the row rather than silently dropping data.
			return true;
		}

		return true;
	}
}

$GLOBALS['wpdb'] = new GCC_Fake_WPDB();

// ---------------------------------------------------------------------------
// Minimal WooCommerce simulation.
// ---------------------------------------------------------------------------

class WC_Session {
	public $data = array();

	public function get( $key ) {
		return isset( $this->data[ $key ] ) ? $this->data[ $key ] : null;
	}

	public function set( $key, $value ) {
		$this->data[ $key ] = $value;
	}

	public function is_enabled() {
		return true;
	}
}

class WC_Coupon {
	public static $store = array();
	public static $next_id = 100;

	public $id = 0;
	public $code = '';
	public $amount = 0.0;
	public $discount_type = 'fixed_cart';
	public $individual_use = false;
	public $post_data = array();

	public function __construct( $code = '' ) {
		if ( '' === $code ) {
			return;
		}

		$found = self::find( $code );

		if ( $found ) {
			$this->id            = $found->id;
			$this->code          = $found->code;
			$this->amount        = $found->amount;
			$this->discount_type = $found->discount_type;
		}
	}

	public static function find( $code ) {
		foreach ( self::$store as $coupon ) {
			if ( $coupon->code === $code ) {
				return $coupon;
			}
		}

		return null;
	}

	public static function create( $args ) {
		$coupon          = new self();
		$coupon->id      = self::$next_id++;
		$coupon->code    = $args['code'];
		$coupon->amount  = isset( $args['amount'] ) ? (float) $args['amount'] : 0.0;
		$coupon->discount_type = isset( $args['discount_type'] ) ? $args['discount_type'] : 'fixed_cart';

		self::$store[ $coupon->id ] = $coupon;

		return $coupon;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_code() {
		return $this->code;
	}

	public function get_amount() {
		return $this->amount;
	}

	public function get_discount_type() {
		return $this->discount_type;
	}

	public function set_discount_type( $type ) {
		$this->discount_type = $type;
	}

	public function get_meta( $key, $single = true ) {
		return isset( $this->post_data[ $key ] ) ? $this->post_data[ $key ] : '';
	}
}

class WC_Order_Item {
	public $name = '';
	public $type = '';
	public $meta = array();
	public $data = array();
	public $order_id = 0;

	public function __construct( $type = '', $name = '' ) {
		$this->type = $type;
		$this->name = $name;
	}

	public function get_name() {
		return $this->name;
	}

	public function set_name( $name ) {
		$this->name = $name;
	}

	public function get_type() {
		return $this->type;
	}

	public function add_meta_data( $key, $value, $unique = false ) {
		if ( $unique && isset( $this->meta[ $key ] ) ) {
			return;
		}

		$this->meta[ $key ] = $value;
	}

	public function get_meta( $key, $single = true ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}

	public function set_order_id( $id ) {
		$this->order_id = $id;
	}

	public function get_order_id() {
		return $this->order_id;
	}

	public function save() {
		return true;
	}

	public function get_meta_data( $key, $single = true ) {
		return $this->get_meta( $key, $single );
	}
}

class WC_Order_Item_Fee extends WC_Order_Item {
	public $amount = 0.0;
	public $tax_status = 'taxable';
	public $tax_class = '';

	public function __construct( $type = 'fee', $name = '' ) {
		parent::__construct( $type, $name );
	}

	public function set_amount( $amount ) {
		$this->amount = (float) $amount;
	}

	public function get_amount() {
		return $this->amount;
	}

	public function set_tax_status( $status ) {
		$this->tax_status = $status;
	}

	public function get_tax_status() {
		return $this->tax_status;
	}

	public function set_tax_class( $class ) {
		$this->tax_class = $class;
	}

	public function get_tax_class() {
		return $this->tax_class;
	}
}

class WC_Order_Item_Product extends WC_Order_Item {
	public $product_id = 0;
	public $quantity = 1;
	public $subtotal = 0.0;
	public $product = null;

	public function __construct( $product_id = 0, $quantity = 1 ) {
		parent::__construct( 'line_item', '' );
		$this->product_id = $product_id;
		$this->quantity   = $quantity;
	}

	public function get_product_id() {
		return $this->product_id;
	}

	public function get_quantity() {
		return $this->quantity;
	}

	public function set_quantity( $qty ) {
		$this->quantity = (int) $qty;
	}

	public function get_total() {
		return $this->subtotal;
	}

	public function set_product( $product ) {
		$this->product = $product;

		if ( $product ) {
			$this->product_id = $product->get_id();
		}
	}

	public function get_product() {
		return $this->product;
	}
}

/**
 * Minimal WC_Product fake: enough meta/price behaviour for the gift card
 * product feature (is_gift_card_product, product_card_type, issue_for_order).
 */
class WC_Product {
	public static $store  = array();
	public static $next_id = 500;

	public $id = 0;
	public $price = 0.0;
	public $meta_data = array();

	public function __construct( $args = array() ) {
		$this->id = self::$next_id++;

		foreach ( $args as $key => $value ) {
			$this->$key = $value;
		}

		self::$store[ $this->id ] = $this;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_price() {
		return $this->price;
	}

	public function get_meta( $key, $single = true ) {
		return isset( $this->meta_data[ $key ] ) ? $this->meta_data[ $key ] : '';
	}

	public function update_meta_data( $key, $value ) {
		$this->meta_data[ $key ] = $value;
	}

	public function save() {
		return true;
	}
}

function wc_get_product( $id ) {
	if ( $id instanceof WC_Product ) {
		return $id;
	}

	return isset( WC_Product::$store[ $id ] ) ? WC_Product::$store[ $id ] : false;
}

class WC_Order_Item_Coupon extends WC_Order_Item {
	public $coupon = null;

	public function __construct( $coupon_code = '' ) {
		parent::__construct( 'coupon', $coupon_code );
	}

	public function get_code() {
		return $this->name;
	}
}

class WC_Order extends WC_Order_Item {
	public static $store = array();
	public static $next_id = 1000;

	public $id = 0;
	public $status = 'pending';
	public $user_id = 0;
	public $total = 0.0;
	public $discount_total = 0.0;
	public $items = array();
	public $meta_data = array();
	public $notes = array();
	public $transaction_id = '';
	public $payment_method = '';
	public $order_number = '';
	public $throw_on_get_items = false;

	public function __construct( $args = array() ) {
		parent::__construct( 'order', '' );

		$this->id           = self::$next_id++;
		$this->order_number = (string) $this->id;

		foreach ( $args as $key => $value ) {
			$this->$key = $value;
		}

		self::$store[ $this->id ] = $this;
	}

	public function get_id() {
		return $this->id;
	}

	public function get_order_number() {
		return $this->order_number;
	}

	public function get_user_id() {
		return $this->user_id;
	}

	public function set_user_id( $id ) {
		$this->user_id = (int) $id;
	}

	public function get_status() {
		return $this->status;
	}

	public function set_status( $status ) {
		$this->status = $status;
	}

	public function get_total() {
		return $this->total;
	}

	public function set_total( $total ) {
		$this->total = (float) $total;
	}

	public function get_discount_total() {
		return $this->discount_total;
	}

	public function set_discount_total( $total ) {
		$this->discount_total = (float) $total;
	}

	public function add_item( $item ) {
		$this->items[] = $item;
		return $item;
	}

	public function get_items( $type = '' ) {
		if ( $this->throw_on_get_items ) {
			throw new RuntimeException( 'forced get_items failure' );
		}

		if ( '' === $type ) {
			return $this->items;
		}

		$out = array();

		foreach ( $this->items as $item ) {
			if ( $item->get_type() === $type ) {
				$out[] = $item;
			}
		}

		return $out;
	}

	public function update_meta_data( $key, $value ) {
		$this->meta_data[ $key ] = $value;
	}

	public function get_meta( $key, $single = true ) {
		return isset( $this->meta_data[ $key ] ) ? $this->meta_data[ $key ] : '';
	}

	public function add_order_note( $note ) {
		$this->notes[] = $note;
	}

	public function get_order_notes() {
		return $this->notes;
	}

	public function set_transaction_id( $id ) {
		$this->transaction_id = $id;
	}

	public function get_transaction_id() {
		return $this->transaction_id;
	}

	public function set_payment_method( $method ) {
		$this->payment_method = $method;
	}

	public function get_payment_method() {
		return $this->payment_method;
	}

	public function payment_complete( $transaction_id = '', $money_received = null ) {
		if ( '' !== $transaction_id ) {
			$this->set_transaction_id( $transaction_id );
		}

		$from = $this->status;

		$this->status = 'completed';

		if ( 'completed' !== $from ) {
			do_action( 'woocommerce_order_status_' . $this->status, $this->id, $this );
			do_action( 'woocommerce_order_status_changed', $this->id, $from, $this->status, $this );
		} else {
			do_action( 'woocommerce_order_status_' . $this->status, $this->id, $this );
		}
	}

	public function save() {
		return true;
	}

	public function get_billing_first_name() {
		return isset( $this->meta_data['_billing_first_name'] ) ? $this->meta_data['_billing_first_name'] : '';
	}
}

function wc_get_order( $id ) {
	if ( $id instanceof WC_Order ) {
		return $id;
	}

	return isset( WC_Order::$store[ $id ] ) ? WC_Order::$store[ $id ] : false;
}

class WC_Cart_Fee {
	public $key = '';
	public $name = '';
	public $amount = 0.0;
	public $taxable = false;
	public $tax_status = 'taxable';
	public $tax_class = '';
	public $meta_data = array();
	public $order_id = 0;

	public function __construct( $name = '', $amount = 0.0, $taxable = false, $tax_status = 'taxable' ) {
		$this->name       = $name;
		$this->amount     = (float) $amount;
		$this->taxable    = (bool) $taxable;
		$this->tax_status = $tax_status;
	}

	public function get_name() {
		return $this->name;
	}

	public function set_name( $name ) {
		$this->name = $name;
	}

	public function set_amount( $amount ) {
		$this->amount = (float) $amount;
	}

	public function get_amount() {
		return $this->amount;
	}

	public function set_tax_status( $status ) {
		$this->tax_status = $status;
	}

	public function get_tax_status() {
		return $this->tax_status;
	}

	public function set_tax_class( $class ) {
		$this->tax_class = $class;
	}

	public function get_tax_class() {
		return $this->tax_class;
	}

	public function get_order_id() {
		return $this->order_id;
	}

	public function set_order_id( $order_id ) {
		$this->order_id = (int) $order_id;
	}

	public function add_meta_data( $key, $value, $unique = false ) {
		if ( $unique && isset( $this->meta_data[ $key ] ) ) {
			return;
		}

		$this->meta_data[ $key ] = $value;
	}

	public function update_meta_data( $key, $value ) {
		$this->meta_data[ $key ] = $value;
	}

	public function get_meta( $key, $single = true ) {
		return isset( $this->meta_data[ $key ] ) ? $this->meta_data[ $key ] : '';
	}

	public function get_meta_data( $key, $single = true ) {
		return $this->get_meta( $key, $single );
	}

	public function save() {
		return true;
	}

	public function get_data() {
		return array(
			'key'          => $this->key,
			'name'         => $this->name,
			'amount'       => $this->amount,
			'taxable'      => $this->taxable,
			'tax_status'   => $this->tax_status,
			'tax_class'    => $this->tax_class,
			'total'        => $this->amount,
			'qty'          => 1,
			'meta_data'    => $this->meta_data,
		);
	}

	public function get_values() {
		return (array) $this->get_data();
	}
}

class WC_Cart {
	public $fees = array();
	public $coupons = array();
	public $items = array();
	public $goods_total = 0.0;

	/**
	 * The total the last totals run published. Between runs this is what the
	 * rest of the request sees; a recalculation replaces it.
	 *
	 * @var float
	 */
	public $published_total = 0.0;

	/** Items added between sync rounds, for assertions. */
	public $fee_events = array();

	public $fee_seq = 0;

	/**
	 * Real WooCommerce behaviour: every cart mutation ends with a totals
	 * recalculation, and a recalculation starts by clearing fee lines that were
	 * not persisted with the cart. Fees added mid-request are therefore wiped on
	 * the next recalculation unless the plugin re-adds them itself.
	 */
	public $recalculating = false;

	public function calculate_totals() {
		$this->recalculating = true;

		try {
			// Real WooCommerce keeps the cart's own fee lines (shipping, third
			// party fees — they are persisted with the cart) and recalculates the
			// totals from the full contents. Fee lines a plugin adds transiently
			// during a request — the way the old plugin added its redemption —
			// are not persisted, so they are dropped here at the start of the run:
			// that is the bug being fixed. The plugin's new design re-adds its
			// lines inside the cycle, by the woocommerce_cart_total filter, so
			// they are part of the published total from the first get_total().
			$this->fees = $this->persisted_fees();

			$this->recalculate();

			do_action( 'woocommerce_after_calculate_totals', $this );
		} finally {
			$this->recalculating = false;
		}
	}

	/**
	 * The cart's fee lines that are persisted with the cart and survive a
	 * recalculation: every line that is not one of the plugin's own transient
	 * redemption lines.
	 *
	 * @return array<string,WCCartFee>
	 */
	protected function persisted_fees() {
		$persistent = array();

		foreach ( $this->fees as $key => $fee ) {
			if ( GCC\Cart::FEE_META === $fee->get_meta( '_gcc_fee' ) ) {
				continue;
			}

			$persistent[ $key ] = $fee;
		}

		return $persistent;
	}

	/**
	 * Work the total out from the cart's current lines, running it through the
	 * woocommerce_cart_total filter the way WooCommerce does when it publishes
	 * the total for the rest of the request.
	 *
	 * @return float
	 */
	public function recalculate() {
		$this->published_total = $this->get_total( 'edit' );

		return $this->published_total;
	}

	public function add_fee( $name, $amount, $taxable = false, $tax_status = 'taxable' ) {
		$fee = new WC_Cart_Fee( $name, (float) $amount, $taxable, $tax_status );

		// The real cart keys fees by the fee item's id, so a clear-then-add cycle
		// produces a distinct key rather than overwriting the removed line.
		$key = 'fee_' . ( $this->fee_seq++ );

		$fee->key = $key;

		$this->fees[ $key ] = $fee;
		$this->fee_events[] = array( 'add', $key, $name, $amount );

		// Real WooCommerce does NOT recalculate when a plugin adds a fee during
		// the recalculation cycle (WC_Cart_Fees::add_fee() bails out while the
		// totals are being calculated), and a fee added OUTSIDE a recalculation
		// is wiped by the next one — exactly as it is on a real store. Nothing
		// survives to the next totals run unless the plugin re-adds it inside
		// the cycle itself. Outside a cycle the published total is refreshed so
		// a plain get_total() the caller makes right away sees the new line,
		// the way WooCommerce's own cached total would.
		if ( ! $this->recalculating ) {
			$this->published_total += (float) $amount;
		}

		return true;
	}

	/**
	 * Drop a fee line, republishing the total outside a cycle the way a plain
	 * get_total() would after the line is gone.
	 *
	 * @param string $key Fee line key.
	 */
	public function remove_fee( $key ) {
		if ( isset( $this->fees[ $key ] ) ) {
			$amount = $this->fees[ $key ]->amount;

			$this->fee_events[] = array( 'remove', $key, $amount );
			unset( $this->fees[ $key ] );

			if ( ! $this->recalculating ) {
				$this->published_total += $amount;
			}
		}
	}

	public function get_fees() {
		return $this->fees;
	}

	public function get_fee_total() {
		$total = 0.0;

		foreach ( $this->fees as $fee ) {
			$total += $fee->amount;
		}

		return $total;
	}

	public function apply_coupon( $code ) {
		$coupon = WC_Coupon::find( $code );

		if ( ! $coupon ) {
			return false;
		}

		$this->coupons[ $code ] = $coupon;

		return true;
	}

	public function remove_coupon( $code ) {
		unset( $this->coupons[ $code ] );
	}

	public function get_coupons() {
		return $this->coupons;
	}

	public function get_total( $context = 'view' ) {
		$total = $this->goods_total + $this->get_fee_total();

		if ( $this->recalculating ) {
			// Only during a recalculation, exactly like WooCommerce: the
			// woocommerce_cart_total filter is what the plugin uses to work its
			// redemption into the total, and a stray get_total() call must not
			// run it.
			$total = apply_filters( 'woocommerce_cart_total', $total );
		}

		return $total;
	}

	/**
	 * The total the last totals run published. Between runs this is what the
	 * rest of the request sees: templates, order creation and gateways all read
	 * the published total, not a freshly recalculated one.
	 *
	 * @return float
	 */
	public function get_total_published() {
		return (float) $this->published_total;
	}

	public function empty_cart() {
		$this->fees            = array();
		$this->coupons         = array();
		$this->goods_total     = 0.0;
		$this->published_total = 0.0;
	}
}

class WC_Payment_Gateway {
	public $id = '';
	public $method_title = '';
	public $method_description = '';
	public $title = '';
	public $description = '';
	public $enabled = 'yes';
	public $has_fields = false;
	public $supports = array();
	public $form_fields = array();
	public $settings = array();
	public $order = null;

	public function init_form_fields() {}

	public function init_settings() {
		$this->settings = get_option( 'woocommerce_' . $this->id . '_settings', array() );
	}

	public function is_available() {
		return 'yes' === $this->enabled;
	}

	public function get_return_url( $order = null ) {
		return 'https://example.com/checkout/order-pay/' . ( $order ? $order->get_id() : 0 );
	}

	public function process_admin_options() {
		return true;
	}
}

/**
 * Stand-in for WooCommerce's gateway registry. Mirrors the parts the plugin
 * uses: registration, is_available() filtering and instance lookup by id.
 */
class WC_Payment_Gateways {
	private static $instance = null;

	public $payment_gateways = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Rebuild the registry from the woocommerce_payment_gateways filter, as
	 * WooCommerce does on init.
	 */
	public function rebuild() {
		$this->payment_gateways = array();

		$classes = apply_filters( 'woocommerce_payment_gateways', array() );

		foreach ( (array) $classes as $class ) {
			if ( is_string( $class ) && class_exists( $class ) ) {
				$gateway = new $class();

				if ( $gateway instanceof WC_Payment_Gateway && '' !== $gateway->id ) {
					$this->payment_gateways[ $gateway->id ] = $gateway;
				}
			}
		}
	}

	public function available_gateways() {
		$available = array();

		foreach ( $this->payment_gateways as $id => $gateway ) {
			if ( $gateway->is_available() ) {
				$available[ $id ] = $gateway;
			}
		}

		$available = apply_filters( 'woocommerce_available_payment_gateways', $available );

		return $available;
	}

	public function gateway_id( $id ) {
		return isset( $this->payment_gateways[ $id ] ) ? $this->payment_gateways[ $id ] : null;
	}
}

class GCC_Fake_WC {
	public $cart = null;
	public $session = null;
	public $gateways = null;

	public function __construct() {
		$this->session = new WC_Session();
	}

	public function payment_gateways() {
		if ( null === $this->gateways ) {
			$this->gateways = WC_Payment_Gateways::instance();
		}

		return $this->gateways;
	}
}

function WC() {
	static $wc = null;

	if ( null === $wc ) {
		$wc = new GCC_Fake_WC();
	}

	return $wc;
}

class WooCommerce {}

define( 'WC_VERSION', '8.0.0' );

$GLOBALS['gcc_mails'] = array();

// ---------------------------------------------------------------------------
// Load the real plugin.
// ---------------------------------------------------------------------------

require_once __DIR__ . '/giftcard-credit.php';

// The plugin bootstraps on plugins_loaded; fire it so the Plugin instance and
// all hooks are registered, then run the WooCommerce boot hooks the plugin
// listens for.
do_action( 'plugins_loaded' );
do_action( 'woocommerce_init' );

use GCC\Cart;
use GCC\Card;
use GCC\Credit;
use GCC\Wallet;
use GCC\Ledger;
use GCC\Settings;
use GCC\Install;
use GCC\Plugin;
use GCC\Gateways\Gateway;

/**
 * Reset every piece of simulation state between tests.
 */
function gcc_reset() {
GCC_Fake_Action::$actions = array();
GCC_Fake_Action::$filters = array();

$GLOBALS['gcc_options']      = array();
$GLOBALS['gcc_posts']        = array();
$GLOBALS['gcc_current_user'] = 0;
$GLOBALS['gcc_users']        = array();
$GLOBALS['gcc_json']         = null;
$GLOBALS['gcc_mails']        = array();

WC_Order::$store   = array();
WC_Order::$next_id = 1000;
WC_Coupon::$store  = array();
WC_Coupon::$next_id = 100;
WC_Product::$store  = array();
WC_Product::$next_id = 500;

Wallet::clear();
Settings::flush();

// The plugin's per-request guards are static; a fresh simulation must not
// carry them over (loaded_codes would swallow a URL ?code= applied earlier).
$loaded = new ReflectionProperty( 'GCC\\Cart', 'loaded_codes' );
$loaded->setAccessible( true );
$loaded->setValue( null, array() );

$GLOBALS['wpdb'] = new GCC_Fake_WPDB();

// Recreate the plugin tables in the fresh database.
$GLOBALS['wpdb']->tables[ Install::cards_table() ]  = array();
$GLOBALS['wpdb']->tables[ Install::ledger_table() ] = array();
$GLOBALS['wpdb']->tables[ Install::credit_table() ] = array();

WC()->cart    = new WC_Cart();
WC()->session = new WC_Session();
WC()->gateways = null;

Settings::update( Settings::defaults() );

// Re-register the plugin hooks cleared above, then rebuild the gateway
// registry the way WooCommerce does when the payment gateways load.
GCC\Plugin::instance()->init();

do_action( 'woocommerce_init' );

WC()->payment_gateways()->rebuild();
}

/**
 * Build a card row directly.
 */
function gcc_make_card( $amount, $args = array() ) {
return Card::create(
array_merge(
array(
'initial_amount' => $amount,
'balance'        => $amount,
),
$args
)
);
}

/**
 * Simulate a shopper applying a card and the cart recalculating.
 */
function gcc_apply_and_sync( $code ) {
	$result = Wallet::apply_code( $code );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	gcc_recalc();

	return true;
}

/**
 * Run the WooCommerce totals cycle after a redemption change.
 *
 * Real WooCommerce recalculates the cart on every request: the run clears any
 * fee lines that were not persisted with the cart, then fires
 * woocommerce_after_calculate_totals, which is where the plugin reads its
 * state. The fee lines themselves are added by the plugin inside the
 * woocommerce_cart_total filter, as the totals are published.
 */
function gcc_recalc() {
	WC()->cart->calculate_totals();
}

/**
 * The plugin's redemption fee currently on the cart, or null.
 */
function gcc_cart_fee() {
	foreach ( WC()->cart->get_fees() as $fee ) {
		if ( GCC\Cart::FEE_META === $fee->get_meta( '_gcc_fee' ) ) {
			return $fee;
		}
	}

	return null;
}

/**
 * The plugin's redemption fee lines currently on the cart.
 */
function gcc_cart_fees() {
	$fees = array();

	foreach ( WC()->cart->get_fees() as $fee ) {
		if ( GCC\Cart::FEE_META === $fee->get_meta( '_gcc_fee' ) ) {
			$fees[] = $fee;
		}
	}

	return $fees;
}

/**
 * The plugin's redemption fee currently on an order, or null.
 */
function gcc_order_fee( $order ) {
	foreach ( $order->get_items( 'fee' ) as $fee ) {
		if ( Cart::FEE_META === $fee->get_meta( '_gcc_fee' ) ) {
			return $fee;
		}
	}

	return null;
}

/**
 * Build an order that mirrors the cart, as checkout would, then capture the
 * redemption through the plugin's own hook.
 */
function gcc_order_from_cart( $user_id = 0 ) {
	$order = new WC_Order( array( 'user_id' => $user_id ) );

	foreach ( WC()->cart->get_fees() as $fee ) {
		$item = new WC_Order_Item_Fee( 'fee', $fee->get_name() );
		$item->set_amount( $fee->amount );
		$item->set_tax_status( $fee->tax_status );

		foreach ( $fee->meta_data as $key => $value ) {
			$item->add_meta_data( $key, $value );
		}

		$order->add_item( $item );
	}

	$order->set_total( WC()->cart->get_total( 'edit' ) );
	$order->save();

	// The plugin's own capture hook, as the real checkout fires it.
	GCC\Cart::capture_redemption( $order->get_id(), array(), $order );

	return $order;
}
// ---------------------------------------------------------------------------
// Tests.
// ---------------------------------------------------------------------------

gcc_test( 'Plugin loads and reports version 1.10.10', function () {
	ok( class_exists( 'GCC\Cart' ), 'Cart class autoloads' );
	ok( class_exists( 'GCC\Gateways\Gateway' ), 'Gateway class autoloads' );
	is_same( '1.10.10', GCC_VERSION, 'GCC_VERSION is 1.10.10' );
} );

gcc_test( 'A gift card product issues a card when the order completes', function () {
	gcc_reset();

	// Keep the email path out of the way; this test is about issuance.
	Settings::update( array( 'send_email_to_buyer' => 'no' ) );

	$product = new WC_Product(
		array(
			'price'     => 25.0,
			'meta_data' => array(
				'_gcc_is_gift_card' => 'yes',
				'_gcc_card_type'    => 'digital',
			),
		)
	);

	ok( GCC\Orders::is_gift_card_product( $product ), 'product flagged as a gift card' );
	is_same( 'digital', GCC\Orders::product_card_type( $product ), 'card type reads from product meta' );

	$order = new WC_Order( array( 'user_id' => 42 ) );
	$order->update_meta_data( '_billing_first_name', 'Ada' );

	$item = new WC_Order_Item_Product( $product->get_id(), 2 );
	$item->set_product( $product );
	$item->add_meta_data( '_gcc_recipient_email', 'friend@example.com' );
	$item->add_meta_data( '_gcc_recipient_name', 'Grace' );
	$item->add_meta_data( '_gcc_message', 'Enjoy!' );
	$order->add_item( $item );
	$order->save();

	GCC\Orders::issue_for_order( $order->get_id() );

	$issued = json_decode( (string) $order->get_meta( '_gcc_cards_issued' ), true );
	ok( is_array( $issued ) && count( $issued ) === 2, 'one card issued per unit quantity' );

	$cards = $GLOBALS['wpdb']->tables[ Install::cards_table() ];

	ok( count( $cards ) === 2, 'two card rows exist' );

	foreach ( $cards as $row ) {
		is_money( 25.0, (float) $row->balance, 'card carries the product price' );
		is_money( 25.0, (float) $row->initial_amount, 'initial amount matches price' );
		is_same( 42, (int) $row->user_id, 'card belongs to the buyer' );
		is_same( $order->get_id(), (int) $row->purchase_order_id, 'purchase order recorded' );
		is_same( 'friend@example.com', $row->recipient_email, 'recipient email carried over' );
		is_same( 'Grace', $row->recipient_name, 'recipient name carried over' );
		is_same( 'Enjoy!', $row->message, 'gift message carried over' );
	}

	// Issuing twice must not double-issue.
	GCC\Orders::issue_for_order( $order->get_id() );

	ok( count( $GLOBALS['wpdb']->tables[ Install::cards_table() ] ) === 2, 'a second completion does not issue more cards' );
} );

gcc_test( 'A non-gift-card product issues nothing', function () {
	gcc_reset();

	Settings::update( array( 'send_email_to_buyer' => 'no' ) );

	$product = new WC_Product( array( 'price' => 10.0 ) );
	ok( ! GCC\Orders::is_gift_card_product( $product ), 'plain product is not a gift card' );

	$order = new WC_Order( array( 'user_id' => 7 ) );
	$item  = new WC_Order_Item_Product( $product->get_id(), 1 );
	$item->set_product( $product );
	$order->add_item( $item );
	$order->save();

	GCC\Orders::issue_for_order( $order->get_id() );

	ok( '' === (string) $order->get_meta( '_gcc_cards_issued' ), 'no cards issued meta on a plain order' );
	ok( 0 === count( $GLOBALS['wpdb']->tables[ Install::cards_table() ] ), 'no card rows created' );
} );

gcc_test( 'Admin save persists the gift card product flags', function () {
	gcc_reset();

	$product = new WC_Product( array( 'price' => 50.0 ) );

	$_POST['gcc_is_gift_card'] = 'yes';
	$_POST['gcc_card_type']    = 'physical';

	GCC\Orders::save_product_fields( $product );

	is_same( 'yes', $product->get_meta( '_gcc_is_gift_card' ), 'gift card flag persisted' );
	is_same( 'physical', $product->get_meta( '_gcc_card_type' ), 'card type persisted' );
	ok( GCC\Orders::is_gift_card_product( $product ), 'product now reads as a gift card' );

	// An unknown type falls back to digital.
	$_POST['gcc_is_gift_card'] = 'yes';
	$_POST['gcc_card_type']    = 'not-a-real-type';
	GCC\Orders::save_product_fields( $product );
	is_same( 'digital', $product->get_meta( '_gcc_card_type' ), 'unknown type falls back to digital' );

	unset( $_POST['gcc_is_gift_card'], $_POST['gcc_card_type'] );
} );

gcc_test( 'Confirmation balance is hooked into the order confirmation', function () {
	GCC\Cart::init();

	// The hooks must exist so the thank-you page and emails actually render it.
	$email_hooks = GCC_Fake_Action::$actions['woocommerce_email_order_meta'];
	$order_hooks = GCC_Fake_Action::$actions['woocommerce_order_details_after_order_table'];

	$found_email = false;
	$found_order = false;

	foreach ( (array) $email_hooks as $callbacks ) {
		foreach ( (array) $callbacks as $callback ) {
			if ( is_array( $callback ) && 'confirmation_balance' === $callback[1] ) {
				$found_email = true;
			}
		}
	}

	foreach ( (array) $order_hooks as $callbacks ) {
		foreach ( (array) $callbacks as $callback ) {
			if ( is_array( $callback ) && 'confirmation_balance' === $callback[1] ) {
				$found_order = true;
			}
		}
	}

	ok( $found_email, 'email hook registered' );
	ok( $found_order, 'order details hook registered' );
} );

gcc_test( 'Applying a card adds one negative fee line, never a coupon', function () {
	gcc_reset();

	$card = gcc_make_card( 50.0 );

	WC()->cart->goods_total = 100.0;

	$result = gcc_apply_and_sync( $card->code );

	ok( ! is_wp_error( $result ), 'card applies cleanly' );
	ok( count( WC()->cart->get_coupons() ) === 0, 'no coupon lands on the cart' );

	$fees = gcc_cart_fees();

	is_same( 1, count( $fees ), 'one redemption line is on the cart' );

	$fee = $fees[0];

	is_money( -50.0, $fee->amount, 'the line carries the whole card amount as a negative' );
	is_money( 50.0, (float) $fee->get_meta( '_gcc_amount' ), 'the line meta records the amount' );
	is_same( 'card', $fee->get_meta( '_gcc_kind' ), 'the line is marked as a gift card' );
	is_same( Cart::card_label(), $fee->get_name(), 'the line is labelled "Gift card"' );

	is_money( 50.0, WC()->cart->get_total( 'edit' ), 'cart total is goods minus redemption' );
} );

gcc_test( 'The fee covers shipping and other fees, capped at the cart total', function () {
	gcc_reset();

	$card = gcc_make_card( 200.0 );

	WC()->cart->goods_total = 80.0;

	WC()->cart->add_fee( 'Shipping', 10.0 );
	WC()->cart->add_fee( 'Gift wrap', 5.0 );

	gcc_apply_and_sync( $card->code );

	$fee = gcc_cart_fee();

	ok( null !== $fee, 'fee present' );

	// 80 + 10 + 5 = 95 is the cart total; the card (200) is capped at it.
	is_money( -95.0, $fee->amount, 'fee is capped at the full cart total including shipping' );
	is_money( 0.0, WC()->cart->get_total( 'edit' ), 'cart total floors at zero' );
} );

gcc_test( 'A full-coverage card survives repeated recalculations', function () {
	gcc_reset();

	$card = gcc_make_card( 60.0 );

	WC()->cart->goods_total = 60.0;

	gcc_apply_and_sync( $card->code );

	// The redemption travels inside the woocommerce_cart_total filter: every
	// totals run re-adds the lines the run wipes, so repeated syncs and
	// recalculations must neither duplicate nor drop them.
	Cart::sync();
	Cart::sync();
	gcc_recalc();
	gcc_recalc();

	$fees = gcc_cart_fees();

	is_same( 1, count( $fees ), 'the redemption line survives repeated syncs' );
	is_same( 'card', $fees[0]->get_meta( '_gcc_kind' ), 'the surviving line is the gift card line' );
	is_money( -60.0, $fees[0]->amount, 'the line amount is stable' );
	is_money( 0.0, WC()->cart->get_total( 'edit' ), 'total stays at zero' );

	$gcc_fees = 0;

	foreach ( WC()->cart->get_fees() as $f ) {
		if ( Cart::FEE_META === $f->get_meta( '_gcc_fee' ) ) {
			$gcc_fees++;
		}
	}

	is_same( 1, $gcc_fees, 'only one redemption fee line exists' );

	// The order must carry the same discount the cart shows.
	$order = gcc_order_from_cart();

	is_money( 0.0, (float) $order->get_total(), 'the order total is zero' );

	$fee = gcc_order_fee( $order );

	ok( null !== $fee, 'the order carries the redemption line' );
	is_money( -60.0, $fee->get_amount(), 'the order line carries the whole amount' );
	is_same( 'card', $fee->get_meta( '_gcc_kind' ), 'the order line is marked as a gift card' );
} );

gcc_test( 'Store credit and cards sit as separate lines, credit first', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 7;
	$GLOBALS['gcc_users'][7]     = (object) array( 'user_email' => 'shopper@example.com' );

	Credit::set_balance( 7, 30.0 );

	$card = gcc_make_card( 40.0 );

	WC()->cart->goods_total = 100.0;

	gcc_apply_and_sync( $card->code );

	$fees = gcc_cart_fees();

	is_same( 2, count( $fees ), 'credit and card sit as two separate lines' );
	is_same( 'credit', $fees[0]->get_meta( '_gcc_kind' ), 'the store credit line comes first' );
	is_money( -30.0, $fees[0]->amount, 'the store credit line carries 30' );
	is_same( Cart::credit_label(), $fees[0]->get_name(), 'the store credit line is labelled' );
	is_same( 'card', $fees[1]->get_meta( '_gcc_kind' ), 'the gift card line comes second' );
	is_money( -40.0, $fees[1]->amount, 'the gift card line carries 40' );
	is_same( Cart::card_label(), $fees[1]->get_name(), 'the gift card line is labelled' );
	is_money( -70.0, (float) $fees[0]->amount + (float) $fees[1]->amount, 'the two lines together carry credit (30) + card (40)' );
	is_money( 30.0, WC()->cart->get_total( 'edit' ), 'remaining total is 30' );
} );

gcc_test( 'Removing a card removes the fee', function () {
	gcc_reset();

	$card = gcc_make_card( 25.0 );

	WC()->cart->goods_total = 100.0;

	gcc_apply_and_sync( $card->code );

	ok( null !== gcc_cart_fee(), 'fee applied' );

	Wallet::remove_code( $card->code );
	Cart::sync();

	ok( null === gcc_cart_fee(), 'fee removed with the card' );
	is_money( 100.0, WC()->cart->get_total( 'edit' ), 'cart total restored' );
} );

gcc_test( 'Credit-only redemption works without any card', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 8;
	$GLOBALS['gcc_users'][8]     = (object) array( 'user_email' => 'credit@example.com' );

	Credit::set_balance( 8, 45.0 );

	WC()->cart->goods_total = 100.0;

	Wallet::restore_session();
	Cart::sync();

	$fee = gcc_cart_fee();

	ok( null !== $fee, 'credit-only fee present' );
	is_money( -45.0, $fee->amount, 'fee carries the whole credit balance' );
	is_money( 55.0, WC()->cart->get_total( 'edit' ), 'remaining total is 55' );
} );

gcc_test( 'Credit-only order settles through the gateway end to end', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 60;
	$GLOBALS['gcc_users'][60]    = (object) array( 'user_email' => 'credit-only-checkout@example.com' );

	// A shopper with store credit and no gift cards at all: the whole order is
	// covered by credit, so the gateway must settle it and drain the balance.
	Credit::set_balance( 60, 40.0 );

	WC()->cart->goods_total = 40.0;

	Wallet::restore_session();
	Cart::sync();

	$fee = gcc_cart_fee();

	ok( null !== $fee, 'credit-only fee present' );
	is_money( 0.0, WC()->cart->get_total( 'edit' ), 'cart total is zero' );

	$order = gcc_order_from_cart( 60 );

	is_money( 40.0, (float) $order->get_meta( '_gcc_credit_amount' ), 'order records the credit amount' );
	is_money( 0.0, (float) $order->get_meta( '_gcc_card_amount' ), 'no card amount recorded' );
	is_money( 0.0, $order->get_total(), 'order total is zero' );

	$gateway = new Gateway();
	$result  = $gateway->process_payment( $order->get_id() );

	is_same( 'success', $result['result'], 'gateway settles the credit-only order' );
	is_money( 0.0, Credit::get_balance( 60 ), 'credit balance drained' );
} );

gcc_test( 'Credit-only order is refundable back to the balance', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 61;
	$GLOBALS['gcc_users'][61]    = (object) array( 'user_email' => 'credit-refund@example.com' );

	Credit::set_balance( 61, 25.0 );

	WC()->cart->goods_total = 25.0;

	Wallet::restore_session();
	Cart::sync();

	$order = gcc_order_from_cart( 61 );

	$gateway = new Gateway();
	$gateway->process_payment( $order->get_id() );

	is_money( 0.0, Credit::get_balance( 61 ), 'credit spent' );

	// Cancelling the order must put the credit back, or the shopper loses it.
	Cart::maybe_handle_status( $order->get_id(), 'processing', 'cancelled', $order );

	is_money( 25.0, Credit::get_balance( 61 ), 'credit restored on cancel' );
} );

gcc_test( 'Confirmation shows the remaining balance on each applied card', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 62;
	$GLOBALS['gcc_users'][62]    = (object) array( 'user_email' => 'confirm@example.com' );

	// A £100 card on a £60 order: £60 is spent and £40 stays on the card, so
	// the confirmation must show £40.00 remaining.
	$card = gcc_make_card( 100.0, array( 'user_id' => 62 ) );

	WC()->cart->goods_total = 60.0;

	gcc_apply_and_sync( $card->code );

	$order = gcc_order_from_cart( 62 );

	$gateway = new Gateway();
	$gateway->process_payment( $order->get_id() );

	ob_start();
	Cart::confirmation_balance( $order );
	$html = ob_get_clean();

	ok( false !== strpos( $html, 'Gift card balances' ), 'confirmation section present' );
	ok( false !== strpos( $html, $card->code ), 'card code shown' );
	ok( false !== strpos( $html, '£40.00 remaining' ), 'card shows its remaining balance' );
} );

gcc_test( 'Confirmation renders nothing for orders without a card redemption', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 63;
	$GLOBALS['gcc_users'][63]    = (object) array( 'user_email' => 'nocard@example.com' );

	Credit::set_balance( 63, 10.0 );

	WC()->cart->goods_total = 50.0;

	Wallet::restore_session();
	Cart::sync();

	$order = gcc_order_from_cart( 63 );

	$gateway = new Gateway();
	$gateway->process_payment( $order->get_id() );

	ob_start();
	Cart::confirmation_balance( $order );
	$html = ob_get_clean();

	is_same( '', $html, 'credit-only order shows no card balance section' );
} );

gcc_test( 'Order capture records the fee amounts as order meta', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 9;
	$GLOBALS['gcc_users'][9]     = (object) array( 'user_email' => 'capture@example.com' );

	Credit::set_balance( 9, 20.0 );

	$card = gcc_make_card( 30.0 );

	WC()->cart->goods_total = 120.0;

	gcc_apply_and_sync( $card->code );

	$order = gcc_order_from_cart( 9 );

	is_money( 30.0, (float) $order->get_meta( '_gcc_card_amount' ), 'order records card amount' );
	is_money( 20.0, (float) $order->get_meta( '_gcc_credit_amount' ), 'order records credit amount' );
	is_money( 50.0, (float) $order->get_meta( Cart::FEE_ORDER_META ), 'order records the fee total' );

	$meta = $order->get_meta( '_gcc_redemption', true );

	ok( is_array( $meta ), 'redemption meta recorded' );
	is_money( 20.0, $meta['credit'], 'redemption meta credit' );
} );

gcc_test( 'Gateway settles a partially used card and keeps the remainder on it', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 10;
	$GLOBALS['gcc_users'][10]    = (object) array( 'user_email' => 'settle@example.com' );

	$card = gcc_make_card( 50.0, array( 'user_id' => 10 ) );

	WC()->cart->goods_total = 3.80;

	gcc_apply_and_sync( $card->code );

	$order = gcc_order_from_cart( 10 );

	$gateway = new Gateway();
	$result  = $gateway->process_payment( $order->get_id() );

	is_same( 'success', $result['result'], 'gateway settles the order' );

	$fresh = Card::get( $card->id );

	is_money( 46.20, $fresh->balance, 'only the spent share left the card' );
	is_same( 'active', $fresh->status, 'card stays active with remaining balance' );

	is_money( 0.0, Credit::get_balance( 10 ), 'unspent balance is not moved to store credit' );
	is_money( 3.80, (float) $order->get_meta( '_gcc_card_amount' ), 'order records only the spent amount' );
	is_money( 0.0, (float) $order->get_meta( '_gcc_leftover' ), 'no leftover is banked' );

	// The shopper can use the card again: the reported bug was the card being
	// marked fully used after a single small purchase.
	ok( $fresh->is_redeemable(), 'card is still redeemable' );
	is_same( '', $fresh->get_unusable_reason(), 'no unusable reason on the card' );
} );

gcc_test( 'Gateway settles a partially used order and keeps the remainder', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 14;
	$GLOBALS['gcc_users'][14]    = (object) array( 'user_email' => 'settle-full@example.com' );

	$card = gcc_make_card( 100.0, array( 'user_id' => 14 ) );

	WC()->cart->goods_total = 60.0;

	gcc_apply_and_sync( $card->code );

	$order = gcc_order_from_cart( 14 );

	$gateway = new Gateway();
	$result  = $gateway->process_payment( $order->get_id() );

	is_same( 'success', $result['result'], 'gateway settles the order' );

	$fresh = Card::get( $card->id );

	is_money( 40.0, $fresh->balance, 'only the order share left the card' );
	is_same( 'active', $fresh->status, 'card stays active with remaining balance' );
	is_money( 60.0, (float) $order->get_meta( '_gcc_card_amount' ), 'order records the spent amount' );
} );

gcc_test( 'A second settlement of the same order does not drain the card again', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 15;
	$GLOBALS['gcc_users'][15]    = (object) array( 'user_email' => 'settle-twice@example.com' );

	$card = gcc_make_card( 50.0, array( 'user_id' => 15 ) );

	WC()->cart->goods_total = 3.80;

	gcc_apply_and_sync( $card->code );

	$order = gcc_order_from_cart( 15 );

	$gateway = new Gateway();
	$result  = $gateway->process_payment( $order->get_id() );

	is_same( 'success', $result['result'], 'gateway settles the order' );

	$fresh = Card::get( $card->id );
	is_money( 46.20, $fresh->balance, 'first settlement leaves £46.20' );

	// The block checkout (and a double submit) can run process_payment() more than
	// once for the same order. The second run must not take from the card again —
	// otherwise the £46.20 remainder is destroyed and the card reads as fully used.
	$result2 = $gateway->process_payment( $order->get_id() );

	$fresh = Card::get( $card->id );
	is_money( 46.20, $fresh->balance, 'second settlement does not drain the card further' );
	is_same( 'active', $fresh->status, 'card stays active after a repeated settlement' );
	ok( $fresh->is_redeemable(), 'card is still redeemable after a repeated settlement' );
} );

gcc_test( 'Gateway rejects an amount above the recorded fee', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 11;
	$GLOBALS['gcc_users'][11]    = (object) array( 'user_email' => 'reject@example.com' );

	$card = gcc_make_card( 20.0 );

	WC()->cart->goods_total = 100.0;

	gcc_apply_and_sync( $card->code );

	$order = gcc_order_from_cart( 11 );

	// Tamper: claim far more was redeemed than the fee carries.
	$order->update_meta_data( '_gcc_card_amount', 500.0 );
	$order->update_meta_data( Cart::FEE_ORDER_META, 20.0 );
	$order->save();

	$gateway = new Gateway();
	$result  = $gateway->process_payment( $order->get_id() );

	is_same( 'failure', $result['result'], 'gateway rejects the inflated amount' );
} );
gcc_test( 'Every gateway failure result uses the WooCommerce failure contract', function () {
	gcc_reset();

	// WooCommerce only treats 'success' as a completed payment. A failure must come
	// back as result 'failure' with a singular 'message' (the key the Store API
	// legacy bridge reads) — returning 'fail' made block checkout report a 500 and
	// classic checkout fall back to the generic "There was an error processing your
	// order" string, which is the shopper-reported symptom.
	$gateway = new Gateway();

	// 1. Order not found.
	$result = $gateway->process_payment( 999999 );
	is_same( 'failure', $result['result'], 'missing order returns failure' );
	ok( ! empty( $result['message'] ), 'missing order carries a shopper-visible message' );
	is_same( $result['message'], $result['messages'][0], 'missing order message keys agree' );

	// 2. No card or credit recorded on the order: build the order manually so no
	// redemption fee is captured on it.
	gcc_reset();
	$order = new WC_Order( array( 'user_id' => 0 ) );
	$order->set_total( 10.0 );
	$order->save();
	WC_Order::$store[ $order->get_id() ] = $order;
	$result = $gateway->process_payment( $order->get_id() );
	is_same( 'failure', $result['result'], 'order with no redemption returns failure' );
	ok( false !== strpos( $result['message'], 'No gift card' ), 'no-redemption message is specific' );

	// 3. Charged amount above the recorded fee (tampered meta).
	gcc_reset();
	$GLOBALS['gcc_current_user'] = 90;
	$GLOBALS['gcc_users'][90]    = (object) array( 'user_email' => 'contract@example.com' );
	$card = gcc_make_card( 20.0, array( 'user_id' => 90 ) );
	WC()->cart->goods_total = 5.0;
	gcc_apply_and_sync( $card->code );
	$order = gcc_order_from_cart( 90 );
	WC_Order::$store[ $order->get_id() ] = $order;
	$order->update_meta_data( '_gcc_card_amount', 500.0 );
	$order->save();
	$result = $gateway->process_payment( $order->get_id() );
	is_same( 'failure', $result['result'], 'inflated amount returns failure' );
	ok( false !== strpos( $result['message'], 'exceeds' ), 'inflated-amount message is specific' );

	// No failure path may ever return the legacy 'fail' value.
	foreach ( array( 999998, 999997 ) as $bogus_id ) {
		$r = $gateway->process_payment( $bogus_id );
		is_same( 'failure', $r['result'], 'bogus order id returns failure, not fail' );
	}
} );

gcc_test( 'Refund restores card and credit', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 12;
	$GLOBALS['gcc_users'][12]    = (object) array( 'user_email' => 'refund@example.com' );

	$card = gcc_make_card( 100.0, array( 'user_id' => 12 ) );

	WC()->cart->goods_total = 60.0;

	gcc_apply_and_sync( $card->code );

	$order = gcc_order_from_cart( 12 );

	$gateway = new Gateway();
	$gateway->process_payment( $order->get_id() );

	is_money( 40.0, Card::get( $card->id )->balance, 'unspent balance stays on the card' );

	Cart::maybe_handle_status( $order->get_id(), 'processing', 'cancelled', $order );

	$fresh = Card::get( $card->id );

	is_money( 100.0, $fresh->balance, 'spent share restored to the card' );
	is_same( 'active', $fresh->status, 'card active' );
	is_money( 0.0, Credit::get_balance( 12 ), 'no store credit involved' );
} );

gcc_test( 'Ledger records issue, redeem and a manual credit grant', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 13;
	$GLOBALS['gcc_users'][13]    = (object) array( 'user_email' => 'ledger@example.com' );

	$card = gcc_make_card( 100.0, array( 'user_id' => 13 ) );

	Ledger::add(
		array(
			'card_id'       => $card->id,
			'user_id'       => 13,
			'type'          => 'issued',
			'amount'        => 100.0,
			'balance_after' => 100.0,
			'reference'     => $card->code,
		)
	);

	WC()->cart->goods_total = 60.0;

	gcc_apply_and_sync( $card->code );

	$order = gcc_order_from_cart( 13 );

	$gateway = new Gateway();
	$gateway->process_payment( $order->get_id() );

	$entries = Ledger::query( array( 'card_id' => $card->id, 'per_page' => -1 ) );
	$types   = wp_list_pluck( $entries, 'type' );

	ok( in_array( 'issued', $types, true ), 'ledger has the issue entry' );
	ok( in_array( 'redeemed', $types, true ), 'ledger has the redemption entry' );

	// Settling an order no longer banks anything as store credit; the explicit
	// move-to-credit path (admin grant or the shopper's own move) does.
	Credit::add( 13, 5.0, array( 'type' => 'credit_granted', 'notes' => 'Admin grant' ) );

	$user_entries = Ledger::query( array( 'user_id' => 13, 'per_page' => -1 ) );
	$user_types   = wp_list_pluck( $user_entries, 'type' );

	ok( in_array( 'credit_granted', $user_types, true ), 'ledger records the credit grant' );
} );

gcc_test( 'Legacy gcc_ coupons are discovered and cleaned up', function () {
	gcc_reset();

	$GLOBALS['wpdb']->tables[ $GLOBALS['wpdb']->posts ] = array();

	$GLOBALS['wpdb']->tables[ $GLOBALS['wpdb']->posts ][] = (object) array(
		'ID'        => 501,
		'post_type' => 'shop_coupon',
		'post_name' => 'gcc_ABCD1234',
	);

	$GLOBALS['wpdb']->tables[ $GLOBALS['wpdb']->posts ][] = (object) array(
		'ID'        => 502,
		'post_type' => 'shop_coupon',
		'post_name' => 'gcc_credit',
	);

	$GLOBALS['wpdb']->tables[ $GLOBALS['wpdb']->posts ][] = (object) array(
		'ID'        => 503,
		'post_type' => 'shop_coupon',
		'post_name' => 'real-coupon',
	);

	$ids = Install::legacy_coupon_ids();

	ok( in_array( 501, $ids, true ), 'legacy card coupon discovered' );
	ok( in_array( 502, $ids, true ), 'legacy credit coupon discovered' );
	ok( ! in_array( 503, $ids, true ), 'unrelated coupons are not touched' );

	Cart::cleanup_legacy_coupons();

	ok( true, 'cleanup runs without error' );
} );

gcc_test( 'URL redemption (?code=) applies the card through the wallet', function () {
	gcc_reset();

	$card = gcc_make_card( 35.0 );

	WC()->cart->goods_total = 100.0;

	$applied = Cart::load_code_from_request( $card->code );

	ok( true === $applied, 'URL code applies' );

	$fee = gcc_cart_fee();

	ok( null !== $fee, 'fee present after URL redemption' );
	is_money( -35.0, $fee->amount, 'fee carries the card' );
} );

gcc_test( 'URL redemption (?code=) refuses when the card cannot land a fee', function () {
	gcc_reset();

	$card = gcc_make_card( 50.0 );

	// An empty cart has nothing to redeem against, so the sync adds no fee.
	WC()->cart->goods_total = 0.0;

	$result = Cart::load_code_from_request( $card->code );

	ok( is_wp_error( $result ), 'URL redemption reports an error when nothing is applied' );
	ok( null === gcc_cart_fee(), 'no redemption fee is left on the cart' );
	ok( ! Wallet::is_applied( $card ), 'the card is dropped from the wallet, not silently kept' );
} );

gcc_test( 'AJAX redeem reports success only when the fee is on the cart', function () {
	gcc_reset();

	$card = gcc_make_card( 15.0 );

	WC()->cart->goods_total = 100.0;

	$_REQUEST['code'] = $card->code;

	try {
		Cart::ajax_redeem();
		ok( false, 'ajax_redeem should send a JSON response' );
	} catch ( GCC_Json_Response_Exception $e ) {
		ok( true === $e->data['success'], 'ajax redeem reports success' );
	}

	ok( null !== gcc_cart_fee(), 'fee on cart after AJAX redeem' );

	unset( $_REQUEST['code'] );
} );

gcc_test( 'Store credit cap is honoured in the fee', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 14;
	$GLOBALS['gcc_users'][14]    = (object) array( 'user_email' => 'cap@example.com' );

	Credit::set_balance( 14, 100.0 );

	Settings::update(
		array(
			'credit_max_per_order' => 25.0,
			'credit_min_redeem'    => 0,
		)
	);

	WC()->cart->goods_total = 100.0;

	Cart::sync();

	$fee = gcc_cart_fee();

	ok( null !== $fee, 'fee present' );
	is_money( -25.0, $fee->amount, 'credit capped at credit_max_per_order' );
} );

gcc_test( 'min_order_total blocks redemption below the minimum', function () {
	gcc_reset();

	Settings::update( array( 'min_order_total' => 50.0 ) );

	$card = gcc_make_card( 10.0 );

	WC()->cart->goods_total = 20.0;

	$result = Wallet::apply_code( $card->code );

	ok( is_wp_error( $result ), 'card refused below the minimum' );
	is_same( 'gcc_min_total', $result->get_error_code(), 'refusal reason is the minimum' );

	WC()->cart->goods_total = 80.0;

	$result = Wallet::apply_code( $card->code );

	ok( ! is_wp_error( $result ), 'card accepted above the minimum' );
} );

gcc_test( 'Card validation refuses wrong owner, expired and drained cards', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 15;
	$GLOBALS['gcc_users'][15]    = (object) array( 'user_email' => 'owner@example.com' );

	$other = gcc_make_card( 10.0, array( 'user_id' => 99, 'code' => 'OWNER99' ) );

	$result = Wallet::apply_code( $other->code );

	ok( is_wp_error( $result ), "another account's card is refused" );

	$expired = gcc_make_card( 10.0, array( 'expires_at' => '2000-01-01 00:00:00', 'code' => 'EXPIRED01' ) );

	$result = Wallet::apply_code( $expired->code );

	ok( is_wp_error( $result ), 'expired card is refused' );

	$drained = gcc_make_card( 10.0, array( 'code' => 'DRAINED01' ) );
	$drained->save( array( 'balance' => 0.0 ) );

	$result = Wallet::apply_code( $drained->code );

	ok( is_wp_error( $result ), 'drained card is refused' );
} );

gcc_test( 'Move to credit drains the card into the balance', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 16;
	$GLOBALS['gcc_users'][16]    = (object) array( 'user_email' => 'move@example.com' );

	$card = gcc_make_card( 50.0, array( 'user_id' => 16 ) );

	$moved = Credit::transfer_from_card( $card, 50.0 );

	is_money( 50.0, $moved, 'full balance moved' );
	is_money( 50.0, Credit::get_balance( 16 ), 'credit balance grew' );

	$fresh = Card::get( $card->id );

	is_money( 0.0, $fresh->balance, 'card drained' );
} );

gcc_test( 'Checkout shows the balance due after the gift card is deducted', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 26;
	$GLOBALS['gcc_users'][26]    = (object) array( 'user_email' => 'due@example.com' );

	$card = gcc_make_card( 50.0, array( 'user_id' => 26 ) );

	WC()->cart->goods_total = 53.80;

	gcc_apply_and_sync( $card->code );

	is_money( 50.0, Cart::card_use(), 'card applied in full' );
	is_money( 3.80, Cart::balance_due(), 'balance due is the remaining amount' );

	ob_start();
	Cart::balance_due_notice();
	$html = ob_get_clean();

	ok( false !== strpos( $html, 'gcc-checkout-due' ), 'notice is rendered' );
	ok( false !== strpos( $html, '£50.00' ), 'notice shows the applied amount' );
	ok( false !== strpos( $html, '£3.80' ), 'notice shows the balance due' );
	ok( false !== strpos( $html, 'Balance due' ), 'notice labels the balance due' );
} );

gcc_test( 'Checkout survives fee items third-party code turns into plain objects', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 28;
	$GLOBALS['gcc_users'][28]    = (object) array( 'user_email' => 'plain@example.com' );

	$card = gcc_make_card( 50.0, array( 'user_id' => 28 ) );

	WC()->cart->goods_total = 53.80;

	gcc_apply_and_sync( $card->code );

	// Simulate a plugin that swaps cart fee items for plain objects with no
	// get_meta() method: identifying the fee must degrade gracefully, not fatal.
	foreach ( WC()->cart->fees as $key => $fee ) {
		$plain                       = new stdClass();
		$plain->amount               = $fee->amount;
		$plain->meta_data            = array( '_gcc_fee' => GCC\Cart::FEE_META );
		WC()->cart->fees[ $key ]   = $plain;
	}

	is_money( 3.80, Cart::balance_due(), 'balance due still computed with a plain-object fee' );

	ob_start();
	Cart::balance_due_notice();
	$html = ob_get_clean();

	ok( false !== strpos( $html, '£3.80' ), 'notice still renders with a plain-object fee' );
} );

gcc_test( 'Checkout balance due is zero when the card covers the order', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 27;
	$GLOBALS['gcc_users'][27]    = (object) array( 'user_email' => 'covered@example.com' );

	$card = gcc_make_card( 50.0, array( 'user_id' => 27 ) );

	WC()->cart->goods_total = 3.80;

	gcc_apply_and_sync( $card->code );

	is_money( 0.0, Cart::balance_due(), 'nothing left due' );

	ob_start();
	Cart::balance_due_notice();
	$html = ob_get_clean();

	ok( false !== strpos( $html, '£0.00' ), 'notice shows the zero balance due' );
} );

gcc_test( 'No balance-due notice without a redemption on the cart', function () {
	gcc_reset();

	WC()->cart->goods_total = 42.0;
	gcc_recalc();

	ob_start();
	Cart::balance_due_notice();
	$html = ob_get_clean();

	ok( '' === trim( $html ), 'nothing rendered when no card is applied' );
} );

gcc_test( 'A part-used card stays redeemable on a later visit', function () {
	gcc_reset();

	$GLOBALS['gcc_current_user'] = 71;
	$GLOBALS['gcc_users'][71]    = (object) array( 'user_email' => 'reuse@example.com' );

	$card = gcc_make_card( 50.0, array( 'user_id' => 71 ) );
	$code = $card->code;

	// First purchase: a £3.80 order paid with the £50 card.
	WC()->cart->goods_total = 3.80;
	gcc_apply_and_sync( $code );

	$order = gcc_order_from_cart( 71 );
	$gateway = new Gateway();
	$gateway->process_payment( $order->get_id() );

	$fresh = Card::get( $card->id );
	is_money( 46.20, $fresh->balance, 'first order leaves £46.20 on the card' );
	ok( $fresh->is_redeemable(), 'card is still redeemable right after the first order' );

	// Second visit: the shopper is back with a fresh cart and a new order. The
	// reported bug was that the card still read as "fully used" here. The cart is
	// emptied by hand and the wallet cleared — but not the database — so the card's
	// balance survives between the two visits, the way a real return visit does.
	WC()->cart->empty_cart();
	WC()->cart->goods_total = 12.0;
	Wallet::clear();
	WC()->session->set( 'gcc_applied', array() );

	$reapplied = Wallet::apply_code( $code );

	ok( true === $reapplied, 'the part-used card applies again on a later visit' );

	// Let the totals cycle run so the fee reflects the new £12 cart.
	gcc_recalc();

	is_money( 12.0, Cart::card_use(), 'the second order takes the full £12 from the card' );

	$order2 = gcc_order_from_cart( 71 );
	$gateway->process_payment( $order2->get_id() );

	$final = Card::find_by_code( $code );

	ok( null !== $final, 'the card is still findable after the second order' );
	is_money( 34.20, $final->balance, 'second order leaves £34.20 on the card' );
	is_same( 'active', $final->status, 'card stays active after the second order' );
	ok( $final->is_redeemable(), 'card is still redeemable after the second order' );
} );

gcc_test( 'A stale wallet amount never drains the card on an order without the fee', function () {
	gcc_reset();

	// The reported bug: a part-used card read as "fully used". The card's spent
	// share is taken from self::$card_use / self::$credit_use — statics left over
	// from the last cart sync. When the order that actually gets paid carries no
	// redemption fee line (WooCommerce dropped it, or it was assembled outside the
	// cart sync), the old capture fallback charged that stale amount, which can be
	// the card's whole balance from an earlier, larger cart, draining it to zero.
	$card = gcc_make_card( 50.0 );

	// A sync against a large cart leaves self::$card_use at the full £50.
	WC()->cart->goods_total = 50.0;
	Wallet::apply_code( $card->code );
	Cart::sync();

	// The order that is actually paid carries no redemption fee line and is only
	// worth £2.00 (e.g. the shopper reduced the cart, or the fee line was lost).
	$order = new WC_Order( array( 'user_id' => 0 ) );
	$order->set_total( 2.0 );
	$order->save();

	Cart::capture_redemption( $order->get_id(), array(), $order );

	// The capture must be clamped to what the order can absorb, never the stale £50.
	is_money( 2.0, (float) $order->get_meta( '_gcc_card_amount' ), 'capture is clamped to the order total, not the stale wallet amount' );

	$gateway = new Gateway();
	$gateway->process_payment( $order->get_id() );

	$fresh = Card::get( $card->id );

	is_money( 48.0, $fresh->balance, 'the card keeps its remainder instead of being drained' );
	is_same( 'active', $fresh->status, 'the card is not flipped to redeemed' );
	ok( $fresh->is_redeemable(), 'the card is still redeemable after the order' );
	is_same( '', $fresh->get_unusable_reason(), 'the card never reads as fully used' );
} );

gcc_test( 'Checkout logs and rethrows when capture_redemption fails', function () {
	gcc_reset();

	$card = gcc_make_card( 50.0 );
	WC()->cart->goods_total = 2.0;
	WC()->cart->add_fee( 'Shipping', 1.80 );
	Wallet::apply_code( $card->code );
	Cart::sync();

	$order = gcc_order_from_cart();
	$order->set_total( 3.8 );
	$order->save();

	// Register the order so wc_get_order() inside capture_redemption returns our
	// throw-on-get_items() order, forcing the capture to fail mid-loop.
	WC_Order::$store[ $order->get_id() ] = $order;
	$order->throw_on_get_items = true;

	$logger = gcc_test_reset_logger();
	$threw  = false;

	try {
		Cart::capture_redemption( $order->get_id(), array(), $order );
	} catch ( Throwable $e ) {
		$threw = true;
	}

	// The store reported "error processing your order" with no log capturing it. The
	// wrapper must log the failure and rethrow so the stack trace is recorded.
	ok( $threw, 'capture_redemption rethrows the exception' );
	is_same( 1, count( $logger->entries ), 'the failure was logged to wc_get_logger' );
	$entry = $logger->entries[0];
	is_same( 'gcc-gift-card', $entry['args']['source'], 'log entry uses the gcc-gift-card source' );
	ok( false !== strpos( $entry['message'], 'capture_redemption failed' ), 'log message names capture_redemption' );
	ok( isset( $entry['args']['context']['trace'] ), 'log entry carries a stack trace' );
} );

gcc_test( 'Checkout logs and converts the exception to a failure result when process_payment fails', function () {
	gcc_reset();

	$card = gcc_make_card( 50.0 );
	WC()->cart->goods_total = 2.0;
	WC()->cart->add_fee( 'Shipping', 1.80 );
	Wallet::apply_code( $card->code );
	Cart::sync();

	$order = gcc_order_from_cart();
	$order->set_total( 3.8 );
	$order->save();
	Cart::capture_redemption( $order->get_id(), array(), $order );

	// Force settle() to throw by making the order's card lookup fail. We register a
	// throw-on-get_items order so the gateway's payment path hits a Throwable.
	$order->throw_on_get_items = true;
	WC_Order::$store[ $order->get_id() ] = $order;

	$gateway = new Gateway();
	$logger  = gcc_test_reset_logger();
	$result  = $gateway->process_payment( $order->get_id() );

	// The exception must be logged with a stack trace, then converted into a
	// WooCommerce 'failure' result with a shopper-visible message — not rethrown.
	// A rethrown error reaches neither frontend as JSON: classic checkout shows only
	// the generic "There was an error processing your order" fallback, and block
	// checkout surfaces a 500. The reported bug was exactly this generic message.
	is_same( 'failure', $result['result'], 'process_payment returns a failure result' );
	ok( ! empty( $result['message'] ), 'the failure result carries a shopper-visible message' );
	ok( ! empty( $result['messages'][0] ), 'the failure result keeps a messages list' );
	is_same( $result['message'], $result['messages'][0], 'message and messages[0] agree' );
	is_same( 1, count( $logger->entries ), 'the payment failure was logged to wc_get_logger' );
	$entry = $logger->entries[0];
	is_same( 'gcc-gift-card', $entry['args']['source'], 'log entry uses the gcc-gift-card source' );
	ok( false !== strpos( $entry['message'], 'process_payment failed' ), 'log message names process_payment' );
	ok( isset( $entry['args']['context']['trace'] ), 'log entry carries a stack trace' );
} );

gcc_test( 'Diagnostic logging can be switched off from the plugin settings', function () {
	gcc_reset();

	$card = gcc_make_card( 50.0 );
	WC()->cart->goods_total = 2.0;
	WC()->cart->add_fee( 'Shipping', 1.80 );
	Wallet::apply_code( $card->code );
	Cart::sync();

	$order = gcc_order_from_cart();
	$order->set_total( 3.8 );
	$order->save();

	WC_Order::$store[ $order->get_id() ] = $order;
	$order->throw_on_get_items = true;

	// Turn the diagnostic log off.
	Settings::update( array( 'debug_log' => 'no' ) );
	$logger = gcc_test_reset_logger();

	$threw = false;

	try {
		Cart::capture_redemption( $order->get_id(), array(), $order );
	} catch ( Throwable $e ) {
		$threw = true;
	}

	// The failure still surfaces, but nothing is written while the log is off.
	ok( $threw, 'capture_redemption still rethrows with the log disabled' );
	is_same( 0, count( $logger->entries ), 'nothing is logged while the debug log is off' );

	// Turn it back on and confirm the failure is captured again.
	Settings::update( array( 'debug_log' => 'yes' ) );
	$logger = gcc_test_reset_logger();

	$threw = false;

	try {
		Cart::capture_redemption( $order->get_id(), array(), $order );
	} catch ( Throwable $e ) {
		$threw = true;
	}

	ok( $threw, 'capture_redemption rethrows with the log enabled' );
	is_same( 1, count( $logger->entries ), 'the failure is logged again once enabled' );
} );

gcc_test( 'Settings screen registers the diagnostics section and debug log field', function () {
	gcc_reset();

	$GLOBALS['gcc_settings_sections'] = array();
	$GLOBALS['gcc_settings_fields']   = array();

	\GCC\Admin\Settings_Screen::register();

	ok( isset( $GLOBALS['gcc_settings_sections']['gcc-settings']['gcc_debug'] ), 'the Diagnostics section is registered' );
	ok( isset( $GLOBALS['gcc_settings_fields']['gcc-settings']['gcc_debug']['gcc_debug_log'] ), 'the debug log field is registered' );
} );

// ---------------------------------------------------------------------------
// Runner.
// ---------------------------------------------------------------------------

echo "Gift Card & Store Credit — verify_all.php\n";
echo str_repeat( '=', 60 ) . "\n\n";

foreach ( $GLOBALS['gcc_tests'] as $index => $test ) {
	$name = $test[0];
	$fn   = $test[1];

	echo 'Test ' . ( $index + 1 ) . ': ' . $name . "\n";

	try {
		$fn();
	} catch ( Throwable $e ) {
		$GLOBALS['gcc_failed']++;
		$GLOBALS['gcc_failures'][] = $name . ' threw: ' . $e->getMessage();
		echo "  ERROR: " . $e->getMessage() . "\n";
	}
}

echo "\n" . str_repeat( '=', 60 ) . "\n";
printf( "Passed: %d  Failed: %d\n", $GLOBALS['gcc_passed'], $GLOBALS['gcc_failed'] );

if ( $GLOBALS['gcc_failed'] > 0 ) {
	echo "\nFailures:\n";

	foreach ( $GLOBALS['gcc_failures'] as $failure ) {
		echo "  - {$failure}\n";
	}

	exit( 1 );
}

echo "All verification tests passed.\n";
exit( 0 );
