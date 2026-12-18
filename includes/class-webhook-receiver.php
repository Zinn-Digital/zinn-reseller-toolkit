<?php
/**
 * P7-222: what a signed Zinn Digital webhook delivery says, as pure logic.
 *
 * Zinn posts every webhook in one envelope, `{id, type, topic, org_id, subject, text, html,
 * data}`, and the reseller event (`{id, type, occurred_at, data: {service_id, status, ...}}`)
 * is its `data` (D105310). The delivery id header, `X-Zinn-Delivery`, is
 * `<subscription id>:<event id>` and the same on every retry. The rules are the same as the
 * billing-panel modules' (`integrations/tests/WebhookSignatureTest.php` checks every panel
 * against one wire file), so nothing here needs WordPress loaded.
 *
 * @package Zinn\Reseller
 */

declare( strict_types=1 );

namespace Zinn\Reseller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signature check and envelope unwrap for inbound Zinn webhooks.
 */
class Webhook_Receiver {

	/**
	 * Whether a delivery is correctly signed and fresh.
	 *
	 * `X-Zinn-Signature: sha256=<hex HMAC-SHA256 over "<X-Zinn-Timestamp>.<raw body>">`. Pass the
	 * RAW body exactly as received; re-encoded JSON no longer matches the MAC.
	 *
	 * @param string              $raw_body        The request body, byte for byte.
	 * @param array<string,mixed> $headers         Request headers (any case).
	 * @param string              $secret          The subscription's signing secret.
	 * @param int                 $max_age_seconds Reject deliveries older (or further ahead) than this.
	 * @param int|null            $now             Unix time to check against (tests only).
	 * @return bool
	 */
	public static function verify( string $raw_body, array $headers, string $secret, int $max_age_seconds = 300, ?int $now = null ): bool {
		if ( '' === $secret ) {
			return false;
		}
		$lower = array();
		foreach ( $headers as $name => $value ) {
			$lower[ strtolower( (string) $name ) ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
		}
		$timestamp = $lower['x-zinn-timestamp'] ?? '';
		$signature = $lower['x-zinn-signature'] ?? '';
		if ( ! ctype_digit( $timestamp ) ) {
			return false;
		}
		$now = $now ?? time();
		if ( abs( $now - (int) $timestamp ) > $max_age_seconds ) {
			return false;
		}
		$expected = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
		return hash_equals( $expected, $signature );
	}

	/**
	 * The event inside one delivery body: the envelope's `data` when it is an event, else the
	 * body as it is (a bare event, or the verify delivery, whose `type` is the same).
	 *
	 * @param array<string,mixed> $body The decoded body.
	 * @return array<string,mixed>
	 */
	public static function event( array $body ): array {
		$inner = $body['data'] ?? null;
		if ( is_array( $inner ) && is_string( $inner['type'] ?? null ) && is_array( $inner['data'] ?? null ) ) {
			return $inner;
		}
		return $body;
	}
}
