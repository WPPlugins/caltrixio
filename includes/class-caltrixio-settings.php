<?php
/**
 * Settings page: its own Caltrixio menu in the WordPress admin.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores the connection settings. The secret key is never printed back to the page.
 */
class Caltrixio_Settings {

	const OPTION = 'caltrixio_settings';

	/** Daily report of the plugin's settings to Caltrixio. */
	const REPORT_ACTION = 'caltrixio_report_settings';

	/** The version last reported, so an upgrade reports at once. */
	const REPORTED_OPTION = 'caltrixio_reported_version';

	/**
	 * The settings page's hook suffix, from add_menu_page().
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_old_page' ) );
		// Tell Caltrixio who sends order emails: on every save, after an upgrade and daily.
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'report' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'report' ) );
		add_action( self::REPORT_ACTION, array( __CLASS__, 'report' ) );
		// Cached pages keep what they printed before: clear them when that changes.
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'purge_page_cache' ), 10, 0 );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'purge_on_change' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'schedule_report' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CALTRIXIO_FILE ), array( __CLASS__, 'action_links' ) );
		// options.php checks manage_options by default; the page is for shop managers.
		add_filter(
			'option_page_capability_caltrixio',
			function () {
				return 'manage_woocommerce';
			}
		);
	}

	/**
	 * Defaults that need no translation. The plugin reads them on plugins_loaded
	 * (is_connected() and the feature switches), before WordPress loads translations.
	 */
	const DEFAULTS = array(
		'public_key'     => '',
		'secret_key'     => '',
		'checkout_optin' => 'yes',
		'order_emails'   => 'no',
		'back_in_stock'  => 'yes',
	);

	/**
	 * The default labels, translated: read them on init or later.
	 *
	 * @return array
	 */
	private static function default_labels() {
		return array(
			'optin_label'         => __( 'Email me with news and offers', 'caltrixio' ),
			'back_in_stock_label' => __( 'Email me when it is back in stock', 'caltrixio' ),
		);
	}

	/**
	 * All settings with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$defaults = self::DEFAULTS + self::default_labels();
		$saved    = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	}

	/**
	 * One setting. Translates a default label only when that label is asked for.
	 *
	 * @param string $key Setting name.
	 * @return string
	 */
	public static function get( $key ) {
		$saved = get_option( self::OPTION, array() );
		if ( is_array( $saved ) && array_key_exists( $key, $saved ) ) {
			return (string) $saved[ $key ];
		}
		$defaults = array_key_exists( $key, self::DEFAULTS ) ? self::DEFAULTS : self::default_labels();
		return isset( $defaults[ $key ] ) ? (string) $defaults[ $key ] : '';
	}

	/**
	 * Whether both keys are present.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::get( 'public_key' ) && '' !== self::get( 'secret_key' );
	}

	/**
	 * The Caltrixio API, as the shopper's browser reaches it. Not a setting: every store
	 * uses https://api.caltrixio.com, and only wp-config.php can point a test site elsewhere
	 * (define( 'CALTRIXIO_ENDPOINT', 'http://localhost:8080' )), since this address decides
	 * where the secret key is sent.
	 *
	 * @return string
	 */
	public static function endpoint() {
		$url = defined( 'CALTRIXIO_ENDPOINT' ) ? self::clean_url( CALTRIXIO_ENDPOINT ) : '';
		return '' !== $url ? $url : 'https://api.caltrixio.com';
	}

	/**
	 * The API as this server reaches it: the same address unless wp-config.php defines
	 * CALTRIXIO_SERVER_ENDPOINT (e.g. http://host.docker.internal:8080 in development).
	 *
	 * @return string
	 */
	public static function server_endpoint() {
		$url = defined( 'CALTRIXIO_SERVER_ENDPOINT' ) ? self::clean_url( CALTRIXIO_SERVER_ENDPOINT ) : '';
		return '' !== $url ? $url : self::endpoint();
	}

	/**
	 * The settings page's address.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'admin.php?page=caltrixio' );
	}

	/**
	 * Its own top-level menu, under WooCommerce, with the Caltrixio mark as the icon
	 * (WordPress recolors the SVG to match the admin color scheme).
	 */
	public static function menu() {
		$mark = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 500 500.724"><path fill="#a7aaad" transform="matrix(1,0,0,-1,360.3753,35.83029)" d="M0 0C-16.423-6.563-29.607-16.958-39.559-31.177-49.524-45.409-57.192-60.037-62.568-75.076-67.951-90.128-73.064-109.407-77.903-132.922-84.367-161.919-87.592-185.167-87.592-202.664-87.592-226.744-81.006-245.204-67.816-258.05-54.632-270.91-31.886-277.33 .403-277.33H99.629C138.218-187.019 149.134-86.782 131.285 9.555 130.995 9.658 130.704 9.745 130.415 9.848H60.955C36.736 9.848 16.416 6.563 0 0"/><path fill="#a7aaad" transform="matrix(1,0,0,-1,323.7963,395.0785)" d="M0 0C-107.172 0-160.758 50.204-160.758 150.619-160.758 172.746-157.413 200.83-150.716 234.864-136.466 307.787-113.981 361.172-83.274 395.079-172.12 379.246-255.415 339.226-323.796 279.525-289.36 94.697-160.45-47.539 2.487-105.646 38.539-74.105 69.03-38.457 93.959 0Z"/></svg>';
		self::$hook = (string) add_menu_page(
			__( 'Caltrixio', 'caltrixio' ),
			__( 'Caltrixio', 'caltrixio' ),
			'manage_woocommerce',
			'caltrixio',
			array( __CLASS__, 'render' ),
			'data:image/svg+xml;base64,' . base64_encode( $mark ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- an inline SVG icon.
			'55.8'
		);
	}

	/**
	 * The settings page's stylesheet and, once connected, the script that follows a
	 * historical data sync. Loaded on this page only.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public static function enqueue_admin( $hook_suffix ) {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'caltrixio-admin', CALTRIXIO_URL . 'assets/css/caltrixio-admin.css', array(), CALTRIXIO_VERSION );
		if ( ! self::is_connected() ) {
			return;
		}
		wp_enqueue_script( 'caltrixio-admin', CALTRIXIO_URL . 'assets/js/caltrixio-admin.js', array(), CALTRIXIO_VERSION, array( 'in_footer' => true ) );
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => Caltrixio_Backfill::AJAX,
			'nonce'  => wp_create_nonce( Caltrixio_Backfill::AJAX ),
			'now'    => __( 'Last update just now.', 'caltrixio' ),
		);
		wp_add_inline_script( 'caltrixio-admin', 'var caltrixioAdmin = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Report the settings Caltrixio needs to know about: whether the store handed its
	 * customer order emails over. Caltrixio warns when that disagrees with its live
	 * order-email flows, so customers don't get two copies, or none.
	 */
	public static function report() {
		if ( ! self::is_connected() ) {
			return;
		}
		Caltrixio_Client::queue(
			'/v1/store/settings',
			array(
				'platform'       => 'woocommerce',
				'plugin_version' => CALTRIXIO_VERSION,
				'order_emails'   => 'yes' === self::get( 'order_emails' ),
			)
		);
		update_option( self::REPORTED_OPTION, CALTRIXIO_VERSION, false );
	}

	/**
	 * Settings that change what storefront pages print: the script's key, the checkout
	 * consent checkbox and the back-in-stock form.
	 */
	const PAGE_SETTINGS = array( 'public_key', 'checkout_optin', 'optin_label', 'back_in_stock', 'back_in_stock_label' );

	/**
	 * Clear the page cache when a setting pages print changed.
	 *
	 * @param mixed $old Settings before the save.
	 * @param mixed $new Settings after it.
	 */
	public static function purge_on_change( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();
		foreach ( self::PAGE_SETTINGS as $key ) {
			if ( ( $old[ $key ] ?? null ) !== ( $new[ $key ] ?? null ) ) {
				self::purge_page_cache();
				return;
			}
		}
	}

	/**
	 * Clear the store's page cache, so no page served from it lacks the Caltrixio script
	 * (or still shows old settings): a page cached before the plugin was connected would
	 * never record Active on Site or Viewed Product. Each cache plugin is called only
	 * when it is active; the settings page names the others.
	 */
	public static function purge_page_cache() {
		// These are the cache plugins' own hooks, so they can't carry the Caltrixio prefix.
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache.
		do_action( 'wpfc_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Fastest Cache.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain(); // WP Rocket.
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all(); // W3 Total Cache.
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache(); // WP Super Cache.
		}
	}

	/**
	 * Keep a daily report scheduled, and report at once after an upgrade.
	 */
	public static function schedule_report() {
		if ( ! self::is_connected() || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::REPORT_ACTION, array(), Caltrixio_Client::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::REPORT_ACTION, array(), Caltrixio_Client::GROUP );
		}
		if ( get_option( self::REPORTED_OPTION ) !== CALTRIXIO_VERSION ) {
			self::report();
		}
	}

	/**
	 * Settings > Caltrixio (before 0.7.1) now lives in its own menu: send bookmarks there.
	 */
	public static function redirect_old_page() {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only redirect.
		if ( 'options-general.php' === $pagenow && isset( $_GET['page'] ) && 'caltrixio' === $_GET['page'] ) {
			wp_safe_redirect( self::page_url() );
			exit;
		}
	}

	/**
	 * A "Settings" link under the plugin's name on the Plugins page.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function action_links( $links ) {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'caltrixio' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Settings API registration (handles nonces and capability checks).
	 */
	public static function register() {
		register_setting(
			'caltrixio',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	/**
	 * Whether this WordPress install is a local or development environment
	 * (WP_ENVIRONMENT_TYPE). Only there may the API be reached over plain http.
	 *
	 * @return bool
	 */
	private static function is_dev_environment() {
		$type = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
		return in_array( $type, array( 'local', 'development' ), true );
	}

	/**
	 * Only http(s) URLs; plain http is allowed for local development hosts only, and only
	 * when WordPress itself runs as a local or development environment. Applied to the
	 * wp-config.php overrides.
	 *
	 * @param string $url URL.
	 * @return string Empty when invalid.
	 */
	private static function clean_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		if ( '' === $url ) {
			return '';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( 0 === strpos( $url, 'http://' ) && ( ! self::is_dev_environment() || ! in_array( $host, array( 'localhost', '127.0.0.1', 'host.docker.internal' ), true ) ) ) {
			return '';
		}
		return untrailingslashit( $url );
	}

	/**
	 * Sanitize submitted settings. A blank secret field keeps the stored key.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$current = self::all();
		$input   = is_array( $input ) ? $input : array();
		$out     = $current;
		// Endpoints saved by 0.7.1 and earlier, when they were settings.
		unset( $out['endpoint'], $out['server_endpoint'] );

		$public = isset( $input['public_key'] ) ? sanitize_text_field( wp_unslash( $input['public_key'] ) ) : '';
		if ( '' === $public || preg_match( '/^pk_[a-z0-9]{8,64}$/', $public ) ) {
			$out['public_key'] = $public;
		} else {
			add_settings_error( self::OPTION, 'public_key', __( 'The public key should start with pk_.', 'caltrixio' ) );
		}

		$secret = isset( $input['secret_key'] ) ? sanitize_text_field( wp_unslash( $input['secret_key'] ) ) : '';
		if ( '' !== $secret ) {
			if ( preg_match( '/^sk_[a-z0-9]{8,64}$/', $secret ) ) {
				$out['secret_key'] = $secret;
			} else {
				add_settings_error( self::OPTION, 'secret_key', __( 'The secret key should start with sk_.', 'caltrixio' ) );
			}
		}
		if ( ! empty( $input['clear_secret'] ) ) {
			$out['secret_key'] = '';
		}

		$out['checkout_optin'] = ! empty( $input['checkout_optin'] ) ? 'yes' : 'no';
		if ( isset( $input['optin_label'] ) ) {
			$out['optin_label'] = sanitize_text_field( wp_unslash( $input['optin_label'] ) );
		}
		$out['order_emails'] = ! empty( $input['order_emails'] ) ? 'yes' : 'no';
		$out['back_in_stock'] = ! empty( $input['back_in_stock'] ) ? 'yes' : 'no';
		if ( isset( $input['back_in_stock_label'] ) ) {
			$out['back_in_stock_label'] = sanitize_text_field( wp_unslash( $input['back_in_stock_label'] ) );
		}
		return $out;
	}

	/**
	 * Settings screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$s      = self::all();
		$name   = self::OPTION;
		$status = Caltrixio_Backfill::status();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Caltrixio', 'caltrixio' ); ?></h1>
			<p><?php esc_html_e( 'Find both keys in Caltrixio under Integrations > API keys.', 'caltrixio' ); ?></p>
			<?php settings_errors( self::OPTION ); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'caltrixio' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="caltrixio-public"><?php esc_html_e( 'Public key', 'caltrixio' ); ?></label></th>
						<td><input id="caltrixio-public" class="regular-text code" name="<?php echo esc_attr( $name ); ?>[public_key]" value="<?php echo esc_attr( $s['public_key'] ); ?>" autocomplete="off" />
						<p class="description"><?php esc_html_e( 'Used on your storefront for browsing activity. Safe to expose.', 'caltrixio' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="caltrixio-secret"><?php esc_html_e( 'Secret key', 'caltrixio' ); ?></label></th>
						<td><input id="caltrixio-secret" type="password" class="regular-text code" name="<?php echo esc_attr( $name ); ?>[secret_key]" value="" autocomplete="new-password"
							placeholder="<?php echo esc_attr( '' !== $s['secret_key'] ? __( 'Saved. Leave blank to keep it.', 'caltrixio' ) : 'sk_...' ); ?>" />
						<?php if ( '' !== $s['secret_key'] ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[clear_secret]" value="1" /> <?php esc_html_e( 'Remove saved key', 'caltrixio' ); ?></label>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Used only by this server for orders and consent. Never shown again after saving.', 'caltrixio' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Checkout opt-in', 'caltrixio' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[checkout_optin]" value="1" <?php checked( 'yes', $s['checkout_optin'] ); ?> />
						<?php esc_html_e( 'Show an unchecked marketing consent checkbox at checkout', 'caltrixio' ); ?></label><br />
						<input class="regular-text" name="<?php echo esc_attr( $name ); ?>[optin_label]" value="<?php echo esc_attr( $s['optin_label'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Order emails', 'caltrixio' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[order_emails]" value="1" <?php checked( 'yes', $s['order_emails'] ); ?> />
						<?php esc_html_e( 'Let Caltrixio send order emails to customers instead of WooCommerce', 'caltrixio' ); ?></label>
						<p class="description"><?php esc_html_e( 'Turns off the WooCommerce customer emails for processing, on-hold, completed, cancelled and refunded orders. Turn this on only after the Order confirmation, Shipping confirmation, Order cancelled and Refund confirmation flows are live in Caltrixio, or customers get no order emails. Emails to store staff are not affected.', 'caltrixio' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Back in stock', 'caltrixio' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[back_in_stock]" value="1" <?php checked( 'yes', $s['back_in_stock'] ); ?> />
						<?php esc_html_e( 'Show a "Notify me when it is back" form on sold-out product pages', 'caltrixio' ); ?></label><br />
						<input class="regular-text" name="<?php echo esc_attr( $name ); ?>[back_in_stock_label]" value="<?php echo esc_attr( $s['back_in_stock_label'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Shoppers get an email from the Back in stock flow in Caltrixio when the product is available again. Turn that flow on first.', 'caltrixio' ); ?></p></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Page caching and custom templates', 'caltrixio' ); ?></h2>
			<p><?php esc_html_e( 'Every storefront page loads the Caltrixio script. When you connect or change these settings, the plugin clears LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache and WP Fastest Cache. With another page cache or a CDN that caches pages, clear it yourself after connecting.', 'caltrixio' ); ?></p>
			<p><?php esc_html_e( 'A custom template that prints its own HTML without calling wp_head() and wp_footer(), such as a product landing page, gets no script, so its visits and product views aren\'t recorded. Print the tags before </head> in that template:', 'caltrixio' ); ?></p>
			<p><code>&lt;?php if ( function_exists( 'caltrixio_tracking_tags' ) ) { echo caltrixio_tracking_tags(); } ?&gt;</code></p>

			<?php if ( self::is_connected() ) : ?>
				<h2><?php esc_html_e( 'Historical data', 'caltrixio' ); ?></h2>
				<p><?php esc_html_e( 'Send all customers, the last 24 months of orders and your published products to Caltrixio. Runs in the background in small batches; this page updates by itself.', 'caltrixio' ); ?></p>
				<?php $about = Caltrixio_Backfill::describe( $status ); ?>
				<p id="caltrixio-sync" aria-live="polite">
					<span class="spinner<?php echo $about['running'] ? ' is-active' : ''; ?>"></span>
					<span class="caltrixio-sync__text"><?php echo esc_html( $about['text'] ); ?></span>
					<?php if ( $status['updated'] > 0 ) : ?>
						<span class="description caltrixio-sync__when">
							<?php
							/* translators: %s: time since the last progress, e.g. "2 mins" */
							echo esc_html( sprintf( __( 'Last update %s ago.', 'caltrixio' ), human_time_diff( $status['updated'] ) ) );
							?>
						</span>
					<?php endif; ?>
				</p>
				<p class="description caltrixio-sync__stalled"<?php echo $about['stalled'] ? '' : ' hidden'; ?>>
					<?php esc_html_e( 'No progress for 10 minutes. Background jobs may not be running on this site: check WooCommerce > Status > Scheduled Actions (search for caltrixio) for pending or failed actions.', 'caltrixio' ); ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="caltrixio_backfill" />
					<?php wp_nonce_field( 'caltrixio_backfill' ); ?>
					<?php submit_button( __( 'Sync historical data', 'caltrixio' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
