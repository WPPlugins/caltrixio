<?php
/**
 * Server-side events (Q34): cart, checkout, orders, customers and marketing consent are sent
 * from the store server with the secret key, so ad blockers cannot drop them.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce hooks that produce Caltrixio events.
 */
class Caltrixio_Events {

	/**
	 * WooCommerce customer emails Caltrixio replaces when "Order emails" is on.
	 */
	const REPLACED_EMAILS = array(
		'customer_on_hold_order',
		'customer_processing_order',
		'customer_completed_order',
		'customer_refunded_order',
		'customer_cancelled_order',
	);

	const OPTIN_FIELD = 'caltrixio/marketing-optin';

	// Checkout details sent per WooCommerce session at most: a shopper fixing typos stays
	// well under it; a script cycling through other people's emails doesn't get far.
	const CHECKOUT_DETAILS_LIMIT = 10;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'added_to_cart' ), 10, 4 );
		add_action( 'template_redirect', array( __CLASS__, 'started_checkout' ) );

		// Name and location a guest types before placing the order (abandoned checkout emails).
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'classic_checkout_details' ) );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'block_checkout_details' ) );

		// Remember the shopper's cookie id on the order so the order joins their browsing history.
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'stamp_order' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'stamp_order' ) );

		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'order_placed' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'order_placed' ), 20, 1 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_status_changed' ), 20, 3 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'order_refunded' ), 20, 2 );

		// Caltrixio sends order emails instead of WooCommerce (the Caltrixio page).
		if ( 'yes' === Caltrixio_Settings::get( 'order_emails' ) && Caltrixio_Settings::is_connected() ) {
			foreach ( self::REPLACED_EMAILS as $email_id ) {
				add_filter( 'woocommerce_email_enabled_' . $email_id, '__return_false', 20 );
			}
		}

		add_action( 'woocommerce_created_customer', array( __CLASS__, 'customer_changed' ) );
		add_action( 'woocommerce_save_account_details', array( __CLASS__, 'customer_changed' ) );
		add_action( 'woocommerce_customer_save_address', array( __CLASS__, 'customer_changed' ) );

		if ( 'yes' === Caltrixio_Settings::get( 'checkout_optin' ) ) {
			add_action( 'woocommerce_review_order_before_submit', array( __CLASS__, 'render_optin' ) );
			add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_classic_optin' ) );
			add_action( 'woocommerce_init', array( __CLASS__, 'register_block_optin' ) );
		}
	}

	/**
	 * Added to Cart.
	 *
	 * @param string $cart_item_key Cart key.
	 * @param int    $product_id    Product.
	 * @param int    $quantity      Quantity.
	 * @param int    $variation_id  Variation.
	 */
	public static function added_to_cart( $cart_item_key, $product_id, $quantity, $variation_id ) {
		if ( Caltrixio_Cart_Restore::$restoring ) {
			return; // rebuilding a saved cart is not new shopping activity
		}
		$profile = Caltrixio_Payloads::current_profile();
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( empty( $profile ) || ! $product ) {
			return;
		}
		$cart = Caltrixio_Payloads::cart();
		// Sum of the cart lines, not WC()->cart->get_total(): WooCommerce recalculates totals
		// on this same hook at priority 20, after this handler, so the total is still stale here.
		$cart_value = 0.0;
		foreach ( $cart['items'] as $item ) {
			$cart_value += ( isset( $item['price'] ) ? (float) $item['price'] : 0.0 ) * ( isset( $item['quantity'] ) ? (int) $item['quantity'] : 0 );
		}
		Caltrixio_Client::queue(
			'/v1/track',
			array(
				'event'      => 'Added to Cart',
				'value'      => (float) $product->get_price() * (int) $quantity,
				'profile'    => $profile,
				'properties' => array_merge(
					Caltrixio_Payloads::product( $product, $quantity ),
					array(
						'cart_items' => $cart['items'],
						'cart_value' => round( $cart_value, wc_get_price_decimals() ),
						'cart_url'   => wc_get_cart_url(),
					)
				),
			)
		);
	}

	/**
	 * Started Checkout, once per cart contents per session.
	 */
	public static function started_checkout() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		$hash = WC()->cart->get_cart_hash();
		if ( WC()->session && WC()->session->get( 'caltrixio_checkout' ) === $hash ) {
			return;
		}
		$profile = Caltrixio_Payloads::current_profile();
		if ( empty( $profile ) ) {
			return;
		}
		if ( WC()->session ) {
			WC()->session->set( 'caltrixio_checkout', $hash );
		}
		$cart = Caltrixio_Payloads::cart();
		Caltrixio_Client::queue(
			'/v1/track',
			array(
				'event'      => 'Started Checkout',
				'value'      => $cart['value'],
				'profile'    => $profile,
				'properties' => array(
					'items'        => $cart['items'],
					'item_names'   => wp_list_pluck( $cart['items'], 'name' ),
					'currency'     => get_woocommerce_currency(),
					'checkout_url' => Caltrixio_Cart_Restore::link(),
				),
			)
		);
	}

	/**
	 * Classic checkout: WooCommerce posts the whole form when an address field changes,
	 * after verifying its update-order-review nonce.
	 *
	 * @param string $post_data The checkout form, URL-encoded.
	 */
	public static function classic_checkout_details( $post_data ) {
		parse_str( (string) $post_data, $form );
		$get = static function ( $key ) use ( $form ) {
			return isset( $form[ $key ] ) && is_string( $form[ $key ] ) ? sanitize_text_field( $form[ $key ] ) : '';
		};
		self::send_checkout_details(
			array(
				'email'      => $get( 'billing_email' ),
				'first_name' => $get( 'billing_first_name' ),
				'last_name'  => $get( 'billing_last_name' ),
				'city'       => $get( 'billing_city' ),
				'state'      => $get( 'billing_state' ),
				'zip'        => $get( 'billing_postcode' ),
				'country'    => $get( 'billing_country' ),
			)
		);
	}

	/**
	 * Checkout block: the Store API has saved the billing details on the session customer.
	 *
	 * @param WC_Customer $customer Customer.
	 */
	public static function block_checkout_details( $customer ) {
		if ( ! $customer instanceof WC_Customer ) {
			return;
		}
		self::send_checkout_details(
			array(
				'email'      => $customer->get_billing_email(),
				'first_name' => $customer->get_billing_first_name(),
				'last_name'  => $customer->get_billing_last_name(),
				'city'       => $customer->get_billing_city(),
				'state'      => $customer->get_billing_state(),
				'zip'        => $customer->get_billing_postcode(),
				'country'    => $customer->get_billing_country(),
			)
		);
	}

	/**
	 * Queue a fill-only identify once per distinct set of details. Signed-in customers are
	 * skipped: their account and orders already describe them.
	 *
	 * @param array $fields Checkout fields.
	 */
	private static function send_checkout_details( array $fields ) {
		if ( is_user_logged_in() || ! WC()->session ) {
			return;
		}
		$profile = Caltrixio_Payloads::checkout_details( $fields );
		if ( null === $profile ) {
			return;
		}
		$hash = md5( wp_json_encode( $profile ) );
		$sent = (array) WC()->session->get( 'caltrixio_checkout_details', array() );
		if ( in_array( $hash, $sent, true ) || count( $sent ) >= self::CHECKOUT_DETAILS_LIMIT ) {
			return;
		}
		$sent[] = $hash;
		WC()->session->set( 'caltrixio_checkout_details', $sent );
		Caltrixio_Client::queue(
			'/v1/identify',
			array(
				'profile'   => $profile,
				'fill_only' => true,
			)
		);
	}

	/**
	 * Save the cookie id on the order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function stamp_order( $order ) {
		$aid = Caltrixio_Payloads::anonymous_id();
		if ( '' !== $aid && $order instanceof WC_Order ) {
			$order->update_meta_data( '_caltrixio_aid', $aid );
		}
	}

	/**
	 * Checkout finished (classic receives an id, the Store API an order object).
	 *
	 * @param int|WC_Order $order Order.
	 */
	public static function order_placed( $order ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( ! $order ) {
			return;
		}
		self::send_consent( $order );
		if ( in_array( $order->get_status(), Caltrixio_Payloads::PAID_STATUSES, true ) ) {
			self::send_order( $order );
		}
	}

	/**
	 * Orders paid later (gateways, manual orders) are sent when they reach a paid status.
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 */
	public static function order_status_changed( $order_id, $from, $to ) {
		if ( in_array( $to, Caltrixio_Payloads::PAID_STATUSES, true ) ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				self::send_order( $order );
				// "Completed" means shipped or delivered: send "Fulfilled Order" once.
				if ( 'completed' === $to && ! $order->get_meta( '_caltrixio_fulfilled' ) ) {
					$payload = Caltrixio_Payloads::fulfilled_order( $order );
					if ( null !== $payload ) {
						Caltrixio_Client::queue( '/v1/track', $payload );
						$order->update_meta_data( '_caltrixio_fulfilled', time() );
						$order->save_meta_data();
					}
				}
			}
			return;
		}
		// A paid order that is cancelled no longer counts as revenue.
		if ( 'cancelled' === $to && in_array( $from, Caltrixio_Payloads::PAID_STATUSES, true ) ) {
			$order = wc_get_order( $order_id );
			if ( $order && $order->get_meta( '_caltrixio_sent' ) ) {
				$payload = Caltrixio_Payloads::cancelled_order( $order );
				if ( null !== $payload ) {
					Caltrixio_Client::queue( '/v1/track', $payload );
				}
			}
		}
	}

	/**
	 * Full or partial refund. Only orders Caltrixio already knows about are reported.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public static function order_refunded( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund || ! $order->get_meta( '_caltrixio_sent' ) ) {
			return;
		}
		$payload = Caltrixio_Payloads::refunded_order( $order, $refund );
		if ( null !== $payload ) {
			Caltrixio_Client::queue( '/v1/track', $payload );
		}
	}

	/**
	 * Queue "Placed Order" once per order (the API also deduplicates on unique_id).
	 *
	 * @param WC_Order $order Order.
	 */
	private static function send_order( $order ) {
		if ( $order->get_meta( '_caltrixio_sent' ) ) {
			return;
		}
		$payload = Caltrixio_Payloads::placed_order( $order );
		if ( null === $payload ) {
			return;
		}
		Caltrixio_Client::queue( '/v1/track', $payload );
		$order->update_meta_data( '_caltrixio_sent', time() );
		$order->save_meta_data();
	}

	/**
	 * Customer account created or edited.
	 *
	 * @param int $customer_id Customer id.
	 */
	public static function customer_changed( $customer_id ) {
		$profile = Caltrixio_Payloads::customer_profile( (int) $customer_id );
		if ( ! empty( $profile['email'] ) ) {
			Caltrixio_Client::queue( '/v1/identify', array( 'profile' => $profile ) );
		}
	}

	/**
	 * Classic checkout: unchecked consent checkbox (never pre-checked).
	 */
	public static function render_optin() {
		woocommerce_form_field(
			'caltrixio_optin',
			array(
				'type'  => 'checkbox',
				'class' => array( 'form-row-wide' ),
				'label' => esc_html( Caltrixio_Settings::get( 'optin_label' ) ),
			),
			0
		);
	}

	/**
	 * Classic checkout: store the choice (WooCommerce has already verified its checkout nonce).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function save_classic_optin( $order ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WooCommerce checkout.
		if ( ! empty( $_POST['caltrixio_optin'] ) ) {
			$order->update_meta_data( '_caltrixio_optin', 'yes' );
		}
	}

	/**
	 * Checkout block: register an additional checkbox field (WooCommerce 8.9+).
	 */
	public static function register_block_optin() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::OPTIN_FIELD,
				'label'    => Caltrixio_Settings::get( 'optin_label' ),
				'location' => 'order',
				'type'     => 'checkbox',
			)
		);
	}

	/**
	 * Send explicit consent captured at checkout.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function send_consent( $order ) {
		$opted = 'yes' === $order->get_meta( '_caltrixio_optin' )
			|| in_array( $order->get_meta( '_wc_other/' . self::OPTIN_FIELD ), array( true, 1, '1', 'yes', 'true' ), true );
		$email = $order->get_billing_email();
		if ( ! $opted || '' === (string) $email ) {
			return;
		}
		Caltrixio_Client::queue(
			'/v1/identify',
			array(
				'profile' => array( 'email' => $email ),
				'consent' => array(
					'email'  => 'subscribed',
					'source' => 'woocommerce_checkout',
				),
			)
		);
	}
}
