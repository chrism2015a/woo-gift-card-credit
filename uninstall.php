<?php
/**
 * Uninstall cleanup.
 *
 * Data is only removed when the site owner opts in, so a mistaken deactivation
 * cannot destroy gift card balances.
 *
 * @package GCC
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Allow the site owner to opt in to a real purge.
 *
 * @param bool $purge Whether to drop tables and options. Default false.
 */
$gcc_purge = apply_filters( 'gcc_purge_data_on_uninstall', false );

if ( ! $gcc_purge ) {
	return;
}

global $wpdb;

foreach ( array( 'gift_cards', 'ledger', 'store_credit' ) as $gcc_table ) {
	$name = $wpdb->prefix . 'gcc_' . $gcc_table;
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$name}" ); // phpcs:ignore WordPress.DB
}

delete_option( 'gcc_settings' );

$gcc_card_ids = $wpdb->get_col(
	"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'gcc_card'" // phpcs:ignore WordPress.DB
);

foreach ( $gcc_card_ids as $gcc_id ) {
	wp_delete_post( (int) $gcc_id, true );
}