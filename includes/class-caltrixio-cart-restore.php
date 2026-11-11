<?php
/**
 * Cart restore links (Q68). Abandoned checkout emails link here instead of the bare
 * checkout URL, so a shopper who left on a laptop and opens the email on a phone gets
 * the same cart back.
 *
 * The link carries a random token (the cart snapshot is stored server-side for 7 days)
 * and an HMAC of it. It only restores products; it never logs anyone in and carries
 * no personal data.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Saves cart snapshots and restores them from signed links.
 */
class Caltrixio_Cart_Restore {

	const PARAM_TOKEN = 'cx_cart';
	const PARAM_SIG   = 'cx_sig';
	const TTL         = 7 * DAY_IN_SECONDS;
	const MAX_LINES   = 50;

	/**
	 * True while a saved cart is being rebuilt (suppresses Added to Cart events).
	 *
	 * @var bool
	 */
	public static $restoring = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		// Before Caltrixio_Events::started_checkout (priority 10) so the restored
		// checkout is not reported as a new one in the same request.
		add_action( 'template_redirect', array( __CLASS__, 'maybe_restore' ), 5 );
	}

	/**
	 * Link that restores the current cart, or the plain checkout URL when the cart is empty.
	 * One snapshot per cart contents per session.
	 *
	 * @return string
	 */
	public static function link() {
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return wc_get_checkout_url();
		}
		$hash  = WC()->cart->get_cart_hash();
		$saved = WC()->session ? WC()->session->get( 'caltrixio_restore' ) : null;
		if ( is_array( $saved ) && isset( $saved['hash'], $saved['token'] ) && $saved['hash'] === $hash && get_transient( self::key( $saved['token'] ) ) ) {
			$token = $saved['token'];
		} else {
			$token = wp_generate_password( 32, false, false );
			set_transient( self::key( $token ), self::snapshot(), self::TTL );
			if ( WC()->session ) {
				WC()->session->set( 'caltrixio_restore', array( 'hash' => $hash, 'token' => $token ) );
			}
		}
		return add_query_arg(
			array(
				self::PARAM_TOKEN => $token,
				self::PARAM_SIG   => self::sign( $token ),
			),
			wc_get_checkout_url()
		);
	}

	/**
	 * Restore the cart from a link, then redirect to the clean checkout URL.
	 */
	public static function maybe_restore() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the HMAC replaces a nonce: links are opened from email, not forms.
		if ( ! isset( $_GET[ self::PARAM_TOKEN ], $_GET[ self::PARAM_SIG ] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET[ self::PARAM_TOKEN ] ) );
		$sig   = sanitize_text_field( wp_unslash( $_GET[ self::PARAM_SIG ] ) );
		// phpcs:enable

		$lines = preg_match( '/^[A-Za-z0-9]{32}$/', $token ) && hash_equals( self::sign( $token ), $sig ) ? get_transient( self::key( $token ) ) : false;
		if ( ! is_array( $lines ) || ! WC()->cart ) {
			wc_add_notice( __( 'That cart link has expired. Your items may still be in your cart.', 'caltrixio' ), 'notice' );
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		self::$restoring = true;
		WC()->cart->empty_cart();
		$missing = 0;
		foreach ( array_slice( $lines, 0, self::MAX_LINES ) as $line ) {
			$product_id = isset( $line['product_id'] ) ? absint( $line['product_id'] ) : 0;
			$quantity   = isset( $line['quantity'] ) ? max( 1, absint( $line['quantity'] ) ) : 1;
			$variation  = isset( $line['variation_id'] ) ? absint( $line['variation_id'] ) : 0;
			$attributes = isset( $line['variation'] ) && is_array( $line['variation'] ) ? array_map( 'sanitize_text_field', $line['variation'] ) : array();
			$product    = $product_id ? wc_get_product( $variation ? $variation : $product_id ) : null;
			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				++$missing;
				continue;
			}
			if ( ! WC()->cart->add_to_cart( $product_id, $quantity, $variation, $attributes ) ) {
				++$missing;
			}
		}
		self::$restoring = false;
		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		if ( $missing > 0 ) {
			wc_add_notice( __( 'Some items from your saved cart are no longer available.', 'caltrixio' ), 'notice' );
		}
		wp_safe_redirect( remove_query_arg( array( self::PARAM_TOKEN, self::PARAM_SIG ), wc_get_checkout_url() ) );
		exit;
	}

	/**
	 * Minimal cart snapshot: enough to rebuild lines, nothing about the shopper.
	 *
	 * @return array
	 */
	private static function snapshot() {
		$lines = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$lines[] = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => (int) $item['variation_id'],
				'quantity'     => (int) $item['quantity'],
				'variation'    => isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : array(),
			);
			if ( count( $lines ) >= self::MAX_LINES ) {
				break;
			}
		}
		return $lines;
	}

	/**
	 * Transient key for a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	private static function key( $token ) {
		return 'caltrixio_cart_' . $token;
	}

	/**
	 * Short HMAC so links cannot be forged or tampered with.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	private static function sign( $token ) {
		return substr( hash_hmac( 'sha256', $token, wp_salt( 'auth' ) . 'caltrixio-cart' ), 0, 24 );
	}
}
