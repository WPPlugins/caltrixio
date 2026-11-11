<?php
/**
 * Storefront tracking: loads the Caltrixio SDK with the public key and records
 * browsing activity (Viewed Product) and checkout email capture.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Browser-side tracking. Only the public key is ever printed to the page.
 */
class Caltrixio_Tracker {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_logout', array( __CLASS__, 'logout' ) );
		add_shortcode( 'caltrixio_form', array( __CLASS__, 'form_shortcode' ) );
	}

	/**
	 * [caltrixio_form id="FORM_ID"]: placeholder that the SDK fills with an embedded
	 * signup form designed in Caltrixio. Popups need no shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function form_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => '' ), $atts, 'caltrixio_form' );
		$id   = preg_match( '/^[a-f0-9-]{36}$/', (string) $atts['id'] ) ? $atts['id'] : '';
		if ( '' === $id ) {
			return '';
		}
		return '<div data-caltrixio-form="' . esc_attr( $id ) . '"></div>';
	}

	/**
	 * On logout, forget who this browser was: the anonymous id cookie expires now, and
	 * the next page tells the SDK to clear the identity it keeps in localStorage. On a
	 * shared computer the next visitor's browsing and checkout would otherwise be
	 * credited to the previous customer.
	 */
	public static function logout() {
		$secure = is_ssl();
		setcookie( 'cx_aid', '', time() - HOUR_IN_SECONDS, '/', '', $secure, false );
		setcookie( 'caltrixio_reset', '1', 0, '/', '', $secure, true );
	}

	/**
	 * Whether this page has its tags: enqueued, or printed by caltrixio_tracking_tags().
	 *
	 * @var bool
	 */
	private static $done = false;

	/**
	 * Enqueue the SDK and the page-specific commands.
	 */
	public static function enqueue() {
		if ( is_admin() || self::$done ) {
			return;
		}
		self::$done = true;
		wp_enqueue_script( 'caltrixio-sdk', CALTRIXIO_URL . 'assets/js/caltrixio.js', array(), CALTRIXIO_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_add_inline_script( 'caltrixio-sdk', self::queue(), 'before' );

		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() ) {
			wp_enqueue_script( 'caltrixio-checkout', CALTRIXIO_URL . 'assets/js/caltrixio-checkout.js', array( 'caltrixio-sdk' ), CALTRIXIO_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
		}
	}

	/**
	 * The tags for a page WordPress doesn't build: a template that prints its own HTML
	 * and never calls wp_head() or wp_footer() (a product landing page) gets no enqueued
	 * script, so no Active on Site or Viewed Product. It echoes these before </head>.
	 * Empty when the plugin isn't connected or the page has its tags already.
	 *
	 * The tags are the same for every visitor: such templates often send their own
	 * public cache headers, and a page cached with one shopper's identity would hand it
	 * to everyone. The SDK still knows returning shoppers from their own browser.
	 *
	 * @return string
	 */
	public static function tags() {
		if ( is_admin() || self::$done || ! Caltrixio_Settings::is_connected() ) {
			return '';
		}
		self::$done = true;
		$src = add_query_arg( 'ver', CALTRIXIO_VERSION, CALTRIXIO_URL . 'assets/js/caltrixio.js' );
		return wp_get_inline_script_tag( self::queue( false ) ) . wp_get_script_tag(
			array(
				'src'   => esc_url( $src ),
				'defer' => true,
			)
		);
	}

	/**
	 * The page's commands for the SDK, queued until it loads: init, on a product page
	 * Viewed Product and, when $visitor, this visitor's own: a reset after log out and
	 * who is signed in.
	 *
	 * @param bool $visitor Include the visitor's own commands (pages WordPress builds).
	 * @return string JavaScript.
	 */
	private static function queue( $visitor = true ) {
		$commands   = array();
		$commands[] = array(
			'init',
			array(
				'key'      => Caltrixio_Settings::get( 'public_key' ),
				'endpoint' => Caltrixio_Settings::endpoint(),
			),
		);

		if ( $visitor && ! empty( $_COOKIE['caltrixio_reset'] ) ) {
			$commands[] = array( 'reset' );
			setcookie( 'caltrixio_reset', '', time() - HOUR_IN_SECONDS, '/', '', is_ssl(), true );
		}

		$user = $visitor ? wp_get_current_user() : null;
		if ( $user && $user->exists() ) {
			$commands[] = array(
				'identify',
				array_filter(
					array(
						'email'       => $user->user_email,
						'external_id' => (string) $user->ID,
						'first_name'  => $user->first_name,
						'last_name'   => $user->last_name,
					)
				),
			);
		}

		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$commands[] = array( 'track', 'Viewed Product', Caltrixio_Payloads::product( $product ) );
			}
		}

		// The queue is replayed by the SDK once it loads. wp_json_encode escapes "</script>".
		return 'window._cx=window._cx||[];' . implode(
			'',
			array_map(
				static function ( $c ) {
					return 'window._cx.push(' . wp_json_encode( $c ) . ');';
				},
				$commands
			)
		);
	}
}

if ( ! function_exists( 'caltrixio_tracking_tags' ) ) {
	/**
	 * Caltrixio's tracking tags for a custom template that skips wp_head() and
	 * wp_footer(). Print them before </head>:
	 *
	 *     if ( function_exists( 'caltrixio_tracking_tags' ) ) {
	 *         echo caltrixio_tracking_tags(); // phpcs:ignore WordPress.Security.EscapeOutput
	 *     }
	 *
	 * The tags are the same for every visitor, so a publicly cached page is safe.
	 *
	 * @return string HTML, already escaped.
	 */
	function caltrixio_tracking_tags() {
		return Caltrixio_Tracker::tags();
	}
}
