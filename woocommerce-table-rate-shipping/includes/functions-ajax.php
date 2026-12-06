<?php
/**
 * Ajax Functions collection.
 *
 * @package WooCommerce_Table_Rate_Shipping
 */

use WooCommerce\Shipping\Table_Rate\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Delete rate via ajax function
 */
add_action( 'wp_ajax_woocommerce_table_rate_delete', 'woocommerce_table_rate_delete' );

/**
 * Delete table rate.
 *
 * @return void
 */
function woocommerce_table_rate_delete() {
	check_ajax_referer( 'delete-rate', 'security' );

	// The nonce proves intent, not permission. Fail the same way `check_ajax_referer()`
	// does above: the caller in assets/js/table-rate-rows.js removes the rows from its
	// success callback without inspecting the body, so a 200 response would hide the
	// rows while leaving them in the database.
	// phpcs:ignore WordPress.WP.Capabilities.Unknown --- this is a WooCommerce capability.
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( -1, 403 );
	}

	if ( ! empty( $_POST['rate_id'] ) ) {
		$rate_ids = is_array( $_POST['rate_id'] ) ? array_map( 'intval', wp_unslash( $_POST['rate_id'] ) ) : array( intval( $_POST['rate_id'] ) );

		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $rate_ids ), '%d' ) );

		$rows_deleted = $wpdb->query(
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Repeated arguments.
			$wpdb->prepare( "DELETE FROM {$wpdb->prefix}woocommerce_shipping_table_rates WHERE rate_id IN ({$placeholders})", ...$rate_ids )
		// phpcs:enable
		);

		// Only invalidate when rows were actually removed; deleting an unsaved row
		// (rate_id 0) matches nothing. Deleting bypasses WooCommerce's save paths,
		// which normally clear cached rates, so it must be done explicitly.
		if ( $rows_deleted ) {
			Helpers::flush_rates_cache();
		}
	}

	die();
}
