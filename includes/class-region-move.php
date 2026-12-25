<?php
/**
 * P7-230: the region a site runs in, chosen at order and moved later from the order screen.
 *
 * A hosting product may name a Zinn® region (a city code such as `eu-de`; empty = any
 * region). The site is created there (`POST /v1/sites` `region`), never on Footprint-Free,
 * which has no region choice. The order screen's "Zinn® hosting" panel shows each site's
 * region and a "Move to" choice with the charge stated BEFORE the press: the first move of a
 * site in 12 months is free; after that the region move fee is added to the reseller's
 * Zinn® statement at wholesale (the client is never charged). A paid move starts only when
 * the shop owner ticks "Accept the charge" (or the product allows paid moves); otherwise
 * the save states the amount and moves nothing. A full city, a move already running or a
 * Footprint-Free site is refused before any write, and the order note says why.
 *
 * The same decision as the WHMCS, Blesta, ClientExec and HostBill modules
 * (`integrations/hostbill/ZinnHostBillClient.php` `regionMovePlan`), so the panels agree.
 *
 * @package Zinn\Reseller
 */

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Region at order, and the region move from the order screen.
 */
class Region_Move {

	/**
	 * Product meta: the region code new sites are placed in ('' = any region).
	 */
	public const REGION_META = '_zinn_reseller_region';

	/**
	 * Product meta: 'yes' when a paid region move may start without the per-move tick.
	 */
	public const PAID_META = '_zinn_reseller_region_move_paid';

	/**
	 * Order form field: `site id => region code` to move to.
	 */
	public const FIELD = 'zinn_region_move';

	/**
	 * Order form field: `site id => 'yes'` when the shop owner accepts the charge.
	 */
	public const ACCEPT_FIELD = 'zinn_region_move_accept';

	/**
	 * Nonce action and field for the order form.
	 */
	public const NONCE = 'zinn_region_move';

	/**
	 * Zero-decimal currencies (minor unit = major unit).
	 */
	private const ZERO_DECIMAL = array( 'JPY', 'KRW', 'VND', 'CLP', 'ISK', 'HUF', 'TWD', 'UGX', 'XAF', 'XOF' );

	/**
	 * Wire the order save hook.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Fires on the legacy and the HPOS order screen alike.
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save_order' ), 20, 1 );
	}

	/**
	 * The `region` for `POST /v1/sites`: the product's region, never on Footprint-Free.
	 *
	 * @param string $product_line Zinn® product line.
	 * @param string $region       The product's region code.
	 * @return string '' when the create carries no region.
	 */
	public static function create_region( string $product_line, string $region ): string {
		if ( 'footprint_free' === $product_line ) {
			return '';
		}
		return strtolower( trim( $region ) );
	}

	/**
	 * What one press of "move" does, decided BEFORE any write.
	 *
	 * @param array<string,mixed> $state        `GET /v1/sites/{id}/region-move`.
	 * @param string              $wanted       The region to move to ('' = none chosen).
	 * @param bool                $paid_allowed The shop owner accepted a charge for this move.
	 * @return array{action:string,region:string,message:string} `none`, `refuse` or `move`.
	 */
	public static function plan( array $state, string $wanted, bool $paid_allowed ): array {
		$wanted  = strtolower( trim( $wanted ) );
		$current = strtolower( trim( (string) ( $state['current_region'] ?? '' ) ) );
		if ( '' === $wanted || $wanted === $current ) {
			return array(
				'action'  => 'none',
				'region'  => $wanted,
				'message' => '' === $wanted
					? __( 'No region was chosen, so nothing was moved.', 'zinn-reseller' )
					/* translators: %s: region code, e.g. eu-de. */
					: sprintf( __( 'The site already runs in %s.', 'zinn-reseller' ), $wanted ),
			);
		}
		$blocked = (string) ( $state['blocked_reason'] ?? '' );
		if ( '' !== $blocked ) {
			$why = array(
				'no_region_choice' => __( 'This kind of site runs where the platform places it and cannot choose a region.', 'zinn-reseller' ),
				'move_in_progress' => __( 'A move of this site is already running; wait for it to finish.', 'zinn-reseller' ),
				'not_offered'      => __( 'Region moves are not offered on this account yet.', 'zinn-reseller' ),
			);
			return array(
				'action'  => 'refuse',
				'region'  => $wanted,
				/* translators: %s: the platform's reason code. */
				'message' => $why[ $blocked ] ?? sprintf( __( 'A move cannot start now (%s).', 'zinn-reseller' ), $blocked ),
			);
		}
		$targets = self::targets( $state );
		if ( ! in_array( $wanted, $targets, true ) ) {
			return array(
				'action'  => 'refuse',
				'region'  => $wanted,
				'message' => sprintf(
					/* translators: 1: region code asked for, 2: comma-separated region codes that can take the site. */
					__( '%1$s cannot take this site now. It can move to: %2$s.', 'zinn-reseller' ),
					$wanted,
					array() === $targets ? __( 'no region at the moment', 'zinn-reseller' ) : implode( ', ', $targets )
				),
			);
		}
		$route = sprintf(
			/* translators: 1: region code the site runs in now, 2: region code it moves to. */
			__( 'Moving the site from %1$s to %2$s', 'zinn-reseller' ),
			'' !== $current ? $current : __( 'its current region', 'zinn-reseller' ),
			$wanted
		);
		if ( self::is_free( $state ) ) {
			/* translators: %s: "Moving the site from eu-de to us-east" */
			$message = sprintf( __( '%s is free (the first move of this site in 12 months).', 'zinn-reseller' ), $route );
			return array(
				'action'  => 'move',
				'region'  => $wanted,
				'message' => $message,
			);
		}
		/* translators: 1: "Moving the site from eu-de to us-east", 2: what it costs, e.g. "adds 5.00 USD to your Zinn® statement". */
		$costed = sprintf( __( '%1$s %2$s (your client is not charged).', 'zinn-reseller' ), $route, self::cost( $state ) );
		if ( ! $paid_allowed ) {
			return array(
				'action'  => 'refuse',
				'region'  => $wanted,
				/* translators: %s: "Moving the site … (your client is not charged)." */
				'message' => sprintf( __( '%s Nothing was moved: tick "Accept the charge", then save again.', 'zinn-reseller' ), $costed ),
			);
		}
		return array(
			'action'  => 'move',
			'region'  => $wanted,
			'message' => $costed,
		);
	}

	/**
	 * The regions the site can move to now (available, not the one it runs in).
	 *
	 * @param array<string,mixed> $state `GET /v1/sites/{id}/region-move`.
	 * @return list<string>
	 */
	public static function targets( array $state ): array {
		$current = strtolower( trim( (string) ( $state['current_region'] ?? '' ) ) );
		$out     = array();
		foreach ( (array) ( $state['regions'] ?? array() ) as $row ) {
			$code = is_array( $row ) ? strtolower( trim( (string) ( $row['code'] ?? '' ) ) ) : '';
			if ( '' !== $code && $code !== $current && ! empty( $row['available'] ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * Whether the next move of this site is free.
	 *
	 * @param array<string,mixed> $state `GET /v1/sites/{id}/region-move`.
	 * @return bool
	 */
	public static function is_free( array $state ): bool {
		$fee = (array) ( $state['fee'] ?? array() );
		return ! empty( $fee['free'] );
	}

	/**
	 * What a paid move costs the reseller, in words.
	 *
	 * @param array<string,mixed> $state `GET /v1/sites/{id}/region-move`.
	 * @return string
	 */
	public static function cost( array $state ): string {
		$fee      = (array) ( $state['fee'] ?? array() );
		$amount   = $fee['reseller_amount_minor'] ?? null;
		$currency = strtoupper( (string) ( $fee['reseller_currency'] ?? '' ) );
		if ( is_int( $amount ) && '' !== $currency ) {
			/* translators: %s: amount with currency, e.g. "5.00 USD". */
			return sprintf( __( 'adds %s to your Zinn® statement', 'zinn-reseller' ), self::minor_amount( $amount, $currency ) );
		}
		return __( 'adds the region move fee to your Zinn® statement', 'zinn-reseller' );
	}

	/**
	 * ⛔ Names the site, both cities and the hour: a double save (or a retried call) cannot
	 * start or bill a second move; a deliberate move later is a new key.
	 *
	 * @param string              $site_id Zinn® site id.
	 * @param array<string,mixed> $state   `GET /v1/sites/{id}/region-move`.
	 * @param string              $region  Region moved to.
	 * @return string
	 */
	public static function key( string $site_id, array $state, string $region ): string {
		return 'wc-region-move-' . $site_id . '-' . strtolower( (string) ( $state['current_region'] ?? '' ) )
			. '-' . strtolower( trim( $region ) ) . '-' . gmdate( 'YmdH' );
	}

	/**
	 * Move a site, or say plainly why not.
	 *
	 * @param string   $site_id      Zinn® site id.
	 * @param string   $wanted       Region to move to.
	 * @param bool     $paid_allowed The shop owner accepted a charge.
	 * @param callable $get          `Client::get`-shaped transport.
	 * @param callable $post         `Client::post`-shaped transport.
	 * @return array{action:string,region:string,message:string}
	 */
	public static function move( string $site_id, string $wanted, bool $paid_allowed, callable $get, callable $post ): array {
		$path  = '/v1/sites/' . rawurlencode( $site_id ) . '/region-move';
		$state = $get( $path, array(), false );
		if ( is_wp_error( $state ) || ! is_array( $state ) ) {
			return array(
				'action'  => 'refuse',
				'region'  => strtolower( trim( $wanted ) ),
				'message' => is_wp_error( $state ) ? $state->get_error_message() : __( 'The hosting platform did not answer.', 'zinn-reseller' ),
			);
		}
		$plan = self::plan( $state, $wanted, $paid_allowed );
		if ( 'move' !== $plan['action'] ) {
			return $plan;
		}
		$done = $post( $path, array( 'region' => $plan['region'] ), self::key( $site_id, $state, $plan['region'] ) );
		if ( is_wp_error( $done ) ) {
			$plan['action']  = 'refuse';
			$plan['message'] = $done->get_error_message();
		}
		return $plan;
	}

	/**
	 * Integer minor units as "12.50 USD" (money is never a float).
	 *
	 * @param int    $minor    Amount in minor units.
	 * @param string $currency ISO 4217 code.
	 * @return string
	 */
	public static function minor_amount( int $minor, string $currency ): string {
		$currency = strtoupper( $currency );
		if ( in_array( $currency, self::ZERO_DECIMAL, true ) ) {
			return $minor . ' ' . $currency;
		}
		$sign = $minor < 0 ? '-' : '';
		$abs  = abs( $minor );
		return $sign . intdiv( $abs, 100 ) . '.' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT ) . ' ' . $currency;
	}

	/**
	 * The order note for a `site.region_moved` event.
	 *
	 * @param array<string,mixed> $data The event's data.
	 * @return string
	 */
	public static function moved_note( array $data ): string {
		$domain   = is_string( $data['primary_domain'] ?? null ) && '' !== $data['primary_domain']
			? $data['primary_domain']
			: (string) ( $data['service_id'] ?? '' );
		$region   = (string) ( $data['region'] ?? '' );
		$previous = (string) ( $data['previous_region'] ?? '' );
		if ( '' === $previous ) {
			/* translators: 1: the site's domain, 2: region code it now runs in. */
			return sprintf( __( 'Zinn® reports the hosting site %1$s has moved to %2$s.', 'zinn-reseller' ), $domain, $region );
		}
		/* translators: 1: the site's domain, 2: region code it now runs in, 3: region code it ran in before. */
		return sprintf( __( 'Zinn® reports the hosting site %1$s has moved to %2$s (it was in %3$s).', 'zinn-reseller' ), $domain, $region, $previous );
	}

	/**
	 * Regions a product can name, `code => "City (code)"`, from `GET /v1/catalog/app/regions`.
	 *
	 * @return array<string,string> Empty when the list cannot be read.
	 */
	public static function region_options(): array {
		if ( ! Client::is_configured() ) {
			return array();
		}
		$rows = Client::get( '/v1/catalog/app/regions' );
		if ( is_wp_error( $rows ) || ! is_array( $rows['data'] ?? null ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows['data'] as $row ) {
			$code = is_array( $row ) ? strtolower( (string) ( $row['code'] ?? '' ) ) : '';
			if ( '' !== $code ) {
				$city         = (string) ( $row['city'] ?? '' );
				$out[ $code ] = '' !== $city ? $city . ' (' . $code . ')' : $code;
			}
		}
		return $out;
	}

	/**
	 * The product fields: region at order, and whether paid moves need no tick.
	 *
	 * @return void
	 */
	public static function product_fields(): void {
		$help    = __( 'Where new sites for this product are placed. Any region when blank. Not used on Footprint-Free, which has no region choice.', 'zinn-reseller' );
		$regions = self::region_options();
		if ( array() === $regions ) {
			woocommerce_wp_text_input(
				array(
					'id'          => self::REGION_META,
					'label'       => __( 'Zinn® region (code)', 'zinn-reseller' ),
					'description' => $help,
					'desc_tip'    => true,
				)
			);
		} else {
			woocommerce_wp_select(
				array(
					'id'          => self::REGION_META,
					'label'       => __( 'Zinn® region', 'zinn-reseller' ),
					'description' => $help,
					'desc_tip'    => true,
					'options'     => array( '' => __( 'Any region', 'zinn-reseller' ) ) + $regions,
				)
			);
		}
		woocommerce_wp_checkbox(
			array(
				'id'          => self::PAID_META,
				'label'       => __( 'Allow paid region moves', 'zinn-reseller' ),
				'description' => __( 'The first move of a site in 12 months is free. After that a move adds the region move fee to your Zinn® statement (your client is not charged). Ticked, a paid move from the order screen starts without ticking "Accept the charge" each time.', 'zinn-reseller' ),
			)
		);
	}

	/**
	 * Save the product fields.
	 *
	 * @param object $product WooCommerce product.
	 * @return void
	 */
	public static function save_product_fields( object $product ): void {
		// WooCommerce verified its own nonce for this save.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$region = isset( $_POST[ self::REGION_META ] ) ? strtolower( sanitize_text_field( wp_unslash( (string) $_POST[ self::REGION_META ] ) ) ) : '';
		$product->update_meta_data( self::REGION_META, $region );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$product->update_meta_data( self::PAID_META, isset( $_POST[ self::PAID_META ] ) ? 'yes' : 'no' );
	}

	/**
	 * One site's region row in the order panel: where it runs, and a "Move to" choice with
	 * the charge stated.
	 *
	 * @param string $site_id Zinn® site id.
	 * @return void
	 */
	public static function render_site( string $site_id ): void {
		$state = Client::get( '/v1/sites/' . rawurlencode( $site_id ) . '/region-move', array(), false );
		if ( is_wp_error( $state ) || ! is_array( $state ) ) {
			return;
		}
		$current = (string) ( $state['current_region'] ?? '' );
		if ( '' !== $current ) {
			echo '<p>' . esc_html__( 'Region', 'zinn-reseller' ) . ': <code>' . esc_html( $current ) . '</code></p>';
		}
		$blocked = (string) ( $state['blocked_reason'] ?? '' );
		$targets = self::targets( $state );
		if ( '' !== $blocked || array() === $targets ) {
			if ( '' !== $blocked ) {
				$plan = self::plan( $state, '-', false );
				echo '<p>' . esc_html( $plan['message'] ) . '</p>';
			}
			return;
		}
		$id = 'zinn-region-' . sanitize_html_class( $site_id );
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Move to', 'zinn-reseller' ) . '</label><br />';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $site_id . ']' ) . '">';
		echo '<option value="">' . esc_html__( 'Keep the current region', 'zinn-reseller' ) . '</option>';
		foreach ( $targets as $code ) {
			echo '<option value="' . esc_attr( $code ) . '">' . esc_html( $code ) . '</option>';
		}
		echo '</select></p>';
		if ( self::is_free( $state ) ) {
			echo '<p>' . esc_html__( 'The next move of this site is free (the first in 12 months).', 'zinn-reseller' ) . '</p>';
		} else {
			/* translators: %s: what it costs, e.g. "adds 5.00 USD to your Zinn® statement". */
			echo '<p>' . esc_html( sprintf( __( 'A move %s (your client is not charged).', 'zinn-reseller' ), self::cost( $state ) ) ) . '</p>';
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::ACCEPT_FIELD . '[' . $site_id . ']' ) . '" value="yes" /> '
				. esc_html__( 'Accept the charge', 'zinn-reseller' ) . '</label></p>';
		}
		echo '<p class="description">' . esc_html__( 'The move starts when you update the order.', 'zinn-reseller' ) . '</p>';
	}

	/**
	 * On order save: start each chosen move, and write what happened as an order note.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function save_order( int $order_id ): void {
		if ( ! isset( $_POST[ self::NONCE . '_nonce' ], $_POST[ self::FIELD ] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE . '_nonce' ] ) ), self::NONCE )
			// A move can add a fee to the reseller's statement: shop managers only.
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's own capability.
			|| ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$chosen = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST[ self::FIELD ] ) );
		$accept = isset( $_POST[ self::ACCEPT_FIELD ] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST[ self::ACCEPT_FIELD ] ) ) : array();
		$notes  = self::save_moves( self::order_sites( $order ), $chosen, $accept, array( Client::class, 'get' ), array( Client::class, 'post' ) );
		foreach ( $notes as $note ) {
			$order->add_order_note( $note );
		}
	}

	/**
	 * The moves an order save asks for, each decided and (if allowed) started.
	 *
	 * ⛔ Only a site this order provisioned can be moved from it: a posted id that is not
	 * one of `$sites` is ignored, so a forged form cannot move another order's site.
	 *
	 * @param array<string,bool>   $sites  `site id => its product allows paid moves`, for the
	 *                                     sites this order provisioned.
	 * @param array<string,string> $chosen `site id => region` from the form.
	 * @param array<string,string> $accept `site id => 'yes'` where the charge was accepted.
	 * @param callable             $get    `Client::get`-shaped transport.
	 * @param callable             $post   `Client::post`-shaped transport.
	 * @return list<string> One order note per move asked for.
	 */
	public static function save_moves( array $sites, array $chosen, array $accept, callable $get, callable $post ): array {
		$notes = array();
		foreach ( $chosen as $site_id => $region ) {
			$site_id = (string) $site_id;
			$region  = strtolower( trim( (string) $region ) );
			if ( '' === $region || ! array_key_exists( $site_id, $sites ) ) {
				continue;
			}
			$paid    = true === $sites[ $site_id ] || 'yes' === ( $accept[ $site_id ] ?? '' );
			$plan    = self::move( $site_id, $region, $paid, $get, $post );
			$notes[] = 'move' === $plan['action']
				/* translators: %s: "Moving the site from eu-de to us-east is free …" */
				? sprintf( __( 'Zinn® region move started. %s', 'zinn-reseller' ), $plan['message'] )
				/* translators: %s: why the move did not start. */
				: sprintf( __( 'Zinn® region move not started. %s', 'zinn-reseller' ), $plan['message'] );
		}
		return $notes;
	}

	/**
	 * The sites this order provisioned, each with whether its product allows paid moves.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string,bool>
	 */
	private static function order_sites( \WC_Order $order ): array {
		$out = array();
		foreach ( WooCommerce_Provisioning::order_site_ids( $order ) as $site_id ) {
			$out[ $site_id ] = false;
		}
		foreach ( $order->get_items() as $item ) {
			$site_id = WooCommerce_Provisioning::item_site( $item );
			$product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
			if ( '' !== $site_id && $product ) {
				$out[ $site_id ] = 'yes' === (string) $product->get_meta( self::PAID_META );
			}
		}
		return $out;
	}
}
