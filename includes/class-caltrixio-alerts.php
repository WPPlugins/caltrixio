<?php
/**
 * Back-in-stock requests and product reviews.
 *
 * A "Notify me when it's back" form on sold-out product pages records a Subscribed to
 * Back in Stock event. When the catalog sync reports the product in stock again,
 * Caltrixio raises Back in Stock for each subscriber and the Back in stock flow emails
 * them. Approved product reviews are sent as Submitted Review events.
 *
 * @package Caltrixio
 */

defined( 'ABSPATH' ) || exit;

/**
 * Back-in-stock form and review events.
 */
class Caltrixio_Alerts {

	const AJAX_ACTION  = 'caltrixio_back_in_stock';
	const NONCE_ACTION = 'caltrixio_back_in_stock_nonce';
	const SCRIPT       = 'caltrixio-back-in-stock';
	const RATE_LIMIT   = 5; // requests per visitor IP per 10 minutes
	const EMAIL_LIMIT = 3; // requests per email address per hour (behind a CDN many visitors share an IP)

	/**
	 * Hooks.
	 */
	public static function init() {
		if ( 'yes' === Caltrixio_Settings::get( 'back_in_stock' ) ) {
			add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'render_form' ), 35 );
			add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'subscribe' ) );
			add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( __CLASS__, 'subscribe' ) );
			add_action( 'wp_ajax_' . self::NONCE_ACTION, array( __CLASS__, 'nonce' ) );
			add_action( 'wp_ajax_nopriv_' . self::NONCE_ACTION, array( __CLASS__, 'nonce' ) );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_script' ) );
		}
		add_action( 'comment_post', array( __CLASS__, 'review_posted' ), 20, 2 );
		add_action( 'transition_comment_status', array( __CLASS__, 'review_status_changed' ), 20, 3 );
	}

	/**
	 * Whether a product (or any of its variations) can be requested.
	 *
	 * @param WC_Product $product Product.
	 * @return bool True when the product or one of its variations is sold out.
	 */
	private static function has_sold_out( $product ) {
		if ( ! $product || 'publish' !== $product->get_status() ) {
			return false;
		}
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child && ! $child->is_in_stock() ) {
					return true;
				}
			}
			return false;
		}
		return ! $product->is_in_stock();
	}

	/**
	 * The form, below the add-to-cart area. For variable products it shows only while a
	 * sold-out variation is selected.
	 */
	public static function render_form() {
		global $product;
		if ( ! $product instanceof WC_Product || ! self::has_sold_out( $product ) ) {
			return;
		}
		$variable = $product->is_type( 'variable' );
		$label    = Caltrixio_Settings::get( 'back_in_stock_label' );
		?>
		<form class="caltrixio-bis" data-product="<?php echo esc_attr( (string) $product->get_id() ); ?>" <?php echo $variable ? 'hidden' : ''; ?> novalidate>
			<p class="caltrixio-bis__title"><strong><?php echo esc_html( '' !== $label ? $label : __( 'Email me when it is back in stock', 'caltrixio' ) ); ?></strong></p>
			<p class="caltrixio-bis__row">
				<label class="screen-reader-text" for="caltrixio-bis-email-<?php echo esc_attr( (string) $product->get_id() ); ?>"><?php esc_html_e( 'Email address', 'caltrixio' ); ?></label>
				<input type="email" required autocomplete="email" id="caltrixio-bis-email-<?php echo esc_attr( (string) $product->get_id() ); ?>" name="email" placeholder="<?php esc_attr_e( 'Your email address', 'caltrixio' ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Notify me', 'caltrixio' ); ?></button>
			</p>
			<p class="caltrixio-bis__optin">
				<label><input type="checkbox" name="optin" value="1" /> <?php echo esc_html( Caltrixio_Settings::get( 'optin_label' ) ); ?></label>
			</p>
			<p class="caltrixio-bis__status" role="status" aria-live="polite"></p>
		</form>
		<?php
		// Registered on wp_enqueue_scripts; printed in the footer, after the form.
		wp_enqueue_script( self::SCRIPT );
	}

	/**
	 * Register the form's script (assets/js/caltrixio-back-in-stock.js) and its settings.
	 * It depends on jQuery to follow WooCommerce's variation events. The page holds no
	 * nonce, so a cached copy is the same for every visitor and never goes stale.
	 */
	public static function register_script() {
		wp_register_script( self::SCRIPT, CALTRIXIO_URL . 'assets/js/caltrixio-back-in-stock.js', array( 'jquery' ), CALTRIXIO_VERSION, array( 'in_footer' => true ) );
		$config = array(
			'url'         => admin_url( 'admin-ajax.php' ),
			'action'      => self::AJAX_ACTION,
			'nonceAction' => self::NONCE_ACTION,
			'done'        => __( "Thanks! We'll email you when it's back.", 'caltrixio' ),
			'error'       => __( 'Something went wrong. Please check your email address and try again.', 'caltrixio' ),
		);
		wp_add_inline_script( self::SCRIPT, 'var caltrixioBackInStock = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * AJAX: a fresh nonce for the form, fetched when the shopper submits it. The product
	 * page may come from a page cache older than a nonce's life (up to 24 hours), so the
	 * nonce is not printed there. admin-ajax.php sends no-cache headers, and the response
	 * changes nothing; another site cannot read it (no CORS headers), so the nonce still
	 * guards subscribe() against cross-site posts.
	 */
	public static function nonce() {
		wp_send_json_success( array( 'nonce' => wp_create_nonce( self::AJAX_ACTION ) ) );
	}

	/**
	 * AJAX: record a back-in-stock request.
	 */
	public static function subscribe() {
		check_ajax_referer( self::AJAX_ACTION );
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key  = 'caltrixio_bis_' . md5( $ip );
		$hits = (int) get_transient( $key );
		if ( $hits >= self::RATE_LIMIT ) {
			wp_send_json_error( array( 'code' => 'rate_limited' ), 429 );
		}
		set_transient( $key, $hits + 1, 10 * MINUTE_IN_SECONDS );

		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'code' => 'invalid_email' ), 400 );
		}
		$email_key  = 'caltrixio_bis_e_' . md5( strtolower( $email ) );
		$email_hits = (int) get_transient( $email_key );
		if ( $email_hits >= self::EMAIL_LIMIT ) {
			wp_send_json_error( array( 'code' => 'rate_limited' ), 429 );
		}
		set_transient( $email_key, $email_hits + 1, HOUR_IN_SECONDS );
		$product   = wc_get_product( isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0 );
		$variation = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
		if ( ! $product || ! self::has_sold_out( $product ) ) {
			wp_send_json_error( array( 'code' => 'in_stock' ), 400 );
		}
		$item = $product;
		if ( $variation ) {
			$child = wc_get_product( $variation );
			if ( $child && (int) $child->get_parent_id() === (int) $product->get_id() ) {
				$item = $child;
			}
		}

		$profile = array( 'email' => strtolower( $email ) );
		$current = Caltrixio_Payloads::current_profile();
		if ( ! empty( $current['anonymous_id'] ) ) {
			$profile['anonymous_id'] = $current['anonymous_id'];
		}
		Caltrixio_Client::queue(
			'/v1/track',
			array(
				'event'      => 'Subscribed to Back in Stock',
				'profile'    => $profile,
				'properties' => Caltrixio_Payloads::product( $item ),
				// One request per person, product and day.
				'unique_id'  => 'bis-' . md5( strtolower( $email ) . '|' . $item->get_id() . '|' . gmdate( 'Y-m-d' ) ),
			)
		);
		// Marketing consent is relayed with the store's secret key, so it is taken only
		// from a signed-in customer for their own address. A guest can type anyone's
		// address, and nothing here confirms it (no double opt-in).
		$user = wp_get_current_user();
		$own  = $user && $user->exists() && strtolower( $user->user_email ) === strtolower( $email );
		if ( ! empty( $_POST['optin'] ) && $own ) {
			Caltrixio_Client::queue(
				'/v1/identify',
				array(
					'profile' => $profile,
					'consent' => array(
						'email'  => 'subscribed',
						'source' => 'back_in_stock_form',
					),
				)
			);
		}
		wp_send_json_success();
	}

	/**
	 * New review, approved straight away.
	 *
	 * @param int        $comment_id Comment id.
	 * @param int|string $approved   1 when approved.
	 */
	public static function review_posted( $comment_id, $approved ) {
		if ( 1 === $approved || '1' === $approved ) {
			self::send_review( get_comment( $comment_id ) );
		}
	}

	/**
	 * Review approved later by the store.
	 *
	 * @param string     $new_status New status.
	 * @param string     $old_status Old status.
	 * @param WP_Comment $comment    Comment.
	 */
	public static function review_status_changed( $new_status, $old_status, $comment ) {
		if ( 'approved' === $new_status && 'approved' !== $old_status ) {
			self::send_review( $comment );
		}
	}

	/**
	 * Submitted Review for an approved product review.
	 *
	 * @param WP_Comment|null $comment Comment.
	 */
	private static function send_review( $comment ) {
		if ( ! $comment instanceof WP_Comment || 'product' !== get_post_type( $comment->comment_post_ID ) ) {
			return;
		}
		if ( ! in_array( $comment->comment_type, array( 'review', 'comment', '' ), true ) || ! is_email( $comment->comment_author_email ) ) {
			return;
		}
		$product = wc_get_product( $comment->comment_post_ID );
		if ( ! $product ) {
			return;
		}
		$rating     = (int) get_comment_meta( $comment->comment_ID, 'rating', true );
		$properties = Caltrixio_Payloads::product( $product );
		unset( $properties['quantity'] );
		$properties['review_id'] = (string) $comment->comment_ID;
		$properties['review']    = wp_trim_words( wp_strip_all_tags( $comment->comment_content ), 80 );
		$properties['verified']  = function_exists( 'wc_review_is_from_verified_owner' ) && wc_review_is_from_verified_owner( $comment->comment_ID );
		if ( $rating > 0 ) {
			$properties['rating'] = $rating;
		}
		Caltrixio_Client::queue(
			'/v1/track',
			array(
				'event'      => 'Submitted Review',
				'profile'    => array( 'email' => strtolower( $comment->comment_author_email ) ),
				'properties' => $properties,
				'time'       => gmdate( 'c', strtotime( $comment->comment_date_gmt . ' UTC' ) ),
				'unique_id'  => 'review-' . $comment->comment_ID,
			)
		);
	}
}
