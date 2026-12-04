<?php
/**
 * Plugin Name:       Store Tracking for GA4
 * Plugin URI:        https://wa.me/8801888737916
 * Description:       Google tag (GA4), optional Consent Mode v2 cookie banner and GA4 ecommerce events for WooCommerce.
 * Version:           1.2.1
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Abdullah Al Noman
 * Author URI:        https://nomanwc.com/
 * Support:           WhatsApp +880 1888 737916
 * License:           GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

/* Settings. Each one can be overridden in wp-config.php. */
// The GA4 ID is set under Settings > Store Tracking. STG_GA4_ID in wp-config.php overrides it.
defined( 'STG_ITEM_ID' ) || define( 'STG_ITEM_ID', 'id' );                  // 'id' or 'sku'. Must match your Merchant Center feed.
defined( 'STG_COOKIE_BANNER' ) || define( 'STG_COOKIE_BANNER', false );     // true to show the built-in consent banner.
defined( 'STG_HIDE_PRICES_FROM_GUESTS' ) || define( 'STG_HIDE_PRICES_FROM_GUESTS', false ); // true for private B2B pricing.

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

final class Store_Tracking_GTM {

	const VERSION = '1.2.1';

	/** Product IDs rendered on this page. */
	private static $seen = array();

	/** Cart events created during this request. */
	private static $new = array();

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'wp_head', array( __CLASS__, 'head' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_footer', array( __CLASS__, 'footer' ), 15 );
		add_filter( 'post_class', array( __CLASS__, 'remember_product' ), 30, 3 );
		add_action( 'wc_ajax_stg_items', array( __CLASS__, 'ajax_items' ) );

		// Server-side hooks catch every add or remove: classic, AJAX, blocks and custom order forms.
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add' ), 20, 4 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'on_quantity' ), 20, 4 );
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'on_removed' ), 20, 2 );
		add_action( 'woocommerce_cart_item_restored', array( __CLASS__, 'on_restored' ), 20, 2 );
		add_action( 'woocommerce_applied_coupon', array( __CLASS__, 'on_coupon' ), 20 );
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 20, 2 );
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'on_signup' ), 20, 0 );
	}

	private static function ga4_id() {
		$id = defined( 'STG_GA4_ID' ) ? STG_GA4_ID : get_option( 'stg_ga4_id', '' );
		return preg_match( '/^G-[A-Z0-9]+$/', (string) $id ) ? $id : '';
	}

	/* ---------- Settings screen ---------- */

	public static function menu() {
		add_options_page( 'Store Tracking', 'Store Tracking', 'manage_options', 'store-tracking', array( __CLASS__, 'settings_page' ) );
	}

	public static function register_settings() {
		register_setting(
			'stg_settings',
			'stg_ga4_id',
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( __CLASS__, 'sanitize_id' ),
			)
		);
		add_settings_section( 'stg_main', '', '__return_false', 'store-tracking' );
		add_settings_field( 'stg_ga4_id', 'GA4 Measurement ID', array( __CLASS__, 'id_field' ), 'store-tracking', 'stg_main', array( 'label_for' => 'stg_ga4_id' ) );
	}

	public static function sanitize_id( $value ) {
		$value = strtoupper( trim( sanitize_text_field( (string) $value ) ) );
		if ( '' === $value || preg_match( '/^G-[A-Z0-9]+$/', $value ) ) {
			return $value;
		}
		add_settings_error( 'stg_ga4_id', 'stg_bad_id', 'That is not a GA4 Measurement ID. It starts with G-.' );
		return get_option( 'stg_ga4_id', '' );
	}

	public static function id_field() {
		$locked = defined( 'STG_GA4_ID' );
		printf(
			'<input type="text" id="stg_ga4_id" name="stg_ga4_id" class="regular-text" value="%s" placeholder="G-XXXXXXXXXX"%s>',
			esc_attr( $locked ? STG_GA4_ID : get_option( 'stg_ga4_id', '' ) ),
			$locked ? ' disabled' : ''
		);
		echo '<p class="description">' . esc_html( $locked ? 'Set by STG_GA4_ID in wp-config.php.' : 'Tracking stays off while this is empty.' ) . '</p>';
	}

	public static function settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>Store Tracking</h1><form action="options.php" method="post">';
		settings_fields( 'stg_settings' );
		do_settings_sections( 'store-tracking' );
		submit_button();
		echo '</form></div>';
	}

	private static function active() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return self::ga4_id() && ! is_admin() && ! is_feed() && ! is_preview() && ! is_customize_preview() && ! isset( $_GET['elementor-preview'] );
	}

	/* ---------- <head>: consent defaults, then the Google snippet ---------- */

	public static function head() {
		if ( ! self::active() ) {
			return;
		}

		if ( STG_COOKIE_BANNER ) :
			?>
<script data-cfasync="false" data-no-optimize="1" data-no-defer="1">
window.dataLayer = window.dataLayer || [];
function gtag(){dataLayer.push(arguments);}
gtag('consent','default',{ad_storage:'granted',ad_user_data:'granted',ad_personalization:'granted',analytics_storage:'granted'});
gtag('consent','default',{ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied',analytics_storage:'denied',region:['AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE','IS','LI','NO','GB','CH']});
(function(){var m=document.cookie.match(/(?:^|; )stg_consent=(all|analytics|none)(?:;|$)/);if(!m){return;}var ads=m[1]==='all'?'granted':'denied';gtag('consent','update',{ad_storage:ads,ad_user_data:ads,ad_personalization:ads,analytics_storage:m[1]==='none'?'denied':'granted'});})();
</script>
			<?php
		endif;
		?>
<script data-cfasync="false" data-no-optimize="1" async src="https://www.googletagmanager.com/gtag/js?id=<?php echo esc_attr( self::ga4_id() ); ?>"></script>
<script data-cfasync="false" data-no-optimize="1" data-no-defer="1">
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
  gtag('config', <?php echo wp_json_encode( self::ga4_id() ); ?>);
</script>
		<?php
	}

	public static function enqueue() {
		if ( ! self::active() ) {
			return;
		}
		wp_enqueue_script(
			'store-tracking-gtm',
			plugins_url( 'assets/tracking.js', __FILE__ ),
			array(),
			self::VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/* ---------- Footer: page data and cookie banner ---------- */

	public static function remember_product( $classes, $css_class, $post_id ) {
		if ( ! is_admin() && count( self::$seen ) < 100 && 'product' === get_post_type( $post_id ) ) {
			self::$seen[ $post_id ] = true;
		}
		return $classes;
	}

	public static function footer() {
		if ( ! self::active() ) {
			return;
		}

		$events = array();
		$cart   = null;

		if ( is_order_received_page() ) {
			$purchase = self::purchase();
			if ( $purchase ) {
				$events[] = array(
					'event'     => 'purchase',
					'ecommerce' => $purchase,
				);
			}
		} elseif ( is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$item     = self::item( $product );
				$events[] = array(
					'event'     => 'view_item',
					'ecommerce' => self::money( array( $item ), isset( $item['price'] ) ? $item['price'] : null ),
				);
			}
		} elseif ( ( is_cart() || ( is_checkout() && ! is_wc_endpoint_url( 'order-pay' ) ) ) && WC()->cart && ! WC()->cart->is_empty() ) {
			$cart     = self::cart();
			$events[] = array(
				'event'     => is_cart() ? 'view_cart' : 'begin_checkout',
				'ecommerce' => $cart,
			);
		}

		$products = array();
		foreach ( array_keys( self::$seen ) as $id ) {
			$product = wc_get_product( $id );
			if ( $product && self::is_public( $product ) ) {
				$products[ $id ] = self::item( $product );
			}
		}

		$data = array(
			'currency'     => get_woocommerce_currency(),
			'itemsUrl'     => WC_AJAX::get_endpoint( 'stg_items' ),
			'cookiePath'   => COOKIEPATH ? COOKIEPATH : '/',
			'cookieDomain' => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'listName'     => self::list_name(),
			'products'     => (object) $products,
			'events'       => $events,
			'cart'         => is_checkout() ? $cart : null,
		);

		wp_add_inline_script( 'store-tracking-gtm', 'window.stgData = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );

		if ( STG_COOKIE_BANNER ) {
			self::banner();
		}
	}

	private static function banner() {
		$policy = get_privacy_policy_url();
		?>
<div id="stg-consent" role="dialog" aria-label="Cookie consent" hidden>
	<p>We use cookies to measure how our store is used and to show relevant ads.
	<?php if ( $policy ) : ?>
		<a href="<?php echo esc_url( $policy ); ?>">Privacy policy</a>
	<?php endif; ?>
	</p>
	<div>
		<button type="button" data-consent="all">Accept all</button>
		<button type="button" data-consent="analytics">Analytics only</button>
		<button type="button" data-consent="none">Reject</button>
	</div>
</div>
<style>
#stg-consent{position:fixed;left:16px;right:16px;bottom:16px;z-index:999999;max-width:720px;margin:0 auto;padding:16px;background:#fff;color:#111;border:1px solid #ccc;border-radius:8px;box-shadow:0 8px 30px rgba(0,0,0,.18);font-size:14px;line-height:1.5}
#stg-consent[hidden]{display:none}
#stg-consent p{margin:0 0 12px}
#stg-consent a{color:inherit;text-decoration:underline}
#stg-consent div{display:flex;flex-wrap:wrap;gap:8px}
#stg-consent button{flex:1 1 130px;margin:0;padding:10px 14px;background:#111;color:#fff;border:1px solid #111;border-radius:6px;font:inherit;cursor:pointer}
</style>
		<?php
	}

	/* ---------- Product, cart and order data ---------- */

	private static function text( $value ) {
		return html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	private static function amount( $value ) {
		return round( (float) $value, wc_get_price_decimals() );
	}

	private static function show_prices() {
		return ! STG_HIDE_PRICES_FROM_GUESTS || is_user_logged_in();
	}

	private static function item( $product ) {
		$parent = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		$parent = $parent ? $parent : $product;
		$sku    = 'sku' === STG_ITEM_ID ? $product->get_sku() : '';

		$item = array(
			'item_id'                  => (string) ( $sku ? $sku : $product->get_id() ),
			'item_name'                => self::text( $parent->get_name() ),
			'google_business_vertical' => 'retail',
		);

		if ( self::show_prices() && '' !== (string) $product->get_price() ) {
			$item['price'] = self::amount( wc_get_price_excluding_tax( $product ) );
		}
		if ( $product->is_type( 'variation' ) ) {
			$item['item_variant'] = self::text( wc_get_formatted_variation( $product, true, false ) );
		}
		if ( taxonomy_exists( 'product_brand' ) ) {
			$brands = wc_get_product_terms( $parent->get_id(), 'product_brand', array( 'fields' => 'names' ) );
			if ( $brands ) {
				$item['item_brand'] = self::text( $brands[0] );
			}
		}

		$terms = wc_get_product_terms( $parent->get_id(), 'product_cat', array( 'orderby' => 'parent' ) );
		if ( $terms ) {
			$term    = end( $terms );
			$chain   = array_reverse( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) );
			$chain[] = $term->term_id;
			foreach ( array_slice( $chain, 0, 5 ) as $level => $term_id ) {
				$node = get_term( $term_id, 'product_cat' );
				if ( $node && ! is_wp_error( $node ) ) {
					$item[ 0 === $level ? 'item_category' : 'item_category' . ( $level + 1 ) ] = self::text( $node->name );
				}
			}
		}

		return $item;
	}

	private static function money( $items, $value, $extra = array() ) {
		$data = array( 'currency' => get_woocommerce_currency() );
		if ( null !== $value && self::show_prices() ) {
			$data['value'] = self::amount( $value );
		}
		return array_merge( $data, $extra, array( 'items' => $items ) );
	}

	/** Price is what the customer pays per unit, after discounts and before tax. */
	private static function line_item( $product, $quantity, $subtotal, $total ) {
		$item             = self::item( $product );
		$item['quantity'] = $quantity;
		if ( self::show_prices() ) {
			$item['price'] = self::amount( $total / $quantity );
			if ( $subtotal > $total ) {
				$item['discount'] = self::amount( ( $subtotal - $total ) / $quantity );
			}
		}
		return $item;
	}

	private static function cart() {
		$items = array();
		$value = 0;
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( empty( $line['data'] ) || $line['quantity'] <= 0 ) {
				continue;
			}
			$total    = isset( $line['line_total'] ) ? (float) $line['line_total'] : 0;
			$subtotal = isset( $line['line_subtotal'] ) ? (float) $line['line_subtotal'] : $total;
			$items[]  = self::line_item( $line['data'], $line['quantity'], $subtotal, $total );
			$value   += $total;
		}
		$coupons = WC()->cart->get_applied_coupons();
		return self::money( $items, $value, $coupons ? array( 'coupon' => implode( ',', $coupons ) ) : array() );
	}

	/** Purchase data, returned once per order. */
	private static function purchase() {
		global $wp;
		$order_id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : '';

		if ( ! $order || ! $key || ! $order->key_is_valid( $key ) || $order->has_status( array( 'failed', 'cancelled' ) ) || $order->get_meta( '_stg_tracked' ) ) {
			return null;
		}

		$items = array();
		$value = 0;
		foreach ( $order->get_items() as $line ) {
			$product  = $line->get_product();
			$quantity = $line->get_quantity();
			if ( $quantity <= 0 ) {
				continue;
			}
			if ( $product ) {
				$item = self::line_item( $product, $quantity, (float) $line->get_subtotal(), (float) $line->get_total() );
			} else {
				$item = array(
					'item_id'   => (string) ( $line->get_variation_id() ? $line->get_variation_id() : $line->get_product_id() ),
					'item_name' => self::text( $line->get_name() ),
					'price'     => self::amount( $line->get_total() / $quantity ),
					'quantity'  => $quantity,
				);
			}
			$items[] = $item;
			$value  += (float) $line->get_total();
		}

		$data = array(
			'transaction_id' => (string) $order->get_order_number(),
			'currency'       => $order->get_currency(),
			'value'          => self::amount( $value ),
			'tax'            => self::amount( $order->get_total_tax() ),
			'shipping'       => self::amount( $order->get_shipping_total() ),
			'items'          => $items,
		);

		if ( $order->get_coupon_codes() ) {
			$data['coupon'] = implode( ',', $order->get_coupon_codes() );
		}

		if ( $order->get_billing_email() ) {
			$previous              = wc_get_orders(
				array(
					'billing_email' => $order->get_billing_email(),
					'status'        => wc_get_is_paid_statuses(),
					'date_created'  => '>' . ( time() - 540 * DAY_IN_SECONDS ),
					'exclude'       => array( $order->get_id() ),
					'limit'         => 1,
					'return'        => 'ids',
				)
			);
			$data['customer_type'] = $previous ? 'returning' : 'new';
		}

		$order->update_meta_data( '_stg_tracked', time() );
		$order->save();

		return $data;
	}

	private static function list_name() {
		if ( is_search() ) {
			return 'Search results';
		}
		if ( is_shop() ) {
			return 'Shop';
		}
		if ( is_product_category() || is_product_tag() ) {
			return 'Category: ' . self::text( single_term_title( '', false ) );
		}
		if ( is_front_page() ) {
			return 'Home';
		}
		return 'Product list';
	}

	private static function is_public( $product ) {
		$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		return 'publish' === get_post_status( $id ) && 'publish' === $product->get_status() && '' === get_post_field( 'post_password', $id );
	}

	/** Public product data for items that were added or removed. Read only. */
	public static function ajax_items() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw = isset( $_GET['ids'] ) && is_string( $_GET['ids'] ) ? sanitize_text_field( wp_unslash( $_GET['ids'] ) ) : '';
		$ids = array_slice( array_unique( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) ), 0, 150 );
		$map = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product && self::is_public( $product ) ) {
				$map[ $id ] = self::item( $product );
			}
		}
		wp_send_json( (object) $map );
	}

	/* ---------- Event queue: a small cookie the browser reads and clears ---------- */

	private static function queue( $body, $cart_key = '' ) {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}
		$uid               = bin2hex( random_bytes( 2 ) );
		self::$new[ $uid ] = array(
			'token' => $uid . ':' . $body,
			'key'   => $cart_key,
		);
		self::write_queue();
	}

	private static function write_queue() {
		if ( headers_sent() ) {
			return;
		}
		$old    = isset( $_COOKIE['stg_q'] ) && is_string( $_COOKIE['stg_q'] ) ? explode( '|', sanitize_text_field( wp_unslash( $_COOKIE['stg_q'] ) ) ) : array();
		// sanitize_text_field() strips %xx sequences, so coupon codes travel as base64url.
		$old    = preg_grep( '/^[a-f0-9]{4}:(?:[ar]:\d+:\d+(?:\.\d+)?|c:[A-Za-z0-9_-]{1,150}|l|s)$/', $old );
		$tokens = array_merge( array_values( $old ), array_values( wp_list_pluck( self::$new, 'token' ) ) );

		// Kept small so response headers stay within server limits.
		while ( strlen( implode( '|', $tokens ) ) > 1800 ) {
			array_shift( $tokens );
		}

		// A bulk add runs this many times. Send one stg_q header, not one per item.
		$others = array();
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'Set-Cookie:' ) && 0 !== strpos( ltrim( substr( $header, 11 ) ), 'stg_q=' ) ) {
				$others[] = $header;
			}
		}
		header_remove( 'Set-Cookie' );
		foreach ( $others as $header ) {
			header( $header, false );
		}

		setrawcookie(
			'stg_q',
			implode( '|', $tokens ),
			array(
				'expires'  => time() + HOUR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}

	private static function queue_line( $type, $line, $quantity, $cart_key = '' ) {
		$id = ! empty( $line['variation_id'] ) ? $line['variation_id'] : ( isset( $line['product_id'] ) ? $line['product_id'] : 0 );
		if ( $id && $quantity > 0 ) {
			self::queue( $type . ':' . absint( $id ) . ':' . (float) $quantity, $cart_key );
		}
	}

	public static function on_add( $cart_key, $product_id, $quantity, $variation_id ) {
		// Adding an item already in the cart also fires the quantity hook. Count it once.
		foreach ( self::$new as $uid => $event ) {
			if ( $event['key'] === $cart_key ) {
				unset( self::$new[ $uid ] );
			}
		}
		self::queue_line(
			'a',
			array(
				'product_id'   => $product_id,
				'variation_id' => $variation_id,
			),
			$quantity
		);
	}

	public static function on_quantity( $cart_key, $quantity, $old_quantity, $cart ) {
		$change = (float) $quantity - (float) $old_quantity;
		if ( $change && isset( $cart->cart_contents[ $cart_key ] ) ) {
			self::queue_line( $change > 0 ? 'a' : 'r', $cart->cart_contents[ $cart_key ], abs( $change ), $cart_key );
		}
	}

	public static function on_removed( $cart_key, $cart ) {
		if ( isset( $cart->removed_cart_contents[ $cart_key ] ) ) {
			$line = $cart->removed_cart_contents[ $cart_key ];
			self::queue_line( 'r', $line, $line['quantity'] );
		}
	}

	public static function on_restored( $cart_key, $cart ) {
		if ( isset( $cart->cart_contents[ $cart_key ] ) ) {
			$line = $cart->cart_contents[ $cart_key ];
			self::queue_line( 'a', $line, $line['quantity'] );
		}
	}

	public static function on_coupon( $code ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		self::queue( 'c:' . rtrim( strtr( base64_encode( substr( (string) $code, 0, 100 ) ), '+/', '-_' ), '=' ) );
	}

	public static function on_login( $login, $user ) {
		if ( ! user_can( $user, 'edit_posts' ) && ! user_can( $user, 'manage_woocommerce' ) ) {
			self::queue( 'l' );
		}
	}

	public static function on_signup() {
		self::queue( 's' );
	}
}

add_action( 'plugins_loaded', array( 'Store_Tracking_GTM', 'init' ) );
