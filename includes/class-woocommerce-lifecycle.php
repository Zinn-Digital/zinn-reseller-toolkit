<?php
/**
 * The rest of a hosting order's life in WooCommerce: suspend, unsuspend, terminate and plan change.
 *
 * P7-213 (owner review plan, 2026-11-16). Until this class the Toolkit only PROVISIONED: a
 * refunded order, a failed renewal or a cancelled subscription left the client's site running
 * on the reseller's wholesale bill, and a subscription switch never reached our side.
 *
 * How a shop event maps to a call (one table, {@see self::action_for()}, so a test can read it):
 *
 * - order failed / refunded / cancelled, subscription on-hold  -> suspend (reversible);
 * - subscription active again after on-hold (payment came in)   -> unsuspend;
 * - subscription cancelled / expired                             -> terminate (scheduled deletion);
 * - subscription switched to another product                     -> plan change (`/package`).
 *
 * ⛔ [A222]: there is no "pause" for a plan anywhere; nothing here sends one.
 * ⛔ An unsuspend answered `409` is a hold WE placed (abuse, malware, reseller arrears). It is
 *    never retried or forced from a shop: the order note says so and the site stays held.
 * ⛔ Terminate reads the domain to confirm back from the PLATFORM (`SiteDeletion` contract,
 *    D17363) and writes the scheduled deletion date to an order note; a `404` is "already gone".
 *
 * Every request is built by a pure static function taking a `Client`-shaped transport, so
 * `wp/tests/unit/ResellerToolkitLifecycleContractTest.php` asserts the exact calls with no
 * WordPress loaded.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce (and WooCommerce Subscriptions) lifecycle hooks for provisioned hosting.
 */
class WooCommerce_Lifecycle {

	public const SUSPEND   = 'suspend';
	public const UNSUSPEND = 'unsuspend';
	public const TERMINATE = 'terminate';

	/**
	 * Shop status -> action. Keys are "order:<status>" and "subscription:<status>".
	 *
	 * @var array<string,string>
	 */
	public const ACTIONS = array(
		'order:failed'           => self::SUSPEND,
		'order:refunded'         => self::SUSPEND,
		'order:cancelled'        => self::SUSPEND,
		'subscription:on-hold'   => self::SUSPEND,
		'subscription:active'    => self::UNSUSPEND,
		'subscription:cancelled' => self::TERMINATE,
		'subscription:expired'   => self::TERMINATE,
	);

	/**
	 * Hook into WooCommerce. Called only when the WooCommerce module is enabled.
	 *
	 * @return void
	 */
	public static function register(): void {
		foreach ( array( 'failed', 'refunded', 'cancelled' ) as $status ) {
			add_action(
				'woocommerce_order_status_' . $status,
				static function ( $order_id ) use ( $status ): void {
					self::on_order( (int) $order_id, $status );
				},
				20,
				1
			);
		}
		add_action( 'woocommerce_subscription_status_updated', array( __CLASS__, 'on_subscription' ), 20, 3 );
		add_action( 'woocommerce_subscription_item_switched', array( __CLASS__, 'on_switch' ), 20, 4 );
	}

	/**
	 * The action a shop status asks for, or '' for none.
	 *
	 * @param string $kind   'order' or 'subscription'.
	 * @param string $status WooCommerce status without the `wc-` prefix.
	 * @param string $from   Previous status (subscriptions), '' when unknown.
	 * @return string
	 */
	public static function action_for( string $kind, string $status, string $from = '' ): string {
		$action = self::ACTIONS[ $kind . ':' . $status ] ?? '';
		// ⛔ "active" also fires when a NEW subscription starts; only a return from on-hold
		// (the payment came in) releases a suspension, or every new order would try one.
		if ( self::UNSUSPEND === $action && 'on-hold' !== $from ) {
			return '';
		}
		return $action;
	}

	/**
	 * Run one lifecycle action against the API and say what happened, for an order note.
	 *
	 * @param string   $action  One of the class constants.
	 * @param string   $site_id Hosting service id from the order.
	 * @param string   $reason  Audit note (the order number), never shown to the client.
	 * @param callable $post    `Client::post`-shaped transport: (path, body, idempotency key).
	 * @param callable $get     `Client::get`-shaped transport: (path, query, cache).
	 * @param callable $delete  `Client::delete`-shaped transport: (path, body).
	 * @return array{ok:bool,note:string,held?:bool,scheduled_for?:string}
	 */
	public static function run( string $action, string $site_id, string $reason, callable $post, callable $get, callable $delete ): array {
		$base = '/v1/reseller/services/' . rawurlencode( $site_id );
		if ( self::SUSPEND === $action ) {
			$out = $post( $base . '/suspend', array( 'reason' => substr( $reason, 0, 500 ) ), 'suspend-' . $site_id . '-' . $reason );
			return self::is_error( $out )
				? array(
					'ok'   => false,
					'note' => self::error_message( $out ),
				)
				: array(
					'ok'   => true,
					'note' => __( 'Hosting suspended on Zinn®.', 'zinn-reseller' ),
				);
		}
		if ( self::UNSUSPEND === $action ) {
			$out = $post( $base . '/unsuspend', array(), 'unsuspend-' . $site_id . '-' . $reason );
			if ( 409 === self::error_status( $out ) ) {
				return array(
					'ok'   => false,
					'held' => true,
					'note' => __( 'Not released: Zinn® holds this site (abuse, security or account hold). Only Zinn® support can release it.', 'zinn-reseller' ),
				);
			}
			return self::is_error( $out )
				? array(
					'ok'   => false,
					'note' => self::error_message( $out ),
				)
				: array(
					'ok'   => true,
					'note' => __( 'Hosting unsuspended on Zinn®.', 'zinn-reseller' ),
				);
		}
		if ( self::TERMINATE === $action ) {
			$row = $get( $base, array(), false );
			if ( 404 === self::error_status( $row ) || ( is_array( $row ) && 'deleted' === ( $row['status'] ?? '' ) ) ) {
				return array(
					'ok'   => true,
					'note' => __( 'Hosting was already deleted on Zinn®.', 'zinn-reseller' ),
				);
			}
			if ( self::is_error( $row ) ) {
				return array(
					'ok'   => false,
					'note' => self::error_message( $row ),
				);
			}
			$domain = trim( (string) ( $row['primary_domain'] ?? '' ) );
			if ( '' === $domain ) {
				return array(
					'ok'   => false,
					'note' => __( 'Zinn® did not report this service\'s domain, so the deletion could not be confirmed. Nothing was changed.', 'zinn-reseller' ),
				);
			}
			$out = $delete( '/v1/sites/' . rawurlencode( $site_id ), array( 'confirm_domain' => $domain ) );
			if ( self::is_error( $out ) ) {
				return array(
					'ok'   => false,
					'note' => self::error_message( $out ),
				);
			}
			$when = (string) ( $out['scheduled_for'] ?? '' );
			return array(
				'ok'            => true,
				'scheduled_for' => $when,
				'note'          => '' === $when
					? __( 'Hosting deletion scheduled on Zinn®.', 'zinn-reseller' )
					/* translators: %s: date and time the hosting will be deleted. */
					: sprintf( __( 'Hosting deletion scheduled on Zinn® for %s. Until then it can be cancelled from the Zinn® panel.', 'zinn-reseller' ), $when ),
			);
		}
		return array(
			'ok'   => false,
			'note' => '',
		);
	}

	/**
	 * Move a service to another package (subscription switch).
	 *
	 * @param string   $site_id Hosting service id.
	 * @param string   $package The new product's Zinn® package code.
	 * @param callable $post    `Client::post`-shaped transport.
	 * @return array{ok:bool,note:string}
	 */
	public static function change_package( string $site_id, string $package, callable $post ): array {
		if ( '' === $package ) {
			return array(
				'ok'   => false,
				'note' => __( 'The new product has no Zinn® package, so the plan was not changed on Zinn®.', 'zinn-reseller' ),
			);
		}
		$out = $post( '/v1/reseller/services/' . rawurlencode( $site_id ) . '/package', array( 'plan_code' => $package ), 'package-' . $site_id . '-' . $package );
		return self::is_error( $out )
			? array(
				'ok'   => false,
				'note' => self::error_message( $out ),
			)
			: array(
				'ok'   => true,
				/* translators: %s: Zinn package code. */
				'note' => sprintf( __( 'Hosting plan changed on Zinn® to %s.', 'zinn-reseller' ), $package ),
			);
	}

	/**
	 * An order changed to a status that suspends its hosting.
	 *
	 * @param int    $order_id Order id.
	 * @param string $status   New status.
	 * @return void
	 */
	public static function on_order( int $order_id, string $status ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		self::apply( $order, self::action_for( 'order', $status ), (string) $order_id );
	}

	/**
	 * A subscription changed status.
	 *
	 * @param mixed $subscription `WC_Subscription`.
	 * @param mixed $status       New status.
	 * @param mixed $from         Previous status.
	 * @return void
	 */
	public static function on_subscription( $subscription, $status, $from = '' ): void {
		if ( ! is_object( $subscription ) || ! method_exists( $subscription, 'get_parent' ) ) {
			return;
		}
		$order = $subscription->get_parent();
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// ⛔ Only the sites of THIS subscription's lines: one checkout can make two
		// subscriptions (two billing schedules), and cancelling one must not cancel both.
		self::apply(
			$order,
			self::action_for( 'subscription', (string) $status, (string) $from ),
			(string) $subscription->get_id(),
			self::product_ids( $subscription )
		);
	}

	/**
	 * A subscription line was switched to another product.
	 *
	 * @param mixed $order        Switch order.
	 * @param mixed $subscription `WC_Subscription`.
	 * @param mixed $add_item_id  New line item id.
	 * @param mixed $remove_id    Old line item id (picks which site, when the order has several).
	 * @return void
	 */
	public static function on_switch( $order, $subscription, $add_item_id, $remove_id ): void {
		unset( $order );
		if ( ! is_object( $subscription ) || ! method_exists( $subscription, 'get_parent' ) ) {
			return;
		}
		$parent = $subscription->get_parent();
		if ( ! $parent instanceof \WC_Order ) {
			return;
		}
		$item = $subscription->get_item( (int) $add_item_id );
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		// ⛔ The site of the line being switched AWAY from: with two hosting lines on the
		// parent order, re-packaging the wrong site would bill one plan and run another.
		$old     = method_exists( $subscription, 'get_item' ) ? $subscription->get_item( (int) $remove_id ) : null;
		$from    = is_object( $old ) && method_exists( $old, 'get_product_id' ) ? array( (int) $old->get_product_id() ) : array();
		$sites   = WooCommerce_Provisioning::sites_for_products( $parent, $from );
		$site_id = 1 === count( $sites ) ? $sites[0] : '';
		if ( '' === $site_id ) {
			return;
		}
		$product = $item->get_product();
		$package = $product ? trim( (string) $product->get_meta( WooCommerce_Provisioning::PACKAGE_META ) ) : '';
		$result  = self::change_package( $site_id, $package, array( Client::class, 'post' ) );
		$parent->add_order_note( $result['note'] );
	}

	/**
	 * Apply an action to every site an order provisioned (one per hosting line), and note each result.
	 *
	 * @param \WC_Order           $order       The order that holds the site ids.
	 * @param string              $action      Action, or '' for none.
	 * @param string              $reason      Audit reference.
	 * @param array<int,int>|null $product_ids Only the lines selling these products (a subscription's), or null for all.
	 * @return void
	 */
	private static function apply( \WC_Order $order, string $action, string $reason, ?array $product_ids = null ): void {
		if ( '' === $action || ! Client::is_configured() ) {
			return;
		}
		foreach ( WooCommerce_Provisioning::sites_for_products( $order, $product_ids ) as $site_id ) {
			$result = self::run(
				$action,
				$site_id,
				$reason,
				array( Client::class, 'post' ),
				array( Client::class, 'get' ),
				array( Client::class, 'delete' )
			);
			$order->add_order_note( $result['note'] );
		}
	}

	/**
	 * The product ids a subscription sells.
	 *
	 * @param object $subscription `WC_Subscription`.
	 * @return array<int,int>|null Null when the subscription cannot list its items.
	 */
	private static function product_ids( $subscription ): ?array {
		if ( ! method_exists( $subscription, 'get_items' ) ) {
			return null;
		}
		$ids = array();
		foreach ( (array) $subscription->get_items() as $item ) {
			if ( is_object( $item ) && method_exists( $item, 'get_product_id' ) ) {
				$ids[] = (int) $item->get_product_id();
			}
		}
		return $ids;
	}

	/**
	 * Whether a transport answer is an error.
	 *
	 * @param mixed $out Transport answer.
	 * @return bool
	 */
	private static function is_error( $out ): bool {
		return is_object( $out ) && method_exists( $out, 'get_error_message' );
	}

	/**
	 * The HTTP status an error carries, or 0.
	 *
	 * @param mixed $out Transport answer.
	 * @return int
	 */
	private static function error_status( $out ): int {
		if ( ! self::is_error( $out ) || ! method_exists( $out, 'get_error_data' ) ) {
			return 0;
		}
		$data = $out->get_error_data();
		return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
	}

	/**
	 * The API's own message for an error.
	 *
	 * @param mixed $out Transport answer.
	 * @return string
	 */
	private static function error_message( $out ): string {
		return (string) $out->get_error_message();
	}
}
