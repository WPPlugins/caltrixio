<?php
/**
 * Builds Caltrixio payloads from WooCommerce objects.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Payload builders shared by realtime hooks and the backfill.
 */
class Caltrixio_Payloads {

	const PAID_STATUSES = array( 'processing', 'completed', 'on-hold' );

	/**
	 * The storefront's anonymous id cookie, validated.
	 *
	 * @return string
	 */
	public static function anonymous_id() {
		$raw = isset( $_COOKIE['cx_aid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['cx_aid'] ) ) : '';
		return preg_match( '/^[a-f0-9-]{36}$/', $raw ) ? $raw : '';
	}

	/**
	 * Phone in E.164, or empty. WooCommerce stores free-form numbers; only send unambiguous ones.
	 *
	 * US and Canadian shoppers rarely type +1: with that billing country, a 10-digit number
	 * (area code 2-9), or 11 digits starting with 1, is unambiguous.
	 *
	 * @param string $phone   Raw phone.
	 * @param string $country Billing country code.
	 * @return string
	 */
	private static function phone( $phone, $country ) {
		$phone = preg_replace( '/[\s().-]/', '', (string) $phone );
		if ( in_array( $country, array( 'US', 'CA' ), true ) && preg_match( '/^1?([2-9]\d{9})$/', $phone, $m ) ) {
			$phone = '+1' . $m[1];
		}
		return preg_match( '/^\+[1-9]\d{7,14}$/', $phone ) ? $phone : '';
	}

	/**
	 * A name as plain text. WordPress keeps titles HTML-encoded ("Cedar &amp; Sea Salt"),
	 * and emails escape what they print, so an encoded name reached inboxes as "&amp;".
	 * Tags go first, then one decode; whatever prints it escapes it again.
	 *
	 * @param string $s Name or title.
	 * @return string
	 */
	public static function text( $s ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Remove empty values so the API does not overwrite known data with blanks.
	 *
	 * @param array $profile Profile.
	 * @return array
	 */
	private static function compact( array $profile ) {
		return array_filter(
			$profile,
			static function ( $v ) {
				return '' !== $v && null !== $v && array() !== $v;
			}
		);
	}

	/**
	 * Profile for the current shopper (logged in user and/or cookie).
	 *
	 * @return array
	 */
	public static function current_profile() {
		$profile = array( 'anonymous_id' => self::anonymous_id() );
		$user    = wp_get_current_user();
		if ( $user && $user->exists() ) {
			$profile['email']       = $user->user_email;
			$profile['external_id'] = (string) $user->ID;
			$profile['first_name']  = $user->first_name;
			$profile['last_name']   = $user->last_name;
		}
		return self::compact( $profile );
	}

	/**
	 * Profile from a WooCommerce customer id.
	 *
	 * @param int $customer_id Customer id.
	 * @return array
	 */
	public static function customer_profile( $customer_id ) {
		$customer = new WC_Customer( $customer_id );
		return self::compact(
			array(
				'email'       => $customer->get_email(),
				'external_id' => (string) $customer_id,
				'first_name'  => $customer->get_first_name() ? $customer->get_first_name() : $customer->get_billing_first_name(),
				'last_name'   => $customer->get_last_name() ? $customer->get_last_name() : $customer->get_billing_last_name(),
				'phone'       => self::phone( $customer->get_billing_phone(), $customer->get_billing_country() ),
				'properties'  => self::compact(
					array(
						'city'    => $customer->get_billing_city(),
						'region'  => $customer->get_billing_state(),
						'country' => $customer->get_billing_country(),
						'zip'     => $customer->get_billing_postcode(),
					)
				),
			)
		);
	}

	/**
	 * Profile from what a guest typed at checkout before placing the order, for a fill-only
	 * identify; null when there is nothing to add (the email alone comes from the browser).
	 * The checkout posts after each field, and fill-only takes a name or a location only as
	 * a whole, so each is sent once complete: both names, a city and a ZIP. The store's
	 * default country and state are on the form before anyone types; a ZIP makes them real.
	 * No phone: an unconfirmed number must not reach a profile (orders bring it).
	 *
	 * @param array $f email, first_name, last_name, city, state, zip, country.
	 * @return array|null
	 */
	public static function checkout_details( array $f ) {
		$f     = array_map( array( __CLASS__, 'text' ), $f );
		$email = sanitize_email( isset( $f['email'] ) ? $f['email'] : '' );
		$named = '' !== $f['first_name'] && '' !== $f['last_name'];
		$place = '' !== $f['city'] && '' !== $f['zip'];
		$profile = self::compact(
			array(
				'email'        => is_email( $email ) ? $email : '',
				'anonymous_id' => self::anonymous_id(),
				'first_name'   => $named ? $f['first_name'] : '',
				'last_name'    => $named ? $f['last_name'] : '',
				'properties'   => $place ? self::compact(
					array(
						'city'    => $f['city'],
						'region'  => $f['state'],
						'country' => $f['country'],
						'zip'     => $f['zip'],
					)
				) : array(),
			)
		);
		if ( ( ! $named && ! $place ) || ( empty( $profile['email'] ) && empty( $profile['anonymous_id'] ) ) ) {
			return null;
		}
		return $profile;
	}

	/**
	 * Product summary used in events.
	 *
	 * @param WC_Product $product  Product.
	 * @param int        $quantity Quantity.
	 * @return array
	 */
	public static function product( $product, $quantity = 1 ) {
		$image   = wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' );
		$terms   = get_the_terms( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(), 'product_cat' );
		$catlist = is_array( $terms ) ? array_map( array( __CLASS__, 'text' ), wp_list_pluck( $terms, 'name' ) ) : array();
		return self::compact(
			array(
				'product_id' => $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(),
				'variant_id' => $product->get_parent_id() ? $product->get_id() : null,
				'sku'        => $product->get_sku(),
				'name'       => self::text( $product->get_name() ),
				'price'      => (float) $product->get_price(),
				'quantity'   => (int) $quantity,
				'url'        => $product->get_permalink(),
				'image_url'  => $image ? $image : '',
				'categories' => $catlist,
			)
		);
	}

	/**
	 * Current cart contents.
	 *
	 * @return array{items: array, value: float}
	 */
	public static function cart() {
		$items = array();
		if ( ! WC()->cart ) {
			return array( 'items' => $items, 'value' => 0.0 );
		}
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( isset( $line['data'] ) && $line['data'] instanceof WC_Product ) {
				$items[] = self::product( $line['data'], $line['quantity'] );
			}
		}
		return array(
			'items' => $items,
			'value' => (float) WC()->cart->get_total( 'edit' ),
		);
	}

	/**
	 * "Placed Order" event for an order. unique_id makes re-sends (retries, backfills) idempotent.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null Null when the order has no email.
	 */
	public static function placed_order( $order ) {
		$email = $order->get_billing_email();
		if ( '' === (string) $email ) {
			return null;
		}
		$items   = self::order_items( $order );
		$created = $order->get_date_created();
		return array(
			'event'      => 'Placed Order',
			'unique_id'  => 'order:' . $order->get_id(),
			'value'      => (float) $order->get_total(),
			'time'       => $created ? $created->format( DATE_ATOM ) : gmdate( DATE_ATOM ),
			'profile'    => self::compact(
				array(
					'email'        => $email,
					'external_id'  => $order->get_customer_id() ? (string) $order->get_customer_id() : '',
					'anonymous_id' => (string) $order->get_meta( '_caltrixio_aid' ),
					'first_name'   => $order->get_billing_first_name(),
					'last_name'    => $order->get_billing_last_name(),
					'phone'        => self::phone( $order->get_billing_phone(), $order->get_billing_country() ),
					// Guests have no account, so their location comes from the order (same keys as customer_profile).
					'properties'   => self::compact(
						array(
							'city'    => $order->get_billing_city(),
							'region'  => $order->get_billing_state(),
							'country' => $order->get_billing_country(),
							'zip'     => $order->get_billing_postcode(),
						)
					),
				)
			),
			'properties' => self::compact(
				array(
					'order_id'       => $order->get_id(),
					'order_number'   => $order->get_order_number(),
					'currency'       => $order->get_currency(),
					'subtotal'       => (float) $order->get_subtotal(),
					'discount_total' => (float) $order->get_discount_total(),
					'shipping_total' => (float) $order->get_shipping_total(),
					'tax_total'      => (float) $order->get_total_tax(),
					'discount_codes' => $order->get_coupon_codes(),
					'item_names'     => wp_list_pluck( $items, 'name' ),
					'items'            => $items,
					'status'           => $order->get_status(),
					'shipping_address' => self::shipping_address( $order ),
					'billing_address'  => self::plain_address( (string) $order->get_formatted_billing_address() ),
					'billing_phone'    => trim( (string) $order->get_billing_phone() ),
					'shipping_method'  => self::text( $order->get_shipping_method() ),
					'payment_method'   => self::text( $order->get_payment_method_title() ),
					'order_url'        => self::order_url( $order ),
				)
			),
		);
	}

	/**
	 * "Fulfilled Order" when an order is completed (shipped), with tracking details from
	 * the common shipment tracking plugins when present. Used by shipping confirmations.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null
	 */
	public static function fulfilled_order( $order ) {
		$email = $order->get_billing_email();
		if ( '' === (string) $email ) {
			return null;
		}
		$tracking = self::tracking( $order );
		return array(
			'event'      => 'Fulfilled Order',
			'unique_id'  => 'fulfilled:' . $order->get_id(),
			'value'      => (float) $order->get_total(),
			'time'       => gmdate( DATE_ATOM ),
			'profile'    => self::compact( array( 'email' => $email ) ),
			'properties' => self::compact(
				array_merge(
					array(
						'order_id'         => $order->get_id(),
						'order_number'     => $order->get_order_number(),
						'currency'         => $order->get_currency(),
						'items'            => self::order_items( $order ),
						'shipping_address' => self::shipping_address( $order ),
						'shipping_method'  => self::text( $order->get_shipping_method() ),
						'order_url'        => self::order_url( $order ),
					),
					$tracking
				)
			),
		);
	}

	/**
	 * Line items with product details.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function order_items( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$line    = $product ? self::product( $product, $item->get_quantity() ) : array( 'name' => self::text( $item->get_name() ), 'quantity' => $item->get_quantity() );
			$line['line_total'] = (float) $item->get_total();
			$items[]            = $line;
		}
		return $items;
	}

	/**
	 * Shipping address as plain text lines; empty for orders that don't ship.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function shipping_address( $order ) {
		return self::plain_address( (string) $order->get_formatted_shipping_address() );
	}

	/**
	 * A WooCommerce formatted address (HTML with line breaks) as plain text lines.
	 *
	 * @param string $formatted Formatted address; empty when the order has none.
	 * @return string
	 */
	private static function plain_address( $formatted ) {
		if ( '' === $formatted ) {
			return '';
		}
		$text = preg_replace( '#<br\s*/?>#i', "\n", $formatted );
		return trim( wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Where the customer can see the order: the account page for registered customers,
	 * the order-received page (with its private key) for guests.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function order_url( $order ) {
		return $order->get_customer_id() ? $order->get_view_order_url() : $order->get_checkout_order_received_url();
	}

	/**
	 * Tracking from WooCommerce Shipment Tracking / Advanced Shipment Tracking.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function tracking( $order ) {
		// Both plugins add the carrier's name and tracking link for their built-in carriers
		// (USPS, UPS, ...) only when formatting; the saved meta has a slug and no link.
		if ( function_exists( 'ast_get_tracking_items' ) ) {
			$items = ast_get_tracking_items( $order->get_id() );
		} else {
			$items = $order->get_meta( '_wc_shipment_tracking_items' );
		}
		if ( ! is_array( $items ) || empty( $items ) ) {
			return array();
		}
		$last = end( $items );
		if ( ! is_array( $last ) ) {
			return array();
		}
		if ( ! isset( $last['formatted_tracking_link'] ) && class_exists( 'WC_Shipment_Tracking_Actions' ) ) {
			$last = WC_Shipment_Tracking_Actions::get_instance()->get_formatted_tracking_item( $order->get_id(), $last );
		}
		$carrier = ! empty( $last['formatted_tracking_provider'] ) ? $last['formatted_tracking_provider'] : ( ! empty( $last['custom_tracking_provider'] ) ? $last['custom_tracking_provider'] : ( isset( $last['tracking_provider'] ) ? $last['tracking_provider'] : '' ) );
		$url     = ! empty( $last['formatted_tracking_link'] ) ? (string) $last['formatted_tracking_link'] : ( isset( $last['custom_tracking_link'] ) ? (string) $last['custom_tracking_link'] : '' );
		return array(
			'tracking_number' => isset( $last['tracking_number'] ) ? (string) $last['tracking_number'] : '',
			'carrier'         => (string) $carrier,
			'tracking_url'    => 0 === strpos( $url, 'https://' ) ? $url : '',
		);
	}

	/**
	 * "Refunded Order" for one refund (full or partial). Caltrixio subtracts it from the
	 * revenue credited to email.
	 *
	 * @param WC_Order        $order  Order.
	 * @param WC_Order_Refund $refund Refund.
	 * @return array|null
	 */
	public static function refunded_order( $order, $refund ) {
		$email = $order->get_billing_email();
		if ( '' === (string) $email ) {
			return null;
		}
		$created = $refund->get_date_created();
		return array(
			'event'      => 'Refunded Order',
			'unique_id'  => 'refund:' . $refund->get_id(),
			'value'      => abs( (float) $refund->get_amount() ),
			'time'       => $created ? $created->format( DATE_ATOM ) : gmdate( DATE_ATOM ),
			'profile'    => self::compact( array( 'email' => $email ) ),
			'properties' => self::compact(
				array(
					'order_id'     => $order->get_id(),
					'order_number' => $order->get_order_number(),
					'currency'     => $order->get_currency(),
					'reason'       => $refund->get_reason(),
				)
			),
		);
	}

	/**
	 * "Cancelled Order" for a paid order that was cancelled; the value is what had not
	 * already been refunded.
	 *
	 * @param WC_Order $order Order.
	 * @return array|null
	 */
	public static function cancelled_order( $order ) {
		$email = $order->get_billing_email();
		if ( '' === (string) $email ) {
			return null;
		}
		return array(
			'event'      => 'Cancelled Order',
			'unique_id'  => 'cancel:' . $order->get_id(),
			'value'      => max( 0.0, (float) $order->get_total() - (float) $order->get_total_refunded() ),
			'time'       => gmdate( DATE_ATOM ),
			'profile'    => self::compact( array( 'email' => $email ) ),
			'properties' => self::compact(
				array(
					'order_id'     => $order->get_id(),
					'order_number' => $order->get_order_number(),
					'currency'     => $order->get_currency(),
					'order_url'    => self::order_url( $order ),
				)
			),
		);
	}
}
