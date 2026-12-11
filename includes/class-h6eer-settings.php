<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The plugin's one stored option, h6eer_options: its defaults, reading it and
 * cleaning what is saved into it. The settings screen lives in H6EER_Admin.
 */
class H6EER_Settings {

	/**
	 * Version for a CSS or JS file: the plugin version plus when the file last changed,
	 * so browsers fetch a changed file straight away instead of using an old copy.
	 */
	public static function asset_version( string $relative ): string {
		$mtime = @filemtime( H6EER_PLUGIN_DIR . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file just falls back to the plugin version.
		return $mtime ? H6EER_VERSION . '.' . $mtime : H6EER_VERSION;
	}

	const OPTION_KEY     = 'h6eer_options';
	const DEFAULT_PREFIX = '_h6eer_email_';
	const MAX_ADDRESSES  = 5;

	/** Statuses after which an order is finished, so customers cannot change it by default. */
	const FINISHED_STATUSES = [ 'completed', 'cancelled', 'refunded', 'failed', 'checkout-draft', 'trash' ];

	private static $cache = null;

	public static function default_options(): array {
		return [
			'enabled'                 => 1,
			'address_count'           => 1,
			'labels'                  => [],
			'required'                => [],
			'show_checkout'           => 1,
			'show_account'            => 1,
			'show_profile'            => 1,
			'show_order_view'         => 1,
			'key_prefix'              => self::DEFAULT_PREFIX,
			'legacy_prefixes'         => [],
			'remember_on_account'     => 1,
			'prefill_checkout'        => 1,
			'customer_emails'         => [],
			'staff_rules'             => [],
			'edit_customer'           => 1,
			'edit_staff'              => 1,
			'edit_statuses'           => self::default_edit_statuses(),
			'remember_for_next_order' => 1,
			'orders_column'           => 0,
			'orders_search'           => 1,
		];
	}

	/**
	 * Pending, processing and on hold, plus any status another plugin adds that is
	 * not one of the finished ones (such as a custom "despatched" status).
	 *
	 * @return string[] Status slugs without the wc- prefix.
	 */
	public static function default_edit_statuses(): array {
		$out = [ 'pending', 'processing', 'on-hold' ];
		if ( function_exists( 'wc_get_order_statuses' ) && did_action( 'init' ) ) {
			foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
				$status = self::strip_wc( $status );
				if ( ! in_array( $status, self::FINISHED_STATUSES, true ) && ! in_array( $status, $out, true ) ) {
					$out[] = $status;
				}
			}
		}
		return $out;
	}

	public static function strip_wc( string $status ): string {
		return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	public static function get_options(): array {
		if ( null !== self::$cache ) { return self::$cache; }
		$opts = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $opts ) ) { $opts = []; }
		$opts = wp_parse_args( $opts, self::default_options() );
		$opts['address_count'] = max( 1, min( self::MAX_ADDRESSES, (int) $opts['address_count'] ) );
		if ( did_action( 'init' ) ) { self::$cache = $opts; }
		return $opts;
	}

	public static function flush_cache(): void {
		self::$cache = null;
	}

	public static function enabled(): bool {
		return ! empty( self::get_options()['enabled'] );
	}

	/**
	 * The position numbers of the extra addresses: 2 for the first, 3 for the second and so on,
	 * matching how they are stored (the customer's main address counts as 1).
	 *
	 * @return int[]
	 */
	public static function positions( ?array $opts = null ): array {
		$opts  = $opts ?? self::get_options();
		$count = max( 1, min( self::MAX_ADDRESSES, (int) $opts['address_count'] ) );
		return range( 2, $count + 1 );
	}

	public static function label( int $n, ?array $opts = null ): string {
		$opts  = $opts ?? self::get_options();
		$label = isset( $opts['labels'][ $n ] ) ? trim( (string) $opts['labels'][ $n ] ) : '';
		return '' !== $label ? $label : self::default_label( $n );
	}

	public static function default_label( int $n ): string {
		if ( 2 === $n ) {
			return __( 'Also send order emails to', 'h6-extra-email-recipients-for-woocommerce' );
		}
		/* translators: %d: which extra email address this is, such as 2. */
		return sprintf( __( 'Also send order emails to (address %d)', 'h6-extra-email-recipients-for-woocommerce' ), $n - 1 );
	}

	public static function is_required( int $n, ?array $opts = null ): bool {
		$opts = $opts ?? self::get_options();
		return ! empty( $opts['required'][ $n ] );
	}

	/**
	 * Save already-clean options (from the CLI or the tests).
	 */
	public static function store( array $clean ): void {
		update_option( self::OPTION_KEY, $clean );
		self::flush_cache();
	}

	/**
	 * The registered sanitiser for a settings save. A problem (an address that is not
	 * an email address, a bad field name) keeps what was stored and shows an error,
	 * rather than saving half a change.
	 */
	public static function sanitize( $input ): array {
		$errors = [];
		$out    = self::build( $input, $errors );
		if ( $errors ) {
			foreach ( $errors as $i => $message ) {
				add_settings_error( self::OPTION_KEY, 'h6eer_' . $i, $message, 'error' );
			}
			add_settings_error( self::OPTION_KEY, 'h6eer_none', __( 'Nothing was saved. Fix the problem above and save again.', 'h6-extra-email-recipients-for-woocommerce' ), 'error' );
			self::flush_cache();
			return self::get_options();
		}
		self::flush_cache();
		return $out;
	}

	/**
	 * Clean settings input into the stored shape. Keys missing from the input keep
	 * their stored value, so a caller can change one setting at a time.
	 *
	 * @param mixed    $input  Form-shaped input.
	 * @param string[] $errors Filled with plain-English problems.
	 */
	public static function build( $input, array &$errors = [] ): array {
		$stored = get_option( self::OPTION_KEY, [] );
		$stored = is_array( $stored ) ? wp_parse_args( $stored, self::default_options() ) : self::default_options();
		$input  = is_array( $input ) ? $input : [];
		$in     = array_merge( $stored, $input );
		$out    = self::default_options();

		foreach ( [ 'enabled', 'show_checkout', 'show_account', 'show_profile', 'show_order_view', 'remember_on_account', 'prefill_checkout', 'edit_customer', 'edit_staff', 'remember_for_next_order', 'orders_column', 'orders_search' ] as $flag ) {
			$out[ $flag ] = self::flag( $in[ $flag ] ?? 0 );
		}

		$out['address_count'] = max( 1, min( self::MAX_ADDRESSES, absint( $in['address_count'] ?? 1 ) ?: 1 ) );

		$out['labels']   = [];
		$out['required'] = [];
		for ( $n = 2; $n <= self::MAX_ADDRESSES + 1; $n++ ) {
			// Labels and the required setting for hidden positions are kept, so lowering and raising the count loses nothing.
			$label = isset( $in['labels'][ $n ] ) ? sanitize_text_field( (string) $in['labels'][ $n ] ) : '';
			if ( '' !== $label ) { $out['labels'][ $n ] = $label; }
			if ( ! empty( $in['required'][ $n ] ) && self::flag( $in['required'][ $n ] ) ) { $out['required'][ $n ] = 1; }
		}

		// Where the addresses are saved on orders and customers.
		$prefix_error = '';
		$prefix       = self::sanitize_prefix( $in['key_prefix'] ?? self::DEFAULT_PREFIX, $prefix_error );
		if ( '' !== $prefix_error ) {
			$errors[] = $prefix_error;
			$prefix   = (string) $stored['key_prefix'];
		}
		$out['key_prefix'] = $prefix;

		$legacy = $in['legacy_prefixes'] ?? [];
		if ( is_string( $legacy ) ) { $legacy = preg_split( '/[\s,]+/', $legacy ); }
		$out['legacy_prefixes'] = [];
		foreach ( (array) $legacy as $old ) {
			$old_error = '';
			$old       = self::sanitize_prefix( $old, $old_error );
			if ( '' === trim( (string) $old ) ) { continue; }
			if ( '' !== $old_error ) {
				$errors[] = $old_error;
				continue;
			}
			if ( $old !== $prefix && ! in_array( $old, $out['legacy_prefixes'], true ) ) { $out['legacy_prefixes'][] = $old; }
		}
		// Changing where new answers are saved keeps reading the old place, so past orders still show.
		$old_prefix = (string) $stored['key_prefix'];
		if ( $old_prefix !== $prefix && '' !== $old_prefix && ! in_array( $old_prefix, $out['legacy_prefixes'], true ) && false !== get_option( self::OPTION_KEY ) ) {
			$out['legacy_prefixes'][] = $old_prefix;
		}

		// Which customer emails also go to the extra addresses.
		$out['customer_emails'] = [];
		foreach ( (array) ( $in['customer_emails'] ?? [] ) as $email_id => $on ) {
			$email_id = self::sanitize_email_id( (string) $email_id );
			if ( '' !== $email_id && self::flag( $on ) && ! H6EER_Emails::is_protected( $email_id ) ) {
				$out['customer_emails'][ $email_id ] = 1;
			}
		}

		// Staff routing rules.
		$out['staff_rules'] = [];
		foreach ( (array) ( $in['staff_rules'] ?? [] ) as $email_id => $rules ) {
			$email_id = self::sanitize_email_id( (string) $email_id );
			if ( '' === $email_id || ! is_array( $rules ) ) { continue; }
			$position = 0;
			foreach ( $rules as $rule ) {
				if ( ! is_array( $rule ) || ! empty( $rule['delete'] ) ) { continue; }
				$position++;
				$clean = self::sanitize_rule( $rule, $email_id, $position, $errors );
				if ( null !== $clean ) { $out['staff_rules'][ $email_id ][] = $clean; }
			}
		}

		// Who can change the addresses after the order, and until when.
		$statuses = $in['edit_statuses'] ?? [];
		$out['edit_statuses'] = [];
		foreach ( (array) $statuses as $status ) {
			$status = self::strip_wc( sanitize_key( (string) $status ) );
			if ( '' !== $status && ! in_array( $status, $out['edit_statuses'], true ) ) { $out['edit_statuses'][] = $status; }
		}

		return $out;
	}

	/**
	 * One staff rule: who to tell, and for which categories and products.
	 *
	 * @return array|null Null when the rule has no recipients (an empty row is ignored).
	 */
	private static function sanitize_rule( array $rule, string $email_id, int $position, array &$errors ): ?array {
		$raw  = $rule['recipients'] ?? '';
		$raw  = is_array( $raw ) ? implode( ',', $raw ) : (string) $raw;
		$list = [];
		foreach ( preg_split( '/[\s,;]+/', $raw ) as $address ) {
			$address = trim( $address );
			if ( '' === $address ) { continue; }
			$clean = sanitize_email( $address );
			if ( ! is_email( $clean ) || strtolower( $clean ) !== strtolower( $address ) ) {
				$errors[] = sprintf(
					/* translators: 1: rule number, 2: email name. */
					__( 'Rule %1$d for “%2$s” has something that is not an email address. Separate addresses with commas.', 'h6-extra-email-recipients-for-woocommerce' ),
					$position,
					H6EER_Emails::email_title( $email_id )
				);
				continue;
			}
			if ( ! in_array( strtolower( $clean ), array_map( 'strtolower', $list ), true ) ) { $list[] = $clean; }
		}

		$categories = array_values( array_unique( array_filter( array_map( 'absint', self::id_list( $rule['categories'] ?? [] ) ) ) ) );
		$products   = array_values( array_unique( array_filter( array_map( 'absint', self::id_list( $rule['products'] ?? [] ) ) ) ) );

		if ( ! $list ) {
			if ( $categories || $products ) {
				$errors[] = sprintf(
					/* translators: 1: rule number, 2: email name. */
					__( 'Rule %1$d for “%2$s” has products or categories but nobody to tell. Add an email address or remove the rule.', 'h6-extra-email-recipients-for-woocommerce' ),
					$position,
					H6EER_Emails::email_title( $email_id )
				);
			}
			return null;
		}

		return [
			'recipients' => implode( ', ', $list ),
			'categories' => $categories,
			'products'   => $products,
		];
	}

	/** @return array */
	private static function id_list( $value ): array {
		if ( is_string( $value ) ) { return preg_split( '/[\s,]+/', $value ); }
		return (array) $value;
	}

	public static function flag( $value ): int {
		if ( is_array( $value ) ) { $value = end( $value ); }
		return in_array( $value, [ 1, '1', true, 'yes', 'on' ], true ) ? 1 : 0;
	}

	public static function sanitize_email_id( string $id ): string {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $id ) );
	}

	/**
	 * The start of the name addresses are saved under (address N is saved as prefix + N).
	 */
	public static function sanitize_prefix( $raw, string &$error = '' ): string {
		$value = strtolower( trim( (string) $raw ) );
		if ( '' === $value ) {
			$error = __( 'Choose a name to save the addresses under, such as _h6eer_email_.', 'h6-extra-email-recipients-for-woocommerce' );
			return '';
		}
		if ( ! preg_match( '/^[a-z0-9_]{1,40}$/', $value ) ) {
			$error = __( 'The name the addresses are saved under can only use lower-case letters, numbers and underscores, up to 40 characters.', 'h6-extra-email-recipients-for-woocommerce' );
			return '';
		}
		if ( preg_match( '/^_?(billing|shipping)_/', $value ) ) {
			$error = __( 'The addresses cannot be saved under a name starting with billing_ or shipping_, because WooCommerce uses those.', 'h6-extra-email-recipients-for-woocommerce' );
			return '';
		}
		return $value;
	}
}
