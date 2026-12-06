<?php
/**
 * WC_Table_Rate_Shipping class file.
 *
 * @package WooCommerce_Table_Rate_Shipping
 */

namespace WooCommerce\Shipping\Table_Rate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Cache_Helper;

/**
 * Main Class.
 */
class Helpers {

	/**
	 * Get the shipping method database table name.
	 *
	 * @return string
	 */
	public static function get_db_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'woocommerce_shipping_table_rates';
	}

	/**
	 * Get raw shipping rates from the DB.
	 *
	 * Optional filter helper for integration with other plugins.
	 *
	 * @param int    $instance_id Shipping method instance ID.
	 * @param string $output      Output format.
	 *
	 * @return mixed
	 */
	public static function get_shipping_rates( int $instance_id, string $output = OBJECT ) {
		global $wpdb;

		$table_name = self::get_db_table_name();

		$rates = $wpdb->get_results(
			$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT * FROM $table_name WHERE shipping_method_id = %s ORDER BY rate_order;",
				$instance_id
			),
			$output
		);

		/**
		 * Filter the shipping rates returned from the database.
		 *
		 * @since 3.1.7
		 *
		 * @param mixed $rates The shipping rates.
		 *
		 * @return mixed
		 */
		return apply_filters( 'woocommerce_table_rate_get_shipping_rates', $rates );
	}

	/**
	 * Loop through the shipping rates and add flags to indicate if any rate's conditions conflict with another rate's conditions.
	 *
	 * @param array $shipping_rates array of shipping rates.
	 *
	 * @return array
	 */
	public static function flag_conflicting_shipping_rates( array $shipping_rates ): array {
		// Loop through each rate.
		$number_of_rates = count( $shipping_rates );
		for ( $i = 0; $i < $number_of_rates; $i++ ) {
			$rate1 = $shipping_rates[ $i ];

			// Check if min rate is bigger than max rate.
			if ( '' !== $rate1['rate_max'] && $rate1['rate_min'] > $rate1['rate_max'] ) {
				$shipping_rates[ $i ]['is_conflicting_max'] = __( 'Max condition can\'t be less than Min.', 'woocommerce-table-rate-shipping' );
				continue;
			}

			// Compare the current rate with other rates.
			for ( $j = $i + 1; $j < $number_of_rates; $j++ ) {
				$rate2 = $shipping_rates[ $j ];

				// Check if the rates not the same class and condition.
				if (
					$rate1['rate_class'] !== $rate2['rate_class'] ||
					$rate1['rate_condition'] !== $rate2['rate_condition']
				) {
					continue;
				}

				// Rate min if it's empty should represent 0.
				// Using `floatval()` to change empty string to be 0.
				$rate1['rate_min'] = floatval( $rate1['rate_min'] );
				$rate2['rate_min'] = floatval( $rate2['rate_min'] );

				// If the max is empty, it represent an infinite.
				if ( '' === $rate1['rate_max'] ) {
					$rate1['rate_max'] = PHP_FLOAT_MAX;
				}

				// If the max is empty, it represent an infinite.
				if ( '' === $rate2['rate_max'] ) {
					$rate2['rate_max'] = PHP_FLOAT_MAX;
				}

				if (
					( $rate1['rate_min'] >= $rate2['rate_min'] && $rate1['rate_min'] <= $rate2['rate_max'] ) ||
					( $rate1['rate_max'] >= $rate2['rate_min'] && $rate1['rate_max'] <= $rate2['rate_max'] ) ||
					( $rate2['rate_min'] >= $rate1['rate_min'] && $rate2['rate_min'] <= $rate1['rate_max'] ) ||
					( $rate2['rate_max'] >= $rate1['rate_min'] && $rate2['rate_max'] <= $rate1['rate_max'] )
				) {
					// translators: %d is row ID.
					$shipping_rates[ $i ]['is_conflicting_max'] = sprintf( __( 'Max value is overlapping with min value from row %d.', 'woocommerce-table-rate-shipping' ), $j + 1 );
					// translators: %d is row ID.
					$shipping_rates[ $j ]['is_conflicting_min'] = sprintf( __( 'Min value is overlapping with max value from row %d.', 'woocommerce-table-rate-shipping' ), $i + 1 );
				}
			}
		}

		return $shipping_rates;
	}

	/**
	 * Get conflicting shipping rates.
	 *
	 * @param array $flagged_shipping_rates array of flagged shipping rates.
	 *
	 * @return array
	 */
	public static function get_conflicting_shipping_rates( array $flagged_shipping_rates ): array {

		if ( empty( $flagged_shipping_rates ) ) {
			return array();
		}

		$conflicting_shipping_rates = array();

		foreach ( $flagged_shipping_rates as $rate ) {
			if ( ( isset( $rate['is_conflicting_min'] ) && $rate['is_conflicting_min'] ) || ( isset( $rate['is_conflicting_max'] ) && $rate['is_conflicting_max'] ) ) {
				$conflicting_shipping_rates[] = $rate;
			}
		}

		return $conflicting_shipping_rates;
	}

	/**
	 * Get conflicting shipping rates by instance ID.
	 *
	 * Returns an empty array when the woocommerce_table_rate_get_shipping_rates filter
	 * returns something other than an array.
	 *
	 * @param int $instance_id Shipping method instance ID.
	 *
	 * @return array
	 */
	public static function get_conflicting_shipping_rates_by_instance_id( int $instance_id ): array {
		$shipping_rates = self::get_shipping_rates( $instance_id, ARRAY_A );

		// The rows pass through a filter, so validate the shape before the typed helpers.
		if ( ! is_array( $shipping_rates ) ) {
			return array();
		}

		$flagged_shipping_rates = self::flag_conflicting_shipping_rates( $shipping_rates );

		return self::get_conflicting_shipping_rates( $flagged_shipping_rates );
	}

	/**
	 * Read one rate-row column out of $_POST.
	 *
	 * Every rate-row field is submitted as `name[<row index>]`, so a scalar means a malformed
	 * request. Returning an empty array for one keeps the row loop from indexing a string,
	 * where `$condition[0]` would silently yield `'w'` instead of `'weight'`.
	 *
	 * @param string $key $_POST key to read.
	 *
	 * @return array
	 */
	private static function get_submitted_rate_column( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing --- Authorisation is the caller's responsibility; see get_formatted_table_rate_row_values_from_postdata().
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing --- Authorisation is the caller's responsibility; see get_formatted_table_rate_row_values_from_postdata().
		return (array) wc_clean( wp_unslash( $_POST[ $key ] ) );
	}

	/**
	 * Get an array of formatted rate values from the $_POST data.
	 * Returns false if $_POST is empty.
	 *
	 * No nonce is verified here; that is the caller's responsibility. The only caller,
	 * wc_table_rate_admin_shipping_rows_process(), is reached only from process_admin_options()
	 * behind a `manage_woocommerce` check, and writes this return value to the rates table, so
	 * do not add a caller without an equivalent gate.
	 *
	 * @return array|false
	 */
	public static function get_formatted_table_rate_row_values_from_postdata() {

		// phpcs:ignore WordPress.Security.NonceVerification.Missing --- Authorisation is handled by the caller; see the docblock above.
		if ( empty( $_POST ) ) {
			return false;
		}

		$formatted_rate_values = array();

		$precision = function_exists( 'wc_get_rounding_precision' ) ? wc_get_rounding_precision() : 4;

		// Save rates.
		$rate_ids                 = array_map( 'intval', self::get_submitted_rate_column( 'rate_id' ) );
		$shipping_class           = self::get_submitted_rate_column( 'shipping_class' );
		$shipping_condition       = self::get_submitted_rate_column( 'shipping_condition' );
		$shipping_min             = self::get_submitted_rate_column( 'shipping_min' );
		$shipping_max             = self::get_submitted_rate_column( 'shipping_max' );
		$shipping_cost            = self::get_submitted_rate_column( 'shipping_cost' );
		$shipping_per_item        = self::get_submitted_rate_column( 'shipping_per_item' );
		$shipping_cost_per_weight = self::get_submitted_rate_column( 'shipping_cost_per_weight' );
		$cost_percent             = self::get_submitted_rate_column( 'shipping_cost_percent' );
		$shipping_label           = self::get_submitted_rate_column( 'shipping_label' );
		$shipping_priority        = self::get_submitted_rate_column( 'shipping_priority' );
		$shipping_abort           = self::get_submitted_rate_column( 'shipping_abort' );
		$shipping_abort_reason    = self::get_submitted_rate_column( 'shipping_abort_reason' );

		/*
		 * Walk the submitted row indexes in ascending order. Iterating the keys directly,
		 * rather than counting from zero up to the largest key, keeps the work proportional
		 * to the number of rows submitted instead of to the index values themselves.
		 */
		ksort( $rate_ids, SORT_NUMERIC );

		foreach ( $rate_ids as $i => $rate_id ) {

			$rate_class                = $shipping_class[ $i ] ?? '';
			$rate_condition            = $shipping_condition[ $i ] ?? '';
			$rate_min                  = $shipping_min[ $i ] ?? '';
			$rate_max                  = $shipping_max[ $i ] ?? '';
			$rate_cost                 = isset( $shipping_cost[ $i ] ) ? wc_format_decimal( $shipping_cost[ $i ], $precision, true ) : '';
			$rate_cost_per_item        = isset( $shipping_per_item[ $i ] ) ? wc_format_decimal( $shipping_per_item[ $i ], $precision, true ) : '';
			$rate_cost_per_weight_unit = isset( $shipping_cost_per_weight[ $i ] ) ? wc_format_decimal( $shipping_cost_per_weight[ $i ], $precision, true ) : '';
			$rate_cost_percent         = isset( $cost_percent[ $i ] ) ? wc_format_decimal( str_replace( '%', '', $cost_percent[ $i ] ), $precision, true ) : '';
			$rate_label                = $shipping_label[ $i ] ?? '';
			$rate_priority             = isset( $shipping_priority[ $i ] ) ? 1 : 0;
			$rate_abort                = isset( $shipping_abort[ $i ] ) ? 1 : 0;
			$rate_abort_reason         = $shipping_abort_reason[ $i ] ?? '';

			// Format min and max.
			switch ( $rate_condition ) {
				case 'weight':
				case 'price':
				case 'volume':
					if ( $rate_min ) {
						$rate_min = wc_format_decimal( $rate_min, $precision, true );
					}
					if ( $rate_max ) {
						$rate_max = wc_format_decimal( $rate_max, $precision, true );
					}
					break;
				case 'items':
				case 'items_in_class':
					if ( $rate_min ) {
						$rate_min = round( $rate_min );
					}
					if ( $rate_max ) {
						$rate_max = round( $rate_max );
					}
					break;
				default:
					$rate_min = '';
					$rate_max = '';
					break;
			}

			$formatted_rate_values[ $i ] = array(
				'rate_id'                   => $rate_id,
				'rate_class'                => $rate_class,
				'rate_condition'            => $rate_condition,
				'rate_min'                  => $rate_min,
				'rate_max'                  => $rate_max,
				'rate_cost'                 => $rate_cost,
				'rate_cost_per_item'        => $rate_cost_per_item,
				'rate_cost_per_weight_unit' => $rate_cost_per_weight_unit,
				'rate_cost_percent'         => $rate_cost_percent,
				'rate_label'                => $rate_label,
				'rate_priority'             => $rate_priority,
				'rate_abort'                => $rate_abort,
				'rate_abort_reason'         => $rate_abort_reason,
			);
		}

		return $formatted_rate_values;
	}

	/**
	 * Invalidate cached shipping rates after table rates change.
	 *
	 * WooCommerce keys its session rate cache by a package hash embedding the `shipping`
	 * transient version, so bumping that version discards every cached rate at once —
	 * and does so wherever transients are stored, making it object-cache safe.
	 *
	 * @return void
	 *
	 * @since 3.6.7
	 */
	public static function flush_rates_cache(): void {
		WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	/**
	 * Get the volume of a product (length × width × height).
	 *
	 * The value is expressed in the store's dimension unit cubed
	 * (e.g. cm³, in³), as configured under WooCommerce > Settings > Products.
	 *
	 * @param \WC_Product $product Product object.
	 *
	 * @return float
	 */
	public static function get_product_volume( \WC_Product $product ): float {
		return (float) $product->get_length() * (float) $product->get_width() * (float) $product->get_height();
	}
}
