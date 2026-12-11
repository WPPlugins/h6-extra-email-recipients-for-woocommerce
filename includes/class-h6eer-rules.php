<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Staff routing rules: "when the order has one of these products, or a product in
 * one of these categories, also tell these people".
 *
 * - A rule with no products and no categories always applies.
 * - A product in the rule also matches its variations; a variation in the rule
 *   matches only that variation.
 * - A variation is in its parent product's categories.
 * - A category in the rule also matches its child categories, at any depth.
 * - When there are no products to look at (an email about something else), only
 *   rules with no products and no categories apply.
 */
class H6EER_Rules {

	/**
	 * The products an email is about: from an order, a product (low stock, out of
	 * stock), or an array holding a product (backorder).
	 *
	 * @param mixed $object
	 * @return array<int,array{product_id:int,variation_id:int}>
	 */
	public static function products_in( $object ): array {
		$out = [];
		if ( $object instanceof WC_Order_Refund ) {
			$object = wc_get_order( $object->get_parent_id() );
		}
		if ( $object instanceof WC_Order ) {
			foreach ( $object->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) { continue; }
				$out[] = [ 'product_id' => (int) $item->get_product_id(), 'variation_id' => (int) $item->get_variation_id() ];
			}
			return $out;
		}
		if ( is_array( $object ) && isset( $object['product'] ) ) {
			$object = $object['product'];
		}
		if ( $object instanceof WC_Product ) {
			if ( $object->is_type( 'variation' ) ) {
				return [ [ 'product_id' => (int) $object->get_parent_id(), 'variation_id' => (int) $object->get_id() ] ];
			}
			return [ [ 'product_id' => (int) $object->get_id(), 'variation_id' => 0 ] ];
		}
		return $out;
	}

	/**
	 * The categories a product is in, with every parent category above them.
	 *
	 * @return int[]
	 */
	public static function categories_of( int $product_id ): array {
		static $cache = [];
		if ( isset( $cache[ $product_id ] ) ) { return $cache[ $product_id ]; }
		$ids = [];
		if ( $product_id > 0 ) {
			$terms = wc_get_product_term_ids( $product_id, 'product_cat' );
			foreach ( $terms as $term_id ) {
				$ids[] = (int) $term_id;
				foreach ( get_ancestors( (int) $term_id, 'product_cat', 'taxonomy' ) as $parent ) {
					$ids[] = (int) $parent;
				}
			}
		}
		$cache[ $product_id ] = array_values( array_unique( $ids ) );
		return $cache[ $product_id ];
	}

	/**
	 * Why a rule applies to these products, or null when it does not.
	 *
	 * @param array $rule     ['recipients', 'categories' => int[], 'products' => int[]].
	 * @param array $products From products_in().
	 * @return string|null A short reason.
	 */
	public static function match( array $rule, array $products ): ?string {
		$rule_products   = array_map( 'intval', (array) ( $rule['products'] ?? [] ) );
		$rule_categories = array_map( 'intval', (array) ( $rule['categories'] ?? [] ) );

		if ( ! $rule_products && ! $rule_categories ) {
			return __( 'always applies', 'h6-extra-email-recipients-for-woocommerce' );
		}

		foreach ( $products as $line ) {
			$pid = (int) $line['product_id'];
			$vid = (int) $line['variation_id'];
			if ( $rule_products && ( in_array( $pid, $rule_products, true ) || ( $vid && in_array( $vid, $rule_products, true ) ) ) ) {
				$id = in_array( $pid, $rule_products, true ) ? $pid : $vid;
				/* translators: %s: product name. */
				return sprintf( __( 'the order has %s', 'h6-extra-email-recipients-for-woocommerce' ), self::product_name( $vid ? $vid : $id ) );
			}
			if ( $rule_categories ) {
				$hit = array_intersect( self::categories_of( $pid ), $rule_categories );
				if ( $hit ) {
					$term = get_term( (int) reset( $hit ), 'product_cat' );
					return sprintf(
						/* translators: 1: product name, 2: category name. */
						__( '%1$s is in %2$s', 'h6-extra-email-recipients-for-woocommerce' ),
						self::product_name( $vid ? $vid : $pid ),
						$term && ! is_wp_error( $term ) ? $term->name : '#' . (int) reset( $hit )
					);
				}
			}
		}
		return null;
	}

	private static function product_name( int $id ): string {
		$product = wc_get_product( $id );
		return $product ? wp_strip_all_tags( $product->get_name() ) : '#' . $id;
	}

	/**
	 * The people the rules for one email add, with the reason for each rule that applies.
	 *
	 * @param array $rules  Rules for the email.
	 * @param mixed $object What the email is about.
	 * @return array<int,array{recipients:string[],reason:string,rule:int}>
	 */
	public static function apply( array $rules, $object ): array {
		$products = self::products_in( $object );
		$out      = [];
		foreach ( array_values( $rules ) as $i => $rule ) {
			if ( ! is_array( $rule ) ) { continue; }
			$reason = self::match( $rule, $products );
			if ( null === $reason ) { continue; }
			$out[] = [
				'recipients' => H6EER_Addresses::split( (string) ( $rule['recipients'] ?? '' ) ),
				'reason'     => $reason,
				'rule'       => $i + 1,
			];
		}
		return $out;
	}

	/** Plain text for what a rule matches. */
	public static function describe( array $rule ): string {
		$parts = [];
		foreach ( (array) $rule['categories'] as $term_id ) {
			$term    = get_term( (int) $term_id, 'product_cat' );
			$parts[] = $term && ! is_wp_error( $term ) ? $term->name : '#' . (int) $term_id;
		}
		foreach ( (array) $rule['products'] as $product_id ) {
			$product = wc_get_product( (int) $product_id );
			$parts[] = $product ? wp_strip_all_tags( $product->get_name() ) : '#' . (int) $product_id;
		}
		/* translators: %s: list of categories and products. */
		return $parts ? sprintf( __( 'When the order has: %s', 'h6-extra-email-recipients-for-woocommerce' ), implode( ', ', $parts ) ) : __( 'Every order', 'h6-extra-email-recipients-for-woocommerce' );
	}
}
