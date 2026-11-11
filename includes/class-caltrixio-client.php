<?php
/**
 * Server-to-server delivery through Action Scheduler, so shopper requests never wait on
 * Caltrixio and failed sends are retried.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queues and sends API requests with the secret key.
 */
class Caltrixio_Client {

	const ACTION      = 'caltrixio_send';
	const GROUP       = 'caltrixio';
	const MAX_ATTEMPT = 5;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::ACTION, array( __CLASS__, 'deliver' ), 10, 3 );
	}

	/**
	 * Queue a request for background delivery.
	 *
	 * @param string $path    API path, e.g. /v1/track.
	 * @param array  $payload JSON body.
	 */
	public static function queue( $path, array $payload ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			self::send( $path, $payload );
			return;
		}
		as_enqueue_async_action( self::ACTION, array( $path, $payload, 1 ), self::GROUP );
	}

	/**
	 * Action Scheduler callback. Retries with backoff on transient failures.
	 *
	 * @param string $path    API path.
	 * @param array  $payload JSON body.
	 * @param int    $attempt Attempt number.
	 */
	public static function deliver( $path, $payload, $attempt = 1 ) {
		$result = self::send( $path, (array) $payload );
		if ( true === $result || 'permanent' === $result ) {
			return;
		}
		if ( $attempt < self::MAX_ATTEMPT && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 60 * $attempt * $attempt, self::ACTION, array( $path, $payload, $attempt + 1 ), self::GROUP );
		}
	}

	/**
	 * The URL a request with the secret key may go to, or '' when the key must not be
	 * sent there. The key travels only over https; plain http is accepted for the local
	 * development hosts, and only when WordPress runs as a local or development
	 * environment (defense in depth behind the settings page's own check).
	 *
	 * @param string $path API path.
	 * @return string
	 */
	private static function secret_url( $path ) {
		$url    = Caltrixio_Settings::server_endpoint() . $path;
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		if ( 'https' === $scheme ) {
			return $url;
		}
		if ( 'http' === $scheme ) {
			$type = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production';
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( in_array( $type, array( 'local', 'development' ), true ) && in_array( $host, array( 'localhost', '127.0.0.1', 'host.docker.internal' ), true ) ) {
				return $url;
			}
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( sprintf( 'Caltrixio refused to send the secret key to %s: the API endpoint must be https.', (string) wp_parse_url( $url, PHP_URL_HOST ) ), array( 'source' => 'caltrixio' ) );
		}
		return '';
	}

	/**
	 * POST now and return the decoded JSON response, or null on any failure.
	 *
	 * @param string $path    API path.
	 * @param array  $payload JSON body.
	 * @return array|null
	 */
	public static function post_json( $path, array $payload ) {
		$secret = Caltrixio_Settings::get( 'secret_key' );
		$url    = self::secret_url( $path );
		if ( '' === $secret || '' === $url ) {
			return null;
		}
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $secret,
					'Content-Type'  => 'application/json',
					'User-Agent'    => 'Caltrixio-WooCommerce/' . CALTRIXIO_VERSION,
				),
				'body'    => wp_json_encode( (object) $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) ? $body : null;
	}

	/**
	 * Send now.
	 *
	 * @param string $path    API path.
	 * @param array  $payload JSON body.
	 * @return true|string True on success, "permanent" for rejected payloads, "retry" otherwise.
	 */
	public static function send( $path, array $payload ) {
		$secret = Caltrixio_Settings::get( 'secret_key' );
		$url    = self::secret_url( $path );
		if ( '' === $secret || '' === $url ) {
			return 'permanent';
		}
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Authorization' => 'Bearer ' . $secret,
					'Content-Type'  => 'application/json',
					'User-Agent'    => 'Caltrixio-WooCommerce/' . CALTRIXIO_VERSION,
				),
				'body'    => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'retry';
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return true;
		}
		if ( 429 === $code || $code >= 500 ) {
			return 'retry';
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				sprintf( 'Caltrixio rejected %s (%d): %s', $path, $code, wp_remote_retrieve_body( $response ) ),
				array( 'source' => 'caltrixio' )
			);
		}
		return 'permanent';
	}
}
