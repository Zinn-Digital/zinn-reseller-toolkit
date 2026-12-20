<?php
/**
 * The customer's domain, asked for on the product page and carried onto the order.
 *
 * ⛔⛔ Without this a shop could not sell hosting out of the box (P7-213 build defect 1):
 * provisioning reads the order item's `zinn_domain`, and nothing in a stock WooCommerce
 * shop ever wrote it, so every paid order failed with "no domain". The field is asked for
 * on the product page (one hosting product = one site = one domain), checked there, shown
 * in the cart and at checkout, and written onto the order line item that provisioning reads.
 *
 * A shop that already collects the domain its own way turns this off with the
 * `zinn_reseller_collect_domain` filter (return false), per product if it likes.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects the hosting domain for products that carry a Zinn® product line.
 */
class Checkout_Domain {

	/**
	 * The form field name, and the cart item key it is stored under.
	 */
	public const FIELD = 'zinn_domain';

	/**
	 * Hook the product page, the cart and the order.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'woocommerce_before_add_to_cart_button', array( __CLASS__, 'field' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'cart_item_data' ), 10, 2 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'order_item' ), 10, 3 );
		add_filter( 'woocommerce_order_item_display_meta_key', array( __CLASS__, 'meta_label' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( __CLASS__, 'loop_url' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( __CLASS__, 'loop_text' ), 10, 2 );
		add_filter( 'woocommerce_product_supports', array( __CLASS__, 'supports' ), 10, 3 );
		add_filter( 'woocommerce_is_sold_individually', array( __CLASS__, 'sold_individually' ), 10, 2 );
	}

	/**
	 * Turn what a customer typed into a bare hostname, or '' when it is not one.
	 *
	 * Accepts `https://Example.com/path`, `example.com:443` and `example.com.`; refuses an
	 * address with no dot, a label over 63 characters, a label that starts or ends with a
	 * hyphen, and anything that is not letters, digits and hyphens (IDNs are converted to
	 * their `xn--` form first when PHP's intl extension is there).
	 *
	 * @param string $raw What was typed.
	 * @return string
	 */
	public static function normalise( string $raw ): string {
		$host = strtolower( trim( $raw ) );
		$host = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $host );
		$host = (string) preg_replace( '#[/?\#].*$#', '', $host );
		$host = (string) preg_replace( '#:\d+$#', '', $host );
		$host = rtrim( $host, '.' );
		if ( '' !== $host && preg_match( '/[^\x20-\x7e]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			$host  = false === $ascii ? '' : strtolower( $ascii );
		}
		if ( strlen( $host ) > 253 ) {
			return '';
		}
		$label = '(?!-)[a-z0-9-]{1,63}(?<!-)';
		if ( ! preg_match( '/^(' . $label . '\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/', $host ) ) {
			return '';
		}
		return $host;
	}

	/**
	 * Whether a product sells Zinn® hosting and the shop wants the domain asked for here.
	 *
	 * @param mixed $product A `WC_Product`, or a product id.
	 * @return bool
	 */
	public static function applies( $product ): bool {
		if ( is_numeric( $product ) && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( (int) $product );
		}
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_meta' ) ) {
			return false;
		}
		$line = trim( (string) $product->get_meta( WooCommerce_Provisioning::PRODUCT_LINE_META ) );
		if ( '' === $line && method_exists( $product, 'get_parent_id' ) && (int) $product->get_parent_id() > 0 && function_exists( 'wc_get_product' ) ) {
			$parent = wc_get_product( (int) $product->get_parent_id() );
			$line   = is_object( $parent ) ? trim( (string) $parent->get_meta( WooCommerce_Provisioning::PRODUCT_LINE_META ) ) : '';
		}
		if ( '' === $line ) {
			return false;
		}
		/**
		 * Whether the Reseller Toolkit asks for the hosting domain on this product's page.
		 *
		 * Return false when the shop collects it another way and writes the order item's
		 * `zinn_domain` meta itself.
		 *
		 * @param bool  $collect Default true.
		 * @param mixed $product The product.
		 */
		return (bool) apply_filters( 'zinn_reseller_collect_domain', true, $product );
	}

	/**
	 * The field on the product page.
	 *
	 * @return void
	 */
	public static function field(): void {
		global $product;
		if ( ! self::applies( $product ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a prefill from a link (the domain search hands the name on), never acted on.
		$prefill = isset( $_GET['zdrt_domain'] ) ? self::normalise( sanitize_text_field( wp_unslash( (string) $_GET['zdrt_domain'] ) ) ) : '';
		printf(
			'<p class="form-row form-row-wide zdrt-domain-field"><label for="zdrt-domain">%1$s <abbr class="required" title="%2$s">*</abbr></label><input type="text" class="input-text" id="zdrt-domain" name="%3$s" value="%4$s" placeholder="%5$s" autocomplete="off" autocapitalize="none" spellcheck="false" dir="ltr" required /><span class="description">%6$s</span></p>',
			esc_html__( 'Domain for this hosting', 'zinn-reseller' ),
			esc_attr__( 'required', 'zinn-reseller' ),
			esc_attr( self::FIELD ),
			esc_attr( $prefill ),
			esc_attr__( 'example.com', 'zinn-reseller' ),
			esc_html__( 'The website address this hosting is for. You can point the domain at us after you order.', 'zinn-reseller' )
		);
	}

	/**
	 * The domain posted with an add-to-cart, normalised ('' when missing or not a hostname).
	 *
	 * @return string
	 */
	private static function posted(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's own add-to-cart form carries no nonce; this only validates what it posts.
		$raw = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD ] ) ) : '';
		return self::normalise( $raw );
	}

	/**
	 * Refuse an add-to-cart of a hosting product with no usable domain.
	 *
	 * @param mixed $passed     Whether earlier checks passed.
	 * @param mixed $product_id Product id.
	 * @return bool
	 */
	public static function validate( $passed, $product_id ): bool {
		if ( ! $passed || ! self::applies( $product_id ) ) {
			return (bool) $passed;
		}
		if ( '' === self::posted() ) {
			wc_add_notice( __( 'Please enter the domain this hosting is for, such as example.com.', 'zinn-reseller' ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Store the domain with the cart item.
	 *
	 * @param mixed $data       Cart item data.
	 * @param mixed $product_id Product id.
	 * @return array<string,mixed>
	 */
	public static function cart_item_data( $data, $product_id ): array {
		$data = is_array( $data ) ? $data : array();
		if ( self::applies( $product_id ) ) {
			$domain = self::posted();
			if ( '' !== $domain ) {
				$data[ self::FIELD ] = $domain;
			}
		}
		return $data;
	}

	/**
	 * Show the domain under the item in the cart and at checkout.
	 *
	 * @param mixed $item_data Rows already shown.
	 * @param mixed $cart_item The cart item.
	 * @return array<int,array<string,string>>
	 */
	public static function item_data( $item_data, $cart_item ): array {
		$item_data = is_array( $item_data ) ? $item_data : array();
		if ( is_array( $cart_item ) && ! empty( $cart_item[ self::FIELD ] ) ) {
			$item_data[] = array(
				'key'   => __( 'Domain', 'zinn-reseller' ),
				'value' => (string) $cart_item[ self::FIELD ],
			);
		}
		return $item_data;
	}

	/**
	 * Write the domain onto the order line item that provisioning reads.
	 *
	 * @param mixed  $item          `WC_Order_Item_Product`.
	 * @param string $cart_item_key Cart item key (unused).
	 * @param mixed  $values        The cart item.
	 * @return void
	 */
	public static function order_item( $item, $cart_item_key, $values ): void {
		unset( $cart_item_key );
		if ( is_object( $item ) && method_exists( $item, 'add_meta_data' ) && is_array( $values ) && ! empty( $values[ self::FIELD ] ) ) {
			$item->add_meta_data( WooCommerce_Provisioning::ITEM_DOMAIN_META, (string) $values[ self::FIELD ], true );
		}
	}

	/**
	 * Label the order line's domain "Domain" on the order-received page, e-mails and the order
	 * screen, as the cart does, instead of the raw meta key `zinn_domain`.
	 *
	 * @param mixed $display_key The label WooCommerce would show.
	 * @param mixed $meta        The meta row (`WC_Meta_Data`, with a `key`).
	 * @return string
	 */
	public static function meta_label( $display_key, $meta ): string {
		$key = is_object( $meta ) && isset( $meta->key ) ? (string) $meta->key : '';
		if ( WooCommerce_Provisioning::ITEM_DOMAIN_META === $key ) {
			return __( 'Domain', 'zinn-reseller' );
		}
		// P7-213 r43: the order screen showed the raw `_zinn_reseller_site_id` key beside the site's id.
		if ( WooCommerce_Provisioning::ITEM_SITE_META === $key ) {
			return __( 'Hosting site ID', 'zinn-reseller' );
		}
		return is_scalar( $display_key ) ? (string) $display_key : '';
	}

	/**
	 * A hosting product's shop-loop button goes to its page, where the domain is asked.
	 *
	 * @param mixed $url     Add-to-cart URL.
	 * @param mixed $product The product.
	 * @return string
	 */
	public static function loop_url( $url, $product ): string {
		if ( self::applies( $product ) && method_exists( $product, 'get_permalink' ) ) {
			return (string) $product->get_permalink();
		}
		return (string) $url;
	}

	/**
	 * The shop-loop button label for a hosting product.
	 *
	 * @param mixed $text    Button text.
	 * @param mixed $product The product.
	 * @return string
	 */
	public static function loop_text( $text, $product ): string {
		return self::applies( $product ) ? __( 'Choose domain', 'zinn-reseller' ) : (string) $text;
	}

	/**
	 * No AJAX add-to-cart from the shop loop: it would skip the domain.
	 *
	 * @param mixed  $supports Whether supported.
	 * @param string $feature  Feature name.
	 * @param mixed  $product  The product.
	 * @return bool
	 */
	public static function supports( $supports, $feature, $product ): bool {
		if ( 'ajax_add_to_cart' === $feature && self::applies( $product ) ) {
			return false;
		}
		return (bool) $supports;
	}

	/**
	 * One hosting product per cart line: one site, one domain.
	 *
	 * @param mixed $individually Whether sold individually.
	 * @param mixed $product      The product.
	 * @return bool
	 */
	public static function sold_individually( $individually, $product ): bool {
		return self::applies( $product ) ? true : (bool) $individually;
	}
}
