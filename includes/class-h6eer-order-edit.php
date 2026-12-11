<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Changing the extra addresses after the order: by the customer on My Account >
 * View order, and by staff on the order screen in wp-admin. Every change is
 * checked, recorded as a private order note and announced with an action.
 */
class H6EER_Order_Edit {

	const NONCE_CUSTOMER = 'h6eer_order_recipients_';
	const NONCE_STAFF    = 'h6eer_admin_order_recipients';

	public static function init() {
		add_action( 'woocommerce_view_order', [ __CLASS__, 'render_customer_card' ], 20 );
		add_action( 'template_redirect', [ __CLASS__, 'handle_customer_save' ] );

		add_action( 'woocommerce_admin_order_data_after_billing_address', [ __CLASS__, 'render_admin_fields' ] );
		add_action( 'woocommerce_process_shop_order_meta', [ __CLASS__, 'save_admin_fields' ], 50, 2 );
		add_filter( 'woocommerce_ajax_get_customer_details', [ __CLASS__, 'add_to_customer_details' ], 10, 3 );
	}

	/* ------------------------------------------------------- shared rules */

	/**
	 * Whether this customer may change this order's addresses now.
	 */
	public static function customer_can_edit( $order, int $user_id = 0 ): bool {
		$opts    = H6EER_Settings::get_options();
		$user_id = $user_id ? $user_id : get_current_user_id();
		if ( empty( $opts['enabled'] ) || empty( $opts['edit_customer'] ) || $user_id <= 0 || ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return false;
		}
		// Ownership comes from the order itself, never from an id the browser sends.
		if ( (int) $order->get_customer_id() !== $user_id ) { return false; }
		return self::status_allows_edit( $order, $opts );
	}

	public static function status_allows_edit( $order, ?array $opts = null ): bool {
		$opts = $opts ?? H6EER_Settings::get_options();
		return in_array( (string) $order->get_status(), array_map( 'strval', (array) $opts['edit_statuses'] ), true );
	}

	public static function staff_can_edit( $order = null ): bool {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || empty( $opts['edit_staff'] ) ) { return false; }
		$can = current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' );
		if ( $can && $order instanceof WC_Order && ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			$can = false;
		}
		return $can;
	}

	/**
	 * Save a change to an order's addresses, with an order note and the action.
	 *
	 * @param WC_Order          $order
	 * @param array<int,string> $new   Clean addresses by position.
	 * @param array             $actor ['type' => 'customer'|'staff'|'system', 'user_id' => int].
	 * @return bool Whether anything changed.
	 */
	public static function apply_change( $order, array $new, array $actor ): bool {
		$opts = H6EER_Settings::get_options();
		$old  = H6EER_Addresses::for_order( $order, $opts );
		ksort( $new );
		if ( array_map( 'strtolower', $old ) === array_map( 'strtolower', $new ) ) { return false; }

		H6EER_Addresses::set_on_order( $order, $new, $opts );

		$type = $actor['type'] ?? 'system';
		if ( 'customer' === $type ) {
			$by = __( 'the customer', 'h6-extra-email-recipients-for-woocommerce' );
		} elseif ( 'staff' === $type ) {
			$user = get_userdata( (int) ( $actor['user_id'] ?? 0 ) );
			$by   = $user ? $user->display_name : __( 'staff', 'h6-extra-email-recipients-for-woocommerce' );
		} else {
			$by = __( 'the system', 'h6-extra-email-recipients-for-woocommerce' );
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: old addresses, 2: new addresses, 3: who changed them. */
				__( 'Extra recipients changed from %1$s to %2$s by %3$s.', 'h6-extra-email-recipients-for-woocommerce' ),
				H6EER_Addresses::describe( $old ),
				H6EER_Addresses::describe( $new ),
				$by
			),
			0,
			false
		);
		$order->save();

		/**
		 * Fires after an order's extra addresses change.
		 *
		 * @param WC_Order $order
		 * @param array    $old   Addresses before, by position.
		 * @param array    $new   Addresses after, by position.
		 * @param array    $actor ['type' => 'customer'|'staff'|'system', 'user_id' => int].
		 */
		do_action( 'h6eer_order_recipients_changed', $order, $old, $new, $actor );
		return true;
	}

	/* ------------------------------------------------ customer: View order */

	public static function render_customer_card( $order_id ) {
		$opts  = H6EER_Settings::get_options();
		$order = wc_get_order( $order_id );
		if ( empty( $opts['enabled'] ) || ! $order instanceof WC_Order || (int) $order->get_customer_id() !== get_current_user_id() ) { return; }

		$can       = self::customer_can_edit( $order );
		$addresses = H6EER_Addresses::for_order( $order, $opts );
		if ( ! $can && ( empty( $opts['show_order_view'] ) || ! $addresses ) ) { return; }
		?>
		<section class="h6eer-order-card woocommerce-customer-details">
			<h2 class="woocommerce-column__title"><?php esc_html_e( 'Who else is told about this order', 'h6-extra-email-recipients-for-woocommerce' ); ?></h2>
			<?php if ( ! $can ) : ?>
				<ul class="h6eer-address-list">
					<?php foreach ( $addresses as $address ) : ?>
						<li><?php echo esc_html( $address ); ?></li>
					<?php endforeach; ?>
				</ul>
				<?php if ( ! empty( $opts['edit_customer'] ) ) : ?>
					<p class="h6eer-help"><?php esc_html_e( 'This order can no longer be changed.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<p class="h6eer-help"><?php echo esc_html( $addresses ? __( 'These addresses get a copy of the emails about this order. Changes count for every email sent from now on.', 'h6-extra-email-recipients-for-woocommerce' ) : __( 'Add an address to send a copy of the emails about this order to someone else.', 'h6-extra-email-recipients-for-woocommerce' ) ); ?></p>
				<form method="post" class="h6eer-order-form woocommerce-EditAccountForm">
					<?php foreach ( H6EER_Settings::positions( $opts ) as $n ) : ?>
						<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide h6eer-order-row">
							<label for="h6eer_order_<?php echo esc_attr( (string) $n ); ?>"><?php echo esc_html( H6EER_Settings::label( $n, $opts ) ); ?></label>
							<span class="h6eer-input-row">
								<input type="email" class="woocommerce-Input input-text" name="h6eer_order[<?php echo esc_attr( (string) $n ); ?>]" id="h6eer_order_<?php echo esc_attr( (string) $n ); ?>" value="<?php echo esc_attr( $addresses[ $n ] ?? '' ); ?>" autocomplete="off" />
								<?php if ( isset( $addresses[ $n ] ) ) : ?>
									<?php /* translators: %s: an email address. */ ?>
									<button type="submit" class="button-link h6eer-remove" name="h6eer_remove" value="<?php echo esc_attr( (string) $n ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Remove %s', 'h6-extra-email-recipients-for-woocommerce' ), $addresses[ $n ] ) ); ?>"><?php esc_html_e( 'Remove', 'h6-extra-email-recipients-for-woocommerce' ); ?></button>
								<?php endif; ?>
							</span>
						</p>
					<?php endforeach; ?>
					<p class="form-row h6eer-remember">
						<input type="hidden" name="h6eer_remember" value="0" />
						<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
							<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="h6eer_remember" value="1" <?php checked( ! empty( $opts['remember_for_next_order'] ) ); ?> />
							<span><?php esc_html_e( 'Also use these for my next orders', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						</label>
					</p>
					<?php wp_nonce_field( self::NONCE_CUSTOMER . $order->get_id(), 'h6eer_nonce' ); ?>
					<input type="hidden" name="h6eer_order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
					<p><button type="submit" class="woocommerce-Button button<?php echo esc_attr( function_exists( 'wc_wp_theme_get_element_class_name' ) && wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>" name="h6eer_save" value="1"><?php esc_html_e( 'Save', 'h6-extra-email-recipients-for-woocommerce' ); ?></button></p>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	public static function handle_customer_save() {
		if ( ! isset( $_POST['h6eer_nonce'], $_POST['h6eer_order_id'] ) ) { return; }
		// The nonce belongs to one order, so the order number (only ever an integer) is read first.
		$order_id = absint( wp_unslash( $_POST['h6eer_order_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next lines, against this order.
		$nonce    = sanitize_text_field( wp_unslash( $_POST['h6eer_nonce'] ) );
		if ( ! $order_id || ! wp_verify_nonce( $nonce, self::NONCE_CUSTOMER . $order_id ) ) {
			wc_add_notice( __( 'This page was open too long. Please try again.', 'h6-extra-email-recipients-for-woocommerce' ), 'error' );
			return;
		}
		if ( empty( $_POST['h6eer_save'] ) && ! isset( $_POST['h6eer_remove'] ) ) { return; }

		$order = wc_get_order( $order_id );
		$result = self::customer_save(
			$order,
			isset( $_POST['h6eer_order'] ) && is_array( $_POST['h6eer_order'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['h6eer_order'] ) ) : [],
			isset( $_POST['h6eer_remove'] ) ? absint( $_POST['h6eer_remove'] ) : 0,
			isset( $_POST['h6eer_remember'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['h6eer_remember'] ) )
		);
		foreach ( $result['messages'] as $message ) {
			wc_add_notice( $message[0], $message[1] );
		}
		if ( $result['ok'] && $order instanceof WC_Order ) {
			wp_safe_redirect( $order->get_view_order_url() );
			exit;
		}
	}

	/**
	 * A customer's change, checked. Separate from the request so it can be tested.
	 *
	 * @param WC_Order|false $order
	 * @param array          $posted   Typed values by position.
	 * @param int            $remove   A position to clear (the Remove button), or 0.
	 * @param bool           $remember Also save them on the customer's account.
	 * @return array{ok:bool, messages:array<int,array{0:string,1:string}>}
	 */
	public static function customer_save( $order, array $posted, int $remove, bool $remember, int $user_id = 0 ): array {
		$user_id = $user_id ? $user_id : get_current_user_id();
		if ( ! $order instanceof WC_Order || ! self::customer_can_edit( $order, $user_id ) ) {
			return [ 'ok' => false, 'messages' => [ [ __( 'You cannot change this order.', 'h6-extra-email-recipients-for-woocommerce' ), 'error' ] ] ];
		}
		$opts = H6EER_Settings::get_options();
		$raw  = [];
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$value     = $posted[ $n ] ?? ( $posted[ (string) $n ] ?? '' );
			$raw[ $n ] = is_scalar( $value ) ? (string) $value : '';
		}
		if ( $remove ) {
			if ( $remove >= 2 ) {
				$current = H6EER_Addresses::for_order( $order, $opts );
				// Remove keeps the other saved addresses as they are, whatever else was typed.
				$raw = [];
				foreach ( H6EER_Settings::positions( $opts ) as $n ) {
					$raw[ $n ] = $n === $remove ? '' : ( $current[ $n ] ?? '' );
				}
			}
		}

		$errors  = [];
		$dropped = [];
		$clean   = H6EER_Addresses::clean_set( $raw, $order->get_billing_email(), $errors, $dropped, $opts );
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			if ( ! $remove && H6EER_Settings::is_required( $n, $opts ) && ! isset( $clean[ $n ] ) && ! $errors ) {
				/* translators: %s: field label. */
				$errors[] = sprintf( __( '%s is a required field.', 'h6-extra-email-recipients-for-woocommerce' ), H6EER_Settings::label( $n, $opts ) );
			}
		}
		if ( $errors ) {
			$messages = array_map( static function ( $m ) { return [ $m, 'error' ]; }, $errors );
			$messages[] = [ __( 'Nothing was changed.', 'h6-extra-email-recipients-for-woocommerce' ), 'error' ];
			return [ 'ok' => false, 'messages' => $messages ];
		}

		$changed  = self::apply_change( $order, $clean, [ 'type' => 'customer', 'user_id' => $user_id ] );
		$messages = array_map( static function ( $m ) { return [ $m, 'notice' ]; }, $dropped );
		if ( $remember && ! empty( $opts['remember_on_account'] ) ) {
			H6EER_Addresses::set_on_user( $user_id, $clean, $opts );
		}
		$messages[] = [ $changed ? __( 'Saved. Emails about this order now go to these addresses.', 'h6-extra-email-recipients-for-woocommerce' ) : __( 'Nothing needed changing.', 'h6-extra-email-recipients-for-woocommerce' ), 'success' ];
		return [ 'ok' => true, 'messages' => $messages ];
	}

	/* ----------------------------------------------- staff: order screen */

	/**
	 * @param WC_Order $order
	 */
	public static function render_admin_fields( $order ) {
		$opts = H6EER_Settings::get_options();
		if ( empty( $opts['enabled'] ) || ! $order instanceof WC_Order ) { return; }
		$addresses = H6EER_Addresses::for_order( $order, $opts );
		$can       = self::staff_can_edit( $order );
		if ( ! $can && ! $addresses ) { return; }
		echo '<div class="h6eer-admin-order">';
		echo '<h3>' . esc_html__( 'Extra email recipients', 'h6-extra-email-recipients-for-woocommerce' ) . '</h3>';
		if ( ! $can ) {
			echo '<p>' . esc_html( implode( ', ', $addresses ) ) . '</p></div>';
			return;
		}
		wp_nonce_field( self::NONCE_STAFF, 'h6eer_admin_nonce' );
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$id = '_billing_h6eer_extra_' . $n;
			echo '<p class="form-field form-field-wide"><label for="' . esc_attr( $id ) . '">' . esc_html( H6EER_Settings::label( $n, $opts ) ) . '</label>';
			echo '<input type="email" id="' . esc_attr( $id ) . '" name="h6eer_extra[' . esc_attr( (string) $n ) . ']" value="' . esc_attr( $addresses[ $n ] ?? '' ) . '" autocomplete="off" /></p>';
		}
		echo '<p class="description">' . esc_html__( 'Saved when you update the order. Counts for every email sent from now on.', 'h6-extra-email-recipients-for-woocommerce' ) . '</p>';
		echo '</div>';
	}

	/**
	 * @param int           $order_id
	 * @param WC_Order|null $order
	 */
	public static function save_admin_fields( $order_id, $order = null ) {
		if ( ! isset( $_POST['h6eer_admin_nonce'], $_POST['h6eer_extra'] ) ) { return; }
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['h6eer_admin_nonce'] ) ), self::NONCE_STAFF ) ) { return; }
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! self::staff_can_edit( $order ) ) { return; }

		$posted = is_array( $_POST['h6eer_extra'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['h6eer_extra'] ) ) : [];
		$result = self::staff_save( $order, $posted );
		foreach ( $result['errors'] as $error ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) { WC_Admin_Meta_Boxes::add_error( $error ); }
		}
	}

	/**
	 * A staff change, checked.
	 *
	 * @return array{ok:bool, errors:string[], changed:bool}
	 */
	public static function staff_save( $order, array $posted ): array {
		$opts = H6EER_Settings::get_options();
		$raw  = [];
		foreach ( H6EER_Settings::positions( $opts ) as $n ) {
			$value     = $posted[ $n ] ?? ( $posted[ (string) $n ] ?? '' );
			$raw[ $n ] = is_scalar( $value ) ? (string) $value : '';
		}
		$errors  = [];
		$dropped = [];
		$clean   = H6EER_Addresses::clean_set( $raw, $order->get_billing_email(), $errors, $dropped, $opts );
		if ( $errors ) {
			$errors[] = __( 'The extra email recipients were not changed.', 'h6-extra-email-recipients-for-woocommerce' );
			return [ 'ok' => false, 'errors' => $errors, 'changed' => false ];
		}
		$changed = self::apply_change( $order, $clean, [ 'type' => 'staff', 'user_id' => get_current_user_id() ] );
		return [ 'ok' => true, 'errors' => [], 'changed' => $changed ];
	}

	/**
	 * "Load billing address" on the order screen also fills in the customer's saved addresses.
	 */
	public static function add_to_customer_details( $data, $customer, $user_id ) {
		if ( ! H6EER_Settings::enabled() || ! is_array( $data ) ) { return $data; }
		$saved = H6EER_Addresses::for_user( (int) $user_id );
		foreach ( H6EER_Settings::positions() as $n ) {
			$data['billing'][ 'h6eer_extra_' . $n ] = $saved[ $n ] ?? '';
		}
		return $data;
	}
}
