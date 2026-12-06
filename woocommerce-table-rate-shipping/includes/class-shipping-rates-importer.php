<?php
/**
 * Shipping Settings Importer class.
 *
 * @package WooCommerce_Table_Rate_Shipping
 */

namespace WooCommerce\Shipping\Table_Rate;

if ( ! class_exists( 'WP_Importer' ) ) {
	require ABSPATH . 'wp-admin/includes/class-wp-importer.php';
}

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Throwable;
use WP_Importer;

/**
 * Class for importing table rates from CSV files.
 */
class Shipping_Rates_Importer extends WP_Importer {

	/**
	 * Instance ID.
	 *
	 * @var int
	 */
	private int $instance_id;

	/**
	 * Dispatches the importer based on the current step.
	 *
	 * @return void
	 */
	public function dispatch() {
		// This importer loads outside WooCommerce's runtime guard; without WooCommerce
		// there is no shipping method to import rates for, and the cache flush would fatal.
		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_die( esc_html__( 'WooCommerce must be active to import table rates.', 'woocommerce-table-rate-shipping' ) );
		}

		// WordPress only gates registered importers behind the generic `import`
		// capability, which shop managers happen to hold because WooCommerce grants it.
		// Check the capability this data actually belongs to instead.
		// phpcs:ignore WordPress.WP.Capabilities.Unknown --- this is a WooCommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'woocommerce-table-rate-shipping' ), '', array( 'response' => 403 ) );
		}

		$step              = empty( $_GET['step'] ) ? 0 : absint( $_GET['step'] );
		$this->instance_id = isset( $_GET['instance_id'] ) ? absint( $_GET['instance_id'] ) : 0;

		if ( ! $this->instance_id ) {
			wp_die( esc_html__( 'The instance ID is required to process the import.', 'woocommerce-table-rate-shipping' ) );
		}

		// Importing with the override option deletes every rate belonging to the instance,
		// so make sure it is a table rate method before anything destructive can run.
		if ( ! $this->is_table_rate_instance( $this->instance_id ) ) {
			wp_die( esc_html__( 'The instance ID does not belong to a Table Rate shipping method.', 'woocommerce-table-rate-shipping' ) );
		}

		switch ( $step ) {
			case 0:
				$this->upload_form();
				break;
			case 1:
				check_admin_referer( 'import-upload' );
				$file = wp_import_handle_upload();

				if ( isset( $file['error'] ) ) {
					wp_die( esc_html( $file['error'] ) );
				}

				$override_table_rates = isset( $_POST['override_table_rates'] ) && 'yes' === $_POST['override_table_rates'];

				$this->import( $file['file'], $override_table_rates );
				break;
		}
	}

	/**
	 * Checks whether an instance ID belongs to an existing Table Rate shipping method.
	 *
	 * @param int $instance_id Shipping method instance ID.
	 *
	 * @return bool
	 */
	private function is_table_rate_instance( int $instance_id ): bool {
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return false;
		}

		$method = \WC_Shipping_Zones::get_shipping_method( $instance_id );

		return $method instanceof \WC_Shipping_Method && 'table_rate' === $method->id;
	}

	/**
	 * Columns that may be written by an import, mapped to their `$wpdb` format.
	 *
	 * `rate_id` is excluded so imported rows never target an existing row, and
	 * `shipping_method_id` is set from the instance being imported into, not the file.
	 *
	 * @return array<string, string>
	 */
	private function get_rate_columns(): array {
		return array(
			'rate_class'                => '%s',
			'rate_condition'            => '%s',
			'rate_min'                  => '%s',
			'rate_max'                  => '%s',
			'rate_cost'                 => '%s',
			'rate_cost_per_item'        => '%s',
			'rate_cost_per_weight_unit' => '%s',
			'rate_cost_percent'         => '%s',
			'rate_label'                => '%s',
			'rate_priority'             => '%d',
			'rate_order'                => '%d',
			'rate_abort'                => '%d',
			'rate_abort_reason'         => '%s',
		);
	}

	/**
	 * Sanitizes a single imported rate value to match the admin save path.
	 *
	 * The importer is the one write path that bypasses WooCommerce's normal admin
	 * save (`Helpers::update_shipping_rates()`), so it has to apply the same
	 * per-field treatment: cost fields become decimals, everything else textual is
	 * cleaned, and flags are cast. Cleaning the text fields is also what stops an
	 * imported label carrying markup into the admin rates table.
	 *
	 * @param string $column    Column name.
	 * @param mixed  $value     Raw value from the CSV cell.
	 * @param string $format    `$wpdb` format for the column (`%d` or `%s`).
	 * @param int    $precision Decimal precision for cost fields.
	 *
	 * @return string|int
	 */
	private function sanitize_rate_value( string $column, $value, string $format, int $precision ) {
		if ( '%d' === $format ) {
			return intval( $value );
		}

		switch ( $column ) {
			case 'rate_cost':
			case 'rate_cost_per_item':
			case 'rate_cost_per_weight_unit':
				return wc_format_decimal( (string) $value, $precision, true );
			case 'rate_cost_percent':
				return wc_format_decimal( str_replace( '%', '', (string) $value ), $precision, true );
			default:
				return wc_clean( $this->unescape_csv_value( (string) $value ) );
		}
	}

	/**
	 * Remove the single quote the exporter adds in front of formula characters.
	 *
	 * Based on WC_Product_Importer::unescape_data(), but also covers tab and carriage
	 * return, and values whose trigger follows several quotes, because the exporter
	 * escapes those as well. Exactly one quote is removed, so `''=x` imports as `'=x`.
	 *
	 * Files exported before the escaping was added import as before, with one
	 * exception: a value that itself started with a quote followed by a trigger
	 * (`'=x`) was written unescaped, so it now loses that quote and imports as `=x`.
	 * The file does not say which exporter wrote it, so the two cannot be told apart.
	 *
	 * @param string $value Raw value from the CSV cell.
	 *
	 * @return string
	 */
	private function unescape_csv_value( string $value ): string {
		if ( "'" === mb_substr( $value, 0, 1 ) && in_array( mb_substr( ltrim( $value, "'" ), 0, 1 ), Shipping_Rates_Import_Export::FORMULA_TRIGGERS, true ) ) {
			$value = mb_substr( $value, 1 );
		}

		return $value;
	}

	/**
	 * Imports shipping rates from a CSV file.
	 *
	 * @param string $file_path Path to uploaded CSV file.
	 * @param bool   $override_table_rates Whether to override existing table rates.
	 */
	private function import( string $file_path, bool $override_table_rates ) {
		global $wpdb;

		if ( ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			wp_die( esc_html__( 'Cannot read the uploaded file.', 'woocommerce-table-rate-shipping' ) );
		}

		$instance_id = $this->instance_id;

		// fgetcsv() streams the CSV row by row; WP_Filesystem has no equivalent,
		// so using it would require loading the whole file into memory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen --- CSV streaming.
		$handle = fopen( $file_path, 'r' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'Error opening the CSV file.', 'woocommerce-table-rate-shipping' ) );
		}

		$header = fgetcsv( $handle, null, ',', '"', '' );

		// Validate header is an array before processing rows.
		if ( ! is_array( $header ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose --- native stream resource opened with fopen(); WP_Filesystem cannot close it.
			fclose( $handle );
			wp_die( esc_html__( 'CSV file appears to be empty or invalid.', 'woocommerce-table-rate-shipping' ) );
		}

		$header      = array_map( 'trim', $header );
		$columns     = $this->get_rate_columns();
		$precision   = function_exists( 'wc_get_rounding_precision' ) ? wc_get_rounding_precision() : 4;
		$table_rates = array();

		while ( true ) {
			$row = fgetcsv( $handle, null, ',', '"', '' );

			if ( false === $row ) {
				break;
			}

			// Skip malformed rows.
			if ( ! is_array( $row ) ) {
				continue;
			}

			// Attempt to combine header and row into an associative array.
			// PHP 8.0+ throws ValueError on mismatch, earlier versions return false.
			try {
				$rate = array_combine( $header, $row );
			} catch ( Throwable $t ) { // Using Throwable since PHP 7 doesn't support ValueError.
				continue; // Skip rows that don't match the header length.
			}

			// Handle PHP < 8.0 failure case.
			if ( false === $rate ) {
				continue;
			}

			// Only known columns are written, so the uploaded file cannot decide what the
			// insert targets. `rate_id` is dropped with everything else not allowlisted.
			$values = array();

			foreach ( $columns as $column => $format ) {
				$value = isset( $rate[ $column ] ) ? $rate[ $column ] : '';

				$values[ $column ] = $this->sanitize_rate_value( $column, $value, $format, $precision );
			}

			// Keep the file's ordering when it doesn't carry one.
			if ( ! isset( $rate['rate_order'] ) || '' === trim( (string) $rate['rate_order'] ) ) {
				$values['rate_order'] = count( $table_rates );
			}

			$values['shipping_method_id'] = $instance_id;
			$table_rates[]                = $values;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose --- native stream resource opened with fopen(); WP_Filesystem cannot close it.
		fclose( $handle );

		if ( empty( $table_rates ) ) {
			wp_die( esc_html__( 'No valid table rates found in the CSV file.', 'woocommerce-table-rate-shipping' ) );
		}

		// Override existing table rates if requested.
		if ( $override_table_rates ) {
			$wpdb->delete(
				"{$wpdb->prefix}woocommerce_shipping_table_rates",
				array( 'shipping_method_id' => $instance_id ),
				array( '%d' )
			);
		}

		// Insert new table rates.
		$formats = array_merge( array_values( $columns ), array( '%d' ) ); // Trailing %d is shipping_method_id.

		foreach ( $table_rates as $rate ) {
			$wpdb->insert( "{$wpdb->prefix}woocommerce_shipping_table_rates", $rate, $formats );
		}

		// Importing bypasses WooCommerce's admin save paths, which are what normally
		// invalidate cached rates, so it has to be done explicitly.
		Helpers::flush_rates_cache();

		echo '<div class="notice notice-success"><p>' .
			esc_html__( 'Shipping table rates imported successfully.', 'woocommerce-table-rate-shipping' ) .
			' <a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping&instance_id=' . $instance_id ) ) . '" class="button">' .
			esc_html__( 'Go back to instance settings', 'woocommerce-table-rate-shipping' ) .
			'</a></p></div>';
	}

	/**
	 * Displays the upload form for importing CSV file.
	 *
	 * @return void
	 */
	private function upload_form() {
		?>
		<div class="woocommerce-progress-form-wrapper">
			<form class="wc-progress-form-content woocommerce-importer" enctype="multipart/form-data" method="post" action="<?php echo esc_url( add_query_arg( 'step', 1 ) ); ?>">
				<header>
					<h2><?php esc_html_e( 'Import WooCommerce shipping rates from a CSV file.', 'woocommerce-table-rate-shipping' ); ?></h2>
					<p><?php esc_html_e( 'This tool allows you to import WooCommerce Table Rates entries.', 'woocommerce-table-rate-shipping' ); ?></p>
				</header>
				<section>
					<table class="form-table woocommerce-importer-options">
						<tbody>
						<tr>
							<th scope="row">
								<label for="upload"><?php esc_html_e( 'Choose a CSV file from your computer:', 'woocommerce-table-rate-shipping' ); ?></label>
							</th>
							<td>
								<input type="file" id="upload" name="import" required accept=".csv">
								<input type="hidden" name="action" value="save">
								<br><small><?php esc_html_e( 'Maximum size:', 'woocommerce-table-rate-shipping' ); ?> <?php echo esc_html( size_format( wp_max_upload_size() ) ); ?></small>
							</td>
						</tr>
						<tr>
							<th>
								<label for="override_table_rates"><?php esc_html_e( 'Override Table Rates entries?', 'woocommerce-table-rate-shipping' ); ?></label>
							</th>
							<td>
								<input type="checkbox" id="override_table_rates" name="override_table_rates" value="yes">
								<label for="override_table_rates"><?php esc_html_e( 'Replace existing Table Rates with imported data.', 'woocommerce-table-rate-shipping' ); ?></label>
							</td>
						</tr>
						</tbody>
					</table>
				</section>
				<div class="wc-actions">
					<button type="submit" class="button button-primary button-next" value="Continue" name="save_step">
						<?php esc_html_e( 'Continue', 'woocommerce-table-rate-shipping' ); ?>
					</button>
					<?php wp_nonce_field( 'import-upload' ); ?>
				</div>
			</form>
		</div>
		<?php
	}
}
