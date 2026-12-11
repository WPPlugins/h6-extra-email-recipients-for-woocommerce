<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Collecting the extra addresses: the checkout, My Account > Account details and
 * the user profile screen in wp-admin.
 */
class H6EER_Customer {

	public static function init() {
		// After other checkout field plugins (H6 Smart Checkout Fields filters at 9999), so a field they already provide is seen and left alone.
		add_filter( 'woocommerce_checkout_fields', [ __CLASS__, 'add_checkout_fields' ], 10000 );
		// Late, so that when filling in is switched off nothing else fills the boxes either.
		add_filter( 'woocommerce_checkout_get_value', [ __CLASS__, 'prefill' ], 999, 2 );
		add_action( 'woocommerce_after_checkout_validation', [ __CLASS__, 'validate_checkout' ], 10, 2 );
		add_action( 'woocommerce_checkout_create_order', [ __CLASS__, 'save_on_new_order' ], 25, 2 );
		add_action( 'woocommerce_checkout_order_created', [ __CLASS__, 'remember_on_account' ] );

		add_action( 'woocommerce_edit_account_form', [ __CLASS__, 'render_account_fields' ] );
		add_action( 'woocommerce_save_account_details_errors', [ __CLASS__, 'validate_account' ], 10, 2 );
		add_action( 'woocommerce_save_account_details', [ __CLASS__, 'save_account' ] );

		add_filter( 'woocommerce_customer_meta_fields', [ __CLASS__, 'profile_fields' ] );
		add_action( 'personal_options_update', [ __CLASS__, 'before_profile_save' ], 5 );
		add_action( 'edit_user_profile_update', [ __CLASS__, 'before_profile_save' ], 5 );
		add_action( 'personal_options_update', [ __CLASS__, 'after_profile_save' ], 20 );
		add_action( 'edit_user_profile_update', [ __CLASS__, 'after_profile_save' ], 20 );
		add_action( 'user_profile_update_errors', [ __CLASS__, 'profile_errors' ], 10, 3 );

		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );

		// H6 Smart Checkout Fields: when it provides the field, it does not need to list it again on the order screen.
		add_filter( 'h6scf_order_screen_rows', [ __CLASS__, 'hide_from_h6_order_screen' ], 10, 3 );
	}

	public static function enqueue() {
		if ( H6EER_Settings::enabled() && function_exists( 'is_account_page' ) && is_account_page() ) {
			wp_enqueue_style( 'h6eer-frontend', H6EER_PLUGIN_URL . 'assets/css/frontend.css', [], H6EER_Settings::asset_version( 'assets/css/frontend.css' ) );
		}
	}

	/* -------------------------------------------------------------- checkout */

	/**
	 * Every checkout field key, in any section.
	 *
	 * @return string[]
	 */
	private static function field_keys( array $fields ): array {
		$keys = [];
		foreach ( $fields as $section ) {
			if ( is_array( $section ) ) { $keys = array_merge( $keys, array_map( 'strval', array_keys( $section ) ) ); }
		}
		return $keys;
	}

	/**
	 * Positions another plugin already shows a field for, decided the last time the
	 * checkout fields were built. Used on the settings screen.
	 *
	 * @var int[]
	 */
	public static $provided_elsewhere = [];

	public static function add_checkout_fields( $fields ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['show_checkout'] ) || ! is_array( $fields ) ) { return $fields; }

		$existing = self::field_keys( $fields );
		$priority = isset( $fields['billing']['billing_email']['priority'] ) ? (int) $fields['billing']['billing_email']['priority'] : 110;
		self::$provided_elsewhere = [];

		foreach ( H6EER_Settings::positions( $opts ) as $i => $n ) {
			$key = H6EER_Addresses::key( $n, $opts );
			if ( in_array( $key, $existing, true ) ) {
				// Another plugin (such as a checkout fields plugin) already shows this field: leave it as it is.
				self::$provided_elsewhere[] = $n;
				continue;
			}
			$fields['billing'][ $key ] = [
				'type'         => 'email',
				'label'        => H6EER_Settings::label( $n, $opts ),
				'required'     => H6EER_Settings::is_required( $n, $opts ),
				'class'        => [ 'form-row-wide', 'h6eer-field' ],
				'validate'     => [ 'email' ],
				'autocomplete' => 'off',
				'priority'     => $priority + 1 + $i,
			];
		}
		return $fields;
	}

	/**
	 * Show a returning customer the addresses they saved last time.
	 */
	public static function prefill( $value, $input ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) ) { return $value; }
		$position = 0;
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			if ( H6EER_Addresses::key( $n, $opts ) === $input ) { $position = $n; }
		}
		if ( ! $position ) { return $value; }

		if ( empty( $opts['prefill_checkout'] ) ) {
			// Switched off: always start empty. Returning a value (even empty) stops WooCommerce
			// filling the box itself from the customer's account or the session.
			return '';
		}
		if ( null !== $value && '' !== $value ) { return $value; }
		if ( ! is_user_logged_in() ) { return $value; }
		$saved = H6EER_Addresses::for_user( get_current_user_id(), $opts );
		return $saved[ $position ] ?? $value;
	}

	/**
	 * The addresses posted at checkout, by position, for positions that were on the form.
	 *
	 * @return array<int,mixed>
	 */
	private static function posted( array $data, array $opts ): array {
		$raw     = [];
		$request = self::checkout_nonce_ok();
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$key = H6EER_Addresses::key( $n, $opts );
			if ( array_key_exists( $key, $data ) ) {
				$raw[ $n ] = sanitize_text_field( is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : '' );
			} elseif ( $request && isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by checkout_nonce_ok().
				$raw[ $n ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by checkout_nonce_ok().
			}
		}
		return $raw;
	}

	/** Results of checking the checkout nonce, by nonce value. */
	private static $checkout_nonces = [];

	/**
	 * Whether the request carries a valid checkout nonce. Checked once per request and
	 * remembered, because a customer who creates an account at checkout is logged in
	 * part-way through, after which the same nonce would no longer match.
	 */
	private static function checkout_nonce_ok(): bool {
		$nonce = '';
		if ( isset( $_POST['woocommerce-process-checkout-nonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['woocommerce-process-checkout-nonce'] ) );
		} elseif ( isset( $_POST['_wpnonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) );
		}
		if ( '' === $nonce ) { return false; }
		if ( ! isset( self::$checkout_nonces[ $nonce ] ) ) {
			self::$checkout_nonces[ $nonce ] = false !== wp_verify_nonce( $nonce, 'woocommerce-process_checkout' );
		}
		return self::$checkout_nonces[ $nonce ];
	}

	public static function validate_checkout( $data, $errors ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || ! $errors instanceof WP_Error ) { return; }
		self::checkout_nonce_ok(); // Before any account is created and logged in; see checkout_nonce_ok().
		$problems = [];
		$dropped  = [];
		H6EER_Addresses::clean_set( self::posted( (array) $data, $opts ), (string) ( $data['billing_email'] ?? '' ), $problems, $dropped, $opts );
		foreach ( $problems as $i => $problem ) {
			$errors->add( 'h6eer_' . $i, $problem );
		}
	}

	/**
	 * Copy the addresses onto the new order. Saved here whether this plugin or another
	 * one drew the field, so the emails never depend on another plugin's settings.
	 */
	public static function save_on_new_order( $order, $data ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || ! $order instanceof WC_Order ) { return; }
		$raw = self::posted( (array) $data, $opts );
		if ( ! $raw ) { return; }

		$problems = [];
		$dropped  = [];
		$clean    = H6EER_Addresses::clean_set( $raw, $order->get_billing_email(), $problems, $dropped, $opts );
		foreach ( array_keys( $raw ) as $n ) {
			$key = H6EER_Addresses::key( $n, $opts );
			if ( isset( $clean[ $n ] ) ) {
				$order->update_meta_data( $key, $clean[ $n ] );
			}
			// A field another plugin draws under the same name may save its own copy under "_" + name.
			// Its value is the same, so the order is not given a second copy to keep in step.
			if ( (bool) apply_filters( 'h6eer_drop_duplicate_field_copy', true, $key, $order ) && $order->meta_exists( '_' . $key ) ) {
				$order->delete_meta_data( '_' . $key );
			}
		}
	}

	/**
	 * Remember a logged-in customer's addresses for next time.
	 */
	public static function remember_on_account( $order ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['remember_on_account'] ) || ! $order instanceof WC_Order ) { return; }
		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 ) { return; }
		$raw = self::posted( [], $opts );
		if ( ! $raw ) { return; }
		$on_order = H6EER_Addresses::for_order( $order, $opts );
		$saved    = H6EER_Addresses::for_user( $user_id, $opts );
		foreach ( array_keys( $raw ) as $n ) {
			// Only the boxes that were on the form change; an emptied box clears the saved address.
			if ( isset( $on_order[ $n ] ) ) {
				$saved[ $n ] = $on_order[ $n ];
			} else {
				unset( $saved[ $n ] );
			}
		}
		H6EER_Addresses::set_on_user( $user_id, $saved, $opts );
	}

	/* ------------------------------------------------------------ My Account */

	public static function render_account_fields() {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['show_account'] ) ) { return; }
		$saved = H6EER_Addresses::for_user( get_current_user_id(), $opts );
		echo '<fieldset class="h6eer-account"><legend>' . esc_html__( 'Who else is told about your orders', 'h6-extra-email-recipients-for-woocommerce' ) . '</legend>';
		echo '<p class="h6eer-help">' . esc_html__( 'Used for your next orders. To change an order you have already placed, open it from your orders list.', 'h6-extra-email-recipients-for-woocommerce' ) . '</p>';
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$key = H6EER_Addresses::key( $n, $opts );
			woocommerce_form_field(
				'h6eer_account[' . $n . ']',
				[
					'type'     => 'email',
					'label'    => H6EER_Settings::label( $n, $opts ),
					'required' => H6EER_Settings::is_required( $n, $opts ),
					'class'    => [ 'woocommerce-form-row', 'woocommerce-form-row--wide', 'form-row-wide' ],
					'id'       => 'h6eer_account_' . $n,
				],
				$saved[ $n ] ?? ''
			);
			unset( $key );
		}
		echo '</fieldset>';
	}

	/** @return array<int,mixed> */
	private static function posted_account(): array {
		$nonce = '';
		if ( isset( $_POST['save-account-details-nonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['save-account-details-nonce'] ) );
		} elseif ( isset( $_POST['_wpnonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) );
		}
		if ( ! wp_verify_nonce( $nonce, 'save_account_details' ) ) { return []; }
		$raw = isset( $_POST['h6eer_account'] ) && is_array( $_POST['h6eer_account'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['h6eer_account'] ) ) : null;
		if ( null === $raw ) { return []; }
		$out = [];
		foreach ( $raw as $n => $value ) {
			$out[ (int) $n ] = is_scalar( $value ) ? (string) $value : '';
		}
		return $out;
	}

	public static function validate_account( $errors, $user ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['show_account'] ) ) { return; }
		$raw = self::posted_account();
		if ( ! $raw ) { return; }
		$problems = [];
		$dropped  = [];
		$main     = is_object( $user ) && ! empty( $user->user_email ) ? (string) $user->user_email : '';
		$billing  = (string) get_user_meta( get_current_user_id(), 'billing_email', true );
		H6EER_Addresses::clean_set( $raw, '' !== $billing ? $billing : $main, $problems, $dropped, $opts );
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			if ( H6EER_Settings::is_required( $n, $opts ) && '' === trim( (string) ( $raw[ $n ] ?? '' ) ) ) {
				/* translators: %s: field label. */
				$problems[] = sprintf( __( '%s is a required field.', 'h6-extra-email-recipients-for-woocommerce' ), H6EER_Settings::label( $n, $opts ) );
			}
		}
		foreach ( $problems as $i => $problem ) {
			$errors->add( 'h6eer_' . $i, $problem );
		}
	}

	public static function save_account( $user_id ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['show_account'] ) ) { return; }
		$raw = self::posted_account();
		if ( ! $raw ) { return; }
		$problems = [];
		$dropped  = [];
		$billing  = (string) get_user_meta( (int) $user_id, 'billing_email', true );
		if ( '' === $billing ) {
			$user    = get_userdata( (int) $user_id );
			$billing = $user ? (string) $user->user_email : '';
		}
		$clean = H6EER_Addresses::clean_set( $raw, $billing, $problems, $dropped, $opts );
		if ( $problems ) { return; }
		H6EER_Addresses::set_on_user( (int) $user_id, $clean, $opts );
		foreach ( $dropped as $message ) {
			wc_add_notice( $message, 'notice' );
		}
	}

	/* ------------------------------------------------- wp-admin user profile */

	public static function profile_fields( $fields ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['show_profile'] ) || ! is_array( $fields ) ) { return $fields; }
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$fields['billing']['fields'][ H6EER_Addresses::key( $n, $opts ) ] = [
				'label'       => H6EER_Settings::label( $n, $opts ),
				'description' => __( 'Also told about this customer’s orders, for the emails chosen under WooCommerce > H6 Extra Email Recipients.', 'h6-extra-email-recipients-for-woocommerce' ),
			];
		}
		return $fields;
	}

	/** Saved addresses before WooCommerce writes the profile fields, so a refused value can be put back. */
	private static $before_profile = [];

	public static function before_profile_save( $user_id ) {
		self::$before_profile = H6EER_Addresses::for_user( (int) $user_id );
	}

	/** @return array<int,string> */
	private static function posted_profile( int $user_id ): array {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! $user_id || ! wp_verify_nonce( $nonce, 'update-user_' . $user_id ) || ! current_user_can( 'edit_user', $user_id ) ) { return []; }
		$opts = H6EER_Settings::get_options();
		$raw  = [];
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$key = H6EER_Addresses::key( $n, $opts );
			if ( isset( $_POST[ $key ] ) ) { $raw[ $n ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) ); }
		}
		return $raw;
	}

	public static function profile_errors( $errors, $update, $user ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['show_profile'] ) || ! $update ) { return; }
		$problems = [];
		$dropped  = [];
		$user_id  = is_object( $user ) && ! empty( $user->ID ) ? (int) $user->ID : 0;
		H6EER_Addresses::clean_set( self::posted_profile( $user_id ), '', $problems, $dropped, $opts );
		foreach ( $problems as $i => $problem ) {
			$errors->add( 'h6eer_' . $i, $problem . ' ' . __( 'The extra email addresses were not changed.', 'h6-extra-email-recipients-for-woocommerce' ) );
		}
	}

	/**
	 * WooCommerce saves the profile fields as plain text; check them as addresses and put
	 * back the earlier value if anything was refused.
	 */
	public static function after_profile_save( $user_id ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['show_profile'] ) || ! current_user_can( 'edit_user', $user_id ) ) { return; }
		$raw = self::posted_profile( (int) $user_id );
		if ( ! $raw ) { return; }
		$problems = [];
		$dropped  = [];
		$billing  = (string) get_user_meta( (int) $user_id, 'billing_email', true );
		$clean    = H6EER_Addresses::clean_set( $raw, $billing, $problems, $dropped, $opts );
		H6EER_Addresses::set_on_user( (int) $user_id, $problems ? self::$before_profile : $clean, $opts );
	}

	/* ------------------------------------------------ H6 Smart Checkout Fields */

	public static function hide_from_h6_order_screen( $rows, $section = '', $order = null ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['edit_staff'] ) || ! is_array( $rows ) ) { return $rows; }
		$ours = [];
		foreach ( H6EER_Addresses::all_keys( $opts ) as $key ) {
			$ours[] = $key;
			$ours[] = ltrim( $key, '_' );
		}
		return array_values( array_filter( $rows, static function ( $row ) use ( $ours ) {
			return ! ( is_array( $row ) && isset( $row['key'] ) && in_array( (string) $row['key'], $ours, true ) );
		} ) );
	}
}
