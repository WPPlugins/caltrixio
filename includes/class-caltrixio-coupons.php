<?php
/**
 * Unique coupon codes. Caltrixio generates a pool of single-use codes for each coupon
 * set up in its dashboard; every few minutes this pulls the codes that are new or need an
 * expiry date, creates or updates them as WooCommerce coupons, and reports them done.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Coupon sync.
 */
class Caltrixio_Coupons {

	const ACTION   = 'caltrixio_sync_coupons';
	const INTERVAL = 300; // seconds
	const META     = '_caltrixio_coupon';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::ACTION, array( __CLASS__, 'sync' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Keep one recurring sync scheduled.
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::ACTION, array(), Caltrixio_Client::GROUP ) ) {
			return;
		}
		as_schedule_recurring_action( time() + 30, self::INTERVAL, self::ACTION, array(), Caltrixio_Client::GROUP );
	}

	/**
	 * Pull pending codes and create them in WooCommerce. Runs until nothing is pending,
	 * at most a few rounds per run.
	 */
	public static function sync() {
		for ( $round = 0; $round < 4; $round++ ) {
			$pending = Caltrixio_Client::post_json( '/v1/coupons/pending', array() );
			if ( null === $pending || empty( $pending['codes'] ) || ! is_array( $pending['codes'] ) ) {
				return;
			}
			$done = array();
			foreach ( $pending['codes'] as $item ) {
				if ( is_array( $item ) && self::save( $item ) ) {
					$done[] = array(
						'code'       => $item['code'],
						'expires_at' => isset( $item['expires_at'] ) ? $item['expires_at'] : null,
					);
				}
			}
			if ( ! $done || null === Caltrixio_Client::post_json( '/v1/coupons/synced', array( 'codes' => $done ) ) ) {
				return;
			}
			if ( count( $pending['codes'] ) < 500 ) {
				return;
			}
		}
	}

	/**
	 * Create or update one single-use coupon.
	 *
	 * @param array $item Code and settings from Caltrixio.
	 * @return bool
	 */
	private static function save( array $item ) {
		$code = isset( $item['code'] ) ? wc_format_coupon_code( (string) $item['code'] ) : '';
		if ( '' === $code || ! preg_match( '/^[a-z0-9]{2,12}-[a-z0-9]{8}$/', $code ) ) {
			return false;
		}
		$id = wc_get_coupon_id_by_code( $code );
		if ( $id && '1' !== get_post_meta( $id, self::META, true ) ) {
			return false; // a coupon the store made by hand: never touch it
		}
		try {
			$coupon = new WC_Coupon( $id ? $id : 0 );
			$coupon->set_code( $code );
			$coupon->set_discount_type( 'fixed_cart' === $item['discount_type'] ? 'fixed_cart' : 'percent' );
			$coupon->set_amount( (float) $item['amount'] );
			$coupon->set_free_shipping( ! empty( $item['free_shipping'] ) );
			$coupon->set_minimum_amount( isset( $item['minimum_amount'] ) && null !== $item['minimum_amount'] ? (float) $item['minimum_amount'] : '' );
			$coupon->set_individual_use( ! empty( $item['individual_use'] ) );
			$coupon->set_exclude_sale_items( ! empty( $item['exclude_sale_items'] ) );
			$coupon->set_usage_limit( 1 );
			$coupon->set_usage_limit_per_user( 1 );
			$coupon->set_date_expires( ! empty( $item['expires_at'] ) ? strtotime( $item['expires_at'] ) : null );
			$coupon->set_description( isset( $item['description'] ) ? sanitize_text_field( $item['description'] ) : '' );
			$coupon->update_meta_data( self::META, '1' );
			$coupon->save();
		} catch ( Exception $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'Caltrixio coupon ' . $code . ': ' . $e->getMessage(), array( 'source' => 'caltrixio' ) );
			}
			return false;
		}
		return true;
	}
}
