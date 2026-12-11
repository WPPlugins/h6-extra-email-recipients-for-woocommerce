<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * The settings screen under WooCommerce > H6 Extra Email Recipients.
 */
class H6EER_Admin {

	const PAGE = 'h6-extra-email-recipients';

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'add_menu' ], 80 );
		add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
		add_filter( 'option_page_capability_h6eer_settings', [ __CLASS__, 'option_page_capability' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ], 20 );
	}

	public static function option_page_capability( $cap ) {
		return 'manage_woocommerce';
	}

	public static function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'H6 Extra Email Recipients', 'h6-extra-email-recipients-for-woocommerce' ),
			__( 'H6 Extra Email Recipients', 'h6-extra-email-recipients-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE,
			[ __CLASS__, 'render_page' ]
		);
	}

	public static function register_settings() {
		register_setting( 'h6eer_settings', H6EER_Settings::OPTION_KEY, [
			'type'              => 'array',
			'sanitize_callback' => [ 'H6EER_Settings', 'sanitize' ],
			'default'           => H6EER_Settings::default_options(),
			'show_in_rest'      => false,
			'capability'        => 'manage_woocommerce',
		] );
	}

	public static function enqueue_admin_assets( $hook ) {
		if ( 'woocommerce_page_' . self::PAGE !== $hook ) { return; }
		$deps = wp_style_is( 'woocommerce_admin_styles', 'registered' ) ? [ 'woocommerce_admin_styles' ] : [];
		wp_enqueue_style( 'h6eer-admin', H6EER_PLUGIN_URL . 'assets/css/admin.css', $deps, H6EER_Settings::asset_version( 'assets/css/admin.css' ) );

		$script_deps = [ 'jquery', 'jquery-ui-sortable' ];
		if ( wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
			$script_deps[] = 'wc-enhanced-select';
		}
		wp_enqueue_script( 'h6eer-admin', H6EER_PLUGIN_URL . 'assets/js/admin.js', $script_deps, H6EER_Settings::asset_version( 'assets/js/admin.js' ), true );
		wp_localize_script( 'h6eer-admin', 'H6EER', [
			'i18n' => [
				'confirmRemove' => __( 'Remove this rule? Nothing changes until you save.', 'h6-extra-email-recipients-for-woocommerce' ),
				'confirmLeave'  => __( 'You have unsaved changes.', 'h6-extra-email-recipients-for-woocommerce' ),
				'newRule'       => __( 'New rule', 'h6-extra-email-recipients-for-woocommerce' ),
				'everyOrder'    => __( 'Every order', 'h6-extra-email-recipients-for-woocommerce' ),
				/* translators: %s: list of categories and products. */
				'whenHas'       => __( 'When the order has: %s', 'h6-extra-email-recipients-for-woocommerce' ),
				/* translators: 1: first address, 2: number of other addresses. */
				'andMore'       => __( '%1$s and %2$d more', 'h6-extra-email-recipients-for-woocommerce' ),
				'nobody'        => __( 'Nobody yet', 'h6-extra-email-recipients-for-woocommerce' ),
				/* translators: %s: list of order statuses, such as "Pending payment, Processing, On hold". */
				'statusesSome'  => __( 'Customers can change them while an order is %s. After that they can see them but not change them.', 'h6-extra-email-recipients-for-woocommerce' ),
				'statusesNone'  => __( 'No statuses are ticked, so customers see the addresses but can never change them.', 'h6-extra-email-recipients-for-woocommerce' ),
			],
		] );
	}

	/* ---------------------------------------------------------------- page */

	private static function name( string $path ): string {
		return H6EER_Settings::OPTION_KEY . $path;
	}

	/**
	 * The title and one-line summary for the status card.
	 *
	 * @return array{0:string,1:string}
	 */
	public static function plain_status( array $opts ): array {
		if ( empty( $opts['enabled'] ) ) {
			return [
				__( 'Extra email recipients are switched off', 'h6-extra-email-recipients-for-woocommerce' ),
				__( 'Emails go only to their usual recipients and no extra boxes are shown. Everything you set up here is kept and comes back when you switch it on.', 'h6-extra-email-recipients-for-woocommerce' ),
			];
		}
		$count  = (int) $opts['address_count'];
		$emails = count( array_filter( (array) $opts['customer_emails'] ) );
		$rules  = 0;
		foreach ( (array) $opts['staff_rules'] as $list ) {
			$rules += count( (array) $list );
		}
		/* translators: %d: number of extra addresses. */
		$title = sprintf( _n( 'Customers can add %d extra address', 'Customers can add %d extra addresses', $count, 'h6-extra-email-recipients-for-woocommerce' ), $count );
		$parts = [];
		$parts[] = $emails
			/* translators: %d: number of emails. */
			? sprintf( _n( '%d customer email also goes to them.', '%d customer emails also go to them.', $emails, 'h6-extra-email-recipients-for-woocommerce' ), $emails )
			: __( 'No customer emails go to them yet.', 'h6-extra-email-recipients-for-woocommerce' );
		$parts[] = $rules
			/* translators: %d: number of rules. */
			? sprintf( _n( '%d staff routing rule.', '%d staff routing rules.', $rules, 'h6-extra-email-recipients-for-woocommerce' ), $rules )
			: __( 'No staff routing rules.', 'h6-extra-email-recipients-for-woocommerce' );
		return [ $title, implode( ' ', $parts ) ];
	}

	private static function is_checkout_block_active(): bool {
		if ( ! function_exists( 'wc_get_page_id' ) ) { return false; }
		$checkout_id = wc_get_page_id( 'checkout' );
		if ( ! $checkout_id || $checkout_id <= 0 ) { return false; }
		$post = get_post( $checkout_id );
		return $post && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $post );
	}

	private static function tabs(): array {
		return [
			'customers' => __( 'Customer addresses', 'h6-extra-email-recipients-for-woocommerce' ),
			'emails'    => __( 'Emails', 'h6-extra-email-recipients-for-woocommerce' ),
			'staff'     => __( 'Staff routing', 'h6-extra-email-recipients-for-woocommerce' ),
			'orders'    => __( 'Orders and editing', 'h6-extra-email-recipients-for-woocommerce' ),
			'test'      => __( 'Try it out', 'h6-extra-email-recipients-for-woocommerce' ),
		];
	}

	private static function render_tab_nav( string $active ): void {
		?>
		<div class="h6eer-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Extra email recipients settings', 'h6-extra-email-recipients-for-woocommerce' ); ?>">
			<?php foreach ( self::tabs() as $key => $label ) : ?>
				<button type="button" class="h6eer-tab<?php echo $active === $key ? ' is-active' : ''; ?>" id="h6eer-tab-<?php echo esc_attr( $key ); ?>" data-tab="<?php echo esc_attr( $key ); ?>" role="tab" aria-controls="h6eer-panel-<?php echo esc_attr( $key ); ?>" aria-selected="<?php echo $active === $key ? 'true' : 'false'; ?>" tabindex="<?php echo $active === $key ? '0' : '-1'; ?>"><?php echo esc_html( $label ); ?></button>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function panel_open( string $key, string $active ): void {
		echo '<div class="h6eer-tab-panel" id="h6eer-panel-' . esc_attr( $key ) . '" role="tabpanel" aria-labelledby="h6eer-tab-' . esc_attr( $key ) . '" tabindex="0"' . ( $active === $key ? '' : ' hidden' ) . '>';
	}

	private static function panel_head( string $title, string $sentence ): void {
		echo '<div class="h6eer-panel-head"><div><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $sentence ) . '</p></div></div>';
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		H6EER_Settings::flush_cache();
		$opts = H6EER_Settings::get_options();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$active = isset( $_GET['h6eer_tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['h6eer_tab'] ) ) : 'customers';
		if ( ! isset( self::tabs()[ $active ] ) ) { $active = 'customers'; }
		[ $title, $sentence ] = self::plain_status( $opts );
		?>
		<div class="wrap h6eer-wrap">
			<h1><?php esc_html_e( 'H6 Extra Email Recipients', 'h6-extra-email-recipients-for-woocommerce' ); ?></h1>

			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only. ?>
			<?php if ( isset( $_GET['settings-updated'] ) ) : ?>
				<?php if ( get_settings_errors( H6EER_Settings::OPTION_KEY ) ) : ?>
					<?php settings_errors( H6EER_Settings::OPTION_KEY ); ?>
				<?php else : ?>
					<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Your changes are saved.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( self::is_checkout_block_active() && ! empty( $opts['show_checkout'] ) ) : ?>
				<div class="notice notice-warning">
					<p><?php esc_html_e( 'Your checkout page uses the newer block checkout. The extra boxes are only added to the classic checkout, so customers will not see them at checkout yet. To show them, edit your Checkout page and switch it to the classic checkout. Emails, My Account and editing after the order work either way.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="options.php" id="h6eer-settings-form">
				<?php settings_fields( 'h6eer_settings' ); ?>

				<div class="h6eer-status-card <?php echo empty( $opts['enabled'] ) ? 'is-disabled' : 'is-enabled'; ?>">
					<span class="h6eer-status-icon dashicons <?php echo empty( $opts['enabled'] ) ? 'dashicons-hidden' : 'dashicons-email-alt'; ?>" aria-hidden="true"></span>
					<div class="h6eer-status-copy">
						<strong><?php echo esc_html( $title ); ?></strong>
						<p><?php echo esc_html( $sentence ); ?></p>
						<p class="h6eer-status-links">
							<button type="button" class="button-link h6eer-go-tab" data-tab="test"><?php esc_html_e( 'See who gets each email', 'h6-extra-email-recipients-for-woocommerce' ); ?></button>
							<span aria-hidden="true">·</span>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ); ?>"><?php esc_html_e( 'WooCommerce email settings', 'h6-extra-email-recipients-for-woocommerce' ); ?></a>
						</p>
					</div>
					<div class="h6eer-status-toggle">
						<input type="hidden" name="<?php echo esc_attr( self::name( '[enabled]' ) ); ?>" value="0" />
						<label class="h6eer-switch">
							<input type="checkbox" name="<?php echo esc_attr( self::name( '[enabled]' ) ); ?>" value="1" <?php checked( (int) $opts['enabled'], 1 ); ?> />
							<span class="h6eer-switch-ui" aria-hidden="true"></span>
							<span class="h6eer-switch-text"><?php esc_html_e( 'Extra recipients', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						</label>
					</div>
				</div>

				<?php self::render_tab_nav( $active ); ?>

				<?php self::panel_open( 'customers', $active ); ?>
					<?php self::render_customers_panel( $opts ); ?>
				</div>
				<?php self::panel_open( 'emails', $active ); ?>
					<?php self::render_emails_panel( $opts ); ?>
				</div>
				<?php self::panel_open( 'staff', $active ); ?>
					<?php self::render_staff_panel( $opts ); ?>
				</div>
				<?php self::panel_open( 'orders', $active ); ?>
					<?php self::render_orders_panel( $opts ); ?>
				</div>

			</form>

			<?php self::panel_open( 'test', $active ); ?>
				<?php H6EER_Tester::render(); ?>
			</div>

			<?php // Outside the settings form so Try it out's own forms can sit above it; the button names the form it saves. ?>
			<div class="h6eer-save-bar">
				<?php submit_button( __( 'Save changes', 'h6-extra-email-recipients-for-woocommerce' ), 'primary', 'submit', false, [ 'form' => 'h6eer-settings-form' ] ); ?>
				<span class="h6eer-unsaved" hidden><?php esc_html_e( 'You have unsaved changes', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
			</div>

			<script type="text/template" id="h6eer-rule-template">
				<?php self::render_rule_row( '{{email}}', '{{i}}', [ 'recipients' => '', 'categories' => [], 'products' => [] ], true ); ?>
			</script>
		</div>
		<?php
	}

	/* ------------------------------------------------------ Customer addresses */

	private static function render_customers_panel( array $opts ): void {
		self::panel_head(
			__( 'Customer addresses', 'h6-extra-email-recipients-for-woocommerce' ),
			__( 'Let customers add other people, such as a colleague or their accounts team, who also get the emails about their orders.', 'h6-extra-email-recipients-for-woocommerce' )
		);

		$provided = [];
		if ( ! empty( $opts['enabled'] ) && ! empty( $opts['show_checkout'] ) && function_exists( 'WC' ) && WC()->checkout() ) {
			WC()->checkout()->get_checkout_fields();
			$provided = H6EER_Customer::$provided_elsewhere;
		}
		?>
		<div class="h6eer-grid">
			<label class="h6eer-control h6eer-control--narrow">
				<span class="h6eer-control-label"><?php esc_html_e( 'How many extra addresses', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
				<select name="<?php echo esc_attr( self::name( '[address_count]' ) ); ?>" class="h6eer-address-count">
					<?php for ( $i = 1; $i <= H6EER_Settings::MAX_ADDRESSES; $i++ ) : ?>
						<option value="<?php echo esc_attr( (string) $i ); ?>" <?php selected( (int) $opts['address_count'], $i ); ?>><?php echo esc_html( (string) $i ); ?></option>
					<?php endfor; ?>
				</select>
				<span class="description"><?php esc_html_e( 'Not counting the customer’s own email address.', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
			</label>
		</div>

		<h3 class="h6eer-sub h6eer-sub--spaced"><?php esc_html_e( 'The boxes', 'h6-extra-email-recipients-for-woocommerce' ); ?></h3>
		<ul class="h6eer-field-list">
			<?php for ( $n = 2; $n <= H6EER_Settings::MAX_ADDRESSES + 1; $n++ ) : ?>
				<li class="h6eer-row h6eer-address-row" data-position="<?php echo esc_attr( (string) ( $n - 1 ) ); ?>"<?php echo $n - 1 > (int) $opts['address_count'] ? ' hidden' : ''; ?>>
					<div class="h6eer-row-main h6eer-row-main--address">
						<span class="h6eer-row-number" aria-hidden="true"><?php echo esc_html( (string) ( $n - 1 ) ); ?></span>
						<label class="h6eer-control">
							<?php /* translators: %d: which extra address, such as 1. */ ?>
							<span class="h6eer-control-label"><?php echo esc_html( sprintf( __( 'Label for extra address %d', 'h6-extra-email-recipients-for-woocommerce' ), $n - 1 ) ); ?></span>
							<input type="text" name="<?php echo esc_attr( self::name( '[labels][' . $n . ']' ) ); ?>" value="<?php echo esc_attr( (string) ( $opts['labels'][ $n ] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( H6EER_Settings::default_label( $n ) ); ?>" />
							<?php /* translators: %s: the name the address is saved under. */ ?>
							<span class="description"><?php echo esc_html( sprintf( __( 'For example “Accounts team email”. Saved on orders as %s.', 'h6-extra-email-recipients-for-woocommerce' ), $opts['key_prefix'] . $n ) ); ?></span>
						</label>
						<?php $required = H6EER_Settings::is_required( $n, $opts ); ?>
						<label class="h6eer-toggle h6eer-toggle--required">
							<input type="hidden" name="<?php echo esc_attr( self::name( '[required][' . $n . ']' ) ); ?>" value="0" />
							<?php /* translators: %d: which extra address, such as 1. */ ?>
							<input type="checkbox" class="h6eer-text-box" name="<?php echo esc_attr( self::name( '[required][' . $n . ']' ) ); ?>" value="1" aria-label="<?php echo esc_attr( sprintf( __( 'Customers must fill in extra address %d', 'h6-extra-email-recipients-for-woocommerce' ), $n - 1 ) ); ?>" <?php checked( $required ); ?> />
							<span class="h6eer-toggle-ui" aria-hidden="true"></span>
							<span class="h6eer-toggle-text" aria-hidden="true" data-on="<?php esc_attr_e( 'Must be filled in', 'h6-extra-email-recipients-for-woocommerce' ); ?>" data-off="<?php esc_attr_e( 'Optional', 'h6-extra-email-recipients-for-woocommerce' ); ?>"><?php echo $required ? esc_html__( 'Must be filled in', 'h6-extra-email-recipients-for-woocommerce' ) : esc_html__( 'Optional', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						</label>
					</div>
					<?php if ( in_array( $n, $provided, true ) ) : ?>
						<p class="h6eer-row-note"><?php esc_html_e( 'Your checkout fields plugin already provides this box at checkout, so its label and position are set there. This plugin still saves, remembers and emails it.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p>
					<?php endif; ?>
				</li>
			<?php endfor; ?>
		</ul>

		<h3 class="h6eer-sub h6eer-sub--spaced"><?php esc_html_e( 'Where they are shown', 'h6-extra-email-recipients-for-woocommerce' ); ?></h3>
		<ul class="h6eer-field-list">
			<?php
			$shown  = __( 'Shown', 'h6-extra-email-recipients-for-woocommerce' );
			$hidden = __( 'Hidden', 'h6-extra-email-recipients-for-woocommerce' );
			self::open_toggle_row( 'show_checkout', $opts, __( 'At checkout', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Under the email address in the billing details. Classic checkout only.', 'h6-extra-email-recipients-for-woocommerce' ), $shown, $hidden );
			echo '</li>';
			self::open_toggle_row( 'show_account', $opts, __( 'In My Account > Account details', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Customers change the addresses used for their next orders.', 'h6-extra-email-recipients-for-woocommerce' ), $shown, $hidden );
			echo '</li>';
			self::open_toggle_row( 'show_order_view', $opts, __( 'When viewing an order in My Account', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Shows who else is told about the order. Who can change them there is set on the Orders and editing tab.', 'h6-extra-email-recipients-for-woocommerce' ), $shown, $hidden );
			echo '</li>';
			self::open_toggle_row( 'show_profile', $opts, __( 'On the customer’s profile in wp-admin', 'h6-extra-email-recipients-for-woocommerce' ), __( 'In the “Customer billing address” section, so staff can change them.', 'h6-extra-email-recipients-for-woocommerce' ), $shown, $hidden );
			echo '</li>';
			?>
		</ul>

		<h3 class="h6eer-sub h6eer-sub--spaced"><?php esc_html_e( 'Remembering', 'h6-extra-email-recipients-for-woocommerce' ); ?></h3>
		<ul class="h6eer-field-list">
			<?php
			$on  = __( 'On', 'h6-extra-email-recipients-for-woocommerce' );
			$off = __( 'Off', 'h6-extra-email-recipients-for-woocommerce' );
			self::open_toggle_row( 'remember_on_account', $opts, __( 'Remember for next time', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Saves the addresses a logged-in customer enters at checkout on their account.', 'h6-extra-email-recipients-for-woocommerce' ), $on, $off );
			echo '</li>';
			self::open_toggle_row( 'prefill_checkout', $opts, __( 'Fill in saved addresses at checkout', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Returning customers see the addresses they used last time already in the boxes. Switch off to always start with empty boxes.', 'h6-extra-email-recipients-for-woocommerce' ), $on, $off );
			echo '</li>';
			?>
		</ul>

		<details class="h6eer-more h6eer-more--spaced">
			<summary><span class="h6eer-more-title"><?php esc_html_e( 'Where the addresses are saved', 'h6-extra-email-recipients-for-woocommerce' ); ?></span><span class="h6eer-more-summary"><code><?php echo esc_html( $opts['key_prefix'] ); ?>2</code></span></summary>
			<div class="h6eer-more-body">
				<p class="description"><?php esc_html_e( 'Only change these when moving from another plugin or when told to. Exports and other plugins read the addresses by these names.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p>
				<div class="h6eer-grid">
					<label class="h6eer-control">
						<span class="h6eer-control-label"><?php esc_html_e( 'Saved under', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						<input type="text" class="code" name="<?php echo esc_attr( self::name( '[key_prefix]' ) ); ?>" value="<?php echo esc_attr( $opts['key_prefix'] ); ?>" pattern="[a-z0-9_]+" maxlength="40" />
						<?php /* translators: 1: example name for the first extra address, 2: for the second. */ ?>
						<span class="description"><?php echo esc_html( sprintf( __( 'The first extra address is saved as %1$s, the second as %2$s and so on.', 'h6-extra-email-recipients-for-woocommerce' ), $opts['key_prefix'] . '2', $opts['key_prefix'] . '3' ) ); ?></span>
					</label>
					<label class="h6eer-control">
						<span class="h6eer-control-label"><?php esc_html_e( 'Other names for this answer', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						<textarea rows="2" class="code" name="<?php echo esc_attr( self::name( '[legacy_prefixes]' ) ); ?>"><?php echo esc_textarea( implode( "\n", (array) $opts['legacy_prefixes'] ) ); ?></textarea>
						<span class="description"><?php esc_html_e( 'Older names to read when an order has nothing under the current one, one per line. Added for you when you change “Saved under”, so past orders keep their addresses. Nothing is ever renamed or deleted.', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
					</label>
				</div>
			</div>
		</details>
		<?php
	}

	private static function checkbox( string $key, array $opts, string $label, string $help = '' ): void {
		?>
		<label class="h6eer-check h6eer-check--block">
			<input type="hidden" name="<?php echo esc_attr( self::name( '[' . $key . ']' ) ); ?>" value="0" />
			<input type="checkbox" name="<?php echo esc_attr( self::name( '[' . $key . ']' ) ); ?>" value="1" <?php checked( ! empty( $opts[ $key ] ) ); ?> />
			<span><strong><?php echo esc_html( $label ); ?></strong><?php if ( '' !== $help ) : ?><span class="description"><?php echo esc_html( $help ); ?></span><?php endif; ?></span>
		</label>
		<?php
	}

	/* ---------------------------------------------------------------- Emails */

	private static function render_emails_panel( array $opts ): void {
		self::panel_head(
			__( 'Emails', 'h6-extra-email-recipients-for-woocommerce' ),
			__( 'Choose which customer emails also go to the extra addresses. Emails added by other plugins are listed too.', 'h6-extra-email-recipients-for-woocommerce' )
		);
		$all = H6EER_Emails::all();
		?>
		<ul class="h6eer-field-list">
			<?php foreach ( $all['customer'] as $id => $title ) : ?>
				<?php
				$allowed = H6EER_Emails::allowed( $id );
				$on      = $allowed && ! empty( $opts['customer_emails'][ $id ] );
				$email   = H6EER_Emails::get_email( $id );
				?>
				<li class="h6eer-row<?php echo $on ? '' : ' is-off'; ?>">
					<div class="h6eer-row-main h6eer-row-main--email">
						<div class="h6eer-row-text">
							<strong class="h6eer-field-title"><?php echo esc_html( $title ); ?></strong>
							<span class="h6eer-row-sub">
								<?php
								if ( ! $allowed ) {
									esc_html_e( 'Account security email: only ever goes to the account holder.', 'h6-extra-email-recipients-for-woocommerce' );
								} else {
									echo esc_html( $email && $email->get_description() ? wp_strip_all_tags( $email->get_description() ) : $id );
								}
								?>
							</span>
						</div>
						<span class="h6eer-tags">
							<?php if ( $email && ! $email->is_enabled() ) : ?>
								<span class="h6eer-tag is-muted"><?php esc_html_e( 'Switched off in WooCommerce', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
							<?php endif; ?>
						</span>
						<?php if ( $allowed ) : ?>
							<label class="h6eer-toggle">
								<input type="hidden" name="<?php echo esc_attr( self::name( '[customer_emails][' . $id . ']' ) ); ?>" value="0" />
								<input type="checkbox" class="h6eer-enabled-box" name="<?php echo esc_attr( self::name( '[customer_emails][' . $id . ']' ) ); ?>" value="1" <?php checked( $on ); ?> />
								<span class="h6eer-toggle-ui" aria-hidden="true"></span>
								<span class="h6eer-toggle-text" data-on="<?php esc_attr_e( 'Also to extra addresses', 'h6-extra-email-recipients-for-woocommerce' ); ?>" data-off="<?php esc_attr_e( 'Customer only', 'h6-extra-email-recipients-for-woocommerce' ); ?>"><?php echo $on ? esc_html__( 'Also to extra addresses', 'h6-extra-email-recipients-for-woocommerce' ) : esc_html__( 'Customer only', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
							</label>
						<?php else : ?>
							<span class="h6eer-toggle-text"><?php esc_html_e( 'Customer only', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						<?php endif; ?>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
		<p class="h6eer-panel-foot description"><?php esc_html_e( 'Staff emails such as “New order” are set on the Staff routing tab.', 'h6-extra-email-recipients-for-woocommerce' ); ?></p>
		<?php
	}

	/* --------------------------------------------------------- Staff routing */

	private static function render_staff_panel( array $opts ): void {
		self::panel_head(
			__( 'Staff routing', 'h6-extra-email-recipients-for-woocommerce' ),
			__( 'Send staff emails to extra people, such as each warehouse for the orders it handles. A rule with no products or categories applies to every order.', 'h6-extra-email-recipients-for-woocommerce' )
		);
		$all = H6EER_Emails::all();
		echo '<input type="hidden" name="' . esc_attr( self::name( '[staff_rules][__none]' ) ) . '" value="" />';
		foreach ( $all['staff'] as $id => $title ) {
			$rules = (array) ( $opts['staff_rules'][ $id ] ?? [] );
			?>
			<section class="h6eer-email-rules" data-email="<?php echo esc_attr( $id ); ?>">
				<div class="h6eer-subhead">
					<div>
						<h3><?php echo esc_html( $title ); ?></h3>
						<span class="h6eer-row-sub"><?php echo esc_html( $rules ? sprintf( /* translators: %d: number of rules. */ _n( '%d rule', '%d rules', count( $rules ), 'h6-extra-email-recipients-for-woocommerce' ), count( $rules ) ) : __( 'No rules: goes to its usual recipients only', 'h6-extra-email-recipients-for-woocommerce' ) ); ?></span>
					</div>
					<button type="button" class="button h6eer-add-rule" data-email="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Add a rule', 'h6-extra-email-recipients-for-woocommerce' ); ?></button>
				</div>
				<ul class="h6eer-field-list h6eer-rule-list"<?php echo $rules ? '' : ' hidden'; ?>>
					<?php foreach ( array_values( $rules ) as $i => $rule ) : ?>
						<?php self::render_rule_row( $id, (string) $i, $rule, false ); ?>
					<?php endforeach; ?>
				</ul>
			</section>
			<?php
		}
	}

	/** @return array<int,string> Category id => name with its parents, such as "Regions › North". */
	private static function category_choices(): array {
		static $out = null;
		if ( null !== $out ) { return $out; }
		$out   = [];
		$terms = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
		if ( is_wp_error( $terms ) ) { return $out; }
		$by_id = [];
		foreach ( $terms as $term ) { $by_id[ $term->term_id ] = $term; }
		foreach ( $terms as $term ) {
			$names  = [ $term->name ];
			$parent = (int) $term->parent;
			$guard  = 0;
			while ( $parent && isset( $by_id[ $parent ] ) && $guard++ < 20 ) {
				array_unshift( $names, $by_id[ $parent ]->name );
				$parent = (int) $by_id[ $parent ]->parent;
			}
			$out[ (int) $term->term_id ] = implode( ' › ', $names );
		}
		asort( $out );
		return $out;
	}

	private static function render_rule_row( string $email_id, string $i, array $rule, bool $is_new ): void {
		$base       = self::name( '[staff_rules][' . $email_id . '][' . $i . ']' );
		$recipients = H6EER_Addresses::split( (string) ( $rule['recipients'] ?? '' ) );
		$title      = $recipients ? ( count( $recipients ) > 1 ? sprintf( /* translators: 1: first address, 2: number of other addresses. */ __( '%1$s and %2$d more', 'h6-extra-email-recipients-for-woocommerce' ), $recipients[0], count( $recipients ) - 1 ) : $recipients[0] ) : __( 'New rule', 'h6-extra-email-recipients-for-woocommerce' );
		$sub        = H6EER_Rules::describe( [ 'categories' => $rule['categories'] ?? [], 'products' => $rule['products'] ?? [] ] );
		$categories = array_map( 'intval', (array) ( $rule['categories'] ?? [] ) );
		?>
		<li class="h6eer-row h6eer-rule<?php echo $is_new ? ' is-new is-editing' : ''; ?>">
			<div class="h6eer-row-main">
				<span class="h6eer-handle" title="<?php esc_attr_e( 'Drag to move', 'h6-extra-email-recipients-for-woocommerce' ); ?>" aria-hidden="true"></span>
				<div class="h6eer-row-text">
					<strong class="h6eer-field-title"><?php echo esc_html( $title ); ?></strong>
					<span class="h6eer-row-sub"><?php echo esc_html( $sub ); ?></span>
				</div>
				<span class="h6eer-tags">
					<?php if ( ! $categories && empty( $rule['products'] ) ) : ?>
						<span class="h6eer-tag is-info"><?php esc_html_e( 'Always', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
					<?php endif; ?>
				</span>
				<button type="button" class="button h6eer-edit-toggle" aria-expanded="<?php echo $is_new ? 'true' : 'false'; ?>"><?php esc_html_e( 'Edit', 'h6-extra-email-recipients-for-woocommerce' ); ?></button>
			</div>
			<div class="h6eer-editor"<?php echo $is_new ? '' : ' hidden'; ?>>
				<input type="hidden" class="h6eer-delete" name="<?php echo esc_attr( $base . '[delete]' ); ?>" value="0" />
				<div class="h6eer-basics">
					<label class="h6eer-control h6eer-control--wide">
						<span class="h6eer-control-label"><?php esc_html_e( 'Also send to', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						<textarea rows="2" class="h6eer-recipients" name="<?php echo esc_attr( $base . '[recipients]' ); ?>" placeholder="<?php esc_attr_e( 'warehouse@example.com, manager@example.com', 'h6-extra-email-recipients-for-woocommerce' ); ?>"><?php echo esc_textarea( implode( ', ', $recipients ) ); ?></textarea>
						<span class="description"><?php esc_html_e( 'One or more email addresses, separated by commas.', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
					</label>
					<label class="h6eer-control">
						<span class="h6eer-control-label"><?php esc_html_e( 'When the order has a product in', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						<select multiple="multiple" class="h6eer-categories<?php echo $is_new ? ' h6eer-plain-select' : ' wc-enhanced-select'; ?>" name="<?php echo esc_attr( $base . '[categories][]' ); ?>" data-placeholder="<?php esc_attr_e( 'Any category', 'h6-extra-email-recipients-for-woocommerce' ); ?>">
							<?php foreach ( self::category_choices() as $term_id => $name ) : ?>
								<option value="<?php echo esc_attr( (string) $term_id ); ?>" <?php selected( in_array( $term_id, $categories, true ) ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
						<span class="description"><?php esc_html_e( 'Includes the categories inside them.', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
					</label>
					<label class="h6eer-control">
						<span class="h6eer-control-label"><?php esc_html_e( 'Or one of these products', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
						<select multiple="multiple" class="h6eer-products<?php echo $is_new ? ' h6eer-plain-product-search' : ' wc-product-search'; ?>" name="<?php echo esc_attr( $base . '[products][]' ); ?>" data-action="woocommerce_json_search_products_and_variations" data-placeholder="<?php esc_attr_e( 'Search for a product…', 'h6-extra-email-recipients-for-woocommerce' ); ?>">
							<?php foreach ( (array) ( $rule['products'] ?? [] ) as $product_id ) : ?>
								<?php $product = wc_get_product( (int) $product_id ); ?>
								<option value="<?php echo esc_attr( (string) (int) $product_id ); ?>" selected="selected"><?php echo esc_html( $product ? wp_strip_all_tags( $product->get_formatted_name() ) : '#' . (int) $product_id ); ?></option>
							<?php endforeach; ?>
						</select>
						<span class="description"><?php esc_html_e( 'A product includes all its variations.', 'h6-extra-email-recipients-for-woocommerce' ); ?></span>
					</label>
				</div>
				<div class="h6eer-editor-footer">
					<button type="button" class="button h6eer-done-edit"><?php esc_html_e( 'Close', 'h6-extra-email-recipients-for-woocommerce' ); ?></button>
					<button type="button" class="button-link button-link-delete h6eer-remove-rule"><?php esc_html_e( 'Remove this rule', 'h6-extra-email-recipients-for-woocommerce' ); ?></button>
				</div>
			</div>
		</li>
		<?php
	}

	/* ---------------------------------------------------- Orders and editing */

	private static function render_orders_panel( array $opts ): void {
		self::panel_head(
			__( 'Orders and editing', 'h6-extra-email-recipients-for-woocommerce' ),
			__( 'Who can change the extra addresses after an order is placed. Every change is noted on the order, and counts for every email sent after it.', 'h6-extra-email-recipients-for-woocommerce' )
		);
		$statuses = [];
		foreach ( wc_get_order_statuses() as $status => $label ) {
			$statuses[ H6EER_Settings::strip_wc( $status ) ] = $label;
		}
		$ticked = array_values( array_intersect_key( $statuses, array_flip( (array) $opts['edit_statuses'] ) ) );
		?>
		<h3 class="h6eer-sub"><?php esc_html_e( 'Who can change them', 'h6-extra-email-recipients-for-woocommerce' ); ?></h3>
		<ul class="h6eer-field-list">
			<?php self::open_toggle_row( 'edit_customer', $opts, __( 'Customers, in My Account', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Logged-in customers change them when viewing one of their own orders.', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Allowed', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Not allowed', 'h6-extra-email-recipients-for-woocommerce' ) ); ?>
				<div class="h6eer-row-body"<?php echo empty( $opts['edit_customer'] ) ? ' hidden' : ''; ?>>
					<fieldset class="h6eer-control">
						<legend class="h6eer-control-label"><?php esc_html_e( 'While the order is…', 'h6-extra-email-recipients-for-woocommerce' ); ?></legend>
						<input type="hidden" name="<?php echo esc_attr( self::name( '[edit_statuses][]' ) ); ?>" value="" />
						<div class="h6eer-status-grid">
							<?php foreach ( $statuses as $status => $label ) : ?>
								<label class="h6eer-check">
									<input type="checkbox" class="h6eer-status-box" name="<?php echo esc_attr( self::name( '[edit_statuses][]' ) ); ?>" value="<?php echo esc_attr( $status ); ?>" data-label="<?php echo esc_attr( $label ); ?>" <?php checked( in_array( $status, (array) $opts['edit_statuses'], true ) ); ?> />
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
						</div>
						<p class="h6eer-status-summary<?php echo $ticked ? '' : ' is-warning'; ?>" aria-live="polite"><?php echo esc_html( self::status_summary( $ticked ) ); ?></p>
					</fieldset>
					<?php self::checkbox( 'remember_for_next_order', $opts, __( 'Tick “Also use these for my next orders” to start with', 'h6-extra-email-recipients-for-woocommerce' ), __( 'When ticked, a change on an order is also saved on the customer’s account. Customers can untick it.', 'h6-extra-email-recipients-for-woocommerce' ) ); ?>
				</div>
			</li>
			<?php self::open_toggle_row( 'edit_staff', $opts, __( 'Staff, on the order screen', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Under the billing address, saved with the order’s Update button. “Load billing address” fills them in from the customer’s account.', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Allowed', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Not allowed', 'h6-extra-email-recipients-for-woocommerce' ) ); ?>
			</li>
		</ul>

		<h3 class="h6eer-sub h6eer-sub--spaced"><?php esc_html_e( 'Orders list', 'h6-extra-email-recipients-for-woocommerce' ); ?></h3>
		<ul class="h6eer-field-list">
			<?php self::open_toggle_row( 'orders_column', $opts, __( '“Extra recipients” column', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Shows each order’s extra addresses in WooCommerce > Orders.', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Shown', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Hidden', 'h6-extra-email-recipients-for-woocommerce' ) ); ?>
			</li>
			<?php self::open_toggle_row( 'orders_search', $opts, __( 'Search by extra address', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Searching the orders list also finds orders by their extra addresses.', 'h6-extra-email-recipients-for-woocommerce' ), __( 'On', 'h6-extra-email-recipients-for-woocommerce' ), __( 'Off', 'h6-extra-email-recipients-for-woocommerce' ) ); ?>
			</li>
		</ul>
		<?php
	}

	/**
	 * Start a list row with a title, a line of help and an on/off switch for one setting.
	 * The caller adds anything that belongs under it and closes the </li>.
	 */
	private static function open_toggle_row( string $key, array $opts, string $title, string $sub, string $on_text, string $off_text ): void {
		$on = ! empty( $opts[ $key ] );
		$id = 'h6eer-row-' . $key;
		?>
		<li class="h6eer-row<?php echo $on ? '' : ' is-off'; ?>">
			<div class="h6eer-row-main h6eer-row-main--setting">
				<div class="h6eer-row-text">
					<strong class="h6eer-field-title" id="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></strong>
					<span class="h6eer-row-sub"><?php echo esc_html( $sub ); ?></span>
				</div>
				<label class="h6eer-toggle">
					<input type="hidden" name="<?php echo esc_attr( self::name( '[' . $key . ']' ) ); ?>" value="0" />
					<input type="checkbox" class="h6eer-enabled-box" name="<?php echo esc_attr( self::name( '[' . $key . ']' ) ); ?>" value="1" aria-labelledby="<?php echo esc_attr( $id ); ?>" <?php checked( $on ); ?> />
					<span class="h6eer-toggle-ui" aria-hidden="true"></span>
					<span class="h6eer-toggle-text" aria-hidden="true" data-on="<?php echo esc_attr( $on_text ); ?>" data-off="<?php echo esc_attr( $off_text ); ?>"><?php echo esc_html( $on ? $on_text : $off_text ); ?></span>
				</label>
			</div>
		<?php
	}

	/** The sentence under the order statuses, from the ticked status names. */
	private static function status_summary( array $labels ): string {
		if ( ! $labels ) {
			return __( 'No statuses are ticked, so customers see the addresses but can never change them.', 'h6-extra-email-recipients-for-woocommerce' );
		}
		/* translators: %s: list of order statuses, such as "Pending payment, Processing, On hold". */
		return sprintf( __( 'Customers can change them while an order is %s. After that they can see them but not change them.', 'h6-extra-email-recipients-for-woocommerce' ), implode( ', ', $labels ) );
	}
}
