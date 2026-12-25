<?php
/**
 * P7-233: the included free domain, as the reseller's own per-product choice.
 *
 * ⚖️ Owner answers A207/A243 (2026-11-16): a free domain for a reseller's client on an annual
 * product is the RESELLER's choice, paid by the reseller at wholesale (the domain price less
 * the reseller domain discount). Our own direct free-domain grant never fires for a
 * reseller's client by itself.
 *
 * A hosting product carries the switch "Free domain with annual orders". When it is on and
 * the product is billed annually, the client's first eligible domain in the same order is
 * priced at 0 in the shop: one name per such product, once per customer per product (the
 * "already used" record is the customer's user meta, written when the order is PLACED, so
 * two unpaid orders cannot each take one; a cancelled order gives it back). Eligible = not
 * premium (the API's `is_premium`; unknown counts as premium) and its ending is in the
 * product's "Free domain endings" (empty = .com, .net, .org), like WHMCS's `freedomaintlds`. The
 * name is still registered from the reseller's Zinn® credit at wholesale on payment
 * (Domain_Product::register_paid), so the reseller pays for it and the client does not.
 * When the switch is off the domain is sold at its normal price.
 *
 * ⛔ A guest checkout gets no free domain: there is no account to record "already used"
 * against, so a second order could take a second free name.
 *
 * @package Zinn\Reseller
 */

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The per-product free-domain switch and the cart pricing it drives.
 */
class Free_Domain {

	/**
	 * Product meta: 'yes' when this hosting product includes a free domain on annual orders.
	 */
	public const META = '_zinn_reseller_free_domain';

	/**
	 * User meta: the hosting product ids this customer has already taken a free domain on.
	 */
	public const USED_META = '_zinn_reseller_free_domain_used';

	/**
	 * Product meta: the endings the free domain covers (".com,.net"), like WHMCS's
	 * `freedomaintlds`. Left empty, the product covers DEFAULT_TLDS.
	 */
	public const TLDS_META = '_zinn_reseller_free_domain_tlds';

	/**
	 * The endings a product covers when its list is empty (and every product from 1.7.61).
	 */
	public const DEFAULT_TLDS = '.com,.net,.org';

	/**
	 * Cart line key: the hosting product id a free domain line is included with.
	 */
	public const CART_FLAG = 'zinn_free_domain_for';

	/**
	 * Order line meta: the hosting product id the free domain was included with.
	 */
	public const ITEM_META = '_zinn_reseller_free_domain_for';

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'woocommerce_product_options_inventory_product_data', array( __CLASS__, 'product_field' ), 20 );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_field' ), 20 );
		// After Domain_Product::apply_prices (priority 10) has set each name's own price.
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'item_data' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'order_item' ), 20, 3 );
		// ⛔ Review finding: recorded when the order is PLACED (classic + block checkout), not
		// when it is paid, so a second unpaid order cannot take a second free name.
		// Processing/completed stay as a back-stop for orders made by other routes.
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'record_used' ), 30, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'record_used' ), 30, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'record_used' ), 30, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'record_used' ), 30, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'release_used' ), 30, 1 );
	}

	/**
	 * Whether a product includes a free domain: the switch is on AND it is billed annually.
	 *
	 * @param int $product_id The product.
	 * @return bool
	 */
	public static function product_includes( int $product_id ): bool {
		if ( $product_id <= 0 ) {
			return false;
		}
		return 'yes' === (string) get_post_meta( $product_id, self::META, true )
			&& '' !== (string) get_post_meta( $product_id, WooCommerce_Provisioning::PRODUCT_LINE_META, true )
			&& 'annual' === (string) get_post_meta( $product_id, WooCommerce_Provisioning::INTERVAL_META, true );
	}

	/**
	 * Which domain lines are free, as `cart key => hosting product id`.
	 *
	 * Pure: each eligible hosting product the customer has not already used gives ONE free
	 * name, the first domain line not yet given to another product, in cart order.
	 *
	 * @param array<int,array{key:string,kind:string,product_id:int,includes:bool}> $lines Cart lines in order.
	 * @param array<int,int>                                                        $used  Product ids already used.
	 * @return array<string,int>
	 */
	public static function pick( array $lines, array $used ): array {
		$used    = array_map( 'intval', $used );
		$grants  = array();
		$domains = array();
		foreach ( $lines as $line ) {
			if ( 'domain' === $line['kind'] ) {
				$domains[] = $line;
			} elseif ( 'hosting' === $line['kind'] && $line['includes'] && ! in_array( $line['product_id'], $used, true ) && ! isset( $grants[ $line['product_id'] ] ) ) {
				$grants[ $line['product_id'] ] = isset( $line['tlds'] ) && is_array( $line['tlds'] ) ? $line['tlds'] : array();
			}
		}
		$free = array();
		foreach ( $grants as $product_id => $tlds ) {
			foreach ( $domains as $domain ) {
				if ( isset( $free[ $domain['key'] ] ) ) {
					continue;
				}
				$premium = array_key_exists( 'premium', $domain ) ? $domain['premium'] : null;
				// Unknown premium status counts as premium: fail closed, the reseller pays.
				if ( self::name_eligible( (string) ( $domain['fqdn'] ?? '' ), false !== $premium, $tlds ) ) {
					$free[ $domain['key'] ] = (int) $product_id;
					break;
				}
			}
		}
		return $free;
	}

	/**
	 * Whether a name may be the free one: never premium, and its ending is in the list.
	 *
	 * ⛔ Review finding (P7-233): with no filter a client could take a premium name, or an
	 * expensive ending, free while the reseller paid for it. WHMCS frees only the product's
	 * `freedomaintlds`; this is the same rule. An empty list frees nothing.
	 *
	 * @param string            $fqdn    The name (any case).
	 * @param bool              $premium True when the API quoted it as premium (or did not say).
	 * @param array<int,string> $tlds    The product's free endings, from parse_tlds().
	 * @return bool
	 */
	public static function name_eligible( string $fqdn, bool $premium, array $tlds ): bool {
		$fqdn = strtolower( trim( $fqdn ) );
		if ( $premium || '' === $fqdn ) {
			return false;
		}
		foreach ( $tlds as $tld ) {
			$label = substr( $fqdn, 0, -strlen( $tld ) );
			if ( '' !== $tld && str_ends_with( $fqdn, $tld ) && '' !== $label && false === strpos( $label, '.' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A stored ending list (".com, NET,.co.uk") as lower-case, dotted, unique endings.
	 *
	 * @param string $raw As typed by the reseller.
	 * @return array<int,string>
	 */
	public static function parse_tlds( string $raw ): array {
		$out = array();
		foreach ( explode( ',', strtolower( $raw ) ) as $tld ) {
			$tld = trim( $tld );
			$tld = ltrim( $tld, '.' );
			if ( '' === $tld || ! preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)*$/', $tld ) ) {
				continue;
			}
			$out[ '.' . $tld ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * The free endings a product carries.
	 *
	 * @param int $product_id The product.
	 * @return array<int,string>
	 */
	public static function product_tlds( int $product_id ): array {
		if ( $product_id <= 0 ) {
			return array();
		}
		$raw = trim( (string) get_post_meta( $product_id, self::TLDS_META, true ) );
		// A product saved before 1.7.62, or left empty, covers the default endings.
		return self::parse_tlds( '' === $raw ? self::DEFAULT_TLDS : $raw );
	}

	/**
	 * The product ids a customer has already taken a free domain on.
	 *
	 * @param int $user_id The customer.
	 * @return array<int,int>
	 */
	public static function used( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$raw = get_user_meta( $user_id, self::USED_META, true );
		return is_array( $raw ) ? array_values( array_map( 'intval', $raw ) ) : array();
	}

	/**
	 * Price the free domain lines at 0 and mark them.
	 *
	 * @param object $cart The `WC_Cart`.
	 * @return void
	 */
	public static function apply( $cart ): void {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return;
		}
		$user  = (int) get_current_user_id();
		$lines = array();
		foreach ( $cart->get_cart() as $key => $line ) {
			$product_id = (int) ( $line['product_id'] ?? 0 );
			if ( ! empty( $line[ Domain_Product::FIELD ] ) ) {
				$lines[] = array(
					'key'        => (string) $key,
					'kind'       => 'domain',
					'product_id' => $product_id,
					'includes'   => false,
					'fqdn'       => (string) $line[ Domain_Product::FIELD ],
					'premium'    => 'no' === ( $line[ Domain_Product::CART_PREMIUM ] ?? '' ) ? false : true,
				);
			} else {
				$includes = self::product_includes( $product_id );
				$lines[]  = array(
					'key'        => (string) $key,
					'kind'       => 'hosting',
					'product_id' => $product_id,
					'includes'   => $includes,
					'tlds'       => $includes ? self::product_tlds( $product_id ) : array(),
				);
			}
		}
		$free = $user > 0 ? self::pick( $lines, self::used( $user ) ) : array();
		foreach ( $cart->get_cart() as $key => $line ) {
			if ( isset( $free[ $key ] ) ) {
				$cart->cart_contents[ $key ][ self::CART_FLAG ] = $free[ $key ];
				if ( isset( $line['data'] ) && is_object( $line['data'] ) ) {
					$line['data']->set_price( '0' );
				}
			} elseif ( isset( $cart->cart_contents[ $key ][ self::CART_FLAG ] ) ) {
				unset( $cart->cart_contents[ $key ][ self::CART_FLAG ] );
			}
		}
	}

	/**
	 * Say why the name is free, in the cart and at checkout.
	 *
	 * @param array<int,array<string,string>>|mixed $item_data Rows shown under the item.
	 * @param array<string,mixed>|mixed             $cart_item The cart line.
	 * @return array<int,array<string,string>>
	 */
	public static function item_data( $item_data, $cart_item ): array {
		$item_data = is_array( $item_data ) ? $item_data : array();
		if ( is_array( $cart_item ) && ! empty( $cart_item[ self::CART_FLAG ] ) ) {
			$item_data[] = array(
				'key'   => __( 'Price', 'zinn-reseller' ),
				'value' => __( 'Free with your annual hosting plan', 'zinn-reseller' ),
			);
		}
		return $item_data;
	}

	/**
	 * Write which hosting product the free name came with onto the order line.
	 *
	 * @param object $item          The new `WC_Order_Item_Product`.
	 * @param string $cart_item_key Unused.
	 * @param array  $values        The cart line.
	 * @return void
	 */
	public static function order_item( $item, $cart_item_key, $values ): void {
		unset( $cart_item_key );
		if ( is_array( $values ) && ! empty( $values[ self::CART_FLAG ] ) && is_object( $item ) ) {
			$item->add_meta_data( self::ITEM_META, (int) $values[ self::CART_FLAG ], true );
		}
	}

	/**
	 * The used list after adding the products an order took a free domain on.
	 *
	 * @param array<int,int> $used     Already used.
	 * @param array<int,int> $products Taken by this order.
	 * @return array<int,int>
	 */
	public static function merge_used( array $used, array $products ): array {
		$all = array_values( array_unique( array_map( 'intval', array_merge( $used, $products ) ) ) );
		return array_values( array_filter( $all, static fn( $id ) => $id > 0 ) );
	}

	/**
	 * The used list after giving back the products a cancelled order had taken.
	 *
	 * @param array<int,int> $used     Already used.
	 * @param array<int,int> $products Taken by the cancelled order.
	 * @return array<int,int>
	 */
	public static function without_used( array $used, array $products ): array {
		$products = array_map( 'intval', $products );
		return array_values( array_filter( array_map( 'intval', $used ), static fn( $id ) => ! in_array( $id, $products, true ) ) );
	}

	/**
	 * The customer and the products an order took a free domain on.
	 *
	 * @param int|object $order The order or its id (the block checkout passes the object).
	 * @return array{0:int,1:array<int,int>}|null
	 */
	private static function taken( $order ): ?array {
		if ( ! is_object( $order ) ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order ) : null;
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return null;
		}
		$user = (int) $order->get_customer_id();
		if ( $user <= 0 ) {
			return null;
		}
		$taken = array();
		foreach ( $order->get_items() as $item ) {
			$product_id = is_object( $item ) ? (int) $item->get_meta( self::ITEM_META ) : 0;
			if ( $product_id > 0 ) {
				$taken[] = $product_id;
			}
		}
		return array() === $taken ? null : array( $user, $taken );
	}

	/**
	 * When the order is placed (and again on payment): record each product it took a free
	 * domain on, so a second order, paid or not, cannot take another.
	 *
	 * @param int|object $order The order or its id.
	 * @return void
	 */
	public static function record_used( $order ): void {
		$taken = self::taken( $order );
		if ( null === $taken ) {
			return;
		}
		$used   = self::used( $taken[0] );
		$merged = self::merge_used( $used, $taken[1] );
		if ( $merged !== $used ) {
			update_user_meta( $taken[0], self::USED_META, $merged );
		}
	}

	/**
	 * A cancelled order gives its free domain back, so the client can order again.
	 *
	 * @param int|object $order The order or its id.
	 * @return void
	 */
	public static function release_used( $order ): void {
		$taken = self::taken( $order );
		if ( null === $taken ) {
			return;
		}
		$used = self::used( $taken[0] );
		$left = self::without_used( $used, $taken[1] );
		if ( $left !== $used ) {
			update_user_meta( $taken[0], self::USED_META, $left );
		}
	}

	/**
	 * The switch on the product's Inventory tab, beside the Zinn® billing interval.
	 *
	 * @return void
	 */
	public static function product_field(): void {
		if ( ! function_exists( 'woocommerce_wp_checkbox' ) ) {
			return;
		}
		woocommerce_wp_checkbox(
			array(
				'id'          => self::META,
				'label'       => __( 'Free domain with annual orders', 'zinn-reseller' ),
				'description' => __( 'When this product is billed annually, the client\'s first domain in the same order is free to them, once per client. You pay for the name from your Zinn® credit at your wholesale domain price.', 'zinn-reseller' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => self::TLDS_META,
				'label'       => __( 'Free domain endings', 'zinn-reseller' ),
				'desc_tip'    => true,
				'description' => __( 'The endings the free domain covers, separated by commas (for example .com,.net). Premium names are never free. Left empty, the free domain covers .com, .net and .org.', 'zinn-reseller' ),
			)
		);
	}

	/**
	 * Save the switch.
	 *
	 * @param int $product_id The product.
	 * @return void
	 */
	public static function save_product_field( int $product_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product save nonce before this action.
		update_post_meta( $product_id, self::META, isset( $_POST[ self::META ] ) ? 'yes' : 'no' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$raw = isset( $_POST[ self::TLDS_META ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::TLDS_META ] ) ) : '';
		update_post_meta( $product_id, self::TLDS_META, implode( ',', self::parse_tlds( $raw ) ) );
	}
}
