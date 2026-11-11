<?php
/**
 * Historical sync (Q31): all customers, the last 24 months of paid orders, then the
 * published products, pushed in batches of 100 through Action Scheduler. Caltrixio
 * deduplicates orders by unique_id, so running it again is safe. Progress is kept in an
 * option the settings page reads (and polls while the sync runs).
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Backfill jobs.
 */
class Caltrixio_Backfill {

	const OPTION     = 'caltrixio_backfill';
	const AJAX       = 'caltrixio_backfill_status';
	const BATCH      = 100;
	const CUSTOMERS  = 'caltrixio_backfill_customers';
	const ORDERS     = 'caltrixio_backfill_orders';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_caltrixio_backfill', array( __CLASS__, 'start' ) );
		add_action( self::CUSTOMERS, array( __CLASS__, 'customers_page' ) );
		add_action( self::ORDERS, array( __CLASS__, 'orders_page' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( __CLASS__, 'ajax_status' ) );
	}

	/**
	 * Progress for the settings screen. state is "not started", "running", "retrying" or
	 * "completed"; phase is the part being sent while it runs (customers, orders, products).
	 *
	 * @return array{customers:int, orders:int, products:int, state:string, phase:string, updated:int}
	 */
	public static function status() {
		$s = get_option( self::OPTION, array() );
		return array(
			'customers' => isset( $s['customers'] ) ? (int) $s['customers'] : 0,
			'orders'    => isset( $s['orders'] ) ? (int) $s['orders'] : 0,
			'products'  => isset( $s['products'] ) ? (int) $s['products'] : 0,
			'state'     => isset( $s['state'] ) ? (string) $s['state'] : 'not started',
			'phase'     => isset( $s['phase'] ) ? (string) $s['phase'] : '',
			'updated'   => isset( $s['updated'] ) ? (int) $s['updated'] : 0,
		);
	}

	/**
	 * Merge progress; every change stamps the time, so a stalled sync shows.
	 *
	 * @param array $changes Changes.
	 */
	public static function update( array $changes ) {
		$changes['updated'] = time();
		update_option( self::OPTION, array_merge( self::status(), $changes ), false );
	}

	/**
	 * Whether a sync is going (sending or waiting to retry).
	 *
	 * @return bool
	 */
	public static function is_running() {
		return in_array( self::status()['state'], array( 'running', 'retrying' ), true );
	}

	/**
	 * The status in words, for the settings page and its polling.
	 *
	 * @param array $s A status().
	 * @return array{text:string, running:bool, stalled:bool}
	 */
	public static function describe( array $s ) {
		/* translators: 1: customers sent, 2: orders sent, 3: products sent */
		$counts  = sprintf( __( '%1$d customers, %2$d orders and %3$d products sent.', 'caltrixio' ), $s['customers'], $s['orders'], $s['products'] );
		$running = in_array( $s['state'], array( 'running', 'retrying' ), true );
		$phases  = array(
			'customers' => __( 'Sending customers...', 'caltrixio' ),
			'orders'    => __( 'Sending orders...', 'caltrixio' ),
			'products'  => __( 'Sending products...', 'caltrixio' ),
		);
		switch ( $s['state'] ) {
			case 'completed':
				$text = __( 'Done.', 'caltrixio' ) . ' ' . $counts;
				break;
			case 'retrying':
				$text = __( 'Could not reach Caltrixio; trying again in 2 minutes.', 'caltrixio' ) . ' ' . $counts;
				break;
			case 'running':
				$text = ( isset( $phases[ $s['phase'] ] ) ? $phases[ $s['phase'] ] : __( 'Starting...', 'caltrixio' ) ) . ' ' . $counts;
				break;
			default:
				$text = __( 'Not run yet.', 'caltrixio' );
		}
		// No progress for 10 minutes: the queue may not be running (WP-Cron off, or a backlog).
		$stalled = $running && $s['updated'] > 0 && time() - $s['updated'] > 10 * MINUTE_IN_SECONDS;
		return array( 'text' => $text, 'running' => $running, 'stalled' => $stalled );
	}

	/**
	 * AJAX: the current status, for the settings page while a sync runs.
	 */
	public static function ajax_status() {
		check_ajax_referer( self::AJAX );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( self::describe( self::status() ) );
	}

	/**
	 * Admin button handler.
	 */
	public static function start() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'caltrixio' ), 403 );
		}
		check_admin_referer( 'caltrixio_backfill' );
		if ( Caltrixio_Settings::is_connected() && function_exists( 'as_enqueue_async_action' ) ) {
			self::update( array( 'customers' => 0, 'orders' => 0, 'products' => 0, 'state' => 'running', 'phase' => 'customers' ) );
			as_enqueue_async_action( self::CUSTOMERS, array( 1 ), Caltrixio_Client::GROUP );
		}
		wp_safe_redirect( Caltrixio_Settings::page_url() );
		exit;
	}

	/**
	 * One page of customers, then chain the next page (or move on to orders).
	 *
	 * @param int $page Page number.
	 */
	public static function customers_page( $page ) {
		$ids = get_users(
			array(
				'role'    => 'customer',
				'number'  => self::BATCH,
				'paged'   => (int) $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);
		$profiles = array();
		foreach ( $ids as $id ) {
			$profile = Caltrixio_Payloads::customer_profile( (int) $id );
			if ( ! empty( $profile['email'] ) ) {
				$profiles[] = array( 'profile' => $profile );
			}
		}
		if ( $profiles && true !== Caltrixio_Client::send( '/v1/batch', array( 'profiles' => $profiles ) ) ) {
			self::retry( self::CUSTOMERS, $page );
			return;
		}
		$more = count( $ids ) === self::BATCH;
		self::update(
			array(
				'customers' => self::status()['customers'] + count( $profiles ),
				'state'     => 'running',
				'phase'     => $more ? 'customers' : 'orders',
			)
		);
		if ( $more ) {
			as_enqueue_async_action( self::CUSTOMERS, array( $page + 1 ), Caltrixio_Client::GROUP );
		} else {
			as_enqueue_async_action( self::ORDERS, array( 1 ), Caltrixio_Client::GROUP );
		}
	}

	/**
	 * One page of paid orders from the last 24 months, oldest first.
	 *
	 * @param int $page Page number.
	 */
	public static function orders_page( $page ) {
		$orders = wc_get_orders(
			array(
				'limit'        => self::BATCH,
				'paged'        => (int) $page,
				'status'       => Caltrixio_Payloads::PAID_STATUSES,
				'date_created' => '>' . strtotime( '-24 months' ),
				'orderby'      => 'date',
				'order'        => 'ASC',
				'type'         => 'shop_order',
			)
		);
		$events = array();
		foreach ( $orders as $order ) {
			$payload = Caltrixio_Payloads::placed_order( $order );
			if ( null !== $payload ) {
				$events[] = $payload;
			}
		}
		if ( $events && true !== Caltrixio_Client::send( '/v1/batch', array( 'events' => $events ) ) ) {
			self::retry( self::ORDERS, $page );
			return;
		}
		$more = count( $orders ) === self::BATCH;
		self::update(
			array(
				'orders' => self::status()['orders'] + count( $events ),
				'state'  => 'running',
				'phase'  => $more ? 'orders' : 'products',
			)
		);
		if ( $more ) {
			as_enqueue_async_action( self::ORDERS, array( $page + 1 ), Caltrixio_Client::GROUP );
		} else {
			// Products last: recommendations need the catalog (Q95). The catalog step marks
			// the sync completed.
			as_enqueue_async_action( Caltrixio_Catalog::BACKFILL, array( 1 ), Caltrixio_Client::GROUP );
		}
	}

	/**
	 * Retry a page in two minutes.
	 *
	 * @param string $hook Hook.
	 * @param int    $page Page.
	 */
	private static function retry( $hook, $page ) {
		self::update( array( 'state' => 'retrying' ) );
		as_schedule_single_action( time() + 120, $hook, array( $page ), Caltrixio_Client::GROUP );
	}
}
