<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Reading, checking and saving the extra addresses on orders and customers.
 *
 * Address N (2 for the first extra address) is saved under prefix + N, as order
 * meta through the WC_Order API (so it works with both order storage types) and as
 * user meta. Older prefixes are read when the current one has nothing, so a store
 * that changes the setting, or moves over from another plugin, keeps its data.
 * Nothing here ever deletes data it did not write in the same call.
 */
class H6EER_Addresses {

	/**
	 * The meta keys address N may be stored under, current one first.
	 *
	 * @return string[]
	 */
	public static function keys_for( int $n, ?array $opts = null ): array {
		$opts = $opts ?? H6EER_Settings::get_options();
		$keys = [ $opts['key_prefix'] . $n ];
		foreach ( (array) $opts['legacy_prefixes'] as $old ) {
			$keys[] = $old . $n;
		}
		return array_values( array_unique( $keys ) );
	}

	public static function key( int $n, ?array $opts = null ): string {
		$opts = $opts ?? H6EER_Settings::get_options();
		return $opts['key_prefix'] . $n;
	}

	/**
	 * Every meta key in use for the configured positions (for search).
	 *
	 * @return string[]
	 */
	public static function all_keys( ?array $opts = null ): array {
		$out = [];
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$out = array_merge( $out, self::keys_for( $n, $opts ) );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The order's extra addresses, by position. Positions with nothing are left out.
	 *
	 * @param WC_Order $order
	 * @return array<int,string>
	 */
	public static function for_order( $order, ?array $opts = null ): array {
		$out = [];
		// A refund carries no addresses of its own: use its order's.
		if ( $order instanceof WC_Order_Refund ) {
			$parent = wc_get_order( $order->get_parent_id() );
			return $parent instanceof WC_Order ? self::for_order( $parent, $opts ) : $out;
		}
		if ( ! $order instanceof WC_Order ) { return $out; }
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			foreach ( self::keys_for( $n, $opts ) as $key ) {
				if ( ! $order->meta_exists( $key ) ) { continue; }
				$value = trim( (string) $order->get_meta( $key, true ) );
				// The first key that exists decides, even when it is empty: a removed address stays removed.
				if ( '' !== $value ) { $out[ $n ] = $value; }
				break;
			}
		}
		return $out;
	}

	/**
	 * The addresses saved on a customer's account, by position.
	 *
	 * @return array<int,string>
	 */
	public static function for_user( int $user_id, ?array $opts = null ): array {
		$out = [];
		if ( $user_id <= 0 ) { return $out; }
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			foreach ( self::keys_for( $n, $opts ) as $key ) {
				if ( ! metadata_exists( 'user', $user_id, $key ) ) { continue; }
				$value = trim( (string) get_user_meta( $user_id, $key, true ) );
				if ( '' !== $value ) { $out[ $n ] = $value; }
				break;
			}
		}
		return $out;
	}

	/**
	 * Save addresses on an order (does not call save(); the caller does).
	 *
	 * @param WC_Order          $order
	 * @param array<int,string> $addresses Clean addresses by position; positions missing are cleared.
	 */
	public static function set_on_order( $order, array $addresses, ?array $opts = null ): void {
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$key   = self::key( $n, $opts );
			$value = isset( $addresses[ $n ] ) ? (string) $addresses[ $n ] : '';
			if ( '' === $value ) {
				// Clear it only when something would otherwise show; an empty value stops older names being read.
				if ( $order->meta_exists( $key ) || self::older_value_exists( $order, $n, $opts ) ) {
					$order->update_meta_data( $key, '' );
				}
				continue;
			}
			$order->update_meta_data( $key, $value );
		}
	}

	private static function older_value_exists( $order, int $n, ?array $opts ): bool {
		foreach ( array_slice( self::keys_for( $n, $opts ), 1 ) as $key ) {
			if ( '' !== trim( (string) $order->get_meta( $key, true ) ) ) { return true; }
		}
		return false;
	}

	/**
	 * Save addresses on a customer's account.
	 *
	 * @param array<int,string> $addresses Clean addresses by position; positions missing are cleared.
	 */
	public static function set_on_user( int $user_id, array $addresses, ?array $opts = null ): void {
		if ( $user_id <= 0 ) { return; }
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$key   = self::key( $n, $opts );
			$value = isset( $addresses[ $n ] ) ? (string) $addresses[ $n ] : '';
			if ( '' === $value ) {
				$older = false;
				foreach ( array_slice( self::keys_for( $n, $opts ), 1 ) as $old ) {
					if ( '' !== trim( (string) get_user_meta( $user_id, $old, true ) ) ) { $older = true; }
				}
				if ( metadata_exists( 'user', $user_id, $key ) || $older ) {
					update_user_meta( $user_id, $key, '' );
				}
				continue;
			}
			update_user_meta( $user_id, $key, $value );
		}
	}

	/**
	 * Check one typed address.
	 *
	 * @param string $raw   What was typed.
	 * @param string $error Set to a plain-English problem when it is refused.
	 * @return string The clean address, or '' when empty or refused.
	 */
	public static function clean_one( $raw, string &$error = '' ): string {
		$error = '';
		$raw   = is_scalar( $raw ) ? (string) $raw : '';
		$value = trim( $raw );
		if ( '' === $value ) { return ''; }

		// One address per box: commas, semicolons, line breaks or any control character
		// could add extra recipients or mail headers, so they are refused, not cleaned up.
		if ( preg_match( '/[,;\r\n\t\x00-\x1F\x7F<>"]/', $value ) || preg_match( '/\s/', $value ) ) {
			$error = __( 'This is not a single email address. Put one address in each box.', 'h6-extra-email-recipients-for-woocommerce' );
			return '';
		}

		$clean = sanitize_email( $value );
		$valid = '' !== $clean && is_email( $clean ) && strtolower( $clean ) === strtolower( $value );
		$valid = (bool) apply_filters( 'h6eer_address_valid', $valid, $value, $clean );
		if ( ! $valid ) {
			$error = __( 'This is not a valid email address.', 'h6-extra-email-recipients-for-woocommerce' );
			return '';
		}
		return $clean;
	}

	/**
	 * Check a set of typed addresses: refuse anything that is not an address, and drop
	 * one that repeats the main address or an earlier box.
	 *
	 * @param array<int,mixed> $raw     Typed values by position.
	 * @param string           $main    The main (billing) address, which needs no copy.
	 * @param string[]         $errors  Refused values, as messages.
	 * @param string[]         $dropped Repeated values that were left out, as messages.
	 * @return array<int,string> Clean addresses by position, only configured positions.
	 */
	public static function clean_set( array $raw, string $main, array &$errors = [], array &$dropped = [], ?array $opts = null ): array {
		$out  = [];
		$seen = '' !== trim( $main ) ? [ strtolower( trim( $main ) ) ] : [];
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			if ( ! array_key_exists( $n, $raw ) ) { continue; }
			$error = '';
			$clean = self::clean_one( $raw[ $n ], $error );
			if ( '' !== $error ) {
				// The field's name, not what was typed, so a refused value is never shown back.
				$errors[] = sprintf(
					/* translators: 1: field label, 2: what is wrong. */
					__( '%1$s: %2$s', 'h6-extra-email-recipients-for-woocommerce' ),
					H6EER_Settings::label( $n, $opts ),
					$error
				);
				continue;
			}
			if ( '' === $clean ) { continue; }
			if ( in_array( strtolower( $clean ), $seen, true ) ) {
				$dropped[] = sprintf(
					/* translators: %s: field label. */
					__( '%s repeats an address that is already given, so it was not added twice.', 'h6-extra-email-recipients-for-woocommerce' ),
					H6EER_Settings::label( $n, $opts )
				);
				continue;
			}
			$seen[]    = strtolower( $clean );
			$out[ $n ] = $clean;
		}
		return $out;
	}

	/**
	 * Split a recipient string into addresses, keeping order and dropping repeats.
	 *
	 * @return string[]
	 */
	public static function split( $recipients ): array {
		$list = is_array( $recipients ) ? $recipients : preg_split( '/[,;]/', (string) $recipients );
		$out  = [];
		$seen = [];
		foreach ( $list as $address ) {
			$address = trim( (string) $address );
			if ( '' === $address || isset( $seen[ strtolower( $address ) ] ) ) { continue; }
			$seen[ strtolower( $address ) ] = true;
			$out[] = $address;
		}
		return $out;
	}

	/**
	 * Add addresses to a recipient string, without repeats, keeping what was there first.
	 */
	public static function merge( $recipients, array $extra ): string {
		return implode( ', ', self::split( array_merge( self::split( $recipients ), array_map( 'strval', $extra ) ) ) );
	}

	/** Plain text for a set of addresses in an order note. */
	public static function describe( array $addresses ): string {
		$addresses = array_values( array_filter( array_map( 'strval', $addresses ) ) );
		return $addresses ? implode( ', ', $addresses ) : __( 'none', 'h6-extra-email-recipients-for-woocommerce' );
	}
}
