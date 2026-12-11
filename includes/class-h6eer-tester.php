<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * "Try it out": for a real order, the exact list of people each email would go to
 * and why. It runs WooCommerce's own recipient filter, so whatever other plugins add
 * is included too, which makes the same table the check before switching plugins:
 * export it before and after, and compare.
 */
class H6EER_Tester {

	public static function init() {
		add_action( 'admin_post_h6eer_export_recipients', [ __CLASS__, 'export_csv' ] );
	}

	/**
	 * What each email would do for an order.
	 *
	 * @param WC_Order      $order
	 * @param string[]|null $only  Email ids to include, or null for all.
	 * @return array<int,array{id:string,title:string,customer:bool,enabled:bool,about:string,recipients:string[],why:array}>
	 */
	public static function simulate( $order, ?array $only = null ): array {
		$out = [];
		if ( ! $order instanceof WC_Order ) { return $out; }
		$all = H6EER_Emails::all();

		foreach ( [ 'customer' => true, 'staff' => false ] as $group => $is_customer ) {
			foreach ( $all[ $group ] as $id => $title ) {
				if ( null !== $only && ! in_array( $id, $only, true ) ) { continue; }
				$email  = H6EER_Emails::get_email( $id );
				$object = $order;
				$about  = sprintf( '#%s', $order->get_order_number() );

				if ( in_array( $id, H6EER_Emails::STOCK_EMAILS, true ) ) {
					// Stock emails are about one product: use the order's first product.
					$product = null;
					foreach ( $order->get_items( 'line_item' ) as $item ) {
						$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
						if ( $product ) { break; }
					}
					if ( ! $product ) { continue; }
					$object = 'backorder' === $id ? [ 'product' => $product, 'order_id' => $order->get_id(), 'quantity' => 1 ] : $product;
					$about  = sprintf( 'product #%d', $product->get_id() );
					$base   = (string) get_option( 'woocommerce_stock_email_recipient', get_option( 'admin_email' ) );
				} elseif ( $is_customer ) {
					$base = (string) $order->get_billing_email();
				} else {
					$base = $email ? (string) $email->get_option( 'recipient', get_option( 'admin_email' ) ) : (string) get_option( 'admin_email' );
				}

				$recipients = self::run_filter( $id, $base, $object, $email );
				$why        = H6EER_Emails::explain( $id, $object, $email, $base );
				$known      = array_map( static function ( $r ) { return strtolower( $r['address'] ); }, $why );
				foreach ( $recipients as $address ) {
					if ( ! in_array( strtolower( $address ), $known, true ) ) {
						$why[] = [ 'address' => $address, 'source' => 'other', 'reason' => __( 'Added by another plugin', 'h6-extra-email-recipients-for-woocommerce' ) ];
					}
				}
				// Keep only reasons for addresses that end up on the list (another plugin may have removed one).
				$final = array_map( 'strtolower', $recipients );
				$why   = array_values( array_filter( $why, static function ( $r ) use ( $final ) { return in_array( strtolower( $r['address'] ), $final, true ); } ) );

				$out[] = [
					'id'         => $id,
					'title'      => $title,
					'customer'   => $is_customer,
					'enabled'    => $email ? $email->is_enabled() : true,
					'about'      => $about,
					'recipients' => $recipients,
					'why'        => $why,
				];
			}
		}
		return $out;
	}

	/**
	 * Run the email's recipient filter as WooCommerce would at send time.
	 *
	 * @return string[]
	 */
	private static function run_filter( string $id, string $base, $object, $email ): array {
		$had_object = null;
		if ( $email instanceof WC_Email ) {
			$had_object    = $email->object;
			$email->object = $object;
		}
		$recipient = apply_filters( 'woocommerce_email_recipient_' . $id, $base, $object, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, run as WooCommerce runs it.
		if ( $email instanceof WC_Email ) {
			$email->object = $had_object;
		}
		return H6EER_Addresses::split( (string) $recipient );
	}

	/**
	 * Rows for a set of orders, one per order and email, for the CSV and the CLI.
	 *
	 * @param int[] $order_ids
	 * @return array<int,array{order_id:int,order_number:string,email:string,about:string,recipients:string}>
	 */
	public static function table( array $order_ids ): array {
		$rows = [];
		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) { continue; }
			foreach ( self::simulate( $order ) as $result ) {
				$rows[] = [
					'order_id'     => $order->get_id(),
					'order_number' => (string) $order->get_order_number(),
					'email'        => $result['id'],
					'about'        => $result['about'],
					'recipients'   => implode( ', ', array_map( 'strtolower', $result['recipients'] ) ),
				];
			}
		}
		return $rows;
	}

	/** @return int[] */
	public static function recent_order_ids( int $limit ): array {
		return array_map( 'intval', wc_get_orders( [
			'limit'   => max( 1, min( 1000, $limit ) ),
			'orderby' => 'date',
			'order'   => 'DESC',
			'type'    => 'shop_order',
			'return'  => 'ids',
			'status'  => array_keys( wc_get_order_statuses() ),
		] ) );
	}

	/**
	 * Compare two exported tables (before and after a switch).
	 *
	 * @param array $before Rows from table().
	 * @param array $after  Rows from table().
	 * @param bool  $strict_order Also count a different order of the same people as a difference.
	 * @return array<int,array{key:string,before:string,after:string}> The differences.
	 */
	public static function compare( array $before, array $after, bool $strict_order = false ): array {
		$index = static function ( array $rows ) use ( $strict_order ) {
			$out = [];
			foreach ( $rows as $row ) {
				$list = H6EER_Addresses::split( strtolower( (string) ( $row['recipients'] ?? '' ) ) );
				if ( ! $strict_order ) { sort( $list ); }
				$out[ ( $row['order_id'] ?? '' ) . '|' . ( $row['email'] ?? '' ) ] = implode( ', ', $list );
			}
			return $out;
		};
		$a    = $index( $before );
		$b    = $index( $after );
		$diff = [];
		foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $key ) {
			$x = $a[ $key ] ?? '(missing)';
			$y = $b[ $key ] ?? '(missing)';
			if ( $x !== $y ) { $diff[] = [ 'key' => $key, 'before' => $x, 'after' => $y ]; }
		}
		return $diff;
	}

	public static function export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( esc_html__( 'You do not have permission to do this.', 'h6-extra-email-recipients-for-woocommerce' ) ); }
		check_admin_referer( 'h6eer_export_recipients' );
		$limit = isset( $_POST['last'] ) ? absint( $_POST['last'] ) : 50;
		$rows  = self::table( self::recent_order_ids( $limit ? $limit : 50 ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=email-recipients-' . gmdate( 'Y-m-d-His' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, [ 'order_id', 'order_number', 'email', 'about', 'recipients' ] );
		foreach ( $rows as $row ) {
			fputcsv( $out, array_values( $row ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- writing to the output stream.
		exit;
	}

	/* ------------------------------------------------------------- screen */

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a read-only lookup.
		$typed = isset( $_GET['h6eer_typed'] ) ? sanitize_text_field( wp_unslash( $_GET['h6eer_typed'] ) ) : '';
		if ( '' === $typed && isset( $_GET['h6eer_order'] ) ) {
			$typed = sanitize_text_field( wp_unslash( $_GET['h6eer_order'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$order = '' !== $typed ? self::find_order( $typed ) : null;
		$recent = self::recent_order_ids( 30 );
		?>
		<div class="h6eer-panel-head">
			<div>
				<h2><?php esc_html_e( 'Try it out', 'h6-extra-email-recipients-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'Choose an order to see exactly who each email would go to, and why. Nothing is sent.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p>
			</div>
		</div>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="h6eer-tester">
			<input type="hidden" name="page" value="h6-extra-email-recipients" />
			<input type="hidden" name="h6eer_tab" value="test" />
			<div class="h6eer-grid">
				<label class="h6eer-control">
					<span class="h6eer-control-label"><?php esc_html_e( 'A recent order', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
					<select name="h6eer_order">
						<option value=""><?php esc_html_e( 'Choose…', 'h6-extra-email-recipients-for-woocommerce' ); ?></option>
						<?php foreach ( $recent as $id ) : ?>
							<?php $o = wc_get_order( $id ); if ( ! $o ) { continue; } ?>
							<option value="<?php echo esc_attr( (string) $o->get_order_number() ); ?>" <?php selected( $order && $order->get_id() === $o->get_id() ); ?>>
								<?php
								echo esc_html( sprintf(
									/* translators: 1: order number, 2: customer name, 3: number of extra addresses. */
									__( '#%1$s – %2$s (%3$d extra)', 'h6-extra-email-recipients-for-woocommerce' ),
									$o->get_order_number(),
									trim( $o->get_formatted_billing_full_name() ) ?: $o->get_billing_email(),
									count( H6EER_Addresses::for_order( $o ) )
								) );
								?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>
				<label class="h6eer-control">
					<span class="h6eer-control-label"><?php esc_html_e( 'Or type an order number', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
					<input type="text" name="h6eer_typed" value="" placeholder="<?php esc_attr_e( 'e.g. 1234', 'h6-extra-email-recipients-for-woocommerce' ); ?>" />
				</label>
			</div>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Show who gets each email', 'h6-extra-email-recipients-for-woocommerce' ); ?></button></p>
		</form>

		<?php if ( '' !== $typed && ! $order ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'No order with that number was found.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p></div>
		<?php elseif ( $order ) : ?>
			<div class="h6eer-test-results">
				<?php /* translators: %s: order number. */ ?>
				<h3><?php echo esc_html( sprintf( __( 'Order #%s', 'h6-extra-email-recipients-for-woocommerce' ), $order->get_order_number() ) ); ?></h3>
				<table class="widefat striped">
					<thead><tr><th scope="col"><?php esc_html_e( 'Email', 'h6-extra-email-recipients-for-woocommerce' ); ?></th><th scope="col"><?php esc_html_e( 'Goes to', 'h6-extra-email-recipients-for-woocommerce' ); ?></th><th scope="col"><?php esc_html_e( 'Why', 'h6-extra-email-recipients-for-woocommerce' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( self::simulate( $order ) as $result ) : ?>
						<tr class="<?php echo $result['enabled'] ? '' : 'is-off'; ?>">
							<td>
								<strong><?php echo esc_html( $result['title'] ); ?></strong>
								<br /><span class="description"><?php echo esc_html( $result['customer'] ? __( 'Customer email', 'h6-extra-email-recipients-for-woocommerce' ) : __( 'Staff email', 'h6-extra-email-recipients-for-woocommerce' ) ); ?><?php echo $result['enabled'] ? '' : ' · ' . esc_html__( 'switched off in WooCommerce', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
							</td>
							<td><?php echo $result['recipients'] ? esc_html( implode( ', ', $result['recipients'] ) ) : '<em>' . esc_html__( 'nobody', 'h6-extra-email-recipients-for-woocommerce' ) . '</em>'; ?></td>
							<td>
								<ul class="h6eer-why">
								<?php foreach ( $result['why'] as $row ) : ?>
									<li><code><?php echo esc_html( $row['address'] ); ?></code> <?php echo esc_html( $row['reason'] ); ?></li>
								<?php endforeach; ?>
								</ul>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>

		<div class="h6eer-test-results">
			<h3><?php esc_html_e( 'Check many orders at once', 'h6-extra-email-recipients-for-woocommerce' ); ?></h3>
			<p class="description"><?php esc_html_e( 'Download who every email would go to for your latest orders, as a spreadsheet. Download it before and after a change to your settings or plugins and compare the two.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="h6eer-inline-form">
				<input type="hidden" name="action" value="h6eer_export_recipients" />
				<?php wp_nonce_field( 'h6eer_export_recipients' ); ?>
				<label><?php esc_html_e( 'Latest', 'h6-extra-email-recipients-for-woocommerce' ); ?> <input type="number" name="last" value="50" min="1" max="1000" class="small-text" /> <?php esc_html_e( 'orders', 'h6-extra-email-recipients-for-woocommerce' ); ?></label>
				<button type="submit" class="button"><?php esc_html_e( 'Download CSV', 'h6-extra-email-recipients-for-woocommerce' ); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * An order by its number (which some plugins change) or id.
	 *
	 * @return WC_Order|null
	 */
	public static function find_order( string $typed ) {
		$raw   = trim( $typed );
		$typed = ltrim( $raw, '#' );
		if ( '' === $typed ) { return null; }
		// The number a shop shows can differ from the order id: order number plugins save it in their own meta.
		$keys  = (array) apply_filters( 'h6eer_order_number_meta_keys', [ '_order_number', '_alg_wc_full_custom_order_number', '_alg_wc_custom_order_number', '_order_number_formatted' ] );
		$found = [];
		foreach ( array_unique( array_filter( [ $typed, $raw ] ) ) as $candidate ) {
			foreach ( $keys as $key ) {
				$found = wc_get_orders( [ 'limit' => 1, 'return' => 'ids', 'type' => 'shop_order', 'meta_key' => (string) $key, 'meta_value' => $candidate ] ); // phpcs:ignore WordPress.DB.SlowDBQuery -- a one-off admin lookup.
				if ( $found ) { break 2; }
			}
		}
		$order = $found ? wc_get_order( $found[0] ) : null;
		if ( ! $order && ctype_digit( $typed ) ) {
			$order = wc_get_order( (int) $typed );
		}
		return $order instanceof WC_Order && ! $order instanceof WC_Order_Refund ? $order : null;
	}
}
