<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * WP-CLI commands for checking who each email goes to.
 *
 *     wp h6eer recipients [--last=<n>] [--order=<id>] [--format=<table|csv|json>]
 *     wp h6eer compare <before.csv> <after.csv> [--strict-order]
 */
class H6EER_CLI {

	/**
	 * List who every email would go to for recent orders. Nothing is sent.
	 *
	 * Runs each email's recipient filter as WooCommerce does at send time, so other
	 * plugins' changes are included. Save the CSV before and after a change
	 * and compare them with `wp h6eer compare`.
	 *
	 * ## OPTIONS
	 *
	 * [--last=<n>]
	 * : How many of the latest orders.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--order=<id>]
	 * : One order instead, by id. Can be a comma separated list.
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 */
	public function recipients( $args, $assoc ) {
		$ids = isset( $assoc['order'] )
			? array_filter( array_map( 'absint', explode( ',', (string) $assoc['order'] ) ) )
			: H6EER_Tester::recent_order_ids( (int) \WP_CLI\Utils\get_flag_value( $assoc, 'last', 50 ) );
		$rows = H6EER_Tester::table( $ids );
		\WP_CLI\Utils\format_items( \WP_CLI\Utils\get_flag_value( $assoc, 'format', 'table' ), $rows, [ 'order_id', 'order_number', 'email', 'about', 'recipients' ] );
	}

	/**
	 * Compare two CSV files from `wp h6eer recipients --format=csv`.
	 *
	 * ## OPTIONS
	 *
	 * <before>
	 * : The file saved before the change.
	 *
	 * <after>
	 * : The file saved after the change.
	 *
	 * [--strict-order]
	 * : Also count the same people in a different order as a difference.
	 */
	public function compare( $args, $assoc ) {
		[ $before, $after ] = $args;
		$read = static function ( string $file ): array {
			if ( ! is_readable( $file ) ) { WP_CLI::error( "Cannot read $file" ); }
			$rows   = [];
			$handle = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading a local CSV on the command line.
			$head   = fgetcsv( $handle );
			while ( ( $line = fgetcsv( $handle ) ) !== false ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				if ( count( $line ) === count( $head ) ) { $rows[] = array_combine( $head, $line ); }
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return $rows;
		};
		$diff = H6EER_Tester::compare( $read( $before ), $read( $after ), (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'strict-order', false ) );
		if ( ! $diff ) {
			WP_CLI::success( 'Identical: every email goes to the same people.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $diff, [ 'key', 'before', 'after' ] );
		WP_CLI::error( count( $diff ) . ' differences.' );
	}
}
