<?php
/**
 * The API client — every call this plugin makes to the Zinn® platform.
 *
 * ⛔ ONE class, and every module goes through it. Three modules each rolling their own
 * `wp_remote_get` is three places the API key can leak into a log, three timeout policies
 * and three ideas of what an error looks like — and only one of them would ever be fixed.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A thin, cached HTTP client for the Zinn® public API.
 */
class Client {

	/**
	 * How long a successful catalogue-style GET is cached, in seconds.
	 *
	 * Domain availability and plan lists change slowly and a shop page can be hit hard.
	 * Five minutes keeps a burst of visitors off the API without ever showing a price
	 * that is a working day old.
	 */
	private const CACHE_TTL = 300;

	/**
	 * Seconds to wait for the API. Deliberately short: this runs inside a page render,
	 * and a shop that hangs for 30 seconds because our API is slow is a worse outcome
	 * for the reseller than a search box that says it could not reach us.
	 */
	private const TIMEOUT = 8;

	/**
	 * Whether a service read carries a suspend or unsuspend that has not finished yet.
	 *
	 * ⛔ P7-213 (1.7.48): a suspend is QUEUED, so the read straight after it still says
	 * `active`. Cached for five minutes, that read hid the finished suspend for five minutes
	 * even though the write forgot the previous one. A read with a change in flight is never
	 * cached, so the next page load shows the outcome.
	 *
	 * @param mixed $decoded A decoded response body.
	 * @return bool
	 */
	public static function change_in_flight( $decoded ): bool {
		if ( ! is_array( $decoded ) || ! isset( $decoded['serving_change'] ) || ! is_array( $decoded['serving_change'] ) ) {
			return false;
		}
		return in_array( (string) ( $decoded['serving_change']['state'] ?? '' ), array( 'queued', 'running' ), true );
	}

	/**
	 * Perform a GET and return the decoded body.
	 *
	 * @param string               $path  API path beginning with `/v1/`.
	 * @param array<string,scalar> $query Query parameters.
	 * @param bool                 $cache Whether a successful response may be cached.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function get( string $path, array $query = array(), bool $cache = true ) {
		$url = self::url( $path, $query );

		if ( $cache ) {
			$key    = 'zinn_res_' . md5( $url );
			$cached = get_transient( $key );
			if ( false !== $cached && is_array( $cached ) ) {
				return $cached;
			}
		}

		$response = wp_remote_get( $url, self::args() );
		$decoded  = self::decode( $response );

		if ( $cache && ! is_wp_error( $decoded ) && ! self::change_in_flight( $decoded ) ) {
			set_transient( 'zinn_res_' . md5( $url ), $decoded, self::CACHE_TTL );
		}
		return $decoded;
	}

	/**
	 * Perform a POST.
	 *
	 * ⛔ Never cached, and it carries an `Idempotency-Key` the caller supplies. The one
	 * POST this plugin makes in anger is "provision hosting for this paid order", and
	 * WooCommerce fires its payment hooks more than once in ordinary operation — a gateway
	 * retry, an admin re-sending an order, a webhook arriving twice. Without the key the
	 * client is billed for the second site.
	 *
	 * @param string              $path            API path beginning with `/v1/`.
	 * @param array<string,mixed> $body            JSON body.
	 * @param string              $idempotency_key Stable key for this logical operation.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function post( string $path, array $body, string $idempotency_key = '' ) {
		$args                            = self::args();
		$args['method']                  = 'POST';
		$args['body']                    = wp_json_encode( $body );
		$args['headers']['Content-Type'] = 'application/json';
		if ( '' !== $idempotency_key ) {
			$args['headers']['Idempotency-Key'] = $idempotency_key;
		}
		return self::forget_after_write( $path, self::decode( wp_remote_post( self::url( $path ), $args ) ) );
	}

	/**
	 * Perform a DELETE with a JSON body (P7-213: `DELETE /v1/sites/{id}` needs a typed
	 * `confirm_domain`, and answers `422` to a bare DELETE, D17363). Never cached.
	 *
	 * @param string              $path API path beginning with `/v1/`.
	 * @param array<string,mixed> $body JSON body.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function delete( string $path, array $body ) {
		$args                            = self::args();
		$args['method']                  = 'DELETE';
		$args['body']                    = wp_json_encode( $body );
		$args['headers']['Content-Type'] = 'application/json';
		return self::forget_after_write( $path, self::decode( wp_remote_request( self::url( $path ), $args ) ) );
	}

	/**
	 * The transient key a cached GET of this path is stored under.
	 *
	 * @param string               $path  API path beginning with `/v1/`.
	 * @param array<string,scalar> $query Query parameters.
	 * @return string
	 */
	public static function cache_key( string $path, array $query = array() ): string {
		return 'zinn_res_' . md5( self::url( $path, $query ) );
	}

	/**
	 * After a write to one hosting service, drop the cached read of that service.
	 *
	 * ⛔ P7-213: My hosting reads `GET /v1/reseller/services/{id}` through the five-minute
	 * cache, so for up to five minutes after a suspend, an unsuspend, a plan change or a
	 * deletion the customer saw the OLD state ("Being set up", the old plan). Any write to
	 * `/v1/reseller/services/{id}/…` or `/v1/sites/{id}` now forgets that read, whether it
	 * succeeded or not (a refused write may still mean the state moved under us).
	 *
	 * @param string $path   The path that was written to.
	 * @param mixed  $result The decoded answer, passed through unchanged.
	 * @return mixed
	 */
	public static function forget_after_write( string $path, $result ) {
		if ( preg_match( '#^/v1/(?:reseller/services|sites)/([^/?]+)#', $path, $m ) ) {
			delete_transient( self::cache_key( '/v1/reseller/services/' . $m[1] ) );
		}
		return $result;
	}

	/**
	 * The shop's own wording for a platform refusal it knows, or '' for one it does not.
	 *
	 * ⛔ P7-213 build defect 2: the platform's message is English, so an Arabic shop wrote
	 * English order notes. A refusal carries a stable key (`error.refusal.key`) and its
	 * parameters; the keys the Toolkit can meet are listed here in the platform's exact
	 * English (engine/engine/refusals.py), so they translate with the plugin. An unknown
	 * key keeps the API's own message.
	 *
	 * @param string              $key    Refusal key, e.g. `refusal.reseller.clientAccountCap`.
	 * @param array<string,mixed> $params Refusal parameters.
	 * @return string
	 */
	public static function refusal_message( string $key, array $params = array() ): string {
		switch ( $key ) {
			case 'refusal.reseller.serviceCannotReturnedUse':
				return __( 'This service cannot be returned to use from its current state.', 'zinn-reseller' );
			case 'refusal.reseller.serviceCannotSuspendedCurrent':
				return __( 'This service cannot be suspended from its current state. It may already be suspended, still being set up, or held by our abuse team.', 'zinn-reseller' );
			case 'refusal.reseller.serviceHeldAbuseTeam':
				return __( 'This service is also being held by our abuse team, so releasing your own hold would not bring it back. Please contact support to have that reviewed.', 'zinn-reseller' );
			case 'refusal.reseller.serviceHeldAccountRestricted':
				return __( 'The account this service belongs to is also restricted by our team, so releasing your own hold would not bring it back. Please contact support to have that reviewed.', 'zinn-reseller' );
			case 'refusal.reseller.serviceHeldHtaccessLimit':
				return __( 'This service is also suspended because its .htaccess file grew over the size limit, so releasing your own hold would not bring it back. It comes back on its own once that file is brought under the limit.', 'zinn-reseller' );
			case 'refusal.reseller.serviceHeldUnpaidInvoice':
				return __( 'This service is also suspended for an unpaid payment request on the account it belongs to, so releasing your own hold would not bring it back. It comes back on its own once that invoice is paid.', 'zinn-reseller' );
			case 'refusal.reseller.serviceHoldPlacedCannot':
				return __( 'This service is not on a hold you placed, so it cannot be released here. If it is suspended, it was suspended by our abuse team and only they can return it to service.', 'zinn-reseller' );
			case 'refusal.reseller.fairUseOverGrace':
				if ( ! isset( $params['days'] ) || ! is_numeric( $params['days'] ) ) {
					return '';
				}
				return sprintf(
					/* translators: %d: number of days the reseller plan has been over its fair use. */
					__( 'Your reseller plan has been over its fair-use storage or visits for more than %d days, so new sites cannot be added. Existing sites stay online. Move up a tier to add sites again.', 'zinn-reseller' ),
					(int) $params['days']
				);
			case 'refusal.reseller.fairUseOverGraceClient':
				return __( 'The organisation that manages this hosting cannot add new sites at the moment. Ask them to add capacity.', 'zinn-reseller' );
			case 'refusal.reseller.clientAccountCap':
				return __( 'You have used every client account your reseller plan includes. Move to a larger reseller plan under Billing to add more.', 'zinn-reseller' );
			case 'refusal.reseller.trialClientAccountCap':
				return __( 'Your reseller trial includes one client account. Choose a reseller plan under Billing to add more.', 'zinn-reseller' );
			case 'refusal.reseller.trialEndedClientAccount':
				return __( 'Your reseller trial has ended, so no new client accounts can be added. Your existing client accounts are kept. Choose a reseller plan under Billing to add more.', 'zinn-reseller' );
			case 'refusal.reseller.clientManagementNotIncluded':
				return __( 'Client accounts come with the agency and reseller plans, and your plan does not include them. Choose an agency plan, or apply to resell, to add client accounts. Nothing has been created.', 'zinn-reseller' );
			case 'refusal.hosting.packageFull':
				// P7-213 r43: a full package was the one refusal an Arabic shop still wrote in English.
				if ( ! isset( $params['plan'], $params['used'], $params['limit'] ) || ! is_scalar( $params['plan'] ) || ! is_numeric( $params['used'] ) || ! is_numeric( $params['limit'] ) ) {
					return '';
				}
				return sprintf(
					/* translators: 1: hosting package (plan) name, 2: sites it holds now, 3: sites it can hold. */
					__( '%1$s has no free site slots: it holds %2$d of %3$d sites. Choose another package, or add a site slot to this one.', 'zinn-reseller' ),
					(string) $params['plan'],
					(int) $params['used'],
					(int) $params['limit']
				);
			case 'refusal.reseller.paidPlanRequired':
				return __( 'This needs a paid reseller plan. Your trial includes the reseller panel, branding and one client account. Choose a reseller plan under Billing.', 'zinn-reseller' );
		}
		return '';
	}

	/**
	 * Whether the plugin has an API key at all.
	 *
	 * @return bool
	 */
	public static function is_configured(): bool {
		return '' !== Settings::api_key();
	}

	/**
	 * Build the absolute URL for an API path.
	 *
	 * @param string               $path  API path beginning with `/v1/`.
	 * @param array<string,scalar> $query Query parameters.
	 * @return string
	 */
	private static function url( string $path, array $query = array() ): string {
		$url = untrailingslashit( Settings::api_base() ) . $path;
		return empty( $query ) ? $url : add_query_arg( array_map( 'rawurlencode', $query ), $url );
	}

	/**
	 * Request arguments, including the bearer credential.
	 *
	 * @return array<string,mixed>
	 */
	private static function args(): array {
		return array(
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . Settings::api_key(),
				'Accept'        => 'application/json',
				// So we can tell a reseller's WordPress site apart from their WHMCS box in
				// our own logs when they ask us why something did not provision.
				'User-Agent'    => 'ClientSitePanel-Toolkit/' . ZINN_RESELLER_VERSION . '; ' . home_url( '/' ),
			),
		);
	}

	/**
	 * Turn a `wp_remote_*` result into decoded data or a `WP_Error`.
	 *
	 * ⛔⛔ A non-2xx response becomes a `WP_Error` carrying the API's OWN message. The
	 * platform's errors are written to be shown to a person ("This service cannot be
	 * suspended from its current state"), and replacing them with "Something went wrong"
	 * would throw away the only useful half of the response. ⛔ The status code travels
	 * with it, because a 401 (your key is wrong) and a 409 (the site is not in that state)
	 * need completely different actions from the reseller.
	 *
	 * @param array<string,mixed>|\WP_Error $response Raw `wp_remote_*` result.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function decode( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code >= 200 && $code < 300 ) {
			return is_array( $body ) ? $body : array();
		}
		$message = '';
		$data    = array( 'status' => $code );
		// The stable `error_code` and its `details` (field => message), so a caller can act on
		// WHICH refusal it was: P7-214 holds an order with the shortfall on INSUFFICIENT_CREDIT.
		if ( is_array( $body ) && isset( $body['error']['code'] ) && is_string( $body['error']['code'] ) ) {
			$data['error_code'] = $body['error']['code'];
			$data['details']    = array();
			$rows               = isset( $body['error']['details'] ) && is_array( $body['error']['details'] ) ? $body['error']['details'] : array();
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && isset( $row['field'], $row['message'] ) ) {
					$data['details'][ (string) $row['field'] ] = (string) $row['message'];
				}
			}
		}
		if ( is_array( $body ) && isset( $body['error']['refusal']['key'] ) && is_string( $body['error']['refusal']['key'] ) ) {
			$params              = isset( $body['error']['refusal']['params'] ) && is_array( $body['error']['refusal']['params'] ) ? $body['error']['refusal']['params'] : array();
			$data['refusal_key'] = $body['error']['refusal']['key'];
			$data['params']      = $params;
			$message             = self::refusal_message( $body['error']['refusal']['key'], $params );
		}
		if ( '' === $message && is_array( $body ) && isset( $body['error']['message'] ) ) {
			$message = (string) $body['error']['message'];
		}
		if ( '' === $message ) {
			$message = sprintf(
				/* translators: %d: HTTP status code returned by the hosting API. */
				__( 'The hosting platform answered with status %d.', 'zinn-reseller' ),
				$code
			);
		}
		return new \WP_Error( 'zinn_reseller_api', $message, $data );
	}
}
