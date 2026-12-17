<?php
/**
 * Panel link — the `[zinn_panel_link]` shortcode.
 *
 * A logged-in client of the reseller clicks one link on the reseller's own site and lands
 * in their hosting panel, already signed in. No second password, no second account.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the sign-in link and redeems it.
 */
class Panel_Link {

	/**
	 * User meta key holding the client's Zinn® service id.
	 *
	 * ⛔ Stored per WordPress user rather than looked up by email. Matching a client by
	 * email would mean this plugin could sign anybody into any account whose email it could
	 * guess — the WooCommerce module writes this key when it provisions, and an admin can
	 * set it by hand for a client who bought before the plugin was installed.
	 */
	public const SERVICE_META = '_zinn_reseller_service_id';

	/**
	 * User meta key holding EVERY service id linked to the user (P7-213).
	 *
	 * `SERVICE_META` held one id, so a client with a second site could only ever reach the
	 * last one provisioned. The list is the record now; `SERVICE_META` is still read, so a
	 * link an admin set by hand before 1.7.38 keeps working.
	 */
	public const SERVICES_META = '_zinn_reseller_service_ids';

	/**
	 * Register the shortcode and the redirect endpoint.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_shortcode( 'zinn_panel_link', array( __CLASS__, 'render' ) );
		// The link visitors see names `zdrt_panel` (PF-442); the old action still answers links made before.
		add_action( 'admin_post_zdrt_panel', array( __CLASS__, 'redirect' ) );
		add_action( 'admin_post_zinn_reseller_panel', array( __CLASS__, 'redirect' ) );
	}

	/**
	 * Render the link.
	 *
	 * ⛔⛔ The link points at `admin-post.php`, NOT at a sign-in URL. The sign-in URL is
	 * single-use and short-lived, so minting one while rendering a page would burn it on a
	 * page view, put it in every HTML cache the reseller's site has, and hand it to any
	 * crawler that reads the page. It is minted when the link is *clicked*, server-side,
	 * for the user who clicked it.
	 *
	 * @param array<string,string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function render( $atts = array() ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$services = self::services_for( get_current_user_id() );
		if ( array() === $services ) {
			return '';
		}
		$atts = shortcode_atts(
			array( 'label' => __( 'Manage my hosting', 'zinn-reseller' ) ),
			is_array( $atts ) ? $atts : array(),
			'zinn_panel_link'
		);
		// A client with several services is sent to the list of them in My Account, where
		// each one has its own sign-in link; one service signs straight in, as before.
		$url = ( count( $services ) > 1 && function_exists( 'wc_get_account_endpoint_url' ) )
			? wc_get_account_endpoint_url( My_Hosting::ENDPOINT )
			: self::sign_in_url( $services[0] );
		return sprintf(
			'<a class="zdrt-panel-link" href="%1$s" rel="nofollow noopener">%2$s</a>',
			esc_url( $url ),
			esc_html( (string) $atts['label'] )
		);
	}

	/**
	 * Mint a sign-in URL and send the user to it.
	 *
	 * @return void
	 */
	public static function redirect(): void {
		// `read` is every signed-in account's capability: a customer opens THEIR OWN panel, and
		// the nonce below is not authorisation (docs/1007-wordpress-org-review-standards.md §6).
		if ( ! current_user_can( 'read' ) ) {
			wp_die( esc_html__( 'Please sign in first.', 'zinn-reseller' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'zinn_reseller_panel' );

		$services = self::services_for( get_current_user_id() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked just above.
		$asked   = isset( $_GET['service'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['service'] ) ) : '';
		$service = self::pick( $services, $asked );
		if ( '' === $service ) {
			wp_die(
				esc_html__( 'This account is not linked to a hosting service yet.', 'zinn-reseller' ),
				'',
				array( 'response' => 404 )
			);
		}

		$response = Client::post( '/v1/reseller/services/' . rawurlencode( $service ) . '/sso', array() );
		if ( is_wp_error( $response ) || empty( $response['url'] ) ) {
			$message = is_wp_error( $response )
				? $response->get_error_message()
				: __( 'The hosting platform did not return a sign-in link.', 'zinn-reseller' );
			wp_die( esc_html( $message ), '', array( 'response' => 502 ) );
		}

		// ⛔ `wp_redirect`, not `wp_safe_redirect`: the target is the hosting panel, which
		// is by design a different host from the reseller's site, and the safe variant
		// would refuse it. The URL is not user input — it came from our own API over TLS
		// with our own credential — so the allow-list the safe variant enforces is
		// answering a question that does not arise here.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		wp_redirect( (string) $response['url'] );
		exit;
	}

	/**
	 * The Zinn® service id linked to a WordPress user, or an empty string.
	 *
	 * @param int $user_id WordPress user id.
	 * @return string
	 */
	public static function service_id_for( int $user_id ): string {
		$services = self::services_for( $user_id );
		return array() === $services ? '' : $services[0];
	}

	/**
	 * Every Zinn® service id linked to a WordPress user, oldest first, no duplicates.
	 *
	 * @param int $user_id WordPress user id.
	 * @return array<int,string>
	 */
	public static function services_for( int $user_id ): array {
		$list   = get_user_meta( $user_id, self::SERVICES_META, true );
		$list   = is_array( $list ) ? $list : array();
		$single = (string) get_user_meta( $user_id, self::SERVICE_META, true );
		if ( '' !== $single ) {
			array_unshift( $list, $single );
		}
		$out = array();
		foreach ( $list as $id ) {
			$id = (string) $id;
			if ( '' !== $id && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * The service a sign-in click is for.
	 *
	 * ⛔⛔ Only ever one of the user's OWN services. The id arrives in the query string, so
	 * anything not on the user's list is refused (an empty answer, a 404); otherwise any
	 * signed-in customer could be signed into any site whose id they could read or guess.
	 * No id asked for means the first service, which is the pre-1.7.38 behaviour.
	 *
	 * @param array<int,string> $services The user's services.
	 * @param string            $asked    The id the link named, or ''.
	 * @return string
	 */
	public static function pick( array $services, string $asked ): string {
		if ( '' === $asked ) {
			return $services[0] ?? '';
		}
		return in_array( $asked, $services, true ) ? $asked : '';
	}

	/**
	 * The nonce-protected link that signs the current user into one service when clicked.
	 *
	 * @param string $service_id Zinn® site id (one of the user's own).
	 * @return string
	 */
	public static function sign_in_url( string $service_id ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=zdrt_panel&service=' . rawurlencode( $service_id ) ),
			'zinn_reseller_panel'
		);
	}

	/**
	 * Link a WordPress user to a Zinn® service.
	 *
	 * @param int    $user_id    WordPress user id.
	 * @param string $service_id Zinn® site id.
	 * @return void
	 */
	public static function link( int $user_id, string $service_id ): void {
		if ( '' === $service_id ) {
			return;
		}
		$services = self::services_for( $user_id );
		if ( ! in_array( $service_id, $services, true ) ) {
			$services[] = $service_id;
		}
		update_user_meta( $user_id, self::SERVICES_META, $services );
		if ( '' === (string) get_user_meta( $user_id, self::SERVICE_META, true ) ) {
			update_user_meta( $user_id, self::SERVICE_META, $service_id );
		}
	}
}
