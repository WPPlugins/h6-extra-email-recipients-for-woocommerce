<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Who each email goes to. One way in for every email: WooCommerce's
 * woocommerce_email_recipient_<id> filter, which every email applies when it works
 * out its recipients at send time. Nothing is cached on the order, so a change to
 * the addresses counts for every email sent after it.
 */
class H6EER_Emails {

	/** Stock emails are sent by WooCommerce without an email class; they apply the same filter. */
	const STOCK_EMAILS = [ 'low_stock', 'no_stock', 'backorder' ];

	private static $registered = [];

	public static function init() {
		add_action( 'woocommerce_email', [ __CLASS__, 'register' ], 999 );
		foreach ( self::STOCK_EMAILS as $id ) {
			self::hook( $id );
		}
		// If the mailer was built before this plugin started.
		if ( did_action( 'woocommerce_email' ) && function_exists( 'WC' ) ) {
			self::register( WC()->mailer() );
		}
		add_action( 'woocommerce_email_settings_after', [ __CLASS__, 'render_email_settings_summary' ] );
	}

	/**
	 * Hook every email WooCommerce knows about, including other plugins' emails.
	 *
	 * @param WC_Emails $mailer
	 */
	public static function register( $mailer ) {
		if ( ! is_object( $mailer ) || ! method_exists( $mailer, 'get_emails' ) ) { return; }
		foreach ( (array) $mailer->get_emails() as $email ) {
			if ( $email instanceof WC_Email && ! empty( $email->id ) ) {
				self::hook( (string) $email->id );
			}
		}
	}

	private static function hook( string $id ): void {
		if ( isset( self::$registered[ $id ] ) ) { return; }
		self::$registered[ $id ] = true;
		add_filter( 'woocommerce_email_recipient_' . $id, [ __CLASS__, 'filter_recipient' ], 20, 3 );
	}

	/**
	 * The recipient filter.
	 *
	 * @param string        $recipient Comma separated addresses.
	 * @param mixed         $object    What the email is about.
	 * @param WC_Email|null $email
	 */
	public static function filter_recipient( $recipient, $object = null, $email = null ) {
		if ( ! H6EER_Settings::enabled() ) { return $recipient; }
		$id = $email instanceof WC_Email ? (string) $email->id : substr( current_filter(), strlen( 'woocommerce_email_recipient_' ) );
		if ( '' === $id ) { return $recipient; }

		$extra = [];
		foreach ( self::explain( $id, $object, $email, (string) $recipient ) as $row ) {
			if ( 'main' !== $row['source'] ) { $extra[] = $row['address']; }
		}
		if ( ! $extra ) { return $recipient; }
		return H6EER_Addresses::merge( $recipient, $extra );
	}

	/**
	 * Every address an email goes to and why, starting with the ones it already had.
	 *
	 * @return array<int,array{address:string,source:string,reason:string}>
	 */
	public static function explain( string $id, $object, $email = null, string $recipient = '' ): array {
		$rows = [];
		$seen = [];
		$add  = static function ( string $address, string $source, string $reason ) use ( &$rows, &$seen ) {
			$address = trim( $address );
			$lower   = strtolower( $address );
			if ( '' === $address || isset( $seen[ $lower ] ) ) { return; }
			$seen[ $lower ] = true;
			$rows[]         = [ 'address' => $address, 'source' => $source, 'reason' => $reason ];
		};

		foreach ( H6EER_Addresses::split( $recipient ) as $address ) {
			$add( $address, 'main', __( 'Already set by WooCommerce or another plugin', 'h6-extra-email-recipients-for-woocommerce' ) );
		}
		if ( ! H6EER_Settings::enabled() ) { return $rows; }

		$opts = H6EER_Settings::get_options();

		if ( self::is_customer( $id, $email ) ) {
			if ( ! empty( $opts['customer_emails'][ $id ] ) && self::allowed( $id ) ) {
				$customer = self::customer_addresses( $object, $recipient, $opts );
				$customer = (array) apply_filters( 'h6eer_customer_recipients', $customer, $object, $email, $id );
				foreach ( $customer as $n => $address ) {
					$address = H6EER_Addresses::clean_one( $address );
					if ( '' === $address ) { continue; }
					$add(
						$address,
						'customer',
						is_int( $n ) && $n >= 2
							/* translators: %s: the field label for the extra address. */
							? sprintf( __( 'Customer’s extra address (%s)', 'h6-extra-email-recipients-for-woocommerce' ), H6EER_Settings::label( $n, $opts ) )
							: __( 'Customer’s extra address', 'h6-extra-email-recipients-for-woocommerce' )
					);
				}
			}
			return $rows;
		}

		$rules   = isset( $opts['staff_rules'][ $id ] ) && is_array( $opts['staff_rules'][ $id ] ) ? $opts['staff_rules'][ $id ] : [];
		$matches = $rules ? H6EER_Rules::apply( $rules, $object ) : [];
		$matches = (array) apply_filters( 'h6eer_staff_recipients', $matches, $object, $email, $id );
		foreach ( $matches as $match ) {
			foreach ( (array) ( $match['recipients'] ?? [] ) as $address ) {
				$address = H6EER_Addresses::clean_one( $address );
				if ( '' === $address ) { continue; }
				$add(
					$address,
					'staff',
					/* translators: 1: rule number, 2: why it applies, such as "Blue shirt is in North". */
					sprintf( __( 'Staff rule %1$d: %2$s', 'h6-extra-email-recipients-for-woocommerce' ), (int) ( $match['rule'] ?? 0 ), (string) ( $match['reason'] ?? '' ) )
				);
			}
		}
		return $rows;
	}

	/**
	 * The customer's extra addresses for what the email is about.
	 *
	 * @return array<int,string>
	 */
	public static function customer_addresses( $object, string $recipient, ?array $opts = null ): array {
		$opts = $opts ?? H6EER_Settings::get_options();
		if ( $object instanceof WC_Order || $object instanceof WC_Order_Refund ) {
			$order = $object instanceof WC_Order_Refund ? wc_get_order( $object->get_parent_id() ) : $object;
			if ( ! $order instanceof WC_Order ) { return []; }
			$list = H6EER_Addresses::for_order( $order, $opts );
			// With the checkout boxes off, an order staff create in wp-admin uses the customer's saved addresses.
			if ( ! $list && empty( $opts['show_checkout'] ) && 'admin' === $order->get_created_via() && $order->get_customer_id() ) {
				$list = H6EER_Addresses::for_user( (int) $order->get_customer_id(), $opts );
			}
			return self::without_main( $list, $order->get_billing_email() );
		}
		if ( $object instanceof WP_User ) {
			return self::without_main( H6EER_Addresses::for_user( (int) $object->ID, $opts ), (string) $object->user_email );
		}
		// Anything else: find the customer from the address the email is going to.
		$first = H6EER_Addresses::split( $recipient );
		if ( $first ) {
			$user = get_user_by( 'email', $first[0] );
			if ( $user ) {
				return self::without_main( H6EER_Addresses::for_user( (int) $user->ID, $opts ), $first[0] );
			}
		}
		return [];
	}

	private static function without_main( array $list, string $main ): array {
		$main = strtolower( trim( $main ) );
		return array_filter( $list, static function ( $address ) use ( $main ) {
			return strtolower( trim( (string) $address ) ) !== $main;
		} );
	}

	/* ------------------------------------------------------------ email list */

	/**
	 * Emails that must never go to anyone but the account holder.
	 */
	public static function is_protected( string $id ): bool {
		return (bool) preg_match( '/(reset_password|password|new_account|verify|verification|magic_link|login|otp)/', $id );
	}

	/**
	 * Whether the customer copy may be switched on for this email.
	 */
	public static function allowed( string $id ): bool {
		$allowed = ! self::is_protected( $id );
		return (bool) apply_filters( 'h6eer_emails_allowed', $allowed, $id );
	}

	/**
	 * All emails, split into customer and staff emails, from what WooCommerce has
	 * registered now (other plugins' emails included).
	 *
	 * @return array{customer: array<string,string>, staff: array<string,string>}
	 */
	public static function all(): array {
		$out = [ 'customer' => [], 'staff' => [] ];
		if ( function_exists( 'WC' ) ) {
			foreach ( (array) WC()->mailer()->get_emails() as $email ) {
				if ( ! $email instanceof WC_Email || empty( $email->id ) ) { continue; }
				$title = wp_strip_all_tags( (string) $email->get_title() );
				$out[ $email->is_customer_email() ? 'customer' : 'staff' ][ (string) $email->id ] = '' !== $title ? $title : (string) $email->id;
			}
		}
		$out['staff']['low_stock'] = __( 'Low stock', 'h6-extra-email-recipients-for-woocommerce' );
		$out['staff']['no_stock']  = __( 'Out of stock', 'h6-extra-email-recipients-for-woocommerce' );
		$out['staff']['backorder'] = __( 'Backorder', 'h6-extra-email-recipients-for-woocommerce' );
		return $out;
	}

	public static function is_customer( string $id, $email = null ): bool {
		if ( $email instanceof WC_Email ) { return (bool) $email->is_customer_email(); }
		if ( in_array( $id, self::STOCK_EMAILS, true ) ) { return false; }
		return isset( self::all()['customer'][ $id ] );
	}

	public static function email_title( string $id ): string {
		$all = did_action( 'init' ) ? self::all() : [ 'customer' => [], 'staff' => [] ];
		return $all['customer'][ $id ] ?? ( $all['staff'][ $id ] ?? $id );
	}

	/**
	 * A WC_Email by id, or null for the stock emails and unknown ids.
	 */
	public static function get_email( string $id ) {
		foreach ( (array) WC()->mailer()->get_emails() as $email ) {
			if ( $email instanceof WC_Email && $email->id === $id ) { return $email; }
		}
		return null;
	}

	/* --------------------------------- summary on WooCommerce's email screens */

	/**
	 * A read-only note on the email's own WooCommerce settings screen, linking here.
	 *
	 * @param WC_Email $email
	 */
	public static function render_email_settings_summary( $email ) {
		if ( ! $email instanceof WC_Email || ! current_user_can( 'manage_woocommerce' ) || ! H6EER_Settings::enabled() ) { return; }
		$opts = H6EER_Settings::get_options();
		$id   = (string) $email->id;
		$text = '';
		$tab  = 'emails';
		if ( $email->is_customer_email() ) {
			if ( ! empty( $opts['customer_emails'][ $id ] ) ) {
				$text = __( 'This email also goes to the customer’s extra email addresses.', 'h6-extra-email-recipients-for-woocommerce' );
			} elseif ( self::allowed( $id ) ) {
				$text = __( 'This email does not go to the customer’s extra email addresses.', 'h6-extra-email-recipients-for-woocommerce' );
			}
		} else {
			$tab   = 'staff';
			$count = count( (array) ( $opts['staff_rules'][ $id ] ?? [] ) );
			$text  = $count
				/* translators: %d: number of rules. */
				? sprintf( _n( '%d staff routing rule adds people to this email.', '%d staff routing rules add people to this email.', $count, 'h6-extra-email-recipients-for-woocommerce' ), $count )
				: __( 'No staff routing rules add people to this email.', 'h6-extra-email-recipients-for-woocommerce' );
		}
		if ( '' === $text ) { return; }
		$url = admin_url( 'admin.php?page=h6-extra-email-recipients#' . $tab );
		echo '<div class="notice notice-info inline h6eer-email-note"><p>' . esc_html( $text ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Change this in H6 Extra Email Recipients', 'h6-extra-email-recipients-for-woocommerce' ) . '</a></p></div>';
	}
}
