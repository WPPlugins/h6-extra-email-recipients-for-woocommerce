<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The orders list in wp-admin: an optional "Extra recipients" column, and finding
 * orders by an extra address. Both order storage types are handled.
 */
class H6EER_Orders_List {

	const COLUMN = 'h6eer_extra_recipients';

	public static function init() {
		// Order tables (HPOS).
		add_filter( 'woocommerce_shop_order_list_table_columns', [ __CLASS__, 'add_column' ] );
		add_action( 'woocommerce_shop_order_list_table_custom_column', [ __CLASS__, 'render_hpos_column' ], 10, 2 );
		add_filter( 'woocommerce_order_table_search_query_meta_keys', [ __CLASS__, 'search_keys' ] );
		// Posts storage.
		add_filter( 'manage_edit-shop_order_columns', [ __CLASS__, 'add_column' ] );
		add_action( 'manage_shop_order_posts_custom_column', [ __CLASS__, 'render_legacy_column' ], 10, 2 );
		add_filter( 'woocommerce_shop_order_search_fields', [ __CLASS__, 'search_keys' ] );
	}

	public static function add_column( $columns ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['orders_column'] ) || ! is_array( $columns ) ) { return $columns; }
		$out = [];
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'billing_address' === $key ) {
				$out[ self::COLUMN ] = __( 'Extra recipients', 'h6-extra-email-recipients-for-woocommerce' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Extra recipients', 'h6-extra-email-recipients-for-woocommerce' );
		}
		return $out;
	}

	public static function render_hpos_column( $column, $order ) {
		if ( self::COLUMN !== $column || ! $order instanceof WC_Order ) { return; }
		self::render_cell( $order );
	}

	public static function render_legacy_column( $column, $post_id ) {
		if ( self::COLUMN !== $column ) { return; }
		$order = wc_get_order( $post_id );
		if ( $order instanceof WC_Order ) { self::render_cell( $order ); }
	}

	private static function render_cell( WC_Order $order ): void {
		$list = H6EER_Addresses::for_order( $order );
		echo $list ? esc_html( implode( ', ', $list ) ) : '<span aria-hidden="true">–</span>';
	}

	public static function search_keys( $keys ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['orders_search'] ) || ! is_array( $keys ) ) { return $keys; }
		return array_values( array_unique( array_merge( $keys, H6EER_Addresses::all_keys( $opts ) ) ) );
	}
}
