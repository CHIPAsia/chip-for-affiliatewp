<?php
/**
 * Shared helpers used across plugin modules.
 *
 * @package CHIPforAffiliateWP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Cannot access directly.

/**
 * Reads a value from an array without notices.
 *
 * @param array      $data    Source array.
 * @param string|int $key     Key to read.
 * @param mixed      $default Default value.
 * @return mixed
 */
function chip_affiliatewp_array_value( $data, $key, $default = '' ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- '$default' is the clearest name for a fallback value.
	return isset( $data[ $key ] ) ? $data[ $key ] : $default;
}

/**
 * Formats an amount for display with its currency code.
 *
 * Falls back to a plain number-plus-code string when AffiliateWP's currency
 * helper is unavailable, so the balance card never renders an empty value.
 *
 * @param float  $amount   Amount to format.
 * @param string $currency Currency code.
 * @return string
 */
function chip_affiliatewp_format_money( $amount, $currency = 'MYR' ) {
	$currency  = strtoupper( (string) $currency );
	$formatted = number_format( (float) $amount, 2, '.', ',' );

	if ( function_exists( 'affwp_currency_filter' ) ) {
		return html_entity_decode( affwp_currency_filter( $formatted, $currency ), ENT_QUOTES, 'UTF-8' );
	}

	return $currency . ' ' . $formatted;
}

/**
 * Extracts the HTTP status carried by a WP_Error from the API client.
 *
 * Returns null when the error did not come from an HTTP response (a transport
 * failure, or a locally raised error), so callers can tell "the API answered
 * with 4xx/5xx" apart from "we never reached the API".
 *
 * @param mixed $error WP_Error instance.
 * @return int|null
 */
function chip_affiliatewp_error_http_status( $error ) {
	if ( ! is_wp_error( $error ) || ! method_exists( $error, 'get_error_data' ) ) {
		return null;
	}

	$data = $error->get_error_data();

	if ( is_array( $data ) && isset( $data['status'] ) && is_numeric( $data['status'] ) ) {
		return (int) $data['status'];
	}

	if ( is_numeric( $data ) ) {
		return (int) $data;
	}

	return null;
}

/**
 * Returns the store's configured currency code, upper-cased.
 *
 * Reads AffiliateWP's setting rather than assuming, because the plugin has to
 * refuse payouts when it is not MYR.
 *
 * @return string
 */
function chip_affiliatewp_currency() {
	$currency = function_exists( 'affwp_get_currency' ) ? affwp_get_currency() : '';

	if ( '' === $currency ) {
		$currency = (string) affiliate_wp()->settings->get( 'currency', '' );
	}

	return strtoupper( (string) $currency );
}

/**
 * Parses a stored UTC timestamp into a Unix epoch.
 *
 * Timestamps are written with gmdate(), so they are UTC. strtotime() would
 * interpret them in the site's local timezone, which skews every comparison
 * that reads them back — on a UTC+8 site the ten-minute requery cooldown looked
 * like it had already elapsed, so the cooldown never applied at all. Anchor the
 * parse to UTC instead.
 *
 * @param mixed $value Stored timestamp (Y-m-d H:i:s).
 * @return int Epoch seconds, or 0 when unparseable.
 */
function chip_affiliatewp_parse_utc( $value ) {
	$value = trim( (string) $value );

	if ( '' === $value ) {
		return 0;
	}

	$date = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );

	if ( false === $date ) {
		// Fall back to a UTC-anchored strtotime for any other stored shape.
		$epoch = strtotime( $value . ' UTC' );

		return false === $epoch ? 0 : $epoch;
	}

	return $date->getTimestamp();
}

/**
 * Multibyte-safe substring.
 *
 * @param string $text  Input text.
 * @param int    $limit Maximum length.
 * @return string
 */
function chip_affiliatewp_substr( $text, $limit ) {
	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $text, 0, $limit );
	}

	return substr( $text, 0, $limit );
}

/**
 * Validates a receipt URL before it is stored or linked to.
 *
 * The URL arrives in a signed webhook, so a forged payload is already rejected
 * upstream — but the value ends up in an href, and a signature key is a single
 * point of failure. Accept only an absolute http(s) URL on a chip-in.asia host
 * and drop anything else, so a compromised or misconfigured sender cannot turn
 * the payout drawer into a javascript: link.
 *
 * @param mixed $url Candidate URL.
 * @return string Sanitized URL, or an empty string when it is not acceptable.
 */
function chip_affiliatewp_safe_receipt_url( $url ) {
	$url = trim( (string) $url );

	if ( '' === $url ) {
		return '';
	}

	$url = esc_url_raw( $url );

	if ( '' === $url ) {
		return '';
	}

	$host = wp_parse_url( $url, PHP_URL_HOST );

	if ( ! is_string( $host ) || '' === $host ) {
		return '';
	}

	$host = strtolower( $host );

	// CHIP serves receipts from its own domains (apex or any subdomain).
	$is_chip_host = ( 'chip-in.asia' === $host ) || ( '.chip-in.asia' === substr( $host, -13 ) );

	if ( ! $is_chip_host ) {
		return '';
	}

	$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

	/*
	 * https only: the receipt link is rendered in the admin and emailed, and an
	 * http URL would be a downgrade on a connection the rest of the plugin
	 * (and CHIP) serves over https.
	 */
	if ( 'https' !== $scheme ) {
		return '';
	}

	return $url;
}

/**
 * Trims CHIP's own note about an instruction to something displayable.
 *
 * The field is free text up to 64 KiB, and the note is stored on the payout,
 * rendered in the admin review list, and quoted in the merchant email. Control
 * characters are removed too: it is shown inline and mailed as plain text, and a
 * stray control character would corrupt both.
 *
 * @param string $note Raw note from CHIP.
 * @return string
 */
function chip_affiliatewp_sanitize_note( $note ) {
	$note = (string) $note;

	// Anything that would break a single-line display or a plain-text email.
	$note = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $note );

	// Tabs and newlines become spaces: the note is shown inline.
	$note = (string) preg_replace( '/\s+/', ' ', $note );
	$note = trim( $note );

	/**
	 * Filters how long a CHIP note may be before it is trimmed.
	 *
	 * @param int $limit Maximum characters.
	 */
	$limit = (int) apply_filters( 'chip_affiliatewp_note_limit', 500 );

	if ( $limit > 0 ) {
		$note = chip_affiliatewp_substr( $note, $limit );
	}

	return trim( $note );
}

/**
 * Sanitizes a description for the CHIP Send API.
 *
 * CHIP Send rejects any character outside a fixed allow-list:
 *
 *     alphanumeric, period, space, underscore, hyphen, forward slash,
 *     at symbol, parentheses
 *
 * Referral and payout descriptions routinely contain characters outside that
 * set (notably "#", as in "Commission for referral #42"), which makes the API
 * answer 422 and the payout fail. Normalize to the allowed set before sending,
 * then trim to the API's length budget.
 *
 * @param string $text     Raw description.
 * @param int    $limit    Maximum length after sanitizing.
 * @param string $fallback Used when nothing survives sanitizing, so the
 *                         description still says which payout it belongs to.
 * @return string Safe description, never empty.
 */
function chip_affiliatewp_sanitize_description( $text, $limit = 140, $fallback = '' ) {
	$text = (string) $text;

	// Map common typography to its ASCII equivalent first so meaning survives.
	$text = str_replace(
		array( '’', '‘', '“', '”', '–', '—', '…' ),
		array( "'", "'", '"', '"', '-', '-', '...' ),
		$text
	);

	// "#" reads as "number" in these descriptions; CHIP rejects the character.
	$text = str_replace( '#', 'No.', $text );

	// Drop anything outside the CHIP allow-list.
	$text = preg_replace( '/[^A-Za-z0-9 ._\-\/@()]/', ' ', $text );

	// Collapse the whitespace the replacement above can introduce.
	$text = trim( preg_replace( '/\s+/', ' ', $text ) );

	if ( '' === $text ) {
		/*
		 * Nothing survived: the store wrote it in a script the allow-list
		 * cannot carry, or in punctuation alone. Fall back to something that
		 * still identifies the payout, because a description of "Affiliate
		 * commission payout" answers nothing when it is the first thing the
		 * merchant sees at CHIP.
		 */
		$fallback = trim( preg_replace( '/\s+/', ' ', (string) $fallback ) );
		$fallback = trim( (string) preg_replace( '/[^A-Za-z0-9 ._\-@()\/]/', ' ', $fallback ) );

		$text = '' !== $fallback ? $fallback : 'Affiliate commission payout';
	}

	return chip_affiliatewp_substr( $text, $limit );
}
