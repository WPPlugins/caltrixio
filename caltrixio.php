<?php
/**
 * Plugin Name:       Caltrixio for WooCommerce
 * Plugin URI:        https://caltrixio.com
 * Description:       Sends customers, orders and on-site activity to Caltrixio for email marketing automation.
 * Version:           0.7.9
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Caltrixio, Inc.
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       caltrixio
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

define( 'CALTRIXIO_VERSION', '0.7.9' );
define( 'CALTRIXIO_FILE', __FILE__ );
define( 'CALTRIXIO_DIR', plugin_dir_path( __FILE__ ) );
define( 'CALTRIXIO_URL', plugin_dir_url( __FILE__ ) );

// Declare compatibility with High-Performance Order Storage and the Cart/Checkout blocks (Q33).
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CALTRIXIO_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CALTRIXIO_FILE, true );
		}
	}
);

require_once CALTRIXIO_DIR . 'includes/class-caltrixio-settings.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-client.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-payloads.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-tracker.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-events.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-cart-restore.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-catalog.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-alerts.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-coupons.php';
require_once CALTRIXIO_DIR . 'includes/class-caltrixio-backfill.php';

// Pages cached before activation lack the script.
register_activation_hook( CALTRIXIO_FILE, array( 'Caltrixio_Settings', 'purge_page_cache' ) );

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Caltrixio requires WooCommerce to be installed and active.', 'caltrixio' ) . '</p></div>';
				}
			);
			return;
		}
		Caltrixio_Settings::init();
		Caltrixio_Client::init();
		if ( Caltrixio_Settings::is_connected() ) {
			Caltrixio_Tracker::init();
			Caltrixio_Events::init();
			Caltrixio_Cart_Restore::init();
			Caltrixio_Catalog::init();
			Caltrixio_Alerts::init();
			Caltrixio_Coupons::init();
		}
		Caltrixio_Backfill::init();
	}
);
