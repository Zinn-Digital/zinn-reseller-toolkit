<?php
/**
 * P7-222: the shop's webhook address, `POST /wp-json/zinn-reseller/v1/webhook`.
 *
 * Zinn Digital posts a signed event when a site the shop sold changes state (suspended,
 * restricted, reactivated, deleted …). Without this the shop only learnt of it when the
 * customer complained. A verified `site.*` event lands on the order line that provisioned the
 * site: the line's status meta is updated and the order gets a note the shop owner can read.
 *
 * Every rule that decides anything is in `process()`, which needs no WordPress, so the unit
 * tests drive the same code the route runs. The signature rules are `Webhook_Receiver`'s,
 * shared with every billing-panel module through one wire file.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The REST route and what one delivery does to the shop.
 */
class Webhook_Endpoint {

	/** The REST namespace. */
	public const NS = 'zinn-reseller/v1';

	/** The route under it. */
	public const ROUTE = '/webhook';

	/** Order-line meta: the site's last status as Zinn reported it. */
	public const ITEM_STATUS_META = '_zinn_reseller_site_status';

	/** Order-line meta: `occurred_at` of the last event applied (older ones are ignored). */
	public const ITEM_EVENT_AT_META = '_zinn_reseller_site_event_at';

	/** Order-line meta: the `X-Zinn-Delivery` id of that event. */
	public const ITEM_DELIVERY_META = '_zinn_reseller_site_delivery';

	/**
	 * Hook the route.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * The shop's webhook address, as the reseller pastes it into the Zinn® dashboard.
	 *
	 * @return string
	 */
	public static function url(): string {
		return function_exists( 'rest_url' ) ? rest_url( self::NS . self::ROUTE ) : '';
	}

	/**
	 * Register the route. Anyone may POST to it; the HMAC signature is the authentication.
	 *
	 * @return void
	 */
	public static function routes(): void {
		register_rest_route(
			self::NS,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				// The signature, checked in process(), is the gate: Zinn is not a WordPress user.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * The route callback.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function handle( $request ) {
		$headers = array();
		foreach ( array( 'x-zinn-signature', 'x-zinn-timestamp', 'x-zinn-delivery' ) as $name ) {
			$headers[ $name ] = (string) $request->get_header( $name );
		}
		$secret = (string) ( Settings::get()['webhook_secret'] ?? '' );
		$answer = self::process( (string) $request->get_body(), $headers, $secret, array( __CLASS__, 'find_line' ) );
		return new \WP_REST_Response( $answer['body'], $answer['code'] );
	}

	/**
	 * Decide and apply one delivery.
	 *
	 * @param string              $raw_body  The body, byte for byte.
	 * @param array<string,mixed> $headers   Request headers (any case).
	 * @param string              $secret    The signing secret from the settings.
	 * @param callable            $find_line fn( string $site_id ): ?array{order: object, item: object}.
	 * @param int|null            $now       Unix time (tests only).
	 * @return array{code:int, body:array<string,mixed>}
	 */
	public static function process( string $raw_body, array $headers, string $secret, callable $find_line, ?int $now = null ): array {
		if ( '' === $secret ) {
			return self::answer( 503, array( 'error' => 'no webhook signing secret is saved in the Zinn® Reseller Toolkit settings' ) );
		}
		if ( ! Webhook_Receiver::verify( $raw_body, $headers, $secret, 300, $now ) ) {
			return self::answer( 401, array( 'error' => 'signature did not verify (or the delivery is older than 5 minutes)' ) );
		}
		$body = json_decode( $raw_body, true );
		if ( ! is_array( $body ) ) {
			return self::answer( 400, array( 'error' => 'body is not JSON' ) );
		}
		$event = Webhook_Receiver::event( $body );
		$type  = is_string( $event['type'] ?? null ) ? $event['type'] : '';
		if ( 'reseller.webhook_verify' === $type ) {
			return self::answer( 200, array( 'verified' => true ) );
		}
		if ( 0 !== strpos( $type, 'site.' ) ) {
			return self::answer(
				200,
				array(
					'applied' => false,
					'why'     => 'not a site event',
				)
			);
		}
		$data     = is_array( $event['data'] ?? null ) ? $event['data'] : array();
		$site_id  = is_string( $data['service_id'] ?? null ) ? $data['service_id'] : '';
		$occurred = is_string( $event['occurred_at'] ?? null ) ? $event['occurred_at'] : '';
		$status   = is_string( $data['status'] ?? null ) ? $data['status'] : '';
		// P7-230: a region move carries no status: it writes a note and leaves the status as is.
		$moved = 'site.region_moved' === $type && is_string( $data['region'] ?? null ) && '' !== $data['region'];
		if ( '' === $site_id || ( '' === $status && ! $moved ) ) {
			return self::answer(
				200,
				array(
					'applied' => false,
					'why'     => 'no service in this event',
				)
			);
		}
		$line = $find_line( $site_id );
		if ( ! is_array( $line ) || ! isset( $line['order'], $line['item'] ) ) {
			return self::answer(
				200,
				array(
					'applied' => false,
					'why'     => 'no order in this shop provisioned that site',
				)
			);
		}
		$item = $line['item'];
		$last = (string) $item->get_meta( self::ITEM_EVENT_AT_META, true );
		if ( ! self::is_newer( $occurred, '' === $last ? null : $last ) ) {
			return self::answer(
				200,
				array(
					'applied' => false,
					'why'     => 'already applied or older than the last event',
				)
			);
		}
		$lower = array_change_key_case( array_map( 'strval', $headers ), CASE_LOWER );
		if ( ! $moved ) {
			$item->update_meta_data( self::ITEM_STATUS_META, $status );
		}
		$item->update_meta_data( self::ITEM_EVENT_AT_META, $occurred );
		$item->update_meta_data( self::ITEM_DELIVERY_META, substr( $lower['x-zinn-delivery'] ?? '', 0, 191 ) );
		$item->save();
		$line['order']->add_order_note( $moved ? Region_Move::moved_note( $data ) : self::note( $data ) );
		return self::answer(
			200,
			$moved
				? array(
					'applied' => true,
					'region'  => (string) $data['region'],
				)
				: array(
					'applied' => true,
					'status'  => $status,
				)
		);
	}

	/**
	 * Whether `$occurred_at` is later than the last event applied (an unparsable time never is).
	 *
	 * @param string      $occurred_at ISO-8601 time of the new event.
	 * @param string|null $last        ISO-8601 time of the last event applied, or null.
	 * @return bool
	 */
	public static function is_newer( string $occurred_at, ?string $last ): bool {
		$new = self::instant( $occurred_at );
		if ( null === $new ) {
			return false;
		}
		$old = null === $last ? null : self::instant( $last );
		return null === $old || $new > $old;
	}

	/**
	 * The order note for one event, in the shop's language.
	 *
	 * @param array<string,mixed> $data The event's data.
	 * @return string
	 */
	public static function note( array $data ): string {
		$domain   = is_string( $data['primary_domain'] ?? null ) && '' !== $data['primary_domain']
			? $data['primary_domain']
			: (string) ( $data['service_id'] ?? '' );
		$status   = My_Hosting::status_label( (string) ( $data['status'] ?? '' ) );
		$previous = (string) ( $data['previous_status'] ?? '' );
		if ( '' === $previous ) {
			/* translators: 1: the site's domain, 2: its new status, e.g. "Suspended". */
			return sprintf( __( 'Zinn® reports the hosting site %1$s is now: %2$s.', 'zinn-reseller' ), $domain, $status );
		}
		return sprintf(
			/* translators: 1: the site's domain, 2: its new status, 3: its status before, e.g. "Active". */
			__( 'Zinn® reports the hosting site %1$s is now: %2$s (it was: %3$s).', 'zinn-reseller' ),
			$domain,
			$status,
			My_Hosting::status_label( $previous )
		);
	}

	/**
	 * Find the order line whose provisioned site is `$site_id` (the newest, if a site moved).
	 *
	 * @param string $site_id The Zinn site id.
	 * @return array{order: object, item: object}|null
	 */
	public static function find_line( string $site_id ): ?array {
		global $wpdb;
		// The item-meta table is the same with or without HPOS, so one query serves both.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a signed, rare webhook; the answer must be current.
		$item_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = %s AND meta_value = %s ORDER BY order_item_id DESC LIMIT 1",
				WooCommerce_Provisioning::ITEM_SITE_META,
				$site_id
			)
		);
		if ( $item_id <= 0 || ! function_exists( 'wc_get_order_id_by_order_item_id' ) ) {
			return null;
		}
		$order = wc_get_order( (int) wc_get_order_id_by_order_item_id( $item_id ) );
		$item  = $order ? $order->get_item( $item_id ) : null;
		return $order && $item ? array(
			'order' => $order,
			'item'  => $item,
		) : null;
	}

	/**
	 * A parsed instant, or null.
	 *
	 * @param string $value ISO-8601 text.
	 * @return \DateTimeImmutable|null
	 */
	private static function instant( string $value ): ?\DateTimeImmutable {
		if ( '' === $value ) {
			return null;
		}
		try {
			return new \DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * One answer.
	 *
	 * @param int                 $code HTTP status.
	 * @param array<string,mixed> $body Body (gets `ok`).
	 * @return array{code:int, body:array<string,mixed>}
	 */
	private static function answer( int $code, array $body ): array {
		return array(
			'code' => $code,
			'body' => array( 'ok' => $code < 300 ) + $body,
		);
	}
}
