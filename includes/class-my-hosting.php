<?php
/**
 * My hosting: every hosting service a shop customer has, in WooCommerce My Account (P7-213).
 *
 * One row per service: the domain, its status, its plan, its disk and bandwidth use and a
 * sign-in link to the hosting panel. A customer who bought as a GUEST and later made an
 * account can add those services to it, after confirming a link sent to the address the
 * orders were placed with.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The My Account "My hosting" tab, and the guest-order claim that feeds it.
 */
class My_Hosting {

	/**
	 * The My Account endpoint slug (`/my-account/zinn-hosting/`).
	 */
	public const ENDPOINT = 'zinn-hosting';

	/**
	 * User meta holding a pending guest-order claim: the token's hash, its expiry and the orders.
	 */
	public const CLAIM_META = '_zinn_reseller_hosting_claim';

	/**
	 * How long a claim link stays valid, in seconds.
	 */
	public const CLAIM_TTL = 3600;

	/**
	 * At most this many guest orders are looked at for one customer: a bound on one person's
	 * own orders, never a sweep (CLAUDE.md §2.10).
	 */
	private const GUEST_ORDER_LIMIT = 100;

	/**
	 * Hook the tab, its menu entry and the two claim endpoints.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'menu_items' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( __CLASS__, 'title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush_rewrites' ), 99 );
		add_action( 'admin_post_zdrt_hosting_claim', array( __CLASS__, 'start_claim' ) );
		add_action( 'admin_post_zdrt_hosting_claim_confirm', array( __CLASS__, 'confirm_claim' ) );
		// The sign-in links on the tab use the panel-link endpoint; it must answer even when
		// the reseller has not switched the `[zinn_panel_link]` shortcode on.
		if ( false === has_action( 'admin_post_zdrt_panel', array( Panel_Link::class, 'redirect' ) ) ) {
			add_action( 'admin_post_zdrt_panel', array( Panel_Link::class, 'redirect' ) );
		}
	}

	/**
	 * Register the endpoint as a WooCommerce query var (WooCommerce adds the rewrite rule).
	 *
	 * @param array<string,string> $vars Query vars.
	 * @return array<string,string>
	 */
	public static function query_vars( $vars ): array {
		$vars                   = is_array( $vars ) ? $vars : array();
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	/**
	 * Flush rewrite rules once per plugin version, so the new endpoint resolves.
	 *
	 * @return void
	 */
	public static function maybe_flush_rewrites(): void {
		$version = defined( 'ZINN_RESELLER_VERSION' ) ? (string) ZINN_RESELLER_VERSION : '0';
		if ( get_option( 'zinn_reseller_hosting_rewrite' ) === $version ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( 'zinn_reseller_hosting_rewrite', $version, false );
	}

	/**
	 * Add "My hosting" to the My Account menu, before "Log out".
	 *
	 * @param array<string,string> $items Menu items.
	 * @return array<string,string>
	 */
	public static function menu_items( $items ): array {
		$items = is_array( $items ) ? $items : array();
		$out   = array();
		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$out[ self::ENDPOINT ] = self::title();
			}
			$out[ $key ] = $label;
		}
		if ( ! isset( $out[ self::ENDPOINT ] ) ) {
			$out[ self::ENDPOINT ] = self::title();
		}
		return $out;
	}

	/**
	 * The tab's title.
	 *
	 * @return string
	 */
	public static function title(): string {
		return __( 'My hosting', 'zinn-reseller' );
	}

	/**
	 * A customer-facing label for every platform site status (`SiteStatus` in the API spec).
	 *
	 * ⛔ Derived test: `ResellerToolkitMyHostingTest` reads the enum out of openapi.yaml and
	 * fails when a status is added there and not here, so a new status is never shown raw.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels(): array {
		return array(
			'pending'      => __( 'Pending', 'zinn-reseller' ),
			'provisioning' => __( 'Being set up', 'zinn-reseller' ),
			'active'       => __( 'Active', 'zinn-reseller' ),
			'restricted'   => __( 'Restricted', 'zinn-reseller' ),
			'suspended'    => __( 'Suspended', 'zinn-reseller' ),
			'quarantined'  => __( 'Offline for a security review', 'zinn-reseller' ),
			'failed'       => __( 'Set-up failed, please contact us', 'zinn-reseller' ),
			'deleting'     => __( 'Being deleted', 'zinn-reseller' ),
			'deleted'      => __( 'Deleted', 'zinn-reseller' ),
		);
	}

	/**
	 * The label for one status; an unknown one is never shown raw.
	 *
	 * @param string $status Platform status.
	 * @return string
	 */
	public static function status_label( string $status ): string {
		$labels = self::status_labels();
		return $labels[ $status ] ?? __( 'Unknown', 'zinn-reseller' );
	}

	/**
	 * One display row per service, from the platform's own record of it.
	 *
	 * The read is `GET /v1/reseller/services/{id}`, the only answer that carries usage; it
	 * is cached by `Client::get`, and the loop is bounded by ONE customer's own services.
	 *
	 * @param array<int,string> $service_ids The customer's services.
	 * @param callable          $get         `fn( string $path ): array|\WP_Error`.
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( array $service_ids, callable $get ): array {
		$rows = array();
		foreach ( $service_ids as $id ) {
			$detail = $get( '/v1/reseller/services/' . rawurlencode( $id ) );
			if ( ! is_array( $detail ) || ! isset( $detail['status'] ) ) {
				$rows[] = array(
					'id'          => $id,
					'domain'      => '',
					'status'      => '',
					'label'       => __( 'Details are not available right now', 'zinn-reseller' ),
					'plan'        => '',
					'disk'        => null,
					'bandwidth'   => null,
					'can_sign_in' => true,
				);
				continue;
			}
			$status = (string) $detail['status'];
			$label  = self::status_label( $status );
			// A suspend or unsuspend is queued: say so, never the status it is leaving (P7-213).
			if ( Client::change_in_flight( $detail ) ) {
				$label = 'unsuspend' === ( $detail['serving_change']['kind'] ?? '' )
					? __( 'Being restored', 'zinn-reseller' )
					: __( 'Being suspended', 'zinn-reseller' );
			}
			$rows[] = array(
				'id'          => $id,
				'domain'      => (string) ( $detail['primary_domain'] ?? '' ),
				'status'      => $status,
				'label'       => $label,
				'plan'        => (string) ( $detail['plan_name'] ?? '' ),
				'disk'        => isset( $detail['disk_used_bytes'] ) ? (int) $detail['disk_used_bytes'] : null,
				'bandwidth'   => isset( $detail['bandwidth_used_bytes'] ) ? (int) $detail['bandwidth_used_bytes'] : null,
				// A site being deleted or gone has no panel to sign into.
				'can_sign_in' => ! in_array( $status, array( 'deleting', 'deleted' ), true ),
			);
		}
		return $rows;
	}

	/**
	 * The tab body.
	 *
	 * @return void
	 */
	public static function render(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags.
		if ( isset( $_GET['zdrt_claim'] ) ) {
			$flag = sanitize_key( wp_unslash( (string) $_GET['zdrt_claim'] ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			$notices = array(
				'sent'    => array( 'success', __( 'We have sent a confirmation link to your email address. Open it to add those services to your account.', 'zinn-reseller' ) ),
				'done'    => array( 'success', __( 'The hosting services are now in your account.', 'zinn-reseller' ) ),
				'expired' => array( 'error', __( 'That confirmation link has expired or was already used. Please ask for a new one.', 'zinn-reseller' ) ),
				'failed'  => array( 'error', __( 'We could not send the confirmation email. Please try again later.', 'zinn-reseller' ) ),
			);
			if ( isset( $notices[ $flag ] ) ) {
				printf(
					'<div class="woocommerce-%1$s" role="status">%2$s</div>',
					esc_attr( 'success' === $notices[ $flag ][0] ? 'message' : 'error' ),
					esc_html( $notices[ $flag ][1] )
				);
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; the POST below is nonce-checked.
		$token = isset( $_GET['zdrt_token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['zdrt_token'] ) ) : '';
		if ( '' !== $token ) {
			echo '<div class="woocommerce-info zdrt-hosting-claim">';
			echo esc_html__( 'Add the hosting you bought as a guest to this account?', 'zinn-reseller' );
			printf(
				' <form method="post" action="%1$s" style="display:inline"><input type="hidden" name="action" value="zdrt_hosting_claim_confirm" /><input type="hidden" name="token" value="%2$s" />%3$s<button type="submit" class="button">%4$s</button></form>',
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( $token ),
				wp_nonce_field( 'zdrt_hosting_claim_confirm', '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-built hidden fields.
				esc_html__( 'Confirm', 'zinn-reseller' )
			);
			echo '</div>';
		}

		$guest = '' === $token ? self::claimable_orders( $user_id ) : array();
		if ( array() !== $guest ) {
			echo '<div class="woocommerce-info zdrt-hosting-claim">';
			echo esc_html(
				sprintf(
					/* translators: %d: number of hosting orders placed as a guest. */
					_n(
						'You placed %d hosting order as a guest with this email address. Add it to your account?',
						'You placed %d hosting orders as a guest with this email address. Add them to your account?',
						count( $guest ),
						'zinn-reseller'
					),
					count( $guest )
				)
			);
			printf(
				' <form method="post" action="%1$s" style="display:inline"><input type="hidden" name="action" value="zdrt_hosting_claim" />%2$s<button type="submit" class="button">%3$s</button></form>',
				esc_url( admin_url( 'admin-post.php' ) ),
				wp_nonce_field( 'zdrt_hosting_claim', '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-built hidden fields.
				esc_html__( 'Send me a confirmation link', 'zinn-reseller' )
			);
			echo '</div>';
		}

		$rows = self::rows(
			Panel_Link::services_for( $user_id ),
			static function ( string $path ) {
				return Client::get( $path );
			}
		);
		echo self::table( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in table().
	}

	/**
	 * The services table (WooCommerce's own responsive account table, so it stacks on a phone
	 * and follows the theme's right-to-left styles).
	 *
	 * @param array<int,array<string,mixed>> $rows Rows from `rows()`.
	 * @return string
	 */
	public static function table( array $rows ): string {
		if ( array() === $rows ) {
			return '<p class="woocommerce-Message woocommerce-info">' . esc_html__( 'You have no hosting services yet.', 'zinn-reseller' ) . '</p>';
		}
		$head = array(
			'domain'    => __( 'Website', 'zinn-reseller' ),
			'status'    => __( 'Status', 'zinn-reseller' ),
			'plan'      => __( 'Plan', 'zinn-reseller' ),
			'disk'      => __( 'Disk used', 'zinn-reseller' ),
			'bandwidth' => __( 'Bandwidth used', 'zinn-reseller' ),
			'actions'   => __( 'Panel', 'zinn-reseller' ),
		);
		$html = '<table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders zdrt-hosting-table"><thead><tr>';
		foreach ( $head as $key => $label ) {
			$html .= '<th scope="col" class="zdrt-hosting-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$cells = array(
				'domain'    => esc_html( '' !== $row['domain'] ? (string) $row['domain'] : (string) $row['id'] ),
				'status'    => '<span class="zdrt-status zdrt-status-' . esc_attr( (string) $row['status'] ) . '">' . esc_html( (string) $row['label'] ) . '</span>',
				'plan'      => esc_html( '' !== $row['plan'] ? (string) $row['plan'] : '—' ),
				'disk'      => esc_html( null === $row['disk'] ? '—' : size_format( (int) $row['disk'], 1 ) ),
				'bandwidth' => esc_html( null === $row['bandwidth'] ? '—' : size_format( (int) $row['bandwidth'], 1 ) ),
				'actions'   => $row['can_sign_in']
					? '<a class="woocommerce-button button zdrt-panel-link" rel="nofollow noopener" href="' . esc_url( Panel_Link::sign_in_url( (string) $row['id'] ) ) . '">' . esc_html__( 'Sign in', 'zinn-reseller' ) . '</a>'
					: '—',
			);
			$html .= '<tr>';
			foreach ( $cells as $key => $cell ) {
				$html .= '<td class="zdrt-hosting-' . esc_attr( $key ) . '" data-title="' . esc_attr( $head[ $key ] ) . '">' . $cell . '</td>';
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table>';
	}

	/**
	 * Guest orders placed with this user's email address that provisioned hosting not yet in
	 * the account.
	 *
	 * @param int $user_id WordPress user id.
	 * @return array<int,int> Order ids.
	 */
	public static function claimable_orders( int $user_id ): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$user = get_userdata( $user_id );
		if ( ! $user || '' === (string) $user->user_email ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'customer_id'   => 0,
				'billing_email' => (string) $user->user_email,
				'limit'         => self::GUEST_ORDER_LIMIT,
				'return'        => 'objects',
			)
		);
		$owned  = Panel_Link::services_for( $user_id );
		$ids    = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( self::order_is_claimable( $order, (string) $user->user_email, $owned ) ) {
				$ids[] = (int) $order->get_id();
			}
		}
		return $ids;
	}

	/**
	 * Whether one order may be added to this account.
	 *
	 * ⛔⛔ Re-checked at CONFIRM time, not only when the link is sent: a guest order, placed
	 * with exactly this account's email address, that provisioned a site. An order someone
	 * else has claimed since, or one placed with another address, is never moved.
	 *
	 * @param object            $order WooCommerce order.
	 * @param string            $email The account's email address.
	 * @param array<int,string> $owned Services the account already has.
	 * @return bool
	 */
	public static function order_is_claimable( $order, string $email, array $owned ): bool {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_customer_id' ) ) {
			return false;
		}
		if ( 0 !== (int) $order->get_customer_id() ) {
			return false;
		}
		if ( 0 !== strcasecmp( trim( (string) $order->get_billing_email() ), trim( $email ) ) ) {
			return false;
		}
		// Any one of the order's sites (one per hosting line) not yet in the account.
		return array() !== array_diff( WooCommerce_Provisioning::order_site_ids( $order ), $owned );
	}

	/**
	 * Whether a confirmation token matches the stored claim, has not expired, and the account
	 * still has the email address the link was mailed to.
	 *
	 * ⛔ The address binding means a link only ever works for the inbox it reached: change the
	 * account's address after asking and the link is dead, so a link can never move orders into
	 * an account whose owner did not read that inbox.
	 *
	 * @param mixed  $claim Stored claim (user meta).
	 * @param string $token Token from the link.
	 * @param int    $now   Current Unix time.
	 * @param string $email The account's email address now.
	 * @return bool
	 */
	public static function claim_token_valid( $claim, string $token, int $now, string $email ): bool {
		if ( ! is_array( $claim ) || empty( $claim['hash'] ) || empty( $claim['expires'] ) || empty( $claim['email'] ) || '' === $token ) {
			return false;
		}
		if ( $now > (int) $claim['expires'] ) {
			return false;
		}
		if ( ! hash_equals( (string) $claim['email'], self::email_hash( $email ) ) ) {
			return false;
		}
		return hash_equals( (string) $claim['hash'], hash( 'sha256', $token ) );
	}

	/**
	 * A normalised hash of an email address, as stored on a claim.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private static function email_hash( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	/**
	 * Send the confirmation link for the user's claimable guest orders.
	 *
	 * @return void
	 */
	public static function start_claim(): void {
		if ( ! current_user_can( 'read' ) ) {
			wp_die( esc_html__( 'Please sign in first.', 'zinn-reseller' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'zdrt_hosting_claim' );
		$user_id = get_current_user_id();
		$user    = get_userdata( $user_id );
		$orders  = self::claimable_orders( $user_id );
		if ( ! $user || array() === $orders ) {
			self::back( 'expired' );
		}
		$token = wp_generate_password( 40, false, false );
		update_user_meta(
			$user_id,
			self::CLAIM_META,
			array(
				'hash'    => hash( 'sha256', $token ),
				'expires' => time() + self::CLAIM_TTL,
				'orders'  => $orders,
				'email'   => self::email_hash( (string) $user->user_email ),
			)
		);
		// ⛔ The link only OPENS the tab, which asks the signed-in customer to press Confirm:
		// nothing changes on a GET, so a mail scanner that follows links cannot use the token up.
		$link = add_query_arg( 'zdrt_token', $token, self::tab_url() );
		$sent = wp_mail(
			(string) $user->user_email,
			/* translators: %s: the shop's name. */
			sprintf( __( 'Confirm: add your hosting to your %s account', 'zinn-reseller' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
			sprintf(
				/* translators: 1: number of orders, 2: confirmation link. */
				__( "You asked to add %1\$d hosting order(s) you placed as a guest to your account.\n\nTo confirm, open this link within one hour, sign in if asked, and press Confirm:\n%2\$s\n\nIf you did not ask for this, ignore this email and nothing changes.", 'zinn-reseller' ),
				count( $orders ),
				$link
			)
		);
		self::back( $sent ? 'sent' : 'failed' );
	}

	/**
	 * Redeem the confirmation link: the orders and their services move into the account.
	 *
	 * @return void
	 */
	public static function confirm_claim(): void {
		if ( ! current_user_can( 'read' ) ) {
			wp_die( esc_html__( 'Please sign in first.', 'zinn-reseller' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'zdrt_hosting_claim_confirm' );
		$token   = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) : '';
		$user_id = get_current_user_id();
		$claim   = get_user_meta( $user_id, self::CLAIM_META, true );
		$user    = get_userdata( $user_id );
		$email   = $user ? (string) $user->user_email : '';
		if ( '' === $email || ! self::claim_token_valid( $claim, $token, time(), $email ) ) {
			self::back( 'expired' );
		}
		delete_user_meta( $user_id, self::CLAIM_META ); // Single use, before anything moves.

		foreach ( (array) $claim['orders'] as $order_id ) {
			$order = wc_get_order( (int) $order_id );
			if ( ! $order || ! self::order_is_claimable( $order, $email, Panel_Link::services_for( $user_id ) ) ) {
				continue;
			}
			$sites = WooCommerce_Provisioning::order_site_ids( $order );
			$org   = (string) $order->get_meta( WooCommerce_Provisioning::ORDER_ORG_META );
			$order->set_customer_id( $user_id );
			$order->add_order_note( __( 'The customer confirmed by email that this guest order is theirs; it is now in their account.', 'zinn-reseller' ) );
			$order->save();
			foreach ( $sites as $site ) {
				Panel_Link::link( $user_id, $site );
			}
			// Later orders from this account reuse the client account the first claimed order
			// made, so the customer stays ONE client on the platform from here on.
			if ( '' !== $org && '' === (string) get_user_meta( $user_id, WooCommerce_Provisioning::USER_ORG_META, true ) ) {
				update_user_meta( $user_id, WooCommerce_Provisioning::USER_ORG_META, $org );
			}
		}
		self::back( 'done' );
	}

	/**
	 * Back to the tab with a notice flag.
	 *
	 * @param string $flag Notice flag.
	 * @return void
	 */
	private static function back( string $flag ): void {
		wp_safe_redirect( add_query_arg( 'zdrt_claim', $flag, self::tab_url() ) );
		exit;
	}

	/**
	 * The My hosting tab's address.
	 *
	 * @return string
	 */
	private static function tab_url(): string {
		return function_exists( 'wc_get_account_endpoint_url' ) ? (string) wc_get_account_endpoint_url( self::ENDPOINT ) : home_url( '/' );
	}
}
