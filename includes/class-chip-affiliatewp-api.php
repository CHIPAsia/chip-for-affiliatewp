<?php
/**
 * CHIP Send API client: signed requests and credentials.
 *
 * @package CHIPforAffiliateWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Cannot access directly.

/**
 * Returns the CHIP Send API base URL for a mode.
 *
 * @param string|null $mode 'test', 'live', or null for the current mode.
 * @return string Base URL without trailing slash.
 */
function chip_affiliatewp_api_base_url( $mode = null ) {
	$test_mode = null === $mode
		? (bool) affiliate_wp()->settings->get( 'chip_test_mode' )
		: ( 'test' === $mode );

	if ( $test_mode ) {
		return 'https://staging-api.chip-in.asia/api';
	}

	return 'https://api.chip-in.asia/api';
}

/**
 * Returns the settings key matching a mode.
 *
 * @param string      $suffix Settings key suffix, e.g. "api_key".
 * @param string|null $mode   'test' or 'live'; null uses the current mode.
 * @return string Settings key such as "chip_test_api_key".
 */
function chip_affiliatewp_setting_key( $suffix, $mode = null ) {
	if ( null === $mode ) {
		$mode = affiliate_wp()->settings->get( 'chip_test_mode' ) ? 'test' : 'live';
	}

	return 'chip_' . $mode . '_' . $suffix;
}

/**
 * Returns the configured API credentials for a mode.
 *
 * @param string|null $mode 'test' or 'live'; null uses the current mode.
 * @return array { api_key: string, secret_key: string }
 */
function chip_affiliatewp_credentials( $mode = null ) {
	return array(
		'api_key'    => (string) affiliate_wp()->settings->get( chip_affiliatewp_setting_key( 'api_key', $mode ) ),
		'secret_key' => (string) affiliate_wp()->settings->get( chip_affiliatewp_setting_key( 'secret_key', $mode ) ),
	);
}

/**
 * Whether valid-looking CHIP Send credentials are configured.
 *
 * @return bool
 */
function chip_affiliatewp_has_credentials() {
	$credentials = chip_affiliatewp_credentials();

	return '' !== $credentials['api_key'] && '' !== $credentials['secret_key'];
}

/**
 * Extracts a human-readable error detail from a CHIP API error response.
 *
 * CHIP Send reports validation failures in several shapes, so walk them in
 * order of usefulness and fall back to the raw body when nothing matches.
 *
 * @param mixed  $data Decoded response body.
 * @param string $raw  Raw response body.
 * @return string Error detail, or an empty string when none is available.
 */
function chip_affiliatewp_api_error_detail( $data, $raw = '' ) {
	if ( is_array( $data ) ) {
		foreach ( array( 'message', 'error', 'error_message' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				return $data[ $key ];
			}
		}

		// `errors` may be a string, a list, or a key => message map.
		if ( ! empty( $data['errors'] ) ) {
			$errors = $data['errors'];

			if ( is_string( $errors ) ) {
				return $errors;
			}

			if ( is_array( $errors ) ) {
				$flat = array();

				array_walk_recursive(
					$errors,
					static function ( $value, $key ) use ( &$flat ) {
						if ( is_string( $value ) && '' !== $value ) {
							$flat[] = is_string( $key ) ? $key . ': ' . $value : $value;
						}
					}
				);

				if ( ! empty( $flat ) ) {
					return implode( '; ', array_slice( $flat, 0, 3 ) );
				}
			}
		}
	}

	// Last resort: surface the raw body so support can see what CHIP said.
	if ( is_string( $raw ) && '' !== trim( $raw ) ) {
		return wp_strip_all_tags( substr( trim( $raw ), 0, 300 ) );
	}

	return '';
}

/**
 * Builds a single-use nonce for checksum version 2.
 *
 * CHIP accepts 16-64 characters from A-Z a-z 0-9 _ - and rejects a nonce that
 * was already used with the same API key inside the epoch window
 * ("400 Checksum already used"), so every request needs its own value.
 *
 * @return string 32 hex characters.
 */
function chip_affiliatewp_nonce() {
	try {
		return bin2hex( random_bytes( 16 ) );
	} catch ( Exception $e ) {
		// random_bytes() only throws when no CSPRNG exists; uniqid() is weaker
		// but still unique per request, which is the property CHIP checks.
		return str_replace( '.', '', uniqid( '', true ) );
	}
}

/**
 * Returns the path and query exactly as they travel on the wire.
 *
 * Checksum version 2 signs everything after the host, so this must be derived
 * from the final URL (after query arguments were appended) rather than from
 * the arguments the caller passed.
 *
 * @param string $url Full request URL.
 * @return string Path plus query string, e.g. "/api/send/send_instructions?limit=10".
 */
function chip_affiliatewp_signing_path( $url ) {
	$parts = wp_parse_url( (string) $url );
	$path  = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
	$query = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';

	return $path . $query;
}

/**
 * Returns the checksum version to sign a request with.
 *
 * Version 2 (method, path, body digest, epoch, nonce, API key) is the current
 * scheme; version 1 is legacy. The filter exists so a site that has to stay on
 * v1 for a pinned CHIP deployment can flip back without shipping new code.
 *
 * @param string $path API path, for diagnostics.
 * @return int 1 or 2.
 */
function chip_affiliatewp_checksum_version( $path = '' ) {
	$version = (int) apply_filters( 'chip_affiliatewp_checksum_version', 2, $path );

	return 1 === $version ? 1 : 2;
}

/**
 * Checksum version 1: HMAC-SHA512 over "<epoch><api_key>".
 *
 * Legacy only - it does not sign the request, so a captured checksum can be
 * replayed on a different call inside the epoch window.
 *
 * @param string $epoch    Unix timestamp.
 * @param string $api_key  API key.
 * @param string $secret   API secret.
 * @return string Hex digest.
 */
function chip_affiliatewp_checksum_v1( $epoch, $api_key, $secret ) {
	return hash_hmac( 'sha512', (string) $epoch . (string) $api_key, (string) $secret );
}

/**
 * Builds the version 2 signing string.
 *
 * Seven lines joined with "\n" and no trailing newline:
 * v2, method, path+query, SHA256(body), epoch, nonce, API key.
 *
 * @param string $method         HTTP method.
 * @param string $path_and_query Everything after the host.
 * @param string $body_bytes     Exact bytes sent as the body ('' when none).
 * @param string $epoch          Unix timestamp.
 * @param string $nonce          Single-use nonce.
 * @param string $api_key        API key.
 * @return string Signing string.
 */
function chip_affiliatewp_signing_string_v2( $method, $path_and_query, $body_bytes, $epoch, $nonce, $api_key ) {
	return implode(
		"\n",
		array(
			'v2',
			strtoupper( (string) $method ),
			(string) $path_and_query,
			hash( 'sha256', (string) $body_bytes ),
			(string) $epoch,
			(string) $nonce,
			(string) $api_key,
		)
	);
}

/**
 * Checksum version 2: HMAC-SHA512 over the seven-line signing string.
 *
 * @param string $method         HTTP method.
 * @param string $path_and_query Everything after the host.
 * @param string $body_bytes     Exact bytes sent as the body ('' when none).
 * @param string $epoch          Unix timestamp.
 * @param string $nonce          Single-use nonce.
 * @param string $api_key        API key.
 * @param string $secret         API secret.
 * @return string Hex digest.
 */
function chip_affiliatewp_checksum_v2( $method, $path_and_query, $body_bytes, $epoch, $nonce, $api_key, $secret ) {
	return hash_hmac(
		'sha512',
		chip_affiliatewp_signing_string_v2( $method, $path_and_query, $body_bytes, $epoch, $nonce, $api_key ),
		(string) $secret
	);
}

/**
 * Reads the rate-limit signals off a CHIP Send response.
 *
 * CHIP sends Retry-After and X-RateLimit-* on a 429 only, plus
 * `data.retry_after` in the body. Everything is optional: an older deployment
 * that omits the headers must not turn a 429 into a crash.
 *
 * @param array $response Raw wp_remote_* response.
 * @param mixed $data     Decoded body, when it was JSON.
 * @return array{retry_after: int|null, limit: int|null, remaining: int|null, reset: int|null}
 */
function chip_affiliatewp_rate_limit_info( $response, $data = null ) {
	$retry_after = null;
	$limit       = null;
	$remaining   = null;
	$reset       = null;

	$header = wp_remote_retrieve_header( $response, 'retry-after' );
	if ( is_numeric( $header ) ) {
		$retry_after = max( 0, (int) $header );
	}

	if ( null === $retry_after && is_array( $data ) && isset( $data['data']['retry_after'] ) && is_numeric( $data['data']['retry_after'] ) ) {
		$retry_after = max( 0, (int) $data['data']['retry_after'] );
	}

	foreach ( array(
		'x-ratelimit-limit'     => 'limit',
		'x-ratelimit-remaining' => 'remaining',
		'x-ratelimit-reset'     => 'reset',
	) as $header_name => $target ) {
		$value = wp_remote_retrieve_header( $response, $header_name );
		if ( is_numeric( $value ) ) {
			${$target} = (int) $value;
		}
	}

	return array(
		'retry_after' => $retry_after,
		'limit'       => $limit,
		'remaining'   => $remaining,
		'reset'       => $reset,
	);
}

/**
 * Returns the transient key that remembers a rate-limit window.
 *
 * @param string $method HTTP method.
 * @param string $path   API path.
 * @return string
 */
function chip_affiliatewp_rate_limit_transient_key( $method, $path ) {
	return 'chip_affiliatewp_ratelimit_' . md5( strtoupper( (string) $method ) . '|' . (string) $path );
}

/**
 * Sends a signed request to the CHIP Send API.
 *
 * Every request is signed with checksum version 2: HMAC-SHA512 of
 * "v2, method, path+query, SHA256(body), epoch, nonce, api key". The body is
 * serialised once and both hashed and sent, so the bytes that were signed are
 * the bytes CHIP receives - re-encoding after signing would break the digest.
 *
 * @param string      $method HTTP method, "GET" or "POST".
 * @param string      $path   API path beginning with a slash, e.g. "/send/send_instructions".
 * @param array       $body   Optional JSON payload for POST requests.
 * @param array       $query  Optional query parameters.
 * @param string|null $mode   'test' or 'live'; null uses the current mode.
 * @return array|WP_Error Decoded JSON response, or WP_Error on failure.
 */
function chip_affiliatewp_request( $method, $path, $body = array(), $query = array(), $mode = null ) {
	$credentials = chip_affiliatewp_credentials( $mode );

	if ( '' === $credentials['api_key'] || '' === $credentials['secret_key'] ) {
		return new WP_Error( 'chip_missing_credentials', __( 'CHIP Send API credentials are not configured.', 'chip-for-affiliatewp' ) );
	}

	/*
	 * A 429 from an earlier call means this API key is over its window. CHIP
	 * sends Retry-After with the answer; honouring it here means the plugin
	 * stops calling until the window clears instead of collecting more 429s
	 * (which the payout retry sweep would otherwise do one by one).
	 */
	$limit_key = chip_affiliatewp_rate_limit_transient_key( $method, $path );
	$wait      = get_transient( $limit_key );

	if ( is_numeric( $wait ) && (int) $wait > 0 ) {
		return new WP_Error(
			'chip_rate_limited',
			sprintf(
				/* translators: %d: seconds to wait before the next attempt. */
				__( 'CHIP Send is rate limiting this API key. Retry in %d seconds.', 'chip-for-affiliatewp' ),
				(int) $wait
			),
			array(
				'status'      => 429,
				'retry_after' => (int) $wait,
			)
		);
	}

	$url = chip_affiliatewp_api_base_url( $mode ) . $path;

	if ( ! empty( $query ) ) {
		$url = add_query_arg( $query, $url );
	}

	// Serialise once: the digest and the transmitted body must be identical bytes.
	$body_bytes = empty( $body ) ? '' : (string) wp_json_encode( $body );

	$epoch = (string) time();
	$nonce = chip_affiliatewp_nonce();

	$headers = array(
		'Authorization' => 'Bearer ' . $credentials['api_key'],
		'epoch'         => $epoch,
		'Content-Type'  => 'application/json',
	);

	if ( 2 === chip_affiliatewp_checksum_version( $path ) ) {
		$headers['checksum-version'] = '2';
		$headers['nonce']            = $nonce;
		$headers['checksum']         = chip_affiliatewp_checksum_v2(
			$method,
			chip_affiliatewp_signing_path( $url ),
			$body_bytes,
			$epoch,
			$nonce,
			$credentials['api_key'],
			$credentials['secret_key']
		);
	} else {
		$headers['checksum'] = chip_affiliatewp_checksum_v1( $epoch, $credentials['api_key'], $credentials['secret_key'] );
	}

	$args = array(
		'method'  => $method,
		'timeout' => 30,
		'headers' => $headers,
	);

	if ( '' !== $body_bytes ) {
		$args['body'] = $body_bytes;
	}

	$response = wp_remote_request( $url, $args );

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$raw  = wp_remote_retrieve_body( $response );
	$data = json_decode( $raw, true );

	if ( 429 === $code ) {
		$limits = chip_affiliatewp_rate_limit_info( $response, $data );

		if ( null !== $limits['retry_after'] ) {
			set_transient( $limit_key, (int) $limits['retry_after'], (int) $limits['retry_after'] );
		}

		return new WP_Error(
			'chip_rate_limited',
			sprintf(
				/* translators: %d: seconds to wait before the next attempt. */
				__( 'CHIP Send is rate limiting this API key. Retry in %d seconds.', 'chip-for-affiliatewp' ),
				(int) ( null === $limits['retry_after'] ? 300 : $limits['retry_after'] )
			),
			array(
				'status'      => 429,
				'retry_after' => $limits['retry_after'],
				'rate_limit'  => $limits,
				'body'        => $data,
			)
		);
	}

	if ( $code < 200 || $code >= 300 ) {
		$detail = chip_affiliatewp_api_error_detail( $data, $raw );

		return new WP_Error(
			'chip_api_error',
			sprintf(
				/* translators: 1: HTTP status code, 2: API error detail */
				__( 'CHIP Send API error (HTTP %1$s): %2$s', 'chip-for-affiliatewp' ),
				$code,
				'' !== $detail ? $detail : __( 'request failed', 'chip-for-affiliatewp' )
			),
			array(
				'status' => $code,
				'body'   => $data,
			)
		);
	}

	if ( ! is_array( $data ) ) {
		return new WP_Error( 'chip_api_invalid_response', __( 'CHIP Send API returned an unexpected response.', 'chip-for-affiliatewp' ) );
	}

	return $data;
}

/**
 * Lists CHIP Send instructions filtered by reference.
 *
 * Returns the first matching instruction, or null when none exists. Used to
 * recover an instruction that was already created when a submission retry
 * hits a duplicate-reference rejection.
 *
 * @param string      $reference Reference value.
 * @param string|null $mode      Optional. Mode to search in. Defaults to the
 *                               current mode.
 * @return array|null
 */
function chip_affiliatewp_list_instruction_by_reference( $reference, $mode = null ) {
	$response = chip_affiliatewp_request(
		'GET',
		'/send/send_instructions',
		array(),
		array(
			'page'      => 1,
			'limit'     => 25,
			'reference' => $reference,
		),
		$mode
	);

	if ( is_wp_error( $response ) || empty( $response['results'] ) || ! is_array( $response['results'] ) ) {
		return null;
	}

	foreach ( $response['results'] as $instruction ) {
		if ( isset( $instruction['reference'] ) && $reference === (string) $instruction['reference'] ) {
			return $instruction;
		}
	}

	return null;
}

/**
 * Formats a payout amount for the CHIP Send API.
 *
 * @param string|int|float $amount Amount.
 * @return string Amount with up to two decimal places, e.g. "100.00".
 */
function chip_affiliatewp_format_amount( $amount ) {
	return sprintf( '%0.2f', (float) $amount );
}
