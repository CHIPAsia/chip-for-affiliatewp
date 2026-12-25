<?php
/**
 * CHIP Send webhook auto-registration and inbound webhook handling.
 *
 * @package CHIPforAffiliateWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Cannot access directly.

/**
 * Builds the plugin webhook URL.
 *
 * The URL carries a per-site secret path suffix (same pattern as
 * chip-for-givewp): every WordPress install gets a different webhook URL,
 * so the endpoint cannot be discovered by scanning for a fixed path. The
 * secret is generated once per install and reused. Prefers HTTPS when the
 * request context is SSL: CHIP Send deliveries must not hop through an
 * HTTP->HTTPS redirect, because some HTTP clients rewriting the redirect
 * change POST to GET and land on a 404.
 *
 * @return string
 */
function chip_affiliatewp_webhook_url() {
	$url = rest_url( 'chip-affiliatewp/v1/webhook/' . chip_affiliatewp_webhook_secret() );

	if ( is_ssl() ) {
		$url = preg_replace( '#^http:#', 'https:', $url );
	}

	return $url;
}

/**
 * Whether a recorded callback URL belongs to this site rather than another one.
 *
 * The webhook NAME is identical on every install, so it cannot tell two sites
 * apart - a merchant running two sites on one CHIP account has two webhooks
 * named the same. A URL can: it is built from this site's REST route.
 *
 * Comparison is on scheme+host+path with the secret suffix treated as opaque:
 * the secret may have been regenerated, but a route under this site's own host
 * and plugin namespace is still this site's endpoint. Another site on a
 * different host therefore never matches.
 *
 * @param string $candidate Callback URL recorded at CHIP.
 * @return bool
 */
function chip_affiliatewp_webhook_url_belongs_to_site( $candidate ) {
	$candidate = trim( (string) $candidate );

	if ( '' === $candidate ) {
		return false;
	}

	$candidate_host = strtolower( (string) wp_parse_url( $candidate, PHP_URL_HOST ) );
	$own_url        = chip_affiliatewp_webhook_url();
	$own_host       = strtolower( (string) wp_parse_url( $own_url, PHP_URL_HOST ) );

	if ( '' === $candidate_host || '' === $own_host || $candidate_host !== $own_host ) {
		return false;
	}

	/*
	 * Same host: the path must sit under this plugin's route for THIS site,
	 * not merely somewhere on the site. A URL is built from this site's REST
	 * route, so the whole route prefix is compared, with the secret segment
	 * treated as opaque: the secret may have been regenerated, but a route
	 * under this site's own path is still this site's endpoint.
	 *
	 * Comparing the trailing route alone is not enough on a multisite: every
	 * subsite shares the host, so `example.com/site-b/...` would look like
	 * `example.com/site-a/...` and the other subsite's webhook could be
	 * deleted or repointed here. Anchoring on the own path keeps the sites
	 * apart.
	 */
	$candidate_path = (string) wp_parse_url( $candidate, PHP_URL_PATH );
	$own_path       = (string) wp_parse_url( $own_url, PHP_URL_PATH );

	// Plain permalinks put the route in the query string; there is no path to anchor on.
	if ( ! preg_match( '#/chip-affiliatewp/v1/webhook/[^/]+/?$#', $own_path ) ) {
		return false;
	}

	$route_prefix = (string) preg_replace( '#[^/]+/?$#', '', $own_path );
	$pattern      = '#^' . preg_quote( $route_prefix, '#' ) . '[^/]+/?$#';

	return (bool) preg_match( $pattern, $candidate_path );
}

/**
 * Returns the per-site webhook URL secret, generating it on first use.
 *
 * @return string 32-char hex secret.
 */
function chip_affiliatewp_webhook_secret() {
	$secret = affiliate_wp()->settings->get( 'chip_webhook_secret', '' );

	if ( ! is_string( $secret ) || '' === $secret ) {
		$secret = bin2hex( random_bytes( 16 ) );
		affiliate_wp()->settings->set( array( 'chip_webhook_secret' => $secret ), true );
	}

	return $secret;
}

/**
 * Returns the option keys of the auto-registered webhook for a mode.
 *
 * @param string $mode "test" or "live".
 * @return array { id: string, key: string, checked: string }
 */
function chip_affiliatewp_webhook_option_keys( $mode ) {
	return array(
		'id'      => 'chip_webhook_id_' . $mode,
		'key'     => 'chip_webhook_key_' . $mode,
		'checked' => 'chip_webhook_checked_' . $mode,
	);
}

/**
 * Whether the plugin's CHIP Send webhook is configured for the current mode.
 *
 * A webhook counts as configured when its ID and verification public key
 * are both known — either auto-registered by this plugin or supplied
 * manually via the Webhook Public Key setting.
 *
 * @return bool
 */
function chip_affiliatewp_webhook_configured() {
	$mode = affiliate_wp()->settings->get( 'chip_test_mode' ) ? 'test' : 'live';
	$keys = chip_affiliatewp_webhook_option_keys( $mode );

	/*
	 * Manual key, checked for this mode first. The single-key fallback only
	 * counts when it was set for a webhook we cannot otherwise identify.
	 */
	if ( '' !== trim( (string) affiliate_wp()->settings->get( 'chip_webhook_public_key_' . $mode, '' ) ) ) {
		return true;
	}

	$has_id  = ! empty( affiliate_wp()->settings->get( $keys['id'], '' ) );
	$has_key = ! empty( affiliate_wp()->settings->get( $keys['key'], '' ) );

	// Auto-registered for this mode: both halves are present.
	if ( $has_id && $has_key ) {
		return true;
	}

	// A legacy single manual key with no per-mode webhook recorded.
	if ( '' !== trim( (string) affiliate_wp()->settings->get( 'chip_webhook_public_key', '' ) ) && ! $has_id ) {
		return true;
	}

	return false;
}

/**
 * Checks whether this site's webhook URL is publicly reachable.
 *
 * Sends a harmless unsigned probe to the local REST endpoint; any HTTP
 * response (even a 4xx from the signature check) proves DNS, TLS and the
 * server are reachable from outside the admin session. Loopback failures
 * are cached briefly so the check is not repeated on every save.
 *
 * @return true|WP_Error True when reachable, WP_Error describing the failure.
 */
function chip_affiliatewp_site_publicly_reachable() {
	$url       = chip_affiliatewp_webhook_url();
	$cache_key = 'chip_affiliatewp_webhook_reachable';

	$cached = get_transient( $cache_key );

	if ( 'yes' === $cached ) {
		return true;
	}

	if ( 'no' === $cached ) {
		return new WP_Error( 'chip_webhook_unreachable', __( 'The webhook URL is not publicly reachable from this site.', 'chip-for-affiliatewp' ) );
	}

	$response = wp_remote_post(
		$url,
		array(
			'timeout'    => 10,
			'sslverify'  => true,
			'body'       => '{}',
			'headers'    => array( 'Content-Type' => 'application/json' ),
			'user-agent' => 'CHIP-AffiliateWP/' . CHIP_AFFILIATEWP_VERSION . ' (probe)',
		)
	);

	if ( is_wp_error( $response ) && 0 === (int) wp_remote_retrieve_response_code( $response ) ) {
		set_transient( $cache_key, 'no', 10 * MINUTE_IN_SECONDS );

		/*
		 * The message names the host, not the full URL: the path carries this
		 * site's webhook secret, and that secret is what keeps the endpoint from
		 * being discovered - the bare path answers 404 for the same reason.
		 * Rendering it into a settings notice puts it in front of every admin
		 * session and anything that can read the screen, and the merchant does
		 * not need it to act on an unreachable site.
		 */
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		return new WP_Error(
			'chip_webhook_unreachable',
			sprintf(
				/* translators: 1: Site host, 2: Technical error message */
				__( 'The webhook endpoint on %1$s is not reachable from outside: %2$s. The webhook was not registered — fix site reachability or configure payouts without webhooks (the hourly requery sweep still works).', 'chip-for-affiliatewp' ),
				'' !== $host ? $host : __( 'this site', 'chip-for-affiliatewp' ),
				$response->get_error_message()
			)
		);
	}

	set_transient( $cache_key, 'yes', 10 * MINUTE_IN_SECONDS );

	return true;
}

/**
 * Whether enough time has passed to re-check the webhook again.
 *
 * The `checked` key is written whenever the webhook is confirmed or created.
 * Reading it back turns it into a real cooldown: settings saves fire the
 * auto-registration on every write of affwp_settings — any tab, any plugin —
 * and re-checking a webhook that was confirmed a moment ago is a wasted CHIP
 * API call.
 *
 * @param string|null $mode Optional mode. Defaults to the current mode.
 * @return bool
 */
function chip_affiliatewp_webhook_check_is_due( $mode = null ) {
	$mode = in_array( $mode, array( 'test', 'live' ), true )
		? $mode
		: ( affiliate_wp()->settings->get( 'chip_test_mode' ) ? 'test' : 'live' );

	$keys    = chip_affiliatewp_webhook_option_keys( $mode );
	$checked = (int) affiliate_wp()->settings->get( $keys['checked'], 0 );

	if ( ! $checked ) {
		return true;
	}

	/**
	 * Filters how long a confirmed webhook check stays fresh.
	 *
	 * @param int $seconds Cooldown in seconds.
	 */
	$cooldown = (int) apply_filters( 'chip_affiliatewp_webhook_check_cooldown', HOUR_IN_SECONDS );

	if ( $cooldown < 1 ) {
		return true;
	}

	return ( time() - $checked ) >= $cooldown;
}

/**
 * Ensures a CHIP Send webhook points at this site for the current mode.
 *
 * Idempotent: reuses an existing webhook with the same callback URL, updates
 * a stale same-named webhook whose URL no longer matches (for example after
 * the site address changed), and only creates a new webhook when the site's
 * webhook URL is publicly reachable — an unreachable site must not get a
 * registered webhook that would only collect delivery failures.
 *
 * On success, stores the webhook ID and its verification public key so
 * inbound deliveries can be verified without manual setup.
 *
 * @param bool $force Skip stored-ID fast path (used after errors).
 * @return true|WP_Error
 */
function chip_affiliatewp_ensure_webhook( $force = false ) {
	if ( ! affiliate_wp()->settings->get( 'chip_payouts' ) ) {
		return new WP_Error( 'chip_payouts_disabled', __( 'CHIP Send payout method is not enabled.', 'chip-for-affiliatewp' ) );
	}

	if ( ! chip_affiliatewp_has_credentials() ) {
		return new WP_Error( 'chip_missing_credentials', __( 'CHIP Send API credentials are not configured.', 'chip-for-affiliatewp' ) );
	}

	$mode = affiliate_wp()->settings->get( 'chip_test_mode' ) ? 'test' : 'live';
	$keys = chip_affiliatewp_webhook_option_keys( $mode );
	$url  = chip_affiliatewp_webhook_url();

	// 1. Stored webhook still valid?
	if ( ! $force ) {
		$stored_id = absint( affiliate_wp()->settings->get( $keys['id'], '' ) );

		if ( $stored_id ) {
			$details = chip_affiliatewp_request( 'GET', '/webhooks/' . $stored_id, array(), array(), $mode );

			if ( is_wp_error( $details ) ) {
				// Gone or errored; fall through to discovery below.
				affiliate_wp()->settings->set( array( $keys['id'] => '' ), true );
			} elseif ( (string) chip_affiliatewp_array_value( $details, 'callback_url' ) === $url ) {
				$public_key = (string) chip_affiliatewp_array_value( $details, 'public_key', '' );

				if ( '' !== $public_key ) {
					affiliate_wp()->settings->set( array( $keys['key'] => $public_key ), true );
				}

				affiliate_wp()->settings->set( array( $keys['checked'] => time() ), true );

				return true;
			}
		}
	}

	// 2. Find an existing webhook with our callback URL — never register twice.
	$list = chip_affiliatewp_request( 'GET', '/webhooks', array(), array(), $mode );

	$existing_id   = 0;
	$stale_id      = 0;
	$webhook_email = (string) get_option( 'admin_email' );
	$event_hooks   = array( 'send_instruction_status', 'bank_account_status' );

	if ( ! is_wp_error( $list ) ) {
		$rows = array();

		if ( isset( $list['results'] ) && is_array( $list['results'] ) ) {
			$rows = $list['results'];
		} elseif ( isset( $list[0] ) && is_array( $list[0] ) ) {
			$rows = $list;
		}

		foreach ( $rows as $row ) {
			$row_url = (string) chip_affiliatewp_array_value( $row, 'callback_url' );

			if ( $url === $row_url ) {
				$existing_id = absint( chip_affiliatewp_array_value( $row, 'id' ) );
				break;
			}

			/*
			 * A name-only match is not safe to reuse. The name is the same on
			 * every install ("AffiliateWP Payouts"), so a merchant running two
			 * sites on one CHIP account has two webhooks with it - and adopting
			 * the other site's would repoint it here, silently taking that
			 * site's deliveries.
			 *
			 * The URL is the identifying part: it carries this site's own
			 * secret. A name-only entry is only adopted when it also looks like
			 * a leftover from this site, which the caller indicates by having no
			 * recorded id of its own to reuse.
			 */
			if ( ! $stale_id
				&& 'AffiliateWP Payouts' === (string) chip_affiliatewp_array_value( $row, 'name' )
				&& chip_affiliatewp_webhook_url_belongs_to_site( $row_url ) ) {
				$stale_id = absint( chip_affiliatewp_array_value( $row, 'id' ) );
			}
		}
	}

	// 3. Only touch the remote server when this site is publicly reachable.
	$reachable = chip_affiliatewp_site_publicly_reachable();

	if ( is_wp_error( $reachable ) ) {
		affiliate_wp()->settings->set( array( $keys['checked'] => time() ), true );

		return $reachable;
	}

	$body = array(
		'name'         => 'AffiliateWP Payouts',
		'callback_url' => $url,
		'email'        => $webhook_email,
		'event_hooks'  => $event_hooks,
	);

	if ( $existing_id ) {
		$response = chip_affiliatewp_request( 'PATCH', '/webhooks/' . $existing_id, $body, array(), $mode );
	} elseif ( $stale_id ) {
		// Same-named webhook from an older site URL; repoint it here. The
		// CHIP Send API PATCH endpoint only applies the name field, so a
		// repoint requires deleting the stale webhook and creating a new
		// one with the current callback URL.
		$deleted = chip_affiliatewp_request( 'DELETE', '/webhooks/' . $stale_id, array(), array(), $mode );

		if ( is_wp_error( $deleted ) ) {
			$response = $deleted;
		} else {
			$response = chip_affiliatewp_request( 'POST', '/webhooks', $body, array(), $mode );
		}
	} else {
		$response = chip_affiliatewp_request( 'POST', '/webhooks', $body, array(), $mode );
	}

	if ( is_wp_error( $response ) ) {
		// A conflict during create means the webhook already exists; re-discover it.
		if ( ! $existing_id && ! $stale_id ) {
			$retry = chip_affiliatewp_request( 'GET', '/webhooks', array(), array(), $mode );

			if ( ! is_wp_error( $retry ) && isset( $retry['results'] ) && is_array( $retry['results'] ) ) {
				foreach ( $retry['results'] as $row ) {
					if ( (string) chip_affiliatewp_array_value( $row, 'callback_url' ) === $url ) {
						$existing_id = absint( chip_affiliatewp_array_value( $row, 'id' ) );
						break;
					}
				}

				if ( $existing_id ) {
					$response = chip_affiliatewp_request( 'GET', '/webhooks/' . $existing_id, array(), array(), $mode );
				}
			}
		}

		if ( is_wp_error( $response ) ) {
			affiliate_wp()->settings->set( array( $keys['checked'] => time() ), true );

			return $response;
		}
	}

	$webhook_id = absint( chip_affiliatewp_array_value( $response, 'id', $existing_id ? $existing_id : $stale_id ) );

	if ( empty( $webhook_id ) ) {
		return new WP_Error( 'chip_webhook_invalid_response', __( 'CHIP Send did not return a webhook ID.', 'chip-for-affiliatewp' ) );
	}

	// PATCH responses may omit the public key; fetch the full record.
	$public_key = (string) chip_affiliatewp_array_value( $response, 'public_key', '' );

	if ( '' === $public_key ) {
		$details = chip_affiliatewp_request( 'GET', '/webhooks/' . $webhook_id, array(), array(), $mode );

		if ( ! is_wp_error( $details ) ) {
			$public_key = (string) chip_affiliatewp_array_value( $details, 'public_key', '' );
		}
	}

	affiliate_wp()->settings->set(
		array(
			$keys['id']      => $webhook_id,
			$keys['key']     => $public_key,
			$keys['checked'] => time(),
		),
		true
	);

	return true;
}

/**
 * Resolves the webhook public key for a mode.
 *
 * Test and live are separate webhook objects at CHIP, each with its own public
 * key, so the key has to be resolved per mode. A single shared override would
 * verify test deliveries against the live key (and the reverse) and fail every
 * signature check. Manual key wins; otherwise the key captured by
 * auto-registration.
 *
 * @param string|null $mode "test" or "live". Defaults to the current mode.
 * @return string PEM public key, or empty string when unavailable.
 */
function chip_affiliatewp_webhook_public_key( $mode = null ) {
	$mode = in_array( $mode, array( 'test', 'live' ), true )
		? $mode
		: ( affiliate_wp()->settings->get( 'chip_test_mode' ) ? 'test' : 'live' );

	$manual = trim( (string) affiliate_wp()->settings->get( 'chip_webhook_public_key_' . $mode, '' ) );

	// Legacy single-key setting, read as a fallback so existing installs keep working.
	if ( '' === $manual ) {
		$manual = trim( (string) affiliate_wp()->settings->get( 'chip_webhook_public_key', '' ) );
	}

	if ( '' !== $manual ) {
		return $manual;
	}

	$keys = chip_affiliatewp_webhook_option_keys( $mode );

	return trim( (string) affiliate_wp()->settings->get( $keys['key'], '' ) );
}

/**
 * Counts one failed webhook signature check against the caller's address.
 *
 * The window is a fixed minute: enough for a legitimate client to mistype a
 * signature twice, short enough that a throttled attacker recovers on its own.
 *
 * @param string $failure_key Transient key for the caller's address.
 * @return void
 */
function chip_affiliatewp_note_webhook_signature_failure( $failure_key ) {
	set_transient( $failure_key, (int) get_transient( $failure_key ) + 1, MINUTE_IN_SECONDS );
}

/**
 * Handles inbound CHIP Send webhooks.
 *
 * Deliveries are verified with the RSA X-Signature (SHA512, PKCS#1 v1.5,
 * base64) against the per-webhook public key, then processed exactly once:
 * an advisory-style lock plus terminal-state short-circuits make redeliveries
 * and out-of-order events safe.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function chip_affiliatewp_handle_webhook( $request ) {
	$raw        = (string) $request->get_body();
	$signature  = (string) $request->get_header( 'X-Signature' );
	$event_type = (string) $request->get_header( 'Event-Type' );

	/*
	 * Only failed verifications are counted, so a real CHIP delivery is never
	 * throttled by a flood: a caller who keeps sending bad signatures from one
	 * address stops costing RSA verifications after a handful of attempts.
	 * REMOTE_ADDR, not a forwarding header: the latter is caller-controlled and
	 * would let the attacker pick a fresh bucket per request.
	 */
	$client_ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$failure_key   = 'chip_affiliatewp_webhook_failures_' . md5( $client_ip );
	$failure_limit = (int) apply_filters( 'chip_affiliatewp_webhook_failure_limit', 30 );

	if ( $failure_limit > 0 && (int) get_transient( $failure_key ) >= $failure_limit ) {
		return new WP_Error( 'chip_webhook_rate_limited', __( 'Too many failed webhook verifications.', 'chip-for-affiliatewp' ), array( 'status' => 429 ) );
	}

	/*
	 * Bound the body before doing any crypto. The URL carries a per-site
	 * secret, but if it ever leaks, an unbounded body would let a caller burn
	 * CPU on RSA verification of an arbitrarily large payload. CHIP's own
	 * deliveries are a few KB, so anything past the cap is not a real event.
	 */
	// 128 KiB: comfortably above CHIP's real deliveries, well below anything abusive.
	$max_body = (int) apply_filters( 'chip_affiliatewp_webhook_max_body_bytes', 131072 );

	if ( strlen( $raw ) > $max_body ) {
		return new WP_Error( 'chip_webhook_too_large', __( 'Payload too large.', 'chip-for-affiliatewp' ), array( 'status' => 413 ) );
	}

	/*
	 * Try every configured key, not just the current mode's.
	 *
	 * A webhook belongs to the mode that created it, and a merchant can flip
	 * modes while deliveries for the other one are still in flight — a test
	 * payout completing after the switch to live is the ordinary case. Checking
	 * only the current mode's key would reject those signed deliveries as
	 * forgeries, leaving the payout to be healed by the hourly sweep instead of
	 * settling immediately.
	 *
	 * Trying both keys does not widen the trust: each is a public key CHIP
	 * issued for this site's own webhook, and the signature must still verify
	 * against the exact raw body.
	 */
	$public_keys = array();

	foreach ( array( 'test', 'live' ) as $candidate_mode ) {
		$candidate = chip_affiliatewp_webhook_public_key( $candidate_mode );

		if ( '' !== $candidate ) {
			$public_keys[ $candidate_mode ] = $candidate;
		}
	}

	if ( empty( $public_keys ) ) {
		return new WP_Error( 'chip_webhook_unconfigured', __( 'Webhook signature verification is not configured yet.', 'chip-for-affiliatewp' ), array( 'status' => 503 ) );
	}

	if ( '' === $signature ) {
		chip_affiliatewp_note_webhook_signature_failure( $failure_key );

		return new WP_Error( 'chip_webhook_missing_signature', __( 'Missing signature.', 'chip-for-affiliatewp' ), array( 'status' => 401 ) );
	}

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- unwraps the RSA signature for openssl_verify(), not obfuscation.
	$signature_bytes = (string) base64_decode( $signature, true );

	if ( '' === $signature_bytes ) {
		chip_affiliatewp_note_webhook_signature_failure( $failure_key );

		return new WP_Error( 'chip_webhook_invalid_signature', __( 'Signature verification failed.', 'chip-for-affiliatewp' ), array( 'status' => 401 ) );
	}

	$verified_mode = '';

	foreach ( $public_keys as $candidate_mode => $candidate_key ) {
		$key_object = openssl_pkey_get_public( $candidate_key );

		if ( false === $key_object ) {
			continue;
		}

		if ( 1 === openssl_verify( $raw, $signature_bytes, $key_object, OPENSSL_ALGO_SHA512 ) ) {
			$verified_mode = $candidate_mode;
			break;
		}
	}

	if ( '' === $verified_mode ) {
		chip_affiliatewp_note_webhook_signature_failure( $failure_key );

		return new WP_Error( 'chip_webhook_invalid_signature', __( 'Signature verification failed.', 'chip-for-affiliatewp' ), array( 'status' => 401 ) );
	}

	$payload = json_decode( $raw, true );

	if ( ! is_array( $payload ) ) {
		return new WP_Error( 'chip_webhook_invalid_payload', __( 'Malformed payload.', 'chip-for-affiliatewp' ), array( 'status' => 400 ) );
	}

	// Defensive unwrap in case deliveries ever switch to an envelope with event/data keys.
	if ( isset( $payload['data'] ) && is_array( $payload['data'] ) && ! isset( $payload['state'] ) && ! isset( $payload['status'] ) ) {
		$payload = $payload['data'];
	}

	if ( is_array( $payload ) && isset( $payload[0] ) && is_array( $payload[0] ) ) {
		$payload = $payload[0];
	}

	/*
	 * A bank account changing status invalidates the record we cached for the
	 * affiliate. CHIP sends this when an account moves — notably verified to
	 * rejected, long after we stored it as good. Leaving the stale copy means
	 * the next payout resolves a dead account, is refused, and the affiliate
	 * only learns about it from a failed payout instead of straight away.
	 *
	 * The payload is used as a signal to re-read, not as the new record: the
	 * cached shape is what the read path expects, and re-reading keeps CHIP the
	 * source of truth. Nothing is written from the payload itself, so a payload
	 * we do not fully recognise cannot corrupt the cache.
	 */

	/*
	 * The Event-Type header is not covered by the signature — only the raw body
	 * is. The branch is therefore chosen from the payload's own shape first: a
	 * body carrying an instruction id and state is always an instruction, no
	 * matter what the header says. Without this, a replayed signed delivery
	 * could be steered into the bank-account branch by editing the header.
	 */
	$is_instruction_payload = isset( $payload['state'] ) && ! empty( $payload['id'] );

	if ( 'bank_account_status' === $event_type && ! $is_instruction_payload ) {
		chip_affiliatewp_forget_cached_bank_account_from_webhook( $payload );

		return rest_ensure_response( array( 'handled' => 'bank_account_refreshed' ) );
	}

	// Budget allocation events carry no local state to update.
	if ( ( 'budget_allocation_status' === $event_type && ! $is_instruction_payload )
		|| ( ! isset( $payload['state'] ) && isset( $payload['status'] ) ) ) {
		return rest_ensure_response( array( 'handled' => 'ignored' ) );
	}

	if ( 'send_instruction_status' !== $event_type && ! isset( $payload['state'] ) ) {
		return rest_ensure_response( array( 'handled' => 'ignored' ) );
	}

	if ( empty( $payload['id'] ) || ! isset( $payload['state'] ) ) {
		return new WP_Error( 'chip_webhook_incomplete', __( 'The payload is missing a send instruction ID or state.', 'chip-for-affiliatewp' ), array( 'status' => 400 ) );
	}

	chip_affiliatewp_process_instruction_webhook( $payload, $verified_mode );

	return rest_ensure_response( array( 'handled' => true ) );
}

/**
 * Forgets a cached bank account when CHIP reports a status change.
 *
 * The payload is only trusted well enough to identify WHICH affiliate to
 * refresh — the account reference, which is derived from the affiliate's
 * details. The cached record is then dropped so the next payout re-reads the
 * current status from CHIP. Nothing is written from the payload, so a change in
 * its shape cannot leave the cache holding a record CHIP never sent.
 *
 * @param array $payload Webhook payload.
 * @return void
 */
function chip_affiliatewp_forget_cached_bank_account_from_webhook( $payload ) {
	$reference = (string) chip_affiliatewp_array_value( $payload, 'reference', '' );

	if ( '' === $reference ) {
		return;
	}

	/*
	 * Bank references look like "<prefix>-AFF-<affiliate_id>-<hash>". Parsing
	 * the affiliate out of it is what tells us whose cache to drop.
	 */
	if ( ! preg_match( '/-AFF-(\d+)/', $reference, $matches ) ) {
		return;
	}

	$affiliate_id = absint( $matches[1] );

	if ( ! $affiliate_id ) {
		return;
	}

	/**
	 * Filters whether a bank-account status webhook clears the cached record.
	 *
	 * Return false to keep the cache, e.g. when another integration owns the
	 * account and the local copy is deliberately not refreshed.
	 *
	 * @param bool  $forget       Whether to drop the cache. Default true.
	 * @param int   $affiliate_id Affiliate ID.
	 * @param array $payload      Webhook payload.
	 */
	if ( ! apply_filters( 'chip_affiliatewp_forget_bank_account_on_webhook', true, $affiliate_id, $payload ) ) {
		return;
	}

	chip_affiliatewp_forget_bank_account( $affiliate_id );
}

/**
 * Maps a send instruction webhook payload to the local payout and applies it.
 *
 * Resolution order: the instruction ID stored in payout metadata first, then
 * the deterministic reference embedded in the instruction.
 *
 * @param array  $payload       Webhook payload.
 * @param string $verified_mode Mode whose signature verified the delivery.
 * @return void
 */
function chip_affiliatewp_process_instruction_webhook( $payload, $verified_mode = '' ) {
	global $wpdb;

	/*
	 * The mode the signature verified against is the only reliable statement of
	 * which environment this instruction belongs to. It is what a payout created
	 * here must record: without it, a payout born from a webhook has no mode, and
	 * the first requery after a mode switch resolves the instruction against the
	 * wrong host and 404s forever.
	 */
	$verified_mode = in_array( $verified_mode, array( 'test', 'live' ), true )
		? $verified_mode
		: chip_affiliatewp_current_mode();

	$instruction_id = absint( chip_affiliatewp_array_value( $payload, 'id' ) );
	$reference      = (string) chip_affiliatewp_array_value( $payload, 'reference' );

	/*
	 * Take the lock before looking anything up. Two deliveries can arrive
	 * together — a CHIP retry overlapping the original, or a redelivery racing
	 * a requery — and both would find no payout and create one of their own,
	 * so the instruction ends up with two payout rows and its referral counted
	 * twice. Locking first makes the lookup-and-create step atomic; the second
	 * worker finds the row the first one made.
	 */
	$lock_name = 'chip_affiliatewp_' . md5( 'instruction_' . ( $instruction_id ? $instruction_id : $reference ) );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- advisory lock, not a data read.
	$lock_value = 'mysql' === ( $GLOBALS['wpdb']->is_mysql ? 'mysql' : 'other' ) ? $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ) : null;
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

	if ( null !== $lock_value && '1' !== (string) $lock_value ) {
		// Another worker is already handling this exact delivery.
		return;
	}

	try {
		chip_affiliatewp_process_locked_instruction_webhook( $payload, $verified_mode, $instruction_id, $reference );
	} finally {
		if ( null !== $lock_value && '1' === (string) $lock_value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases the advisory lock above.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}
}

/**
 * Resolves and applies one instruction delivery while its lock is held.
 *
 * Split out so the lock is taken and released around the whole
 * lookup-then-create sequence, never inside it.
 *
 * @param array  $payload       Webhook payload.
 * @param string $verified_mode Mode whose signature verified the delivery.
 * @param int    $instruction_id Instruction ID from the payload.
 * @param string $reference     Reference from the payload.
 * @return void
 */
function chip_affiliatewp_process_locked_instruction_webhook( $payload, $verified_mode, $instruction_id, $reference ) {
	$payout_id = 0;

	/*
	 * Fast path: a payout already stores this instruction ID.
	 *
	 * The mode is passed in because the id alone is not unique across accounts:
	 * test and live can both hold it, and picking the wrong row would leave this
	 * delivery with no payout to reach.
	 */
	if ( $instruction_id ) {
		$payout_id = chip_affiliatewp_find_payout_by_instruction_id( $instruction_id, $verified_mode );
	}

	/*
	 * Reference path: "<prefix>-PO-<payout_id>" or "<prefix>-R-<referral_id>",
	 * optionally with a retry suffix ("-<attempt>").
	 *
	 * Ownership is required here, not decorative. References are unique per
	 * CHIP account rather than per site, so another installation sharing the
	 * account holds references of the same shape under a different prefix -
	 * which is exactly why the settings panel asks each site to set its own.
	 * Reading the payout id out of any "*-PO-<n>" let that other site's
	 * instruction land on whichever local payout carried the number, marking it
	 * - and its referral - paid for money this account never sent.
	 *
	 * The prefix alone is not a sufficient test: it is a setting, and the
	 * fallback is derived from the site URL, so two sites can share a prefix
	 * and a merchant can change it while a payout is in flight. A payout
	 * submitted before the change carries the old prefix in the reference
	 * CHIP delivers back; the reference we recorded at submission is what
	 * resolves it, and a prefix collision must not settle someone else's
	 * instruction.
	 *
	 * A reference counts as ours only when it matches the reference the
	 * payout was submitted under, or when the payout's recorded instruction
	 * id matches the delivery's instruction id. For a referral with no payout
	 * yet (the single-referral run whose reply was lost), the submission path
	 * stores the pending reference on the referral before sending.
	 */
	if ( ! $payout_id && preg_match( '/-(PO|R)-(\d+)(?:-\d+)?$/', $reference, $matches ) ) {
		if ( 'PO' === $matches[1] ) {
			$candidate = absint( $matches[2] );

			if ( chip_affiliatewp_payout_matches_delivery( $candidate, $reference, $instruction_id ) ) {
				$payout_id = $candidate;
			}
		} else {
			$referral_id = absint( $matches[2] );
			$referral    = affwp_get_referral( $referral_id );

			if ( $referral && ! empty( $referral->payout_id ) ) {
				$owns = chip_affiliatewp_payout_matches_delivery( absint( $referral->payout_id ), $reference, $instruction_id );
			} elseif ( $referral ) {
				$owns = chip_affiliatewp_referral_reference_matches( $referral_id, $reference );
			} else {
				$owns = false;
			}

			if ( ! $owns ) {
				$referral = null;
			}

			if ( $referral && ! empty( $referral->payout_id ) ) {
				$payout_id = absint( $referral->payout_id );
			} elseif ( $referral && 'paid' === $referral->status ) {
				/*
				 * Already paid, but with no payout on record — a referral whose
				 * status was set directly, or carried over from before payouts
				 * existed. Nothing is owed for it, and materialising a payout
				 * here would give the retry path a row to resubmit: it would
				 * send a second instruction and move the money twice for one
				 * commission. Acknowledge the delivery and leave it alone.
				 */
				return;
			} elseif ( $referral ) {
				/*
				 * Single-referral run: the payout row was never created. Create
				 * it now.
				 *
				 * The currency guard belongs here too. A store cannot submit a
				 * payout when it is not on MYR, so an instruction only exists
				 * because the store was on MYR when it was sent — but a store
				 * that switched currency afterwards would otherwise have this
				 * delivery materialise a payout row for an instruction whose
				 * amount CHIP read as ringgit. Nothing is sent from here, so
				 * no money moves; acknowledging the delivery and leaving the
				 * row alone keeps the payout list consistent with the payments
				 * the plugin is willing to make.
				 */
				if ( 'MYR' !== chip_affiliatewp_currency() || 'MYR' !== chip_affiliatewp_referral_currency( $referral ) ) {
					return;
				}

				$payout_id = affwp_add_payout(
					array(
						'affiliate_id'  => $referral->affiliate_id,
						'referrals'     => $referral->ID,
						'amount'        => $referral->amount,
						'payout_method' => 'chip',
						'status'        => 'processing',
						'service_id'    => $instruction_id,
						'description'   => wp_json_encode(
							array(
								'instruction_id' => $instruction_id,
								'reference'      => $reference,
								'state'          => (string) chip_affiliatewp_array_value( $payload, 'state', '' ),
								'referral_ids'   => array( (int) $referral->ID ),
								'recovered'      => true,
								'mode'           => $verified_mode,
							)
						),
					)
				);

				/*
				 * Record the mode in payout meta as well: the requery path reads
				 * it from there, and this payout was born without a submission
				 * to set it.
				 */
				if ( $payout_id ) {
					chip_affiliatewp_update_payout_data(
						(int) $payout_id,
						array(
							'instruction_id' => $instruction_id,
							'reference'      => $reference,
							'state'          => (string) chip_affiliatewp_array_value( $payload, 'state', '' ),
							'referral_ids'   => array( (int) $referral->ID ),
							'mode'           => $verified_mode,
							'last_checked'   => gmdate( 'Y-m-d H:i:s' ),
						)
					);

					chip_affiliatewp_clear_pending_reference( (int) $referral->ID );
				}
			}
		}
	}

	if ( ! $payout_id ) {
		return;
	}

	/*
	 * The delivery must belong to the account this payout was submitted in.
	 *
	 * Instruction ids are unique per CHIP account, not globally: test and live
	 * are separate accounts with separate id sequences, so a live instruction
	 * can carry an id a test-mode payout also holds. The fast path above
	 * resolves on that id alone, so without this check a live delivery settles
	 * a test payout - and marks its referral paid - on the strength of an
	 * instruction this site's account never issued.
	 *
	 * A payout records the mode it was submitted in. When it does not (a row
	 * from before modes were recorded), the delivery's own mode is the only
	 * statement available and the delivery is applied.
	 */
	$payout_data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
	$payout_mode = (string) chip_affiliatewp_array_value( $payout_data, 'mode', '' );

	if ( in_array( $payout_mode, array( 'test', 'live' ), true ) && $payout_mode !== $verified_mode ) {
		return;
	}

	chip_affiliatewp_apply_instruction( $payout_id, $payload );
}

/**
 * Whether a reference is the one a payout was submitted under.
 *
 * A payout records the reference it sent. Matching against it is how a delivery
 * stays resolvable after the merchant changes the reference prefix, or after
 * the site moves and the derived fallback changes with it - neither of which
 * should orphan a payout that is already at CHIP.
 *
 * It cannot admit another site's instruction: the recorded value is one this
 * site generated when submitting, so a reference belonging to a different site
 * never equals it. It also has to match on a payout that exists, so there is
 * nothing to confirm when the number names no row.
 *
 * @param int    $payout_id Payout ID parsed out of the reference.
 * @param string $reference Reference the delivery carries.
 * @return bool
 */
function chip_affiliatewp_payout_reference_matches( $payout_id, $reference ) {
	$payout_id = absint( $payout_id );

	if ( ! $payout_id ) {
		return false;
	}

	$payout = affwp_get_payout( $payout_id );

	if ( ! $payout || 'chip' !== $payout->payout_method ) {
		return false;
	}

	$data = chip_affiliatewp_payout_data( $payout );

	$recorded = (string) chip_affiliatewp_array_value( $data, 'reference', '' );

	return '' !== $recorded && $recorded === (string) $reference;
}

/**
 * Whether a delivery matches a payout by its recorded reference or instruction id.
 *
 * @param int    $payout_id     Payout ID parsed from the reference.
 * @param string $reference     Reference the delivery carries.
 * @param int    $instruction_id Instruction ID the delivery carries.
 * @return bool
 */
function chip_affiliatewp_payout_matches_delivery( $payout_id, $reference, $instruction_id = 0 ) {
	if ( chip_affiliatewp_payout_reference_matches( $payout_id, $reference ) ) {
		return true;
	}

	$payout_id      = absint( $payout_id );
	$instruction_id = absint( $instruction_id );

	if ( ! $payout_id || ! $instruction_id ) {
		return false;
	}

	$payout = affwp_get_payout( $payout_id );

	if ( ! $payout || 'chip' !== $payout->payout_method ) {
		return false;
	}

	$data     = chip_affiliatewp_payout_data( $payout );
	$recorded = absint( chip_affiliatewp_array_value( $data, 'instruction_id', 0 ) );

	if ( ! $recorded ) {
		$recorded = absint( $payout->service_id ?? 0 );
	}

	return $recorded && $recorded === $instruction_id;
}

/**
 * Whether a reference is the one a single-referral submission stored before
 * sending it to CHIP.
 *
 * @param int    $referral_id Referral ID.
 * @param string $reference   Reference from the delivery.
 * @return bool
 */
function chip_affiliatewp_referral_reference_matches( $referral_id, $reference ) {
	$referral_id = absint( $referral_id );

	if ( ! $referral_id ) {
		return false;
	}

	$recorded = (string) affwp_get_referral_meta( $referral_id, 'chip_pending_reference', true );

	return '' !== $recorded && hash_equals( $recorded, (string) $reference );
}

/**
 * Finds a CHIP payout by its stored send instruction ID.
 *
 * Instruction ids are unique per CHIP account, not globally, so two payouts can
 * hold the same id - one per mode. The mode the delivery verified against picks
 * between them; a row with no recorded mode (one written before modes were
 * stored) is the only statement available for it and is taken as a fallback.
 *
 * Returning the first id-matched row regardless would leave the delivery unable
 * to reach its own payout: the caller would find a payout of the other account,
 * recognise it as such, and stop - never looking the right one up.
 *
 * @param int    $instruction_id CHIP Send instruction ID.
 * @param string $mode           Optional. Mode the delivery verified against.
 * @return int Payout ID, or 0 when not found.
 */
function chip_affiliatewp_find_payout_by_instruction_id( $instruction_id, $mode = '' ) {
	$payouts = affiliate_wp()->affiliates->payouts->get_payouts(
		array(
			'payout_method' => 'chip',
			'status'        => array( 'processing', 'paid', 'failed' ),
			'service_id'    => $instruction_id,
		)
	);

	if ( empty( $payouts ) ) {
		return 0;
	}

	$payouts  = is_array( $payouts ) ? $payouts : array( $payouts );
	$fallback = 0;

	foreach ( $payouts as $candidate ) {
		$candidate_id = is_object( $candidate ) ? absint( $candidate->payout_id ?? 0 ) : absint( $candidate );

		if ( ! $candidate_id ) {
			continue;
		}

		$candidate_mode = (string) chip_affiliatewp_array_value( chip_affiliatewp_payout_data( $candidate ), 'mode', '' );

		if ( '' !== $mode && $candidate_mode === $mode ) {
			return $candidate_id;
		}

		if ( ! $fallback && '' === $candidate_mode ) {
			$fallback = $candidate_id;
		}
	}

	return $fallback;
}

/**
 * Registers the inbound webhook REST route.
 *
 * The route path carries a per-site secret suffix: each WordPress install
 * therefore has a different webhook URL, and requests to the bare path are
 * answered 404 so the endpoint cannot be discovered by scanning.
 *
 * @return void
 */
function chip_affiliatewp_register_rest_route() {
	register_rest_route(
		'chip-affiliatewp/v1',
		'/webhook',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'chip_affiliatewp_handle_webhook_not_found',
			'permission_callback' => '__return_true',
		)
	);

	register_rest_route(
		'chip-affiliatewp/v1',
		'/webhook/(?P<secret>[A-Za-z0-9]+)',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'chip_affiliatewp_handle_webhook_request',
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * Verifies the per-site secret in the route before handling a webhook.
 *
 * The route is registered with a placeholder so the WordPress REST index does
 * not disclose the actual secret suffix to anonymous callers.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function chip_affiliatewp_handle_webhook_request( $request ) {
	$url_params = $request->get_url_params();
	$secret     = isset( $url_params['secret'] ) ? (string) $url_params['secret'] : '';

	if ( '' === $secret || ! hash_equals( chip_affiliatewp_webhook_secret(), $secret ) ) {
		return chip_affiliatewp_handle_webhook_not_found();
	}

	return chip_affiliatewp_handle_webhook( $request );
}

/**
 * Answers requests to the undecorated webhook path with a 404.
 *
 * @return WP_Error
 */
function chip_affiliatewp_handle_webhook_not_found() {
	return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'chip-for-affiliatewp' ), array( 'status' => 404 ) );
}
add_action( 'rest_api_init', 'chip_affiliatewp_register_rest_route' );
