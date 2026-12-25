<?php
/**
 * Sell a searched domain through the reseller's OWN shop cart (P7-214).
 *
 * ⛔⛔ Before this, "Register it" on the domain search sent the visitor OUT to our panel: the
 * reseller lost the sale and their customer saw our brand. Now a shop that marks one
 * WooCommerce product as its "domain product" gets the visitor into its own cart:
 *
 *   1. The search links "Register it" to `?add-to-cart=<product>&zinn_domain_name=<fqdn>`.
 *   2. Adding to cart RE-CHECKS the name with the API (never trusts the URL) and prices it:
 *      the product's own price, or the platform price plus the shop's mark-up percentage.
 *   3. When the order is paid the name is registered at the reseller's wholesale price from
 *      their Zinn® credit (`POST /v1/reseller/domain-orders`, `Idempotency-Key` per line).
 *   4. When the credit is short, or anything else refuses it, the order is put ON HOLD with a
 *      note that says why and how to release it. ⛔ NEVER refunded or cancelled: the customer
 *      paid, the reseller tops up and sets the order back to Processing, and the same
 *      idempotency key registers it exactly once.
 *
 * ⛔ The item meta key is `zinn_domain_name`, NOT the hosting `zinn_domain`: provisioning
 * treats any line carrying `zinn_domain` as hosting, so reusing it would try to build a
 * website for every domain sold.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The WooCommerce domain product: cart, price and registration on payment.
 */
class Domain_Product {

	/**
	 * Product meta: `yes` when this product sells the searched domain.
	 */
	public const PRODUCT_META = '_zinn_reseller_domain_product';

	/**
	 * Product meta: mark-up percentage on the platform price ('' = use the product's own price).
	 */
	public const MARKUP_META = '_zinn_reseller_domain_markup';

	/**
	 * Request field, cart key and order item meta that carry the domain name.
	 */
	public const FIELD = 'zinn_domain_name';

	/**
	 * Cart key for the price worked out when the name was added.
	 */
	public const CART_PRICE = 'zinn_domain_price';

	/**
	 * Cart key: 'no' when the API quoted the name as NOT premium, 'yes' otherwise. A line
	 * without it (a cart from before 1.7.62) counts as premium for Free_Domain.
	 */
	public const CART_PREMIUM = 'zinn_domain_premium';

	/**
	 * Order item meta: the platform's domain order id once registered.
	 */
	public const ITEM_ORDER_META = '_zinn_reseller_domain_order_id';

	/**
	 * Hook the product editor, the cart and the paid order.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_fields' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_fields' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'cart_item_data' ), 10, 2 );
		add_filter( 'woocommerce_get_item_data', array( __CLASS__, 'item_data' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'apply_prices' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'order_item' ), 10, 3 );
		add_filter( 'woocommerce_order_item_display_meta_key', array( __CLASS__, 'meta_label' ), 10, 2 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'register_paid' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'register_paid' ), 20, 1 );
	}

	/**
	 * Whether a product is the shop's domain product.
	 *
	 * @param mixed $product A `WC_Product`, or a product id.
	 * @return bool
	 */
	public static function is_domain_product( $product ): bool {
		if ( is_numeric( $product ) && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( (int) $product );
		}
		return is_object( $product ) && method_exists( $product, 'get_meta' ) && 'yes' === (string) $product->get_meta( self::PRODUCT_META );
	}

	/**
	 * The shop's domain product id, or 0 when it has not marked one.
	 *
	 * @return int
	 */
	public static function product_id(): int {
		static $id = null;
		if ( null !== $id ) {
			return $id;
		}
		$id = 0;
		if ( function_exists( 'wc_get_products' ) ) {
			$found = wc_get_products(
				array(
					'status'     => 'publish',
					'limit'      => 1,
					'return'     => 'ids',
					'meta_key'   => self::PRODUCT_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed lookup per search page.
					'meta_value' => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
				)
			);
			$id    = is_array( $found ) && isset( $found[0] ) ? (int) $found[0] : 0;
		}
		return $id;
	}

	/**
	 * Where "Register it" sends the visitor: the shop's cart, with the name.
	 *
	 * @param int    $product_id The domain product.
	 * @param string $fqdn       The name.
	 * @return string
	 */
	public static function add_to_cart_url( int $product_id, string $fqdn ): string {
		$base = function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : home_url( '/' );
		return add_query_arg(
			array(
				'add-to-cart' => $product_id,
				self::FIELD   => rawurlencode( $fqdn ),
			),
			$base
		);
	}

	/**
	 * Split a name into the `sld` and `tld` the API wants (`acme.co.uk` -> `acme` + `co.uk`).
	 *
	 * @param string $fqdn A normalised name.
	 * @return array{sld:string,tld:string}|null Null when it is not label + extension.
	 */
	public static function split( string $fqdn ): ?array {
		$fqdn = Checkout_Domain::normalise( $fqdn );
		$dot  = strpos( $fqdn, '.' );
		if ( '' === $fqdn || false === $dot ) {
			return null;
		}
		return array(
			'sld' => substr( $fqdn, 0, $dot ),
			'tld' => substr( $fqdn, $dot + 1 ),
		);
	}

	/**
	 * The price the visitor pays, in the shop's currency, as a decimal string.
	 *
	 * ⛔ With a mark-up set, the platform price is used only when it is in the shop's own
	 * currency: converting at an invented rate would sell at the wrong price. An unpriced
	 * name (`price` null) is never free either. Both return null, and the name is refused.
	 *
	 * @param array<string,mixed> $result        One `DomainSearchResult`.
	 * @param string              $product_price The product's own price ('' when unset).
	 * @param string              $markup        Mark-up percentage ('' = use the product price).
	 * @param string              $currency      The shop's currency code.
	 * @return string|null
	 */
	public static function price_for( array $result, string $product_price, string $markup, string $currency ): ?string {
		if ( '' === trim( $markup ) ) {
			return is_numeric( $product_price ) ? (string) $product_price : null;
		}
		$price = isset( $result['price'] ) && is_array( $result['price'] ) ? $result['price'] : null;
		if ( null === $price || ! isset( $price['amount_minor'], $price['currency'] ) || ! is_numeric( $markup ) ) {
			return null;
		}
		if ( strtoupper( (string) $price['currency'] ) !== strtoupper( $currency ) ) {
			return null;
		}
		$minor = (int) ceil( ( (int) $price['amount_minor'] ) * ( 100 + (float) $markup ) / 100 );
		return sprintf( '%d.%02d', intdiv( $minor, 100 ), $minor % 100 );
	}

	/**
	 * The editor fields on the product's General tab.
	 *
	 * @return void
	 */
	public static function product_fields(): void {
		if ( ! function_exists( 'woocommerce_wp_checkbox' ) ) {
			return;
		}
		echo '<div class="options_group">';
		woocommerce_wp_checkbox(
			array(
				'id'          => self::PRODUCT_META,
				'label'       => __( 'Zinn® domain product', 'zinn-reseller' ),
				'description' => __( 'Sell the names visitors find with the [zinn_domain_search] box through this product. Each paid order registers the name from your Zinn® credit at your wholesale price.', 'zinn-reseller' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => self::MARKUP_META,
				'label'       => __( 'Domain mark-up (%)', 'zinn-reseller' ),
				'desc_tip'    => true,
				'description' => __( 'Leave empty to charge this product\'s own price for every name. Set a percentage to charge the platform price for each extension plus that mark-up (shop currency must match).', 'zinn-reseller' ),
				'type'        => 'number',
			)
		);
		echo '</div>';
	}

	/**
	 * Save the editor fields.
	 *
	 * @param int $product_id The product.
	 * @return void
	 */
	public static function save_product_fields( int $product_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product save nonce before this action.
		$on     = isset( $_POST[ self::PRODUCT_META ] ) ? 'yes' : 'no';
		$markup = isset( $_POST[ self::MARKUP_META ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::MARKUP_META ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		update_post_meta( $product_id, self::PRODUCT_META, $on );
		update_post_meta( $product_id, self::MARKUP_META, is_numeric( $markup ) && (float) $markup >= 0 ? $markup : '' );
	}

	/**
	 * The name from the add-to-cart request, normalised ('' when absent or invalid).
	 *
	 * @return string
	 */
	private static function requested(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- add-to-cart links carry no nonce in WooCommerce; the name is re-checked with the API.
		$raw = isset( $_REQUEST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST[ self::FIELD ] ) ) : '';
		return Checkout_Domain::normalise( $raw );
	}

	/**
	 * Look the name up again and price it. Null with a shop notice when it cannot be sold.
	 *
	 * @param int       $product_id The domain product.
	 * @param string    $fqdn       The name.
	 * @param bool|null $premium    Set to the API's `is_premium` for the name (null when unknown).
	 * @return string|null The price.
	 */
	private static function quote( int $product_id, string $fqdn, ?bool &$premium = null ): ?string {
		$premium = null;
		$parts   = self::split( $fqdn );
		if ( null === $parts || ! Client::is_configured() ) {
			return null;
		}
		$response = Client::post(
			'/v1/domains/search',
			array(
				'query' => $fqdn,
				'tlds'  => array( $parts['tld'] ),
			)
		);
		if ( is_wp_error( $response ) || ! isset( $response['results'] ) || ! is_array( $response['results'] ) ) {
			return null;
		}
		foreach ( $response['results'] as $result ) {
			if ( is_array( $result ) && strtolower( (string) ( $result['fqdn'] ?? '' ) ) === $fqdn ) {
				if ( 'available' !== Domain_Search::classify( $result ) ) {
					return null;
				}
				$premium = ! empty( $result['is_premium'] );
				$product = wc_get_product( $product_id );
				return self::price_for(
					$result,
					$product ? (string) $product->get_price( 'edit' ) : '',
					$product ? (string) $product->get_meta( self::MARKUP_META ) : '',
					function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : ''
				);
			}
		}
		return null;
	}

	/**
	 * Refuse the add-to-cart when there is no name, or it cannot be registered.
	 *
	 * @param bool|mixed $passed     Validation so far.
	 * @param int|mixed  $product_id Product being added.
	 * @return bool
	 */
	public static function validate( $passed, $product_id ): bool {
		if ( ! $passed || ! self::is_domain_product( (int) $product_id ) ) {
			return (bool) $passed;
		}
		$fqdn = self::requested();
		if ( '' === $fqdn ) {
			wc_add_notice( __( 'Search for a domain name first, then choose "Register it".', 'zinn-reseller' ), 'error' );
			return false;
		}
		if ( null === self::quote( (int) $product_id, $fqdn ) ) {
			wc_add_notice(
				/* translators: %s: domain name. */
				sprintf( __( '%s cannot be registered here right now. Search again, or contact us.', 'zinn-reseller' ), $fqdn ),
				'error'
			);
			return false;
		}
		return true;
	}

	/**
	 * Carry the name and its price on the cart line.
	 *
	 * @param array<string,mixed>|mixed $data       Cart item data.
	 * @param int|mixed                 $product_id Product.
	 * @return array<string,mixed>
	 */
	public static function cart_item_data( $data, $product_id ): array {
		$data = is_array( $data ) ? $data : array();
		if ( self::is_domain_product( (int) $product_id ) ) {
			$fqdn = self::requested();
			if ( '' !== $fqdn ) {
				$premium                    = null;
				$data[ self::FIELD ]        = $fqdn;
				$data[ self::CART_PRICE ]   = (string) self::quote( (int) $product_id, $fqdn, $premium );
				$data[ self::CART_PREMIUM ] = false === $premium ? 'no' : 'yes';
			}
		}
		return $data;
	}

	/**
	 * Price each domain line at the figure worked out when it was added.
	 *
	 * @param object $cart The `WC_Cart`.
	 * @return void
	 */
	public static function apply_prices( $cart ): void {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return;
		}
		foreach ( $cart->get_cart() as $line ) {
			if ( isset( $line[ self::CART_PRICE ], $line['data'] ) && is_numeric( $line[ self::CART_PRICE ] ) && is_object( $line['data'] ) ) {
				$line['data']->set_price( (string) $line[ self::CART_PRICE ] );
			}
		}
	}

	/**
	 * Show the name in the cart and at checkout.
	 *
	 * @param array<int,array<string,string>>|mixed $item_data Rows shown under the item.
	 * @param array<string,mixed>|mixed             $cart_item The cart line.
	 * @return array<int,array<string,string>>
	 */
	public static function item_data( $item_data, $cart_item ): array {
		$item_data = is_array( $item_data ) ? $item_data : array();
		if ( is_array( $cart_item ) && ! empty( $cart_item[ self::FIELD ] ) ) {
			$item_data[] = array(
				'key'   => __( 'Domain name', 'zinn-reseller' ),
				'value' => (string) $cart_item[ self::FIELD ],
			);
		}
		return $item_data;
	}

	/**
	 * Write the name onto the order line.
	 *
	 * @param object $item          The new `WC_Order_Item_Product`.
	 * @param string $cart_item_key Unused.
	 * @param array  $values        The cart line.
	 * @return void
	 */
	public static function order_item( $item, $cart_item_key, $values ): void {
		unset( $cart_item_key );
		if ( is_array( $values ) && ! empty( $values[ self::FIELD ] ) && is_object( $item ) ) {
			$item->add_meta_data( self::FIELD, (string) $values[ self::FIELD ], true );
		}
	}

	/**
	 * A readable label for the name on order screens and e-mails.
	 *
	 * @param string|mixed $display_key The key WooCommerce would show.
	 * @param object|mixed $meta        The meta row.
	 * @return string
	 */
	public static function meta_label( $display_key, $meta ): string {
		if ( is_object( $meta ) && isset( $meta->key ) && self::FIELD === $meta->key ) {
			return __( 'Domain name', 'zinn-reseller' );
		}
		if ( is_object( $meta ) && isset( $meta->key ) && self::ITEM_ORDER_META === $meta->key ) {
			return __( 'Domain order ID', 'zinn-reseller' );
		}
		return (string) $display_key;
	}

	/**
	 * The registrant block from the order's billing address.
	 *
	 * @param object $order The `WC_Order`.
	 * @return array<string,string|array<int,string>>
	 */
	public static function registrant( $order ): array {
		return array(
			'first'    => (string) $order->get_billing_first_name(),
			'last'     => (string) $order->get_billing_last_name(),
			'org_name' => (string) $order->get_billing_company(),
			'email'    => (string) $order->get_billing_email(),
			'phone'    => (string) $order->get_billing_phone(),
			// The engine's registrant `street` is a LIST of address lines (domains/registrant.py):
			// a joined string would be read character by character.
			'street'   => array_values( array_filter( array( trim( (string) $order->get_billing_address_1() ), trim( (string) $order->get_billing_address_2() ) ), 'strlen' ) ),
			'city'     => (string) $order->get_billing_city(),
			'state'    => (string) $order->get_billing_state(),
			'postcode' => (string) $order->get_billing_postcode(),
			'country'  => (string) $order->get_billing_country(),
		);
	}

	/**
	 * Register every domain line still to do. One call per line, its own idempotency key.
	 *
	 * @param array<int,array{item_id:int,fqdn:string,key:string}> $todo       Lines to register.
	 * @param array<string,string>                                 $registrant The owner block.
	 * @param callable                                             $post       `Client::post`-shaped transport.
	 * @return array<int,array{order_id:string}|array{hold:string}> Keyed by item id.
	 */
	public static function register_lines( array $todo, array $registrant, callable $post ): array {
		$out = array();
		foreach ( $todo as $t ) {
			$parts = self::split( $t['fqdn'] );
			if ( null === $parts ) {
				$out[ $t['item_id'] ] = array(
					/* translators: %s: what was on the order line. */
					'hold' => sprintf( __( '"%s" is not a domain name we can register.', 'zinn-reseller' ), $t['fqdn'] ),
				);
				continue;
			}
			$result               = $post(
				'/v1/reseller/domain-orders',
				array(
					'kind'       => 'register',
					'sld'        => $parts['sld'],
					'tld'        => $parts['tld'],
					'years'      => 1,
					'registrant' => $registrant,
				),
				$t['key']
			);
			$out[ $t['item_id'] ] = self::outcome( $result );
		}
		return $out;
	}

	/**
	 * What one API answer means for the order: registered, or held with the reason.
	 *
	 * @param array<string,mixed>|\WP_Error|mixed $result The API answer.
	 * @return array{order_id:string}|array{hold:string}
	 */
	public static function outcome( $result ): array {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$data = is_array( $data ) ? $data : array();
			if ( 'INSUFFICIENT_CREDIT' === ( $data['error_code'] ?? '' ) ) {
				$details = isset( $data['details'] ) && is_array( $data['details'] ) ? $data['details'] : array();
				$cur     = (string) ( $details['currency'] ?? '' );
				return array(
					'hold' => sprintf(
						/* translators: 1: amount needed, 2: amount available, 3: currency code. */
						__( 'Your Zinn® credit is short: this name needs %1$s %3$s and %2$s %3$s is available. Top up your credit, then set this order back to Processing to register it. Nothing was charged and the order was not refunded.', 'zinn-reseller' ),
						number_format_i18n( ( (int) ( $details['needed_minor'] ?? 0 ) ) / 100, 2 ),
						number_format_i18n( ( (int) ( $details['available_minor'] ?? 0 ) ) / 100, 2 ),
						$cur
					),
				);
			}
			return array(
				'hold' => sprintf(
					/* translators: %s: the reason the platform gave. */
					__( '%s Fix this, then set this order back to Processing to try again. The order was not refunded.', 'zinn-reseller' ),
					$result->get_error_message()
				),
			);
		}
		$order_id = is_array( $result ) ? (string) ( $result['order_id'] ?? '' ) : '';
		if ( '' === $order_id ) {
			return array( 'hold' => __( 'The platform did not confirm the domain order. Set this order back to Processing to try again.', 'zinn-reseller' ) );
		}
		return array( 'order_id' => $order_id );
	}

	/**
	 * On payment: register each domain line; hold the order (never refund) when one cannot be.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public static function register_paid( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$todo = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$fqdn = (string) $item->get_meta( self::FIELD );
			if ( '' === $fqdn || '' !== (string) $item->get_meta( self::ITEM_ORDER_META ) ) {
				continue;
			}
			$todo[] = array(
				'item_id' => (int) $item->get_id(),
				'fqdn'    => $fqdn,
				'key'     => 'wc-domain-' . $order->get_order_key() . '-' . $item->get_id(),
				'item'    => $item,
			);
		}
		if ( array() === $todo ) {
			return;
		}
		if ( ! Client::is_configured() ) {
			$order->update_status( 'on-hold', __( 'The domain was NOT registered: no Zinn® API key is configured. Add one, then set this order back to Processing.', 'zinn-reseller' ) );
			return;
		}
		$results = self::register_lines( $todo, self::registrant( $order ), array( Client::class, 'post' ) );
		$held    = array();
		foreach ( $todo as $t ) {
			$r = $results[ $t['item_id'] ];
			if ( isset( $r['order_id'] ) ) {
				$t['item']->update_meta_data( self::ITEM_ORDER_META, $r['order_id'] );
				$t['item']->save();
				/* translators: 1: domain name, 2: platform order id. */
				$order->add_order_note( sprintf( __( 'Domain %1$s registered on Zinn® (order %2$s), paid from your credit at wholesale.', 'zinn-reseller' ), $t['fqdn'], $r['order_id'] ) );
				continue;
			}
			/* translators: 1: domain name, 2: the reason. */
			$held[] = sprintf( __( 'Domain %1$s is ON HOLD and was not registered. %2$s', 'zinn-reseller' ), $t['fqdn'], $r['hold'] );
		}
		$order->save();
		if ( array() !== $held ) {
			$order->update_status( 'on-hold', implode( "\n", $held ) );
		}
	}
}
