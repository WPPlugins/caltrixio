<?php
/**
 * Product catalog sync (Q95): products are sent to Caltrixio when they change, so
 * recommendation blocks show current names, prices, images and stock.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Catalog hooks and payloads.
 */
class Caltrixio_Catalog {

	const BACKFILL = 'caltrixio_backfill_catalog';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_new_product', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'changed' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'changed' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'removed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'removed' ) );
		add_action( self::BACKFILL, array( __CLASS__, 'backfill_page' ) );
	}

	/**
	 * Product payload. Variations sync as their parent product, the id used in events.
	 *
	 * @param WC_Product $product Product.
	 * @return array|null
	 */
	public static function payload( $product ) {
		if ( ! $product || $product->is_type( 'variation' ) ) {
			return null;
		}
		$image = wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_single' );
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		$price    = $product->get_price();
		$sold_out = array();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child && ! $child->is_in_stock() ) {
					$sold_out[] = (string) $child_id;
				}
			}
		}
		return array(
			'id'         => (string) $product->get_id(),
			'name'       => Caltrixio_Payloads::text( $product->get_name() ),
			'url'        => $product->get_permalink(),
			'image_url'  => $image ? $image : '',
			'price'      => '' === $price ? null : (float) $price,
			'categories' => is_array( $terms ) ? array_values( array_map( array( 'Caltrixio_Payloads', 'text' ), wp_list_pluck( $terms, 'name' ) ) ) : array(),
			'in_stock'   => 'publish' === $product->get_status() && $product->is_in_stock() && $product->is_visible(),
			// Variations that are sold out, so restocking one size or color can alert shoppers.
			'sold_out_variants' => $sold_out,
		);
	}

	/**
	 * Product created, updated or restocked.
	 *
	 * @param int $product_id Product id.
	 */
	public static function changed( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( $product && $product->is_type( 'variation' ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}
		$payload = self::payload( $product );
		if ( null !== $payload ) {
			Caltrixio_Client::queue( '/v1/catalog', array( 'products' => array( $payload ) ) );
		}
	}

	/**
	 * Product trashed or deleted: stop recommending it.
	 *
	 * @param int $post_id Post id.
	 */
	public static function removed( $post_id ) {
		if ( 'product' === get_post_type( $post_id ) ) {
			Caltrixio_Client::queue( '/v1/catalog', array( 'deleted' => array( (string) $post_id ) ) );
		}
	}

	/**
	 * One page of published products during the historical sync.
	 *
	 * @param int $page Page number.
	 */
	public static function backfill_page( $page ) {
		$products = wc_get_products(
			array(
				'limit'   => Caltrixio_Backfill::BATCH,
				'page'    => (int) $page,
				'status'  => 'publish',
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
		$items = array();
		foreach ( $products as $product ) {
			$payload = self::payload( $product );
			if ( null !== $payload ) {
				$items[] = $payload;
			}
		}
		$sync = Caltrixio_Backfill::is_running();
		if ( $items && true !== Caltrixio_Client::send( '/v1/catalog', array( 'products' => $items ) ) ) {
			if ( $sync ) {
				Caltrixio_Backfill::update( array( 'state' => 'retrying' ) );
			}
			as_schedule_single_action( time() + 120, self::BACKFILL, array( $page ), Caltrixio_Client::GROUP );
			return;
		}
		$more = count( $products ) === Caltrixio_Backfill::BATCH;
		if ( $sync ) {
			Caltrixio_Backfill::update(
				array(
					'products' => Caltrixio_Backfill::status()['products'] + count( $items ),
					'state'    => $more ? 'running' : 'completed',
					'phase'    => $more ? 'products' : '',
				)
			);
		}
		if ( $more ) {
			as_enqueue_async_action( self::BACKFILL, array( $page + 1 ), Caltrixio_Client::GROUP );
		}
	}
}
