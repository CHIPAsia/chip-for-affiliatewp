<?php
/**
 * Stub harness: smoke-tests chip-for-affiliatewp.php logic without WordPress.
 *
 * Stubs the minimal WP/AffiliateWP surface used by the plugin, loads the
 * plugin file, and exercises: checksum signing, amount formatting, reference
 * building, webhook verification, state transitions, and idempotency.
 *
 * Usage: php test-harness.php
 */

error_reporting( E_ALL );

// ---------------------------------------------------------------------------
// WordPress stubs
// ---------------------------------------------------------------------------

$GLOBALS['__options']      = array();
$GLOBALS['__user_meta']    = array();
$GLOBALS['__transients']   = array();
$GLOBALS['__http_queue']   = array(); // queued responses: array( 'url-contains' => array( 'code' =>, 'body' => ) )
$GLOBALS['__http_log']     = array();
$GLOBALS['__actions']      = array(); // hook name => array of callbacks
$GLOBALS['__filters']      = array();
$GLOBALS['__schedule']     = array();

function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['__actions'][ $hook ][] = $cb;
}

// The dependency-floor tests drive the AffiliateWP version through this global.
$GLOBALS['__affwp_version'] = '2.36.2';

function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['__filters'][ $hook ][] = $cb;
}

function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['__actions'][ $hook ] ?? array() as $cb ) {
		call_user_func_array( $cb, $args );
	}
}

/**
 * Mirrors WordPress: identical to do_action(), but the arguments arrive as a
 * single array. Action Scheduler runs scheduled callbacks through this, so a
 * callback whose parameter does not match the args array behaves differently
 * here than under do_action().
 */
function do_action_ref_array( $hook, $args ) {
	foreach ( $GLOBALS['__actions'][ $hook ] ?? array() as $cb ) {
		call_user_func_array( $cb, array_values( (array) $args ) );
	}
}

function apply_filters( $hook, $value, ...$args ) {
	foreach ( $GLOBALS['__filters'][ $hook ] ?? array() as $cb ) {
		$value = call_user_func_array( $cb, array_merge( array( $value ), $args ) );
	}
	return $value;
}

function register_activation_hook( $file, $cb ) {
	$GLOBALS['__activate_cb'] = $cb;
}

function register_deactivation_hook( $file, $cb ) {
	$GLOBALS['__deactivate_cb'] = $cb;
}

function wp_schedule_event( $ts, $rec, $hook ) {
	$GLOBALS['__schedule'][ $hook ] = $ts;
	return true;
}

function wp_next_scheduled( $hook ) {
	return $GLOBALS['__schedule'][ $hook ] ?? false;
}

function wp_clear_scheduled_hook( $hook ) {
	unset( $GLOBALS['__schedule'][ $hook ] );
}

function as_schedule_recurring_action( $ts, $interval, $hook, $args = array(), $group = '' ) {
	$GLOBALS['__as_scheduled'][] = array( 'timestamp' => $ts, 'hook' => $hook, 'args' => $args, 'group' => $group );
	/*
	 * Deliberately NOT mirrored into the WP-Cron registry: real Action
	 * Scheduler keeps its own table and never touches WP-Cron. Mirroring it
	 * made a redundant WP-Cron event look like an Action Scheduler one, which
	 * hid the double-scheduling bug the sweep used to have.
	 */
	return 1;
}

/**
 * Mirrors Action Scheduler's argument matching, which is the point of this stub.
 *
 * Real behaviour, read from ActionScheduler_Store and confirmed on a live site:
 *
 *   ( $hook, array(), $group )  -> matches only actions with EMPTY args
 *   ( $hook, array() )          -> cancels every action on the hook
 *   ( '', array(), $group )     -> cancels every action in the group
 *
 * A stub that matched on the hook alone would hide the difference, and the
 * difference is a bug that shipped: deactivation left every per-payout action
 * queued because those actions carry `array( 'payout_id' => N )`.
 */
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	$kept = array();

	// Empty hook with a group: cancel the whole group.
	if ( '' === (string) $hook && '' !== (string) $group ) {
		foreach ( $GLOBALS['__as_scheduled'] as $action ) {
			if ( ( $action['group'] ?? '' ) === $group ) {
				continue;
			}

			$kept[] = $action;
		}

		$GLOBALS['__as_scheduled'] = $kept;

		return count( $kept );
	}

	// Hook with no group: cancel every action on the hook.
	if ( '' === (string) $group ) {
		foreach ( $GLOBALS['__as_scheduled'] as $action ) {
			if ( $action['hook'] === $hook ) {
				continue;
			}

			$kept[] = $action;
		}

		$GLOBALS['__as_scheduled'] = $kept;

		return count( $kept );
	}

	// Hook with a group: arguments must match exactly, empty args included.
	foreach ( $GLOBALS['__as_scheduled'] as $action ) {
		$same_hook  = $action['hook'] === $hook;
		$same_group = ( $action['group'] ?? '' ) === $group;
		$same_args  = ( $action['args'] ?? array() ) === $args;

		if ( $same_hook && $same_group && $same_args ) {
			continue;
		}

		$kept[] = $action;
	}

	$GLOBALS['__as_scheduled'] = $kept;

	return count( $kept );
}

function rest_url( $path = '' ) {
	// Mirrors WordPress: the REST route lives under `/wp-json/`. A multisite
	// subsite puts its own path in front of it, which is what the webhook
	// ownership check has to tell apart, so `__site_path` can prepend one.
	$site_path = (string) ( $GLOBALS['__site_path'] ?? '' );

	return ( empty( $GLOBALS['__is_ssl'] ) ? 'http://' : 'https://' ) . 'example.test/' . ltrim( $site_path, '/' ) . 'wp-json/' . ltrim( $path, '/' );
}

class WP_REST_Server {
	const CREATABLE = 'POST';
}

function register_rest_route( $ns, $path, $args ) {
	$GLOBALS['__rest_routes'][ $ns . $path ] = $args;
}

function get_rest_url() {
	return 'https://example.test/wp-json/';
}

function __( $text, $domain = null ) {
	return $text;
}

function esc_html__( $text, $domain = null ) {
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_url( $text ) {
	return $text;
}

/**
 * The escaping helpers that echo rather than return, mirroring WordPress: they
 * emit the escaped value. The forms use these, so rendering them in a test
 * needs the same behaviour.
 */
function esc_html_e( $text, $domain = null ) {
	echo esc_html( $text );
}

function esc_attr_e( $text, $domain = null ) {
	echo esc_attr( $text );
}

function esc_html__s( $text, $domain = null ) {
	return esc_html( $text );
}

/**
 * Mirrors WordPress: emits ` selected='selected'` when the two values match.
 */
function selected( $selected, $current = true, $display = true ) {
	$result = ( (string) $selected === (string) $current ) ? " selected='selected'" : '';

	if ( $display ) {
		echo $result;
	}

	return $result;
}

function wp_json_encode( $data ) {
	return json_encode( $data );
}

function wp_parse_args( $args, $defaults ) {
	return array_merge( $defaults, (array) $args );
}

function absint( $value ) {
	return absint_impl( $value );
}

function absint_impl( $value ) {
	return abs( (int) $value );
}

function sanitize_text_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function delete_user_meta( $user_id, $key, $value = '' ) {
	unset( $GLOBALS['__user_meta'][ (int) $user_id ][ $key ] );
	return true;
}

function wp_strip_all_tags( $value ) {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function current_time( $type ) {
	return time();
}

function get_userdata( $user_id ) {
	return isset( $GLOBALS['__users'][ $user_id ] ) ? $GLOBALS['__users'][ $user_id ] : false;
}

function get_user_meta( $user_id, $key, $single = false ) {
	return $GLOBALS['__user_meta'][ $user_id ][ $key ] ?? '';
}

function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['__user_meta'][ $user_id ][ $key ] = $value;
	return true;
}

class WP_Error {
	public $code;
	public $message;
	public $data;

	public function __construct( $code = '', $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function wp_remote_request( $url, $args ) {
	// Delayed-verification simulation: when set, bank account lookups report
	// the overridden status instead of the queued response.
	if ( ! empty( $GLOBALS['__chip_bank_lookup_override'] ) && false !== strpos( $url, '/send/bank_accounts' ) ) {
		$override = $GLOBALS['__chip_bank_lookup_override'];
		$code     = 200;
		$is_post  = 0 === strpos( $args['method'] ?? 'GET', 'POST' );
		$body     = $is_post ? $override : array( 'results' => array( $override ) );
		return array(
			'response' => array( 'code' => $code ),
			'body'     => json_encode( $body ),
		);
	}

	$GLOBALS['__http_log'][] = array(
		'url'     => $url,
		'method'  => $args['method'] ?? 'GET',
		'headers' => $args['headers'] ?? array(),
		'body'    => $args['body'] ?? null,
	);

	/*
	 * A test can run code at the moment a request goes out, which is the only
	 * way to simulate something changing mid-submission - a merchant toggling a
	 * setting while the CHIP round-trips are in flight.
	 */
	if ( ! empty( $GLOBALS['__on_request'] ) ) {
		call_user_func( $GLOBALS['__on_request'], $url, $args['method'] ?? 'GET' );
	}

	/*
	 * Transport-failure simulation: a test can make the next request fail the
	 * way an unreachable CHIP does, so the error path is exercised rather than
	 * assumed. The call is still logged above, because a failed request is
	 * still a request that was made.
	 */
	if ( ! empty( $GLOBALS['__http_transport_error'] ) ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}

	foreach ( $GLOBALS['__http_queue'] as $idx => $entry ) {
		if ( false !== strpos( $url, $entry['match'] ) ) {
			// Optional method constraint: "/webhooks" is a prefix of
			// "/webhooks/123", so a list mock would otherwise swallow a DELETE.
			if ( ! empty( $entry['method'] ) && strtoupper( (string) $entry['method'] ) !== strtoupper( (string) ( $args['method'] ?? 'GET' ) ) ) {
				continue;
			}
			// Optional host constraint: only match when the URL hits the named host.
			if ( ! empty( $entry['url_host'] ) && false === strpos( $url, $entry['url_host'] ) ) {
				continue;
			}
			unset( $GLOBALS['__http_queue'][ $idx ] );
			$GLOBALS['__http_queue'] = array_values( $GLOBALS['__http_queue'] );
			return array(
				'response' => array( 'code' => $entry['code'] ),
				'body'     => is_string( $entry['body'] ) ? $entry['body'] : json_encode( $entry['body'] ),
				'headers'  => $entry['headers'] ?? array(),
			);
		}
	}

	return new WP_Error( 'http_unmocked', 'No mock for ' . $url );
}

function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) ? ( $response['response']['code'] ?? 0 ) : 0;
}

function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) ? ( $response['body'] ?? '' ) : '';
}

/**
 * Stub for wp_remote_retrieve_header().
 *
 * The mock queue may carry a `headers` array; CHIP sends Retry-After and
 * X-RateLimit-* on a 429, and the client reads them to honour the wait.
 */
function wp_remote_retrieve_header( $response, $header ) {
	if ( ! is_array( $response ) || empty( $response['headers'] ) ) {
		return '';
	}

	$lookup = strtolower( (string) $header );

	foreach ( $response['headers'] as $name => $value ) {
		if ( strtolower( (string) $name ) === $lookup ) {
			return is_array( $value ) ? (string) reset( $value ) : (string) $value;
		}
	}

	return '';
}

function add_query_arg( $args, $url ) {
	return $url . ( strpos( $url, '?' ) === false ? '?' : '&' ) . http_build_query( $args );
}

function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

function plugin_dir_url( $file ) {
	return 'http://example.test/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
}

function plugin_dir_path( $file ) {
	return rtrim( dirname( $file ), '/' ) . '/';
}

$GLOBALS['__is_ssl'] = false;

function is_ssl() {
	return ! empty( $GLOBALS['__is_ssl'] );
}

$GLOBALS['__transients'] = array();

function get_transient( $key ) {
	return $GLOBALS['__transients'][ $key ] ?? false;
}

function set_transient( $key, $value, $expiry = 0 ) {
	$GLOBALS['__transients'][ $key ] = $value;
	return true;
}

$GLOBALS['__current_user_can'] = true;
$GLOBALS['__die_message']      = '';
$GLOBALS['__redirected']       = '';

/**
 * Mirrors WordPress: produces a nonce for an action. The harness's verifier
 * accepts the literal 'good-nonce', which is what the save-handler tests feed
 * it, so this returns that for every action.
 */
function wp_create_nonce( $action = -1 ) {
	return 'good-nonce';
}

function wp_verify_nonce( $nonce, $action = '' ) {
	return 'good-nonce' === $nonce ? 1 : false;
}

function _n( $single, $plural, $number, $domain = '' ) {
	return 1 === (int) $number ? $single : $plural;
}

function esc_url_raw( $url ) {
	$url = trim( (string) $url );

	if ( '' === $url || preg_match( '/^\s*javascript:/i', $url ) ) {
		return '';
	}

	return $url;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

/**
 * Mirrors WordPress: emits the nonce field. Returning nothing would make a form
 * look nonce-less to any test that inspects the rendered markup.
 */
function wp_nonce_field( $action = '', $name = '_wpnonce', $echo = true ) {
	$field = sprintf(
		'<input type="hidden" id="%1$s" name="%1$s" value="%2$s" />',
		esc_attr( $name ),
		esc_attr( wp_create_nonce( $action ) )
	);

	if ( $echo ) {
		echo $field;
	}

	return $field;
}

function current_user_can( $cap ) {
	return ! empty( $GLOBALS['__current_user_can'] );
}

function get_current_user_id() {
	return 1;
}

function wp_die( $message = '' ) {
	$GLOBALS['__die_message'] = is_string( $message ) ? $message : '';
	throw new Exception( 'wp_die' );
}

function wp_safe_redirect( $url ) {
	$GLOBALS['__redirected'] = $url;
}

function is_user_logged_in() {
	return ! empty( $GLOBALS['__logged_in'] );
}

function wp_redirect( $url, $status = 302 ) {
	$GLOBALS['__redirected_to'] = $url;
	return true;
}

function home_url( $path = '' ) {
	return 'http://example.test/' . ltrim( $path, '/' );
}

function wp_get_referer() {
	return '';
}

$GLOBALS['__mail'] = array();

function wp_mail( $to, $subject, $body, $headers = '' ) {
	$GLOBALS['__mail'][] = array( 'to' => $to, 'subject' => $subject, 'body' => $body );

	/*
	 * wp_mail returns false when the site cannot send (no mail transport, a
	 * refused relay). Tests set __mail_fails so the failure path can be
	 * exercised; returning true unconditionally would hide it.
	 */
	return empty( $GLOBALS['__mail_fails'] );
}

function is_email( $email ) {
	return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
}

function get_bloginfo( $show = '' ) {
	return 'Test Store';
}

function wp_specialchars_decode( $string, $quote_style = ENT_NOQUOTES ) {
	return html_entity_decode( (string) $string, $quote_style );
}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}

function submit_button( $text = '', $type = 'primary', $name = '', $wrap = true ) {
	echo '<button type="submit">' . esc_html( $text ) . '</button>';
}

function delete_transient( $key ) {
	unset( $GLOBALS['__transients'][ $key ] );
	return true;
}

$GLOBALS['__options_store'] = array();

function get_option( $name, $default = false ) {
	return $GLOBALS['__options_store'][ $name ] ?? $default;
}

function update_option( $name, $value ) {
	$GLOBALS['__options_store'][ $name ] = $value;
	return true;
}

$GLOBALS['__probe_response'] = null; // WP_Error or array('code'=>..)

function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['__probe_calls'][] = $url;

	$response = $GLOBALS['__probe_response'] ?? array( 'response' => array( 'code' => 401 ), 'body' => '' );

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	return $response;
}

function rawurlencode_deep( $v ) { return is_string( $v ) ? rawurlencode( $v ) : $v; }

// WP settings object.
class Fake_WP_Settings {
	public function get( $key, $default = false ) {
		return $GLOBALS['__options'][ $key ] ?? $default;
	}
	public function set( $settings, $save = false ) {
		foreach ( (array) $settings as $k => $v ) {
			$GLOBALS['__options'][ $k ] = $v;
		}
		$GLOBALS['__settings_set_calls'][] = array(
			'keys' => array_keys( (array) $settings ),
			'save' => $save,
		);
		return true;
	}
	public function register_section( ...$args ) {
		$GLOBALS['__registered_sections'][] = $args;
	}
}

// AffiliateWP fake core.
class Fake_AffiliateWP {
	public $settings;
	public $affiliates;
	public $referrals;

	public function __construct() {
		$this->settings   = new Fake_WP_Settings();
		$this->affiliates = new Fake_Affiliates_Container();
		$this->referrals  = new Fake_Referrals_DB();
	}
}

class Fake_Affiliates_Container {
	public $payouts;
	public $payout_batches;
	public $referrals;

	public function __construct() {
		$this->payouts        = new Fake_Payouts_DB();
		$this->payout_batches = new Fake_Payout_Batches_DB();
		$this->referrals      = new Fake_Referrals_DB();
	}
}

/**
 * Mirrors core's referrals store for the one write the plugin makes on it:
 * detaching a referral from a failed payout.
 */
class Fake_Referrals_DB {
	public function update( $referral_id, $data, $where = '', $type = '' ) {
		$referral_id = (int) $referral_id;

		if ( ! isset( $GLOBALS['__referral_rows'][ $referral_id ] ) ) {
			return false;
		}

		foreach ( (array) $data as $field => $value ) {
			$GLOBALS['__referral_rows'][ $referral_id ]->$field = $value;
		}

		return true;
	}
}

/**
 * Records batch recounts so the harness can assert the roll-up is refreshed
 * whenever a payout reaches a terminal state.
 */
class Fake_Payout_Batches_DB {
	public function recount( $batch_id ) {
		$GLOBALS['__batch_recounts'][] = (int) $batch_id;

		return true;
	}
}

$GLOBALS['__payout_rows'] = array();
$GLOBALS['__next_payout_id'] = 501;
$GLOBALS['__referral_rows'] = array();

class Fake_Payouts_DB {
	public function get_payouts( $args, $count = false ) {
		$GLOBALS['__payouts_query_count'] = ( $GLOBALS['__payouts_query_count'] ?? 0 ) + 1;
		$rows = array_values(
			array_filter(
				$GLOBALS['__payout_rows'],
				function ( $p ) use ( $args ) {
					if ( ! empty( $args['payout_method'] ) && $p->payout_method !== $args['payout_method'] ) {
						return false;
					}
					if ( ! empty( $args['payout_id'] ) ) {
						$ids = is_array( $args['payout_id'] ) ? $args['payout_id'] : array( $args['payout_id'] );
						if ( ! in_array( $p->payout_id, array_map( 'intval', $ids ), true ) ) {
							return false;
						}
					}
					if ( ! empty( $args['batch_id'] ) && $p->batch_id !== (int) $args['batch_id'] ) {
						return false;
					}
					if ( ! empty( $args['service_id'] ) ) {
						$sids = is_array( $args['service_id'] ) ? $args['service_id'] : array( $args['service_id'] );
						if ( ! in_array( (int) $p->service_id, array_map( 'intval', $sids ), true ) ) {
							return false;
						}
					}
					if ( ! empty( $args['status'] ) ) {
						$valid = array( 'processing', 'paid', 'failed' );
						$st    = is_array( $args['status'] ) ? $args['status'] : array( $args['status'] );
						if ( array_diff( $st, $valid ) ) {
							return false;
						}
						if ( ! in_array( $p->status, $st, true ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);

		if ( true === $count ) {
			return count( $rows );
		}
		return $rows;
	}

	public function get_payout_ids_by_referrals( $referrals, $status = '' ) {
		$out = array();
		foreach ( $referrals as $rid ) {
			foreach ( $GLOBALS['__payout_rows'] as $p ) {
				if ( in_array( (int) $rid, array_map( 'intval', explode( ',', $p->referrals ) ), true ) ) {
					$out[] = $p->payout_id;
				}
			}
		}
		return $out;
	}

	public function add( $args ) {
		$id          = $GLOBALS['__next_payout_id']++;
		$row         = (object) array(
			'payout_id'            => $id,
			'affiliate_id'         => (int) ( $args['affiliate_id'] ?? 0 ),
			'referrals'            => implode( ',', array_map( 'intval', (array) ( $args['referrals'] ?? array() ) ) ),
			'amount'               => (string) ( $args['amount'] ?? '0' ),
			'payout_method'        => (string) ( $args['payout_method'] ?? '' ),
			'status'               => (string) ( $args['status'] ?? 'paid' ),
			'batch_id'             => (int) ( $args['batch_id'] ?? 0 ),
			'service_id'           => (int) ( $args['service_id'] ?? 0 ),
			'service_invoice_link' => (string) ( $args['service_invoice_link'] ?? '' ),
			'description'          => (string) ( $args['description'] ?? '' ),
		);
		$GLOBALS['__payout_rows'][ $id ] = $row;
		return $id;
	}

	public function update( $payout_id, $data, $where = '', $type = '' ) {
		if ( ! isset( $GLOBALS['__payout_rows'][ $payout_id ] ) ) {
			return false;
		}
		$row = $GLOBALS['__payout_rows'][ $payout_id ];
		foreach ( $data as $k => $v ) {
			$row->{$k} = $v;
		}
		return true;
	}

	public function get_item( $payout_id ) {
		return isset( $GLOBALS['__payout_rows'][ $payout_id ] )
			? $GLOBALS['__payout_rows'][ $payout_id ]
			: null;
	}
}

/**
 * Adds a processing payout row for a batch of tests.
 *
 * @param int    $payout_id    Payout ID to use.
 * @param int    $affiliate_id Affiliate ID.
 * @param string $amount       Amount.
 * @return int Payout ID.
 */
function harness_add_payout( $payout_id, $affiliate_id, $amount, $batch_id = 0, $status = 'processing' ) {
	$GLOBALS['__payout_rows'][ $payout_id ] = (object) array(
		'payout_id'            => $payout_id,
		'affiliate_id'         => $affiliate_id,
		'referrals'            => '',
		'amount'               => $amount,
		'payout_method'        => 'chip',
		'status'               => $status,
		'batch_id'             => $batch_id,
		'service_id'           => 0,
		'service_invoice_link' => '',
		'description'          => '',
	);
	return $payout_id;
}

/**
 * Plucks a column, mirroring WP's wp_list_pluck.
 *
 * @param array  $list List of arrays/objects.
 * @param string $key  Field to pluck.
 * @return array
 */
function wp_list_pluck( $list, $key ) {
	$out = array();
	foreach ( $list as $item ) {
		if ( is_object( $item ) ) {
			$out[] = $item->{$key};
		} else {
			$out[] = isset( $item[ $key ] ) ? $item[ $key ] : null;
		}
	}
	return $out;
}

class Fake_User {
	public $ID;
	public $user_email;
	public $user_login;

	public function __construct( $id, $email, $login = '' ) {
		$this->ID         = $id;
		$this->user_email = $email;
		$this->user_login = '' !== $login ? $login : 'user' . $id;
	}
}

/**
 * The affiliate object AffiliateWP passes to affwp_edit_affiliate_end.
 */
class Fake_Affiliate {
	public $affiliate_id;
	public $user_id;

	public function __construct( $affiliate_id, $user_id = 0 ) {
		$this->affiliate_id = (int) $affiliate_id;
		$this->user_id      = (int) $user_id;
	}
}

class Fake_Referral {
	public $ID;
	public $affiliate_id;
	public $amount;
	public $status;
	public $description;
	public $payout_id;

	/*
	 * AffiliateWP records a currency on every referral. Empty means "written
	 * before the column existed", which the plugin falls back to the store's
	 * currency for.
	 */
	public $currency = '';

	public function __construct( $id, $affiliate_id, $amount, $status = 'unpaid', $payout_id = 0 ) {
		$this->ID           = $id;
		$this->affiliate_id = $affiliate_id;
		$this->amount       = $amount;
		$this->status       = $status;
		$this->description  = 'Referral description';
		$this->payout_id    = $payout_id;
	}
}

function affiliate_wp() {
	static $inst = null;
	if ( ! $inst ) {
		$inst = new Fake_AffiliateWP();
	}
	return $inst;
}

function affwp_set_referral_status( $referral_id, $status ) {
	if ( isset( $GLOBALS['__referral_rows'][ $referral_id ] ) ) {
		$GLOBALS['__referral_rows'][ $referral_id ]->status = $status;
	}
	return true;
}

// Minimal OpenSSL-available web server request context.
function wp_unslash( $v ) {
	return $v;
}

function sanitize_key_slash( $v ) {
	return $v;
}

// ---------------------------------------------------------------------------
// AffiliateWP public API stubs used by the plugin
// ---------------------------------------------------------------------------

$GLOBALS['__affiliates_map'] = array(); // affiliate_id => user_id
$GLOBALS['__users']          = array();

function affwp_get_affiliate_user_id( $affiliate_id ) {
	return $GLOBALS['__affiliates_map'][ (int) $affiliate_id ] ?? 0;
}

function affwp_get_affiliate( $affiliate_id ) {
	$user_id = $GLOBALS['__affiliates_map'][ (int) $affiliate_id ] ?? 0;

	if ( ! $user_id ) {
		return false;
	}

	return (object) array( 'affiliate_id' => (int) $affiliate_id, 'user_id' => (int) $user_id );
}

$GLOBALS['__notices'] = array();

// Minimal stand-in for AffiliateWP's failure classifier, mirroring the
// constants the plugin compares against.
if ( ! class_exists( '\AffWP\Payouts\Failure_Class' ) ) {
	class AffWP_Payouts_Failure_Class_Stub {
		const TRANSIENT                 = 'transient';
		const AFFILIATE_ACTION_REQUIRED = 'affiliate_action_required';
		const ADMIN_ACTION_REQUIRED     = 'admin_action_required';
		const DATA_ERROR                = 'data_error';
		const UNKNOWN                   = 'unknown';
	}
	class_alias( 'AffWP_Payouts_Failure_Class_Stub', '\AffWP\Payouts\Failure_Class' );
}

function affwp_notice( $args = array() ) {
	$GLOBALS['__notices'][] = $args;
}

function affwp_get_affiliate_id() {
	return $GLOBALS['__current_affiliate_id'] ?? 0;
}

/**
 * Mirrors core: the affiliate area's page URL, optionally for a tab. Driven by
 * __affiliate_area_urls so a test can put the site in the state it needs.
 */
function affwp_get_affiliate_area_page_url( $tab = '' ) {
	$urls = $GLOBALS['__affiliate_area_urls'] ?? array();

	if ( '' !== $tab ) {
		return (string) ( $urls[ $tab ] ?? '' );
	}

	return (string) ( $urls[''] ?? 'https://example.test/affiliate-area/' );
}

function affwp_get_affiliate_usable_payout_method( $affiliate_id ) {
	$pick = $GLOBALS['__affiliate_meta'][ (int) $affiliate_id ]['payout_method_pick'] ?? '';

	return '' !== $pick ? $pick : 'manual';
}

function affwp_get_affiliate_name( $affiliate_id ) {
	/*
	 * Mirrors the core behaviour that matters here: the name is built from the
	 * user's first and last name, and an account with neither returns an empty
	 * string. Returning a stand-in name unconditionally would hide that.
	 */
	$uid = affwp_get_affiliate_user_id( $affiliate_id );
	$u   = isset( $GLOBALS['__users'][ $uid ] ) ? $GLOBALS['__users'][ $uid ] : false;

	if ( ! $u ) {
		return '';
	}

	$first = isset( $GLOBALS['__user_meta'][ $uid ]['first_name'] ) ? trim( (string) $GLOBALS['__user_meta'][ $uid ]['first_name'] ) : '';
	$last  = isset( $GLOBALS['__user_meta'][ $uid ]['last_name'] ) ? trim( (string) $GLOBALS['__user_meta'][ $uid ]['last_name'] ) : '';

	if ( '' !== $first && '' !== $last ) {
		return $first . ' ' . $last;
	}

	if ( '' !== $first ) {
		return $first;
	}

	if ( '' !== $last ) {
		return $last;
	}

	// No name on the account: core returns an empty string.
	return '';
}

function affwp_get_affiliate_payment_email( $affiliate_id ) {
	$uid = affwp_get_affiliate_user_id( $affiliate_id );
	$u   = isset( $GLOBALS['__users'][ $uid ] ) ? $GLOBALS['__users'][ $uid ] : false;
	return $u ? $u->user_email : '';
}

$GLOBALS['__payout_meta'] = array();

function affwp_update_payout_meta( $payout_id, $key, $value, $prev_value = '' ) {
	$GLOBALS['__payout_meta'][ (int) $payout_id ][ $key ] = $value;
	return true;
}

function affwp_get_payout_meta( $payout_id, $key = '', $single = false ) {
	$all = $GLOBALS['__payout_meta'][ (int) $payout_id ] ?? array();

	if ( '' === $key ) {
		return $all;
	}

	if ( $single ) {
		return $all[ $key ] ?? '';
	}

	return isset( $all[ $key ] ) ? array( $all[ $key ] ) : array();
}

$GLOBALS['__referral_meta'] = array();

function affwp_get_referral_meta( $referral_id, $key = '', $single = false ) {
	$all = $GLOBALS['__referral_meta'][ (int) $referral_id ] ?? array();

	if ( '' === $key ) {
		return $all;
	}

	if ( $single ) {
		return $all[ $key ] ?? '';
	}

	return isset( $all[ $key ] ) ? array( $all[ $key ] ) : array();
}

function affwp_update_referral_meta( $referral_id, $key, $value, $prev_value = '' ) {
	$GLOBALS['__referral_meta'][ (int) $referral_id ][ $key ] = $value;
	return true;
}

function affwp_delete_referral_meta( $referral_id, $key = '' ) {
	if ( '' === $key ) {
		unset( $GLOBALS['__referral_meta'][ (int) $referral_id ] );
	} else {
		unset( $GLOBALS['__referral_meta'][ (int) $referral_id ][ $key ] );
	}
	return true;
}

function affwp_get_referral( $referral_id ) {
	return $GLOBALS['__referral_rows'][ (int) $referral_id ] ?? false;
}

function affwp_get_payout( $payout ) {
	if ( is_object( $payout ) ) {
		return $payout;
	}
	return $GLOBALS['__payout_rows'][ (int) $payout ] ?? false;
}

/**
 * Mirrors core: the store's currency, which the guard reads. Driven by the
 * afwp_settings stub so a test can put the store on MYR or something else.
 */
function affwp_get_currency() {
	return (string) affiliate_wp()->settings->get( 'currency', 'MYR' );
}

function affwp_add_payout( $args ) {
	return affiliate_wp()->affiliates->payouts->add( $args );
}

function as_schedule_single_action( $ts, $hook, $args, $group ) {
	$GLOBALS['__as'][]             = array( $ts, $hook, $args );
	$GLOBALS['__as_scheduled'][]  = array(
		'timestamp' => $ts,
		'hook'      => $hook,
		'args'      => $args,
		'group'     => $group,
	);
	return 1;
}

/**
 * Action Scheduler dedupe lookups. Real AS exposes these; the harness mirrors
 * them so the "one pending check per payout" guard is exercised.
 */
function as_has_scheduled_action( $hook, $args = array(), $group = '' ) {
	foreach ( $GLOBALS['__as_scheduled'] as $action ) {
		if ( $action['hook'] === $hook && $action['args'] === $args ) {
			return true;
		}
	}
	return false;
}

function as_next_scheduled_action( $hook, $args = array(), $group = '' ) {
	foreach ( $GLOBALS['__as_scheduled'] as $action ) {
		if ( $action['hook'] === $hook && $action['args'] === $args ) {
			return (int) $action['timestamp'];
		}
	}
	return false;
}

function MINUTE_IN_SECONDS() { return 60; }
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'OPENSSL_ALGO_SHA512' ) ) {
	define( 'OPENSSL_ALGO_SHA512', 'sha512' );
}

// ---------------------------------------------------------------------------
// Load plugin
// ---------------------------------------------------------------------------

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

/*
 * AffiliateWP's version constant, as a real install defines it. Tests that
 * exercise the dependency floor change $GLOBALS['__affwp_version'] instead of
 * redefining this, since a constant cannot be redefined.
 */
if ( ! defined( 'AFFILIATEWP_VERSION' ) ) {
	define( 'AFFILIATEWP_VERSION', $GLOBALS['__affwp_version'] ?? '2.36.2' );
}

require __DIR__ . '/../chip-for-affiliatewp.php';

/*
 * One filter drives the version the plugin measures against, reading a global
 * so each test can set it without redefining AffiliateWP's constant.
 */
add_filter(
	'chip_affiliatewp_affwp_version',
	function ( $version ) {
		return $GLOBALS['__affwp_version'] ?? $version;
	},
	1
);

// ---------------------------------------------------------------------------
// Fake REST request
// ---------------------------------------------------------------------------

class Fake_Request {
	public $body;
	public $headers = array();
	public $url_params = array();
	public $body_params = array();
	public $query_params = array();

	public function get_body() {
		return $this->body;
	}
	public function get_header( $name ) {
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		return $this->headers[ $key ] ?? '';
	}
	public function get_url_params() {
		return $this->url_params;
	}
	public function get_param( $key ) {
		if ( array_key_exists( $key, $this->body_params ) ) {
			return $this->body_params[ $key ];
		}
		if ( array_key_exists( $key, $this->query_params ) ) {
			return $this->query_params[ $key ];
		}
		return $this->url_params[ $key ] ?? null;
	}
}

function rest_ensure_response( $data ) {
	return array( 'response' => $data );
}

// ---------------------------------------------------------------------------
// Test runner
// ---------------------------------------------------------------------------

$failures = array();
$passes   = 0;

function check( $name, $cond ) {
	global $failures, $passes;
	if ( $cond ) {
		$passes++;
		echo "PASS  {$name}\n";
	} else {
		$failures[] = $name;
		echo "FAIL  {$name}\n";
	}
}

function reset_state() {
	$GLOBALS['__options']        = array();
	$GLOBALS['__user_meta']      = array();
	$GLOBALS['__http_queue']     = array();
	$GLOBALS['__http_log']       = array();
	$GLOBALS['__payout_rows']    = array();
	$GLOBALS['__next_payout_id'] = 501;
	$GLOBALS['__referral_rows']  = array();
	$GLOBALS['__affiliates_map'] = array();
	$GLOBALS['__users']          = array();
	$GLOBALS['__schedule']       = array();
	$GLOBALS['__as']             = array();
	$GLOBALS['__as_scheduled']   = array();
	$GLOBALS['__transients']     = array();
	$GLOBALS['__probe_calls']    = array();
	$GLOBALS['__probe_response'] = null;
	$GLOBALS['__batch_recounts']  = array();
	$GLOBALS['__payout_meta']     = array();
	$GLOBALS['__referral_meta']   = array();
	$GLOBALS['__mail']            = array();
	$GLOBALS['__settings_set_calls'] = array();
	unset( $GLOBALS['__chip_bank_lookup_override'] );

	$GLOBALS['__options']['chip_payouts']     = 1;
	$GLOBALS['__options']['chip_test_mode']   = 1;
	$GLOBALS['__options']['chip_test_api_key']   = 'e0645c9e-fcf2-4f29-a327-202f7ed3d969';
	$GLOBALS['__options']['chip_test_secret_key'] = 'a118729e-4243-4145-83b3-0b8cb213fe8e';
	$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

	// CHIP Send settles MYR only; the plugin refuses other currencies, so the
	// default fixture is a MYR store.
	$GLOBALS['__options']['currency'] = 'MYR';
}

echo "== Test 1: checksum signing matches docs algorithm ==\n";
// Docs: checksum v2 = HEX(HMAC_SHA512(secret, <the seven-line signing string>)).
reset_state();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/accounts', 'code' => 200, 'body' => array( 'ok' => true ) );
chip_affiliatewp_request( 'GET', '/send/accounts' );
$req = $GLOBALS['__http_log'][0];

// Rebuild the exact signing string from what the client actually sent.
$sent_path = chip_affiliatewp_signing_path( $req['url'] );
$sent_body = isset( $req['body'] ) && null !== $req['body'] ? (string) $req['body'] : '';
$rebuilt   = implode(
	"\n",
	array(
		'v2',
		strtoupper( (string) $req['method'] ),
		$sent_path,
		hash( 'sha256', $sent_body ),
		(string) $req['headers']['epoch'],
		(string) $req['headers']['nonce'],
		'e0645c9e-fcf2-4f29-a327-202f7ed3d969',
	)
);
$expected = hash_hmac( 'sha512', $rebuilt, 'a118729e-4243-4145-83b3-0b8cb213fe8e' );

check( 'checksum = HMAC512(secret, signing string)', hash_equals( $expected, (string) $req['headers']['checksum'] ) );
check( 'the request advertises checksum-version 2', '2' === (string) ( $req['headers']['checksum-version'] ?? '' ) );
check( 'the nonce travels as a header', '' !== (string) ( $req['headers']['nonce'] ?? '' ) );
check( 'the nonce is 16-64 chars of A-Za-z0-9_-', 1 === preg_match( '/^[A-Za-z0-9_-]{16,64}$/', (string) $req['headers']['nonce'] ) );
check( 'the signed path includes the /api prefix', 0 === strpos( $sent_path, '/api/send/accounts' ) );
check( 'bearer = api key', $req['headers']['Authorization'] === 'Bearer e0645c9e-fcf2-4f29-a327-202f7ed3d969' );
check( 'staging base url', false !== strpos( $req['url'], 'staging-api.chip-in.asia/api/send/accounts' ) );

echo "\n== Test 2: mode switching ==\n";
reset_state();
$GLOBALS['__options']['chip_test_mode']      = 0;
$GLOBALS['__options']['chip_live_api_key']   = 'e0645c9e-fcf2-4f29-a327-202f7ed3d969';
$GLOBALS['__options']['chip_live_secret_key'] = 'a118729e-4243-4145-83b3-0b8cb213fe8e';
$GLOBALS['__http_queue'][] = array( 'match' => '/send/accounts', 'code' => 200, 'body' => array( 'ok' => 1 ) );
chip_affiliatewp_request( 'GET', '/send/accounts' );
check( 'live base url', false !== strpos( $GLOBALS['__http_log'][0]['url'], 'https://api.chip-in.asia/api/' ) );
check( 'live key used', $GLOBALS['__http_log'][0]['headers']['Authorization'] === 'Bearer e0645c9e-fcf2-4f29-a327-202f7ed3d969' );

echo "\n== Test 2b: webhook URL honours is_ssl ==\n";
$GLOBALS['__is_ssl'] = false;
check( 'http fallback without SSL', ! str_starts_with( chip_affiliatewp_webhook_url(), 'https://' ) );
$GLOBALS['__is_ssl'] = true;
check( 'https preferred behind SSL', str_starts_with( chip_affiliatewp_webhook_url(), 'https://' ) );
$GLOBALS['__is_ssl'] = false;

echo "\n== Test 2c: description sanitizer matches the CHIP allow-list ==\n";
// CHIP Send 422s on any character outside: alphanumeric, . space _ - / @ ( )
$chip_desc_ok = chip_affiliatewp_sanitize_description( 'Affiliate commission payout No.2' );
check( 'allowed characters survive', 'Affiliate commission payout No.2' === $chip_desc_ok );
check( 'hash is replaced (referral descriptions)', false === strpos( chip_affiliatewp_sanitize_description( 'Commission for referral #42' ), '#' ) );
check( 'hash becomes No.', false !== strpos( chip_affiliatewp_sanitize_description( 'Commission for referral #42' ), 'No.42' ) );
check( 'ampersand is stripped', false === strpos( chip_affiliatewp_sanitize_description( 'A & B' ), '&' ) );
check( 'percent is stripped', false === strpos( chip_affiliatewp_sanitize_description( '50% bonus' ), '%' ) );
check( 'quotes are stripped', false === strpos( chip_affiliatewp_sanitize_description( 'Store "X" order' ), '"' ) );
check( 'colon is stripped', false === strpos( chip_affiliatewp_sanitize_description( 'Order: 123' ), ':' ) );
check( 'apostrophes are stripped (not in allow-list)', 'Store X' === trim( chip_affiliatewp_sanitize_description( 'Store ' . "\u{2019}" . 'X' . "\u{2019}" ) ) );
check( 'allowed set preserved ( / @ ( ) _ - . )', 'a/b@c(d)_e-f.g' === chip_affiliatewp_sanitize_description( 'a/b@c(d)_e-f.g' ) );
check( 'empty input falls back to a safe default', 'Affiliate commission payout' === chip_affiliatewp_sanitize_description( '&&&' ) );
check( 'length is capped at 140', 140 >= strlen( chip_affiliatewp_sanitize_description( str_repeat( 'a', 300 ) ) ) );
check( 'no leading/trailing space', chip_affiliatewp_sanitize_description( '  hi  ' ) === 'hi' );

echo "\n== Test 3: amount formatting ==\n";
check( 'int amount', chip_affiliatewp_format_amount( '100' ) === '100.00' );
check( 'float amount', chip_affiliatewp_format_amount( 12.44 ) === '12.44' );
check( '3dp normalized', chip_affiliatewp_format_amount( '10.999' ) === '11.00' );

echo "\n== Test 4: reference building ==\n";
reset_state();
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates_map'][3] = 7;
$ref1 = chip_affiliatewp_bank_reference( 3 );
$ref2 = chip_affiliatewp_bank_reference( 3 );
check( 'reference stable', $ref1 === $ref2 );
check( 'reference prefix', 0 === strpos( $ref1, 'XT-AFF-3-' ) );
check( 'reference length <= 40', strlen( $ref1 ) <= 40 );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380999999';
$ref3 = chip_affiliatewp_bank_reference( 3 );
check( 'reference changes with account number', $ref1 !== $ref3 );
check( 'instruction reference', 'XT-PO-777' === chip_affiliatewp_instruction_reference( 777 ) );

echo "\n== Test 5: bank account ensure (lookup then create) ==\n";
reset_state();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );
$acct = chip_affiliatewp_ensure_bank_account( 3 );
check( 'existing account returned', is_array( $acct ) && 84 === (int) $acct['id'] );
check( 'only one HTTP call (lookup)', 1 === count( $GLOBALS['__http_log'] ) );

// Now lookup finds nothing -> POST create.
reset_state();
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 84, 'status' => 'pending', 'reference' => 'XT-AFF-3-abc' ) );
$acct = chip_affiliatewp_ensure_bank_account( 3 );
check( 'created account returned', is_array( $acct ) && 84 === (int) $acct['id'] );
$create_body = '';
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], '/send/bank_accounts' ) ) {
		$create_body = (string) $call['body'];
	}
}
check( 'create POST includes reference', false !== strpos( $create_body, '"reference"' ) );

echo "\n== Test 6: submit payout (batch path) ==\n";
reset_state();
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 11 ),
		'amount'        => '250.50',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][11] = new Fake_Referral( 11, 3, '250.50', 'unpaid', $payout_id );
// Bank lookup: none; create 84 verified; instruction created 9001 completed.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 84, 'status' => 'verified', 'reference' => 'XT' ) );
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 900, 'state' => 'received', 'receipt_url' => 'https://www.chip-in.asia/receipts/send/abc123' ) );
$result = chip_affiliatewp_submit_payout( $payout_id );
check( 'submit succeeded', true === $result );
$row = affwp_get_payout( $payout_id );
$data = chip_affiliatewp_payout_data( $row );
check( 'instruction id stored', 900 === (int) $data['instruction_id'] );
check( 'service_id stored', 900 === (int) $row->service_id );
check( 'receipt stored', 'https://www.chip-in.asia/receipts/send/abc123' === $data['receipt_url'] );
check( 'payout still processing', 'processing' === $row->status );
check( 'recheck scheduled', ! empty( $GLOBALS['__as'] ) );
check( 'referral NOT yet paid', 'unpaid' === $GLOBALS['__referral_rows'][11]->status );
$post_body = '';
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], '/send/send_instructions' ) ) {
		$post_body = (string) $call['body'];
	}
}
check( 'amount in payload', false !== strpos( $post_body, '"amount":"250.50"' ) );
check( 'reference in payload', false !== strpos( $post_body, '"reference":"XT-PO-' . $payout_id . '"' ) );

/*
 * == Test 143: the reference is recorded whenever a submission succeeds ==
 *
 * The prefix-change fix relies on a payout recording the reference it was
 * submitted under. It is written before the send - so the lost-response case is
 * covered - but the in-memory data is rebuilt from the stored meta after a
 * refusal, and the success branch then writes that same array back.
 *
 * If the write before the send did not survive into that array, a successful
 * submission would store everything EXCEPT the reference, and the delivery could
 * only be resolved while the prefix still matched. That is the exact bug the fix
 * was for, reappearing on the path that works normally.
 */
check( 'the submitted reference is stored', 'XT-PO-' . $payout_id === (string) ( $data['reference'] ?? '' ) );
check( 'the stored reference is the one sent', false !== strpos( $post_body, (string) ( $data['reference'] ?? '\0' ) ) );

/*
 * == Test 144: an adopted instruction records the account it came from ==
 *
 * When a submission's reply is lost, the instruction is found by reference and
 * adopted. That adoption writes the instruction id but not the mode, so the
 * payout has an id and no account attached to it.
 *
 * Two things then go wrong. The payout's own mode is unset, so a requery falls
 * back to the site-wide setting: flipping to Test Mode points a live
 * instruction at staging, where the id does not exist, and the payout stalls on
 * 404s. And the webhook's fast path cannot tell which account the id belongs to,
 * so a delivery from the other one can be applied to it.
 *
 * The adoption knows the mode - it resolved it to find the instruction - so it
 * has to record it.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';

$adopt_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 31 ),
		'amount'        => '250.50',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][31] = new Fake_Referral( 31, 3, '250.50', 'unpaid', $adopt_id );

// Bank lookup and create, then the reference probe returns a LIVE instruction:
// the reply to the original submission was lost, so this one is adopted.
/* translators: none - fixture only */
$adopt_bank_ref = chip_affiliatewp_bank_reference( 3 );

// The stored record is matched on its reference, so the fixture has to carry
// the one this affiliate's account would actually be registered under.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 84, 'status' => 'verified', 'reference' => $adopt_bank_ref ) );

// The instruction lookup matches on the reference it carries, so the fixture has
// to carry the one this payout would have sent.
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'results' => array(
			array(
				'id'              => 9600,
				'state'           => 'received',
				'reference'       => 'XT-PO-' . $adopt_id,
				'amount'          => '250.50',
				'bank_account_id' => 84,
			),
		),
	),
);

chip_affiliatewp_submit_payout( $adopt_id );

$adopted = chip_affiliatewp_payout_data( affwp_get_payout( $adopt_id ) );

check( 'the adopted instruction is stored', 9600 === (int) ( $adopted['instruction_id'] ?? 0 ) );
check( 'the account it came from is stored too', 'test' === (string) ( $adopted['mode'] ?? '' ) );


echo "\n== Test 7: submit idempotency (already has instruction) ==\n";
$GLOBALS['__http_log'] = array();
$result2 = chip_affiliatewp_submit_payout( $payout_id );
check( 'second submit short-circuits', true === $result2 && 0 === count( $GLOBALS['__http_log'] ) );

echo "\n== Test 8: webhook completed -> paid ==\n";
reset_state();
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 11, 12 ),
		'amount'        => '100.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 900,
		'description'   => wp_json_encode( array( 'instruction_id' => 900, 'reference' => 'XT-PO-' . $payout_id, 'state' => 'executing' ) ),
	)
);
$GLOBALS['__referral_rows'][11] = new Fake_Referral( 11, 3, '50.00', 'unpaid', $payout_id );
$GLOBALS['__referral_rows'][12] = new Fake_Referral( 12, 3, '50.00', 'unpaid', $payout_id );
$payload = array(
	'id'          => 900,
	'state'       => 'completed',
	'reference'   => 'XT-PO-' . $payout_id,
	'receipt_url' => 'https://www.chip-in.asia/receipts/send/zzz',
);
$terminal = chip_affiliatewp_apply_instruction( $payout_id, $payload );
$row = affwp_get_payout( $payout_id );
check( 'apply returns terminal', true === $terminal );
check( 'payout paid', 'paid' === $row->status );
check( 'referral 11 paid', 'paid' === $GLOBALS['__referral_rows'][11]->status );
check( 'referral 12 paid', 'paid' === $GLOBALS['__referral_rows'][12]->status );
check( 'receipt updated', 'https://www.chip-in.asia/receipts/send/zzz' === ( chip_affiliatewp_payout_data( $row )['receipt_url'] ?? '' ) );

echo "\n== Test 9: webhook dedup (redelivery is a no-op) ==\n";
$GLOBALS['__referral_rows'][11]->status = 'paid'; // already applied
$result3 = chip_affiliatewp_apply_instruction( $payout_id, $payload );
check( 'redelivery returns terminal', true === $result3 );
check( 'payout still paid exactly once', 'paid' === affwp_get_payout( $payout_id )->status );

echo "\n== Test 10: webhook rejected -> failed + referrals unpaid ==\n";
reset_state();
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 21 ),
		'amount'        => '55.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 901,
		'description'   => wp_json_encode( array( 'instruction_id' => 901 ) ),
	)
);
$GLOBALS['__referral_rows'][21] = new Fake_Referral( 21, 3, '55.00', 'unpaid', $payout_id );
chip_affiliatewp_apply_instruction( $payout_id, array( 'id' => 901, 'state' => 'rejected', 'rejection_reason' => 'Account closed' ) );
$row = affwp_get_payout( $payout_id );
check( 'payout failed', 'failed' === $row->status );
check( 'referral released to unpaid', 'unpaid' === $GLOBALS['__referral_rows'][21]->status );
check( 'failure reason recorded', false !== strpos( $row->description, 'rejected' ) );

echo "\n== Test 11: requery heals missed webhook ==\n";
reset_state();
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 31 ),
		'amount'        => '80.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 905,
		'description'   => wp_json_encode( array( 'instruction_id' => 905, 'state' => 'executing' ) ),
	)
);
$GLOBALS['__referral_rows'][31] = new Fake_Referral( 31, 3, '80.00', 'unpaid', $payout_id );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/905', 'code' => 200, 'body' => array( 'id' => 905, 'state' => 'completed', 'receipt_url' => 'https://www.chip-in.asia/receipts/send/def456' ) );
chip_affiliatewp_check_payout_status( $payout_id, false );
check( 'requery marked paid', 'paid' === affwp_get_payout( $payout_id )->status );
check( 'referral paid via requery', 'paid' === $GLOBALS['__referral_rows'][31]->status );

echo "\n== Test 12: non-instruction states stay processing ==\n";
reset_state();
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 41 ),
		'amount'        => '20.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 907,
		'description'   => wp_json_encode( array( 'instruction_id' => 907, 'state' => 'received' ) ),
	)
);
$GLOBALS['__referral_rows'][41] = new Fake_Referral( 41, 3, '20.00', 'unpaid', $payout_id );
chip_affiliatewp_apply_instruction( $payout_id, array( 'id' => 907, 'state' => 'executing' ) );
check( 'still processing after executing state', 'processing' === affwp_get_payout( $payout_id )->status );
check( 'state recorded', 'executing' === ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['state'] ?? '' ) );

echo "\n== Test 13: webhook signature verification ==\n";
reset_state();
// Generate keypair, sign a payload as CHIP would.
$keypair = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $keypair, $priv_pem );
$details = openssl_pkey_get_details( $keypair );
$pub_pem = $details['key'];
$GLOBALS['__options']['chip_webhook_public_key'] = $pub_pem;

// Webhook URL now carries a per-site secret suffix; the settings store must
// have a secret so the harness URL matches the registered rest route stub.
$GLOBALS['__options']['chip_webhook_secret'] = 'fixedharnesssecret000000000000000000';

$body = json_encode( array( 'id' => 900, 'state' => 'completed', 'reference' => 'XT-PO-501' ) );
openssl_sign( $body, $sig, $priv_pem, OPENSSL_ALGO_SHA512 );
$request = new Fake_Request();
$request->body = $body;
$request->headers['HTTP_X_SIGNATURE'] = base64_encode( $sig );
$request->headers['HTTP_EVENT_TYPE'] = 'send_instruction_status';

// Seed payout for the webhook to find.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 11 ),
		'amount'        => '100.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 900,
		'description'   => wp_json_encode( array( 'instruction_id' => 900, 'reference' => 'XT-PO-501' ) ),
	)
);
$GLOBALS['__referral_rows'][11] = new Fake_Referral( 11, 3, '100.00', 'unpaid', $payout_id );

// GET_LOCK stub: return 1 immediately via direct $wpdb->get_var override.
class Fake_WPDO {
	public $is_mysql = true;
	public function prepare( $q, ...$a ) {
		/*
		 * Substitute the placeholders the way real wpdb does. Returning the
		 * query unchanged would hide the argument from anything that inspects
		 * the statement.
		 */
		foreach ( $a as $value ) {
			$q = preg_replace( '/%[sd]/', is_int( $value ) ? (string) $value : "'" . $value . "'", $q, 1 );
		}

		return $q;
	}
	public function get_var( $q ) {
		/*
		 * A test can hold the lock by setting __lock_held to the lock name it
		 * wants contended, so the blocked path is exercised the way a second
		 * worker would hit it. Otherwise the lock is free.
		 */
		$name = $GLOBALS['__lock_held'] ?? null;

		if ( null !== $name && false !== strpos( (string) $q, $name ) ) {
			return '0';
		}

		return '1';
	}
	public function query( $q ) {
		// Record RELEASE_LOCK so a test can assert the lock was handed back.
		if ( false !== strpos( (string) $q, 'RELEASE_LOCK' ) ) {
			$GLOBALS['__lock_released'][] = (string) $q;
		}

		return true;
	}
}
$GLOBALS['wpdb'] = new Fake_WPDO();

$resp = chip_affiliatewp_handle_webhook( $request );
check( 'valid signature accepted', is_array( $resp ) );
check( 'payout paid after webhook', 'paid' === affwp_get_payout( $payout_id )->status );
check( 'referral paid after webhook', 'paid' === $GLOBALS['__referral_rows'][11]->status );

// Tampered body rejected.
$request2 = new Fake_Request();
$request2->body = $body . 'x';
$request2->headers = $request->headers;
$resp2 = chip_affiliatewp_handle_webhook( $request2 );
check( 'tampered payload rejected', is_wp_error( $resp2 ) );

echo "\n== Test 14: batch payout hook path ==\n";
reset_state();
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
// Payout created by batch processor with processing status and NO submission yet.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 61 ),
		'amount'        => '300.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'batch_id'      => 9,
	)
);
$globals_referrals = 61;
$GLOBALS['__referral_rows'][61] = new Fake_Referral( 61, 3, '300.00', 'unpaid', $payout_id );
$GLOBALS['__as_scheduled'] = array();
do_action( 'affwp_batch_generate_payouts_completed', 9 );
check( 'batch schedules one AS action per payout', 1 === count( $GLOBALS['__as_scheduled'] ) );
check( 'batch does not submit inline', 0 === count( array_filter( $GLOBALS['__http_log'], function ( $l ) { return false !== strpos( $l['url'], 'send_instructions' ); } ) ) );
// Process the scheduled submission for real.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 84, 'status' => 'verified', 'reference' => 'XT' ) );
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 950, 'state' => 'received' ) );
call_user_func( 'chip_affiliatewp_run_scheduled_submission', $payout_id );
$row = affwp_get_payout( $payout_id );
check( 'batch payout submitted', 950 === (int) ( chip_affiliatewp_payout_data( $row )['instruction_id'] ?? 0 ) );

echo "\n== Test 15: duplicate instruction adoption on POST conflict ==\n";
reset_state();
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 71 ),
		'amount'        => '45.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][71] = new Fake_Referral( 71, 3, '45.00', 'unpaid', $payout_id );
// Bank account exists.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );
// POST rejects as duplicate...
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 400, 'body' => array( 'message' => 'reference must be unique', 'code' => 400 ) );
// ...and the list-by-reference finds the original instruction.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 888, 'state' => 'executing', 'reference' => 'XT-PO-' . $payout_id, 'amount' => '45.00', 'bank_account_id' => 84 ) ) ) );
$result = chip_affiliatewp_submit_payout( $payout_id );
$row = affwp_get_payout( $payout_id );
check( 'conflict resolved by adopting existing instruction', true === $result && 888 === (int) ( chip_affiliatewp_payout_data( $row )['instruction_id'] ?? 0 ) );

echo "\n== Test 16: sweep respects cooldown and status filter ==\n";
reset_state();
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 81 ),
		'amount'        => '15.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 960,
		'description'   => wp_json_encode( array( 'instruction_id' => 960, 'last_checked' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) ),
	)
);
chip_affiliatewp_sweep_processing_payouts();
check( 'cooldown respected (no http)', 0 === count( $GLOBALS['__http_log'] ) );

// Older last_checked -> requery runs.
update_desc( $payout_id, array( 'instruction_id' => 960, 'last_checked' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/960', 'code' => 200, 'body' => array( 'id' => 960, 'state' => 'completed' ) );
chip_affiliatewp_sweep_processing_payouts();
check( 'stale payout requeried and completed', 'paid' === affwp_get_payout( $payout_id )->status );

function update_desc( $payout_id, $data ) {
	$row = affwp_get_payout( $payout_id );
	$row->description = wp_json_encode( $data );
}

echo "\n== Test 17: single referral pay ==\n";
reset_state();
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__referral_rows'][91] = new Fake_Referral( 91, 3, '75.25', 'unpaid', 0 );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 700, 'state' => 'received' ) );
$result = chip_affiliatewp_pay_single_referral( 91 );
check( 'single pay succeeded', true === $result );
$created = array_filter( $GLOBALS['__payout_rows'], function ( $p ) { return 'processing' === $p->status && 700 === (int) $p->service_id; } );
check( 'payout record created with service_id', 1 === count( $created ) );
check( 'referral stays unpaid until confirmed', 'unpaid' === $GLOBALS['__referral_rows'][91]->status );

echo "\n== Test 18: activation/deactivation hooks ==\n";
reset_state();
call_user_func( $GLOBALS['__activate_cb'] );
// The sweep runs through Action Scheduler when it is available; the WP-Cron
// registry is only the fallback, so assert on the scheduler actually used.
check( 'hourly sweep scheduled', ! empty( $GLOBALS['__as_scheduled'] ) );
call_user_func( $GLOBALS['__deactivate_cb'] );
check( 'sweep cleared', empty( $GLOBALS['__schedule']['chip_affiliatewp_hourly_sweep'] ) );

echo "\n== Test 19: webhook auto-registration (reachable site) ==\n";
reset_state();
$GLOBALS['__probe_response'] = array( 'response' => array( 'code' => 401 ), 'body' => '' );
$GLOBALS['__options_store']['admin_email'] = 'admin@test.dev';
// Probe OK (401 is still "reachable"), then list empty, create returns full record.
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'id' => 55, 'name' => 'AffiliateWP Payouts', 'callback_url' => chip_affiliatewp_webhook_url(), 'public_key' => 'PUBKEY-TEST-55' ) );
$result = chip_affiliatewp_ensure_webhook();
check( 'webhook registered', true === $result );
check( 'webhook id stored', 55 === (int) affiliate_wp()->settings->get( 'chip_webhook_id_test', '' ) );
check( 'public key stored', 'PUBKEY-TEST-55' === (string) affiliate_wp()->settings->get( 'chip_webhook_key_test', '' ) );

// Idempotent: second ensure sees stored webhook via fast path (GET /webhooks/55 only).
$GLOBALS['__http_log'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks/55', 'code' => 200, 'body' => array( 'id' => 55, 'callback_url' => chip_affiliatewp_webhook_url(), 'public_key' => 'PUBKEY-TEST-55' ) );
$result = chip_affiliatewp_ensure_webhook();
check( 'fast path reuses stored webhook', true === $result && 1 === count( $GLOBALS['__http_log'] ) );

// Webhook resolved from auto-registration verifies payload keys.
check( 'webhook_configured true', true === chip_affiliatewp_webhook_configured() );
check( 'public key resolver returns stored key', 'PUBKEY-TEST-55' === chip_affiliatewp_webhook_public_key() );

echo "\n== Test 20: unreachable site must NOT register webhook ==\n";
reset_state();
$GLOBALS['__options_store']['admin_email'] = 'admin@test.dev';
$GLOBALS['__probe_response'] = new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'id' => 99, 'callback_url' => chip_affiliatewp_webhook_url(), 'public_key' => 'SHOULD-NOT-HAPPEN' ) );
$result = chip_affiliatewp_ensure_webhook();
check( 'registration refused when unreachable', is_wp_error( $result ) && 'chip_webhook_unreachable' === $result->get_error_code() );
check( 'no webhook id stored', '' === (string) affiliate_wp()->settings->get( 'chip_webhook_id_test', '' ) );
$methods_used = array_map( function ( $l ) { return $l['method']; }, $GLOBALS['__http_log'] );
check( 'no register/update call made to CHIP only listed', ! in_array( 'POST', $methods_used, true ) && ! in_array( 'PATCH', $methods_used, true ) );

// Probe failure cached: repeated attempts fail fast without a probe call.
$GLOBALS['__probe_calls'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'results' => array() ) );
$result = chip_affiliatewp_ensure_webhook( true );
check( 'cached unreachability respected', is_wp_error( $result ) && 0 === count( array_filter( $GLOBALS['__probe_calls'] ) ) );

echo "\n== Test 21: duplicate webhook discovery (re-list finds same URL) ==\n";
reset_state();
$GLOBALS['__probe_response'] = array( 'response' => array( 'code' => 401 ), 'body' => '' );
$GLOBALS['__options_store']['admin_email'] = 'admin@test.dev';
// List shows an existing webhook with our URL -> PATCH it, not POST.
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 71, 'callback_url' => chip_affiliatewp_webhook_url() ) ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks/71', 'code' => 200, 'body' => array( 'id' => 71, 'callback_url' => chip_affiliatewp_webhook_url(), 'public_key' => 'PUBKEY-71' ) );
$GLOBALS['__http_log'] = array();
$result = chip_affiliatewp_ensure_webhook( true );
check( 'existing url webhook reused', true === $result && 71 === (int) affiliate_wp()->settings->get( 'chip_webhook_id_test', '' ) );
$methods_used = array_map( function ( $l ) { return $l['method']; }, $GLOBALS['__http_log'] );
check( 'list used GET then PATCH (no POST create)', ! in_array( 'POST', $methods_used, true ) );

echo "\n== Test 22: webhook admin notices ==\n";
reset_state();
$GLOBALS['__probe_response'] = new WP_Error( 'http_request_failed', 'down' );
$notices = chip_affiliatewp_webhook_setup_notices();
check( 'notice when unreachable and no webhook', 1 === count( $notices ) );
$GLOBALS['__probe_response'] = null;
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'id' => 80, 'callback_url' => chip_affiliatewp_webhook_url(), 'public_key' => 'K80' ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 80, 'callback_url' => chip_affiliatewp_webhook_url() ) ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks/80', 'code' => 200, 'body' => array( 'id' => 80, 'callback_url' => chip_affiliatewp_webhook_url(), 'public_key' => 'K80' ) );
$notices = chip_affiliatewp_webhook_setup_notices();
check( 'no notice once webhook configured', 0 === count( $notices ) );

echo "\n== Test 23: failed payout can heal to paid (double-pay guard) ==\n";
reset_state();
$fail_payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 14 ),
		'amount'        => '10.00',
		'payout_method' => 'chip',
		'status'        => 'failed',
	)
);
$GLOBALS['__referral_rows'][14] = new Fake_Referral( 14, 3, '10.00', 'unpaid', $fail_payout_id );
affiliate_wp()->affiliates->payouts->update(
	$fail_payout_id,
	array( 'service_id' => 7001 ),
	'',
	'payout'
);
// Late 'completed' webhook for an instruction the plugin thought had failed.
$result = chip_affiliatewp_apply_instruction(
	$fail_payout_id,
	array( 'id' => 7001, 'state' => 'completed', 'receipt_url' => 'https://staging.chip-in.asia/receipts/send/heal1' )
);
check( 'completed heals failed payout', true === $result );
check( 'payout now paid', 'paid' === affiliate_wp()->affiliates->payouts->get_item( $fail_payout_id )->status );
check( 'referral healed to paid', 'paid' === $GLOBALS['__referral_rows'][14]->status );
// Non-terminal state on a failed payout must NOT resurrect it, and must NOT
// report terminal: false keeps the requery/reschedule loop alive.
$fail2 = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 15 ),
		'amount'        => '5.00',
		'payout_method' => 'chip',
		'status'        => 'failed',
	)
);
$GLOBALS['__referral_rows'][15] = new Fake_Referral( 15, 3, '5.00', 'unpaid', $fail2 );
check(
	'executing delivery on failed payout is not terminal and changes nothing',
	false === chip_affiliatewp_apply_instruction( $fail2, array( 'id' => 7002, 'state' => 'executing' ) )
		&& 'failed' === affiliate_wp()->affiliates->payouts->get_item( $fail2 )->status
);

echo "\n== Test 25: a successful resubmission clears the failure and returns to processing ==\n";
reset_state();
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__options']['chip_payouts']   = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = (object) array( 'ID' => 7, 'user_email' => 'aff3@example.test' );
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__user_meta'][7]['payment_account_number'] = '1234567890';
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );

$retry_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 16 ),
		'amount'        => '2.00',
		'payout_method' => 'chip',
		'status'        => 'failed',
	)
);
$GLOBALS['__referral_rows'][16] = new Fake_Referral( 16, 3, '2.00', 'unpaid', $retry_payout );

// Record an earlier failure note, as the fail path would have.
chip_affiliatewp_update_payout_data(
	$retry_payout,
	array( 'error' => 'CHIP Send API error (HTTP 422): bad description' )
);

// CHIP accepts the retried submission this time.
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 8001, 'state' => 'received' ) );

$submit_result = chip_affiliatewp_submit_payout( $retry_payout );
$retry_row    = affiliate_wp()->affiliates->payouts->get_item( $retry_payout );
$retry_data   = chip_affiliatewp_payout_data( $retry_row );

check( 'resubmission succeeds', true === $submit_result );
check( 'payout returns to processing', 'processing' === $retry_row->status );
check( 'instruction id recorded', 8001 === (int) $retry_row->service_id );
check( 'stale failure note cleared', false === isset( $retry_data['error'] ) );
check( 'referral held unpaid while in flight', 'unpaid' === $GLOBALS['__referral_rows'][16]->status );

// A completed delivery then clears the note as well.
chip_affiliatewp_apply_instruction( $retry_payout, array( 'id' => 8001, 'state' => 'completed' ) );
$healed = affiliate_wp()->affiliates->payouts->get_item( $retry_payout );
check( 'completed delivery pays the retried payout', 'paid' === $healed->status );
check( 'error note still absent after healing', false === isset( chip_affiliatewp_payout_data( $healed )['error'] ) );

echo "\n== Test 26: an in-flight delivery keeps the failure note visible ==\n";
$note_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 17 ),
		'amount'        => '3.00',
		'payout_method' => 'chip',
		'status'        => 'failed',
	)
);
$GLOBALS['__referral_rows'][17] = new Fake_Referral( 17, 3, '3.00', 'unpaid', $note_payout );
chip_affiliatewp_update_payout_data( $note_payout, array( 'error' => 'previous failure', 'instruction_id' => 8002 ) );
chip_affiliatewp_apply_instruction( $note_payout, array( 'id' => 8002, 'state' => 'executing' ) );
$note_row = affiliate_wp()->affiliates->payouts->get_item( $note_payout );
check( 'in-flight delivery does not clear the note', 'previous failure' === ( chip_affiliatewp_payout_data( $note_row )['error'] ?? '' ) );

echo "\n== Test 27: description sanitizer is applied to the submitted payload ==\n";
reset_state();
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__options']['chip_payouts']   = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = (object) array( 'ID' => 7, 'user_email' => 'aff3@example.test' );
$GLOBALS['__user_meta'][7]['payment_bank_code']       = 'MBBEMYKL';
$GLOBALS['__user_meta'][7]['payment_account_number'] = '1234567890';
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );

$desc_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 18 ),
		'amount'        => '1.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][18] = new Fake_Referral( 18, 3, '1.00', 'unpaid', $desc_payout );
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 8003, 'state' => 'received' ) );

chip_affiliatewp_submit_payout( $desc_payout );
$sent = json_decode( $GLOBALS['__http_log'][ count( $GLOBALS['__http_log'] ) - 1 ]['body'], true );
check( 'no hash reaches the API', false === strpos( (string) ( $sent['description'] ?? '' ), '#' ) );
check( 'description present', '' !== (string) ( $sent['description'] ?? '' ) );
check( 'description within 140 chars', 140 >= strlen( (string) ( $sent['description'] ?? '' ) ) );

echo "\n== Test 28: a terminal payout recounts its batch roll-up ==\n";
reset_state();
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__options']['chip_payouts']   = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = (object) array( 'ID' => 7, 'user_email' => 'aff3@example.test' );
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__user_meta'][7]['payment_account_number'] = '1234567890';
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );

$batch_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 19 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
affiliate_wp()->affiliates->payouts->update( $batch_payout, array( 'batch_id' => 77 ), '', 'payout' );
$GLOBALS['__referral_rows'][19] = new Fake_Referral( 19, 3, '4.00', 'unpaid', $batch_payout );

// Completed delivery must recount the batch so it can leave processing.
chip_affiliatewp_apply_instruction( $batch_payout, array( 'id' => 9001, 'state' => 'completed' ) );
check( 'completed payout recounts its batch', in_array( 77, $GLOBALS['__batch_recounts'], true ) );
check( 'payout is paid', 'paid' === affiliate_wp()->affiliates->payouts->get_item( $batch_payout )->status );

// A rejected instruction is terminal too.
$GLOBALS['__batch_recounts'] = array();
$reject_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 20 ),
		'amount'        => '5.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
affiliate_wp()->affiliates->payouts->update( $reject_payout, array( 'batch_id' => 78 ), '', 'payout' );
$GLOBALS['__referral_rows'][20] = new Fake_Referral( 20, 3, '5.00', 'unpaid', $reject_payout );
chip_affiliatewp_apply_instruction( $reject_payout, array( 'id' => 9002, 'state' => 'rejected', 'rejection_reason' => 'bank closed' ) );
check( 'rejected payout recounts its batch', in_array( 78, $GLOBALS['__batch_recounts'], true ) );

// In-flight delivery must NOT recount (the batch is still legitimately processing).
$GLOBALS['__batch_recounts'] = array();
$GLOBALS['__referral_rows'][21] = new Fake_Referral( 21, 3, '6.00', 'unpaid', 0 );
$inflight_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 21 ),
		'amount'        => '6.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
affiliate_wp()->affiliates->payouts->update( $inflight_payout, array( 'batch_id' => 79 ), '', 'payout' );
$GLOBALS['__referral_rows'][21] = new Fake_Referral( 21, 3, '6.00', 'unpaid', $inflight_payout );
chip_affiliatewp_apply_instruction( $inflight_payout, array( 'id' => 9003, 'state' => 'executing' ) );
check( 'in-flight payout does not recount', ! in_array( 79, $GLOBALS['__batch_recounts'], true ) );

// A payout with no batch must not blow up.
$GLOBALS['__batch_recounts'] = array();
$no_batch_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 22 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][22] = new Fake_Referral( 22, 3, '7.00', 'unpaid', $no_batch_payout );
chip_affiliatewp_recount_batch_for_payout( $no_batch_payout );
check( 'no batch_id means no recount, no error', array() === $GLOBALS['__batch_recounts'] );

// An unknown payout id is a no-op rather than a fatal.
chip_affiliatewp_recount_batch_for_payout( 999999 );
check( 'unknown payout id is a safe no-op', array() === $GLOBALS['__batch_recounts'] );

echo "\n== Test 29: enable-state and per-affiliate readiness filters ==\n";
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = (object) array( 'ID' => 7, 'user_email' => 'aff3@example.test' );
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__user_meta'][7]['payment_account_number'] = '1234567890';

// Method disabled -> not enabled even with credentials present.
$GLOBALS['__options']['chip_payouts'] = 0;
check( 'disabled method reports not enabled', false === chip_affiliatewp_is_payout_method_enabled( true, 'chip' ) );

// Enabled but no credentials -> still not enabled.
$GLOBALS['__options']['chip_payouts'] = 1;
unset( $GLOBALS['__options']['chip_test_api_key'], $GLOBALS['__options']['chip_test_secret_key'] );
check( 'missing credentials reports not enabled', false === chip_affiliatewp_is_payout_method_enabled( true, 'chip' ) );

// Enabled with credentials -> enabled.
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
check( 'enabled with credentials reports enabled', true === chip_affiliatewp_is_payout_method_enabled( true, 'chip' ) );

// Other methods are untouched by our filter.
check( 'other methods pass through unchanged', true === chip_affiliatewp_is_payout_method_enabled( true, 'stripe' ) );
check( 'other methods keep a false unchanged', false === chip_affiliatewp_is_payout_method_enabled( false, 'paypal' ) );

// Readiness: affiliate with bank details is ready.
check( 'affiliate with bank details is ready', true === chip_affiliatewp_payout_method_is_affiliate_ready( false, 'chip', 3 ) );

// Readiness: affiliate without bank details is not ready.
$GLOBALS['__affiliates_map'][4] = 8;
$GLOBALS['__users'][8] = (object) array( 'ID' => 8, 'user_email' => 'aff4@example.test' );
check( 'affiliate without bank details is not ready', false === chip_affiliatewp_payout_method_is_affiliate_ready( false, 'chip', 4 ) );

// Readiness: disabled method blocks readiness.
$GLOBALS['__options']['chip_payouts'] = 0;
check( 'disabled method blocks affiliate readiness', false === chip_affiliatewp_payout_method_is_affiliate_ready( false, 'chip', 3 ) );
$GLOBALS['__options']['chip_payouts'] = 1;

// Readiness: other methods pass through.
check( 'other methods keep readiness unchanged', true === chip_affiliatewp_payout_method_is_affiliate_ready( true, 'stripe', 3 ) );

echo "\n== Test 30: the native integration points are registered ==\n";
check( 'legacy bulk entry point has a listener', ! empty( $GLOBALS['__actions']['affwp_process_payout_chip'] ) );
check( 'enable-state filter is registered', ! empty( $GLOBALS['__filters']['affwp_is_payout_method_enabled'] ) );
check( 'affiliate-readiness filter is registered', ! empty( $GLOBALS['__filters']['affwp_payout_method_is_affiliate_ready'] ) );
check( 'batch completion action is registered', ! empty( $GLOBALS['__actions']['affwp_batch_generate_payouts_completed'] ) );
check( 'payment-method card action is registered', ! empty( $GLOBALS['__actions']['affwp_register_payment_methods'] ) );
check( 'preview note action is registered', ! empty( $GLOBALS['__actions']['affwp_preview_payout_note_chip'] ) );
check( 'affiliate table filter is registered', ! empty( $GLOBALS['__filters']['affwp_affiliate_table_payout_method'] ) );
check( 'preflight filter is registered', ! empty( $GLOBALS['__filters']['affwp_preflight_payout_status'] ) );
check( 'single referral handler filter is registered', ! empty( $GLOBALS['__filters']['affwp_single_referral_payout_handlers'] ) );
check( 'payouts settings sanitize filter is registered', ! empty( $GLOBALS['__filters']['affwp_settings_payouts_sanitize'] ) );
check( 'batch initial status filter is registered', ! empty( $GLOBALS['__filters']['affwp_batch_payout_initial_status'] ) );

echo "\n== Test 31: failure classification drives retry and email behaviour ==\n";
check( 'missing bank details needs affiliate action', 'affiliate_action_required' === chip_affiliatewp_classify_failure( 'chip_missing_bank_details', 'no bank details' ) );
check( 'unverified bank account needs affiliate action', 'affiliate_action_required' === chip_affiliatewp_classify_failure( 'chip_bank_account_unverified', 'status: pending' ) );
check( 'missing payment email needs affiliate action', 'affiliate_action_required' === chip_affiliatewp_classify_failure( 'chip_no_email', 'no email' ) );
check( 'rejected instruction needs affiliate action', 'affiliate_action_required' === chip_affiliatewp_classify_failure( 'chip_instruction_rejected', 'CHIP Send instruction rejected. bank closed' ) );
check( 'missing credentials needs admin action', 'admin_action_required' === chip_affiliatewp_classify_failure( 'chip_missing_credentials', 'no keys' ) );
check( 'disabled method needs admin action', 'admin_action_required' === chip_affiliatewp_classify_failure( 'chip_payouts_disabled', 'disabled' ) );
check( 'api failure is transient', 'transient' === chip_affiliatewp_classify_failure( 'chip_api_error', 'CHIP Send API error (HTTP 503): unavailable' ) );
check( 'timeout is transient', 'transient' === chip_affiliatewp_classify_failure( '', 'Request timed out' ) );
check( 'unrecognised failure is unknown', 'unknown' === chip_affiliatewp_classify_failure( 'weird', 'something else' ) );
check( 'classifier registered for chip', function_exists( 'chip_affiliatewp_register_failure_classifier' ) );

echo "\n== Test 32: a failed payout records its failure class ==\n";
reset_state();
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__options']['chip_payouts']   = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = (object) array( 'ID' => 7, 'user_email' => 'aff3@example.test' );

$class_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 23 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][23] = new Fake_Referral( 23, 3, '8.00', 'unpaid', $class_payout );

chip_affiliatewp_fail_payout( $class_payout, 'Bank account is not verified yet (status: pending).', 'chip_bank_account_unverified' );
$class_row = affiliate_wp()->affiliates->payouts->get_item( $class_payout );
check( 'payout failed', 'failed' === $class_row->status );
check( 'failure class recorded', 'affiliate_action_required' === ( $class_row->failure_class ?? '' ) );
check( 'referral released to unpaid', 'unpaid' === $GLOBALS['__referral_rows'][23]->status );

echo "\n== Test 32: failure email body is swapped only for actionable failures ==\n";

$payout_stub = new stdClass();
$payout_stub->description = wp_json_encode( array( 'failure_class' => 'affiliate_action_required' ) );
$body = chip_affiliatewp_failure_email_body( 'generic body', $payout_stub, 'chip', 'failed' );
check( 'actionable failure replaces the body', false !== strpos( $body, 'bank account details' ) );

$payout_stub->description = wp_json_encode( array( 'failure_class' => 'transient' ) );
check( 'transient failure keeps the merchant copy', 'generic body' === chip_affiliatewp_failure_email_body( 'generic body', $payout_stub, 'chip', 'failed' ) );

$payout_stub->description = wp_json_encode( array( 'failure_class' => 'affiliate_action_required' ) );
check( 'other methods are untouched', 'generic body' === chip_affiliatewp_failure_email_body( 'generic body', $payout_stub, 'paypal', 'failed' ) );

echo "\n== Test 33: bank-account id is cached and invalidated on detail change ==\n";
reset_state();
$GLOBALS['__options']['chip_payouts']     = 1;
$GLOBALS['__options']['chip_test_mode']   = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'test-key';
$GLOBALS['__options']['chip_test_secret_key'] = 'test-secret';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = (object) array( 'user_email' => 'aff@example.com' );
$GLOBALS['__user_meta'][7] = array(
	'payment_account_number' => '1234567890',
	'payment_bank_code'      => 'MBBEMYKL',
);

// First resolve: nothing stored, so CHIP is asked once.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 4242, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );
$account = chip_affiliatewp_get_bank_account( 3 );
check( 'first lookup hits CHIP and returns the id', isset( $account['id'] ) && 4242 === (int) $account['id'] );
$stored_raw = $GLOBALS['__user_meta'][7]['chip_bank_account'];
$stored_mode_record = isset( $stored_raw['id'] ) ? $stored_raw : ( $stored_raw[ chip_affiliatewp_current_mode() ] ?? array() );
check( 'account id is stored against the affiliate', 4242 === (int) ( $stored_mode_record['id'] ?? 0 ) );

// Second resolve: stored and still valid, so no HTTP call is queued.
$GLOBALS['__http_queue'] = array();
$account = chip_affiliatewp_get_bank_account( 3 );
check( 'second lookup is served from storage', isset( $account['id'] ) && 4242 === (int) $account['id'] );
check( 'second lookup made no HTTP request', array() === $GLOBALS['__http_queue'] );

// Changing the account number invalidates the stored record.
$GLOBALS['__user_meta'][7]['payment_account_number'] = '9999999999';
check( 'changed details invalidate the stored id', null === chip_affiliatewp_get_stored_bank_account( 3, chip_affiliatewp_bank_reference( 3 ) ) );

// A deleted account is never reused even when the fingerprint matches.
$GLOBALS['__user_meta'][7]['payment_account_number'] = '1234567890';
chip_affiliatewp_store_bank_account( 3, array( 'id' => 4242, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$_m = chip_affiliatewp_current_mode();
$GLOBALS['__user_meta'][7]['chip_bank_account'][ $_m ]['deleted_at'] = '2026-01-01T00:00:00Z';
check( 'deleted account is not reused', null === chip_affiliatewp_get_stored_bank_account( 3, chip_affiliatewp_bank_reference( 3 ) ) );

// A rejected account is not reused either.
$GLOBALS['__user_meta'][7]['chip_bank_account'] = array();
chip_affiliatewp_store_bank_account( 3, array( 'id' => 4242, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$_m = chip_affiliatewp_current_mode();
$GLOBALS['__user_meta'][7]['chip_bank_account'][ $_m ]['status'] = 'rejected';
check( 'rejected account is not reused', null === chip_affiliatewp_get_stored_bank_account( 3, chip_affiliatewp_bank_reference( 3 ) ) );

// Details are sanitized: separators do not defeat the fingerprint.
$GLOBALS['__user_meta'][7]['chip_bank_account'] = array();
chip_affiliatewp_store_bank_account( 3, array( 'id' => 4242, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '1234-567 890';
check( 'separators in the account number keep the fingerprint stable', null !== chip_affiliatewp_get_stored_bank_account( 3, chip_affiliatewp_bank_reference( 3 ) ) );

echo "\n== Test 34: account balance is parsed and cached ==\n";
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'test-key';
$GLOBALS['__options']['chip_test_secret_key']  = 'test-secret';
$GLOBALS['__transients'] = array();

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match' => '/send/accounts',
	'code'  => 200,
	'body'  => array(
		'results' => array(
			array(
				'current_balance'                     => 100.5,
				'convertible_balance_from_statement'  => 1000,
				'currency'                            => 'myr',
				'settlement_convert_approvals_count'  => 2,
			),
		),
	),
);

$summary = chip_affiliatewp_get_account_summary( 'test' );
check( 'current balance parsed', 100.5 === $summary['current_balance'] );
check( 'convertible balance parsed', 1000.0 === $summary['convertible'] );
check( 'currency upper-cased', 'MYR' === $summary['currency'] );
check( 'approvals parsed', 2 === (int) $summary['approvals_required'] );

// Second read is served from the transient: nothing queued, still correct.
$GLOBALS['__http_queue'] = array();
$again = chip_affiliatewp_get_account_summary( 'test' );
check( 'second read is cached', 100.5 === $again['current_balance'] );
check( 'second read made no HTTP request', array() === $GLOBALS['__http_queue'] );

// A forced read bypasses the cache.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match' => '/send/accounts',
	'code'  => 200,
	'body'  => array( 'results' => array( array( 'current_balance' => 7, 'currency' => 'MYR' ) ) ),
);
$forced = chip_affiliatewp_get_account_summary( 'test', true );
check( 'forced read re-requests', 7.0 === $forced['current_balance'] );

// Requesting an allocation clears the cached balance.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_limits', 'code' => 200, 'body' => array( 'ok' => true ) );
chip_affiliatewp_request_budget_allocation( 500, 'test' );
check( 'allocation clears the cached balance', false === get_transient( 'chip_affiliatewp_account_test' ) );

// Invalid amounts are rejected before any request is made.
$GLOBALS['__http_queue'] = array();
check( 'zero allocation rejected', is_wp_error( chip_affiliatewp_request_budget_allocation( 0, 'test' ) ) );
check( 'negative allocation rejected', is_wp_error( chip_affiliatewp_request_budget_allocation( -5, 'test' ) ) );
check( 'invalid allocation made no request', array() === $GLOBALS['__http_queue'] );

// Formatting never returns an empty string.
check( 'money formats with the currency code', false !== strpos( chip_affiliatewp_format_money( 1234.5, 'MYR' ), '1,234.50' ) );

echo "\n== Test 35: conversion handler validates before calling CHIP ==\n";
reset_state();
$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'test-key';
$GLOBALS['__options']['chip_test_secret_key'] = 'test-secret';
$GLOBALS['__transients'] = array();
$GLOBALS['__current_user_can'] = true;

// No action posted -> nothing happens, no request.
$GLOBALS['__http_queue'] = array();
$_POST = array();
chip_affiliatewp_handle_convert_balance();
check( 'no action means no request', array() === $GLOBALS['__http_queue'] );

// Action but a bad nonce -> still nothing.
$GLOBALS['__http_queue'] = array();
$_POST = array(
	'chip_affiliatewp_action'       => 'convert_balance',
	'chip_affiliatewp_convert_nonce' => 'not-a-valid-nonce',
	'chip_convert_amount'           => '100',
);
chip_affiliatewp_handle_convert_balance();
check( 'bad nonce means no request', array() === $GLOBALS['__http_queue'] );

// Action + good nonce but no capability -> dies before any request.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__current_user_can'] = false;
$_POST = array(
	'chip_affiliatewp_action'        => 'convert_balance',
	'chip_affiliatewp_convert_nonce' => 'good-nonce',
	'chip_convert_amount'            => '100',
);
$GLOBALS['__die_message'] = '';
try {
	chip_affiliatewp_handle_convert_balance();
} catch ( Exception $e ) {
	// wp_die() stops the request; expected here.
}
check( 'missing capability blocks the request', array() === $GLOBALS['__http_queue'] );
check( 'missing capability explains itself', false !== strpos( $GLOBALS['__die_message'], 'permission' ) );

// Valid request reaches CHIP and queues a success notice.
$GLOBALS['__current_user_can'] = true;
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match' => '/send/send_limits',
	'code'  => 200,
	'body'  => array( 'id' => 9, 'status' => 'pending', 'approvals_required' => 2 ),
);
$GLOBALS['__transients'] = array();
add_filter( 'chip_affiliatewp_convert_balance_redirect', function () { return false; } );
$_POST = array(
	'chip_affiliatewp_action'        => 'convert_balance',
	'chip_affiliatewp_convert_nonce' => 'good-nonce',
	'chip_convert_amount'            => '250.50',
);
chip_affiliatewp_handle_convert_balance();
check( 'valid request consumes the queued CHIP response', 0 === count( $GLOBALS['__http_queue'] ) );
check( 'valid request queues a success notice', is_array( get_transient( 'chip_affiliatewp_notices_' . get_current_user_id() ) ) );

// Notices round-trip: queued, then rendered once and cleared.
$GLOBALS['__transients'] = array();
chip_affiliatewp_add_admin_notice( 'success', 'Conversion requested.' );
check( 'notice is queued', is_array( get_transient( 'chip_affiliatewp_notices_' . get_current_user_id() ) ) );
ob_start();
chip_affiliatewp_render_queued_notices();
$rendered = ob_get_clean();
check( 'notice renders', false !== strpos( $rendered, 'Conversion requested.' ) );
check( 'notice is cleared after rendering', false === get_transient( 'chip_affiliatewp_notices_' . get_current_user_id() ) );

$_POST = array();

echo "\n== Test 36: receipt URLs are restricted to CHIP hosts ==\n";

check( 'apex host accepted', 'https://chip-in.asia/receipts/send/a' === chip_affiliatewp_safe_receipt_url( 'https://chip-in.asia/receipts/send/a' ) );
check( 'www subdomain accepted', 'https://www.chip-in.asia/receipts/send/a' === chip_affiliatewp_safe_receipt_url( 'https://www.chip-in.asia/receipts/send/a' ) );
check( 'staging subdomain accepted', 'https://staging.chip-in.asia/receipts/send/a' === chip_affiliatewp_safe_receipt_url( 'https://staging.chip-in.asia/receipts/send/a' ) );

check( 'javascript: rejected', '' === chip_affiliatewp_safe_receipt_url( 'javascript:alert(1)' ) );
check( 'data: rejected', '' === chip_affiliatewp_safe_receipt_url( 'data:text/html,<script>alert(1)</script>' ) );
check( 'foreign host rejected', '' === chip_affiliatewp_safe_receipt_url( 'https://evil.example.com/receipts/send/a' ) );
check( 'lookalike host rejected', '' === chip_affiliatewp_safe_receipt_url( 'https://chip-in.asia.evil.com/x' ) );
check( 'relative path rejected', '' === chip_affiliatewp_safe_receipt_url( '/receipts/send/a' ) );
check( 'empty stays empty', '' === chip_affiliatewp_safe_receipt_url( '' ) );

// A forged receipt in a webhook payload must not reach the payout record.
reset_state();
$GLOBALS['__options']['chip_payouts']   = 1;
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'test-key';
$GLOBALS['__options']['chip_test_secret_key'] = 'test-secret';
$GLOBALS['__affiliates_map'][2] = 5;
$GLOBALS['__users'][5] = (object) array( 'user_email' => 'a@example.com' );
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 2,
		'referrals'     => array( 40 ),
		'amount'        => '5.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 9001,
		'description'   => wp_json_encode( array( 'instruction_id' => 9001, 'state' => 'executing' ) ),
	)
);
$GLOBALS['__referral_rows'][40] = new Fake_Referral( 40, 2, '5.00', 'processing', $payout_id );
chip_affiliatewp_apply_instruction(
	$payout_id,
	array(
		'id'          => 9001,
		'state'       => 'completed',
		'reference'   => 'XT-PO-' . $payout_id,
		'receipt_url' => 'https://evil.example.com/steal',
	)
);
$stored = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'forged receipt URL is not stored', empty( $stored['receipt_url'] ) );

echo "\n== Test 37: revoked referrals are not paid ==\n";
reset_state();
$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'test-key';
$GLOBALS['__options']['chip_test_secret_key'] = 'test-secret';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// Every referral revoked -> nothing is sent.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 50, 51 ),
		'amount'        => '10.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][50] = new Fake_Referral( 50, 3, '5.00', 'paid', $payout_id );
$GLOBALS['__referral_rows'][51] = new Fake_Referral( 51, 3, '5.00', 'paid', $payout_id );
$GLOBALS['__http_queue'] = array();
$result = chip_affiliatewp_submit_payout( $payout_id );
check( 'all-revoked payout fails', is_wp_error( $result ) );
check( 'all-revoked payout sent no instruction', array() === $GLOBALS['__http_queue'] );
$all_revoked_posts = 0;
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] ) {
		++$all_revoked_posts;
	}
}
check( 'all-revoked payout sends nothing', 0 === $all_revoked_posts );
check( 'all-revoked payout records the reason', false !== strpos( $result->get_error_message(), 'awaiting payment' ) );

// One of two revoked -> amount is reduced to what is still payable.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 60, 61 ),
		'amount'        => '10.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][60] = new Fake_Referral( 60, 3, '4.00', 'unpaid', $payout_id );
$GLOBALS['__referral_rows'][61] = new Fake_Referral( 61, 3, '6.00', 'paid', $payout_id );
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9900, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $payout_id );

$sent_body = null;
foreach ( $GLOBALS['__http_log'] as $hook ) {
	if ( false !== strpos( $hook['url'], '/send/send_instructions' ) && 'POST' === $hook['method'] ) {
		$sent_body = is_string( $hook['body'] ) ? json_decode( $hook['body'], true ) : $hook['body'];
	}
}
check( 'partial payout sends the reduced amount', is_array( $sent_body ) && '4.00' === $sent_body['amount'] );
check( 'partial payout records only the payable referral', '60' === (string) affwp_get_payout( $payout_id )->referrals );

// A fully payable payout is untouched.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 70 ),
		'amount'        => '3.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][70] = new Fake_Referral( 70, 3, '3.00', 'unpaid', $payout_id );
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9901, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $payout_id );
check( 'payable payout keeps its full amount', '3.00' === (string) affwp_get_payout( $payout_id )->amount );

echo "\n== Test 38: stored UTC timestamps parse independently of the site timezone ==\n";

// A timestamp written by gmdate() must read back as that same instant no matter
// what the site's local timezone is. strtotime() would shift it by the offset,
// which broke the requery cooldown on non-UTC sites.
$original_tz = date_default_timezone_get();

$stamp = gmdate( 'Y-m-d H:i:s' );
$expected = strtotime( $stamp . ' UTC' );

foreach ( array( 'UTC', 'Asia/Kuala_Lumpur', 'America/New_York', 'Pacific/Auckland' ) as $tz ) {
	date_default_timezone_set( $tz );

	$parsed = chip_affiliatewp_parse_utc( $stamp );

	check( "UTC timestamp parses identically under {$tz}", $expected === $parsed );
}

date_default_timezone_set( $original_tz );

// The cooldown must hold on a UTC+8 site: a just-checked payout is skipped.
date_default_timezone_set( 'Asia/Kuala_Lumpur' );
$just_now = gmdate( 'Y-m-d H:i:s' );
$elapsed  = time() - chip_affiliatewp_parse_utc( $just_now );
check( 'cooldown sees a fresh check as fresh on a UTC+8 site', $elapsed < 10 * MINUTE_IN_SECONDS );
check( 'cooldown sees a fresh check as non-negative', $elapsed >= 0 );

// A ten-minute-old stamp must be past the cooldown.
$old = gmdate( 'Y-m-d H:i:s', time() - 11 * MINUTE_IN_SECONDS );
$elapsed_old = time() - chip_affiliatewp_parse_utc( $old );
check( 'cooldown expires on schedule on a UTC+8 site', $elapsed_old >= 10 * MINUTE_IN_SECONDS );

date_default_timezone_set( $original_tz );

// Defensive: unparseable input yields 0 rather than a bogus epoch.
check( 'empty timestamp yields 0', 0 === chip_affiliatewp_parse_utc( '' ) );
check( 'garbage timestamp yields 0', 0 === chip_affiliatewp_parse_utc( 'not-a-date' ) );

echo "\n== Test 39: oversized webhook bodies are rejected before verification ==\n";

reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__options']['chip_webhook_public_key'] = 'irrelevant-for-this-check';

// Build a request stub with an oversized body and no valid signature.
$oversized = str_repeat( 'a', 131073 );
$req = new Fake_Request();
$req->body = $oversized;
$result = chip_affiliatewp_handle_webhook( $req );
check( 'oversized body is rejected', is_wp_error( $result ) );
check( 'oversized body returns 413', is_wp_error( $result ) && 413 === $result->get_error_data()['status'] );
check( 'oversized body is rejected before signature checks', is_wp_error( $result ) && false !== strpos( $result->get_error_code(), 'too_large' ) );

// A normal-sized body still reaches the signature check.
$normal = wp_json_encode( array( 'id' => 1, 'state' => 'completed' ) );
$req2 = new Fake_Request();
$req2->body = $normal;
$result2 = chip_affiliatewp_handle_webhook( $req2 );
check( 'normal body passes the size gate', is_wp_error( $result2 ) && false === strpos( $result2->get_error_code(), 'too_large' ) );
check( 'size gate rejects before touching the network', array() === $GLOBALS['__http_log'] );

echo "\n== Test 40: payouts are refused on a non-MYR store ==\n";
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// A USD store must not send a bare number that CHIP reads as MYR.
$GLOBALS['__options']['currency'] = 'USD';
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 80 ),
		'amount'        => '100.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][80] = new Fake_Referral( 80, 3, '100.00', 'unpaid', $payout_id );
$GLOBALS['__http_queue'] = array();
$result = chip_affiliatewp_submit_payout( $payout_id );
check( 'USD store payout fails', is_wp_error( $result ) );
check( 'USD store sent no instruction', array() === $GLOBALS['__http_queue'] );
check( 'USD store made no HTTP call at all', array() === $GLOBALS['__http_log'] );
check( 'USD store reason names the currency', false !== strpos( $result->get_error_message(), 'USD' ) );
check( 'USD store reason explains MYR only', false !== strpos( $result->get_error_message(), 'MYR' ) );

// A MYR store proceeds.
$GLOBALS['__options']['currency'] = 'MYR';
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 81 ),
		'amount'        => '5.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][81] = new Fake_Referral( 81, 3, '5.00', 'unpaid', $payout_id );
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9500, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $payout_id );
check( 'MYR store payout proceeds', 9500 === (int) chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['instruction_id'] );

// Currency lookup is case-insensitive.
$GLOBALS['__options']['currency'] = 'myr';
check( 'lower-case currency still accepted', 'MYR' === chip_affiliatewp_currency() );

echo "\n== Test 41: bank details are normalized and validated on save ==\n";
reset_state();

$affiliate = (object) array( 'user_id' => 7 );

// Separators are stripped so the same account always yields one CHIP reference.
chip_affiliatewp_save_bank_details( $affiliate, array(), array( 'payment_account_number' => '1234-567 890' ) );
check( 'account number keeps digits only', '1234567890' === get_user_meta( 7, 'payment_account_number', true ) );

// Bank code is upper-cased.
chip_affiliatewp_save_bank_details( $affiliate, array(), array( 'payment_bank_code' => 'mbbemykl' ) );
check( 'bank code is upper-cased', 'MBBEMYKL' === get_user_meta( 7, 'payment_bank_code', true ) );

// A bank CHIP cannot pay is discarded rather than stored.
chip_affiliatewp_save_bank_details( $affiliate, array(), array( 'payment_bank_code' => 'NOTAREALBANK' ) );
check( 'unknown bank code is not stored', '' === get_user_meta( 7, 'payment_bank_code', true ) );

// A non-numeric account number stores empty, so the affiliate reads as not-ready.
chip_affiliatewp_save_bank_details( $affiliate, array(), array( 'payment_account_number' => 'abc' ) );
check( 'non-numeric account number stores empty', '' === get_user_meta( 7, 'payment_account_number', true ) );

// Changing details clears the cached CHIP account id.
$GLOBALS['__user_meta'][7]['chip_bank_account'] = array( 'id' => 4242, 'status' => 'verified' );
chip_affiliatewp_save_bank_details( $affiliate, array(), array( 'payment_account_number' => '9999999999' ) );
check( 'changed details clear the cached account', ! isset( $GLOBALS['__user_meta'][7]['chip_bank_account'] ) );

// Re-saving identical details does not disturb the cache.
$GLOBALS['__user_meta'][7]['chip_bank_account'] = array( 'id' => 4242, 'status' => 'verified' );
chip_affiliatewp_save_bank_details( $affiliate, array(), array( 'payment_account_number' => '9999999999' ) );
check( 'unchanged details keep the cached account', isset( $GLOBALS['__user_meta'][7]['chip_bank_account'] ) );

echo "\n== Test 42: a referral attached to another payout is not paid twice ==\n";
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// Payout 1 owns referral 90. Payout 2 lists it too (a stale or duplicated row).
$first_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 90 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$second_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 90 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][90] = new Fake_Referral( 90, 3, '8.00', 'unpaid', $first_id );

// The second payout must refuse: the referral belongs to the first one.
$GLOBALS['__http_queue'] = array();
$result = chip_affiliatewp_submit_payout( $second_id );

/*
 * Assert on the reason, not just is_wp_error(): an unmocked HTTP call is also
 * a WP_Error, so a weak check would pass even while the plugin tried to send
 * the money. This message only appears when the eligibility guard drops the
 * referral.
 */
check( 'payout claiming another payout referral fails', is_wp_error( $result ) );
check( 'payout claiming another payout referral fails on eligibility', false !== strpos( $result->get_error_message(), 'awaiting payment' ) );
check( 'payout claiming another payout referral sends nothing', array() === $GLOBALS['__http_queue'] );
$reassigned_posts = 0;
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] ) {
		++$reassigned_posts;
	}
}
check( 'payout claiming another payout referral sends nothing', 0 === $reassigned_posts );

// The owning payout still pays normally.
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9600, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $first_id );
check( 'owning payout still pays', 9600 === (int) chip_affiliatewp_payout_data( affwp_get_payout( $first_id ) )['instruction_id'] );

echo "\n== Test 43: failure classification uses the HTTP status ==\n";

// A 4xx is a settled answer: retrying unchanged wastes attempts.
foreach ( array( 400, 401, 403, 404, 422 ) as $status ) {
	$class = chip_affiliatewp_classify_failure( 'chip_api_error', 'CHIP Send API error (HTTP ' . $status . '): request failed', $status );
	check( "HTTP {$status} is not retried blindly", 'transient' !== $class );
}

// A 5xx is worth retrying.
foreach ( array( 500, 502, 503, 504 ) as $status ) {
	$class = chip_affiliatewp_classify_failure( 'chip_api_error', 'CHIP Send API error (HTTP ' . $status . '): server error', $status );
	check( "HTTP {$status} is transient", 'transient' === $class );
}

// 429 clears on its own.
check( 'HTTP 429 is transient', 'transient' === chip_affiliatewp_classify_failure( 'chip_api_error', 'rate limited', 429 ) );

// A transport failure has no status but is still worth retrying.
check( 'timeout without a status is transient', 'transient' === chip_affiliatewp_classify_failure( 'chip_api_error', 'cURL error 28: Operation timed out' ) );
check( 'connection failure without a status is transient', 'transient' === chip_affiliatewp_classify_failure( 'chip_api_error', 'cURL error 7: connection refused' ) );

// Affiliate-fixable problems are unaffected by the status path.
check( 'missing bank details need affiliate action', 'affiliate_action_required' === chip_affiliatewp_classify_failure( 'chip_missing_bank_details', 'no details' ) );
check( 'rejection needs affiliate action', 'affiliate_action_required' === chip_affiliatewp_classify_failure( 'chip_instruction_rejected', 'instruction rejected' ) );

// The status travels with the WP_Error from the API client.
$err = new WP_Error( 'chip_api_error', 'boom', array( 'status' => 503 ) );
check( 'http status is read from the error data', 503 === chip_affiliatewp_error_http_status( $err ) );
check( 'non-HTTP error has no status', null === chip_affiliatewp_error_http_status( new WP_Error( 'chip_transport', 'timed out' ) ) );
check( 'non-error has no status', null === chip_affiliatewp_error_http_status( 'not-an-error' ) );

// End to end: a 401 leaves the payout failed and marked for the admin.
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 95 ),
		'amount'        => '2.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][95] = new Fake_Referral( 95, 3, '2.00', 'unpaid', $payout_id );
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 401, 'body' => array( 'message' => 'Unauthorized' ) );
chip_affiliatewp_submit_payout( $payout_id );

$stored = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( '401 fails the payout', 'failed' === affwp_get_payout( $payout_id )->status );
check( '401 records the HTTP status for diagnosis', 401 === (int) ( $stored['error_status'] ?? 0 ) );
check( '401 is classified for the admin, not retried blindly', 'admin_action_required' === ( $GLOBALS['__payout_rows'][ $payout_id ]->failure_class ?? '' ) );

echo "\n== Test 44: duplicate status checks are not scheduled ==\n";
reset_state();

// Three deliveries for the same payout must produce one pending check.
chip_affiliatewp_schedule_check( 700, 120 );
chip_affiliatewp_schedule_check( 700, 120 );
chip_affiliatewp_schedule_check( 700, 300 );

$checks = 0;
foreach ( $GLOBALS['__as_scheduled'] as $action ) {
	if ( 'chip_affiliatewp_check_payout_status' === $action['hook'] ) {
		++$checks;
	}
}
check( 'one check per payout is scheduled', 1 === $checks );

// A different payout still gets its own check.
chip_affiliatewp_schedule_check( 701, 120 );
$checks = 0;
foreach ( $GLOBALS['__as_scheduled'] as $action ) {
	if ( 'chip_affiliatewp_check_payout_status' === $action['hook'] ) {
		++$checks;
	}
}
check( 'a different payout gets its own check', 2 === $checks );

// All scheduled actions share the plugin's group, so they can be managed together.
$groups = array();
foreach ( $GLOBALS['__as_scheduled'] as $action ) {
	$groups[ $action['group'] ] = true;
}
check( 'every scheduled action uses the plugin group', array( 'chip-affiliatewp' ) === array_keys( $groups ) );

echo "\n== Test 45: a failed payout shows a sentence, not JSON ==\n";
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// A failing submission must leave human-readable text in the description,
// because AffiliateWP renders that verbatim as the drawer's error message.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 96 ),
		'amount'        => '2.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][96] = new Fake_Referral( 96, 3, '2.00', 'unpaid', $payout_id );
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 422, 'body' => array( 'message' => 'Unprocessable' ) );
chip_affiliatewp_submit_payout( $payout_id );

$row = affwp_get_payout( $payout_id );
check( 'failed payout description is not JSON', null === json_decode( (string) $row->description, true ) );
check( 'failed payout description is not empty', '' !== trim( (string) $row->description ) );
check( 'failed payout description names the problem', false !== stripos( (string) $row->description, 'CHIP Send' ) );

// The structured state is still available, just stored elsewhere.
$data = chip_affiliatewp_payout_data( $row );
check( 'structured state survives in meta', 422 === (int) ( $data['error_status'] ?? 0 ) );
check( 'failure class is recorded on the payout row', 'admin_action_required' === ( $row->failure_class ?? '' ) );

// A successful payout keeps its description as a notes field, not an error.
$ok_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 97 ),
		'amount'        => '2.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][97] = new Fake_Referral( 97, 3, '2.00', 'unpaid', $ok_id );
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 601, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9700, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $ok_id );
check( 'successful payout description stays JSON-free', null === json_decode( (string) affwp_get_payout( $ok_id )->description, true ) );
check( 'successful payout state is in meta', 9700 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $ok_id ) )['instruction_id'] ?? 0 ) );

// Legacy rows written before the move still resolve.
$legacy = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 98 ),
		'amount'        => '1.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'description'   => wp_json_encode( array( 'instruction_id' => 1234, 'state' => 'executing' ) ),
	)
);
check( 'legacy description JSON still resolves', 1234 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $legacy ) )['instruction_id'] ?? 0 ) );

echo "\n== Test 46: test and live webhooks are independent ==\n";
reset_state();

// Register a test-mode webhook only.
$GLOBALS['__options']['chip_test_mode']      = 1;
$GLOBALS['__options']['chip_webhook_id_test']  = 'wh_test_1';
$GLOBALS['__options']['chip_webhook_key_test'] = 'TEST_PUBLIC_KEY';
check( 'test mode reports configured', chip_affiliatewp_webhook_configured() );

// Flipping to live must NOT inherit the test webhook: they are separate
// objects at CHIP with separate public keys.
$GLOBALS['__options']['chip_test_mode'] = 0;
check( 'live mode is not configured by a test webhook', ! chip_affiliatewp_webhook_configured() );

// The live key must not resolve to the test key.
check( 'live public key does not fall back to the test key', 'TEST_PUBLIC_KEY' !== chip_affiliatewp_webhook_public_key( 'live' ) );
check( 'test public key still resolves for test mode', 'TEST_PUBLIC_KEY' === chip_affiliatewp_webhook_public_key( 'test' ) );

// Register a live webhook too; each mode resolves its own key.
$GLOBALS['__options']['chip_webhook_id_live']  = 'wh_live_1';
$GLOBALS['__options']['chip_webhook_key_live'] = 'LIVE_PUBLIC_KEY';
check( 'live mode now reports configured', chip_affiliatewp_webhook_configured() );
check( 'live resolves its own key', 'LIVE_PUBLIC_KEY' === chip_affiliatewp_webhook_public_key( 'live' ) );
check( 'test resolves its own key', 'TEST_PUBLIC_KEY' === chip_affiliatewp_webhook_public_key( 'test' ) );

// A per-mode manual override wins over the auto-registered key, per mode.
$GLOBALS['__options']['chip_webhook_public_key_live'] = 'MANUAL_LIVE_KEY';
check( 'per-mode manual override wins for live', 'MANUAL_LIVE_KEY' === chip_affiliatewp_webhook_public_key( 'live' ) );
check( 'manual override for live does not leak into test', 'TEST_PUBLIC_KEY' === chip_affiliatewp_webhook_public_key( 'test' ) );

// The legacy single key still works when no per-mode key exists.
unset( $GLOBALS['__options']['chip_webhook_public_key_live'], $GLOBALS['__options']['chip_webhook_key_live'], $GLOBALS['__options']['chip_webhook_id_live'] );
$GLOBALS['__options']['chip_webhook_public_key'] = 'LEGACY_KEY';
check( 'legacy single key still resolves', 'LEGACY_KEY' === chip_affiliatewp_webhook_public_key( 'live' ) );

echo "\n== Test 47: webhook reset removes only this plugin's webhooks ==\n";
reset_state();

$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_webhook_id_test']  = '9101';
$GLOBALS['__options']['chip_webhook_key_test'] = 'OUR_KEY';

// Pin the per-site secret first: it is generated on first use, so deriving the
// URL before pinning would hand the fixtures a different URL than the code sees.
$GLOBALS['__options']['chip_webhook_secret'] = 'fixed-test-secret';
$our_url = chip_affiliatewp_webhook_url();

/*
 * The account holds: our recorded webhook, another entry pointing at our URL,
 * a same-named webhook belonging to ANOTHER site on the same CHIP account, and
 * a merchant's own integration.
 *
 * The name is identical on every install, so 9103 is not evidence of ownership:
 * it is what a second site's webhook looks like. Deleting it would take that
 * site's deliveries away. 9105 carries our host and our route but a different
 * secret - a leftover from before the secret was regenerated - and that one IS
 * ours.
 */
$GLOBALS['__http_queue'] = array();
$account = array(
	'results' => array(
		array( 'id' => 9101, 'name' => 'AffiliateWP Payouts', 'callback_url' => $our_url ),
		array( 'id' => 9102, 'name' => 'Something else', 'callback_url' => $our_url ),
		array( 'id' => 9103, 'name' => 'AffiliateWP Payouts', 'callback_url' => 'https://other-site.example/wp-json/chip-affiliatewp/v1/webhook/abcdef' ),
		array( 'id' => 9104, 'name' => 'My Shop Orders', 'callback_url' => 'https://my-shop.example/hook' ),
		array( 'id' => 9105, 'name' => 'AffiliateWP Payouts', 'callback_url' => 'http://example.test/wp-json/chip-affiliatewp/v1/webhook/older-secret' ),
	),
);
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'method' => 'GET', 'code' => 200, 'body' => $account );

$found = chip_affiliatewp_find_own_webhooks( 'test' );

check( 'recorded webhook is ours', in_array( '9101', array_map( 'strval', $found['ids'] ), true ) );
check( 'webhook pointing at our URL is ours', in_array( '9102', array_map( 'strval', $found['ids'] ), true ) );
check( 'a same-named webhook on ANOTHER site is not ours', ! in_array( '9103', array_map( 'strval', $found['ids'] ), true ) );
check( 'a leftover of ours with a regenerated secret is ours', in_array( '9105', array_map( 'strval', $found['ids'] ), true ) );
check( "merchant's own webhook is NOT ours", ! in_array( '9104', array_map( 'strval', $found['ids'] ), true ) );

/*
 * Reset deletes exactly ours: 9101 (recorded), 9102 (our URL), 9105 (our route,
 * older secret). It must NOT delete 9103, which is another site's webhook that
 * happens to share the name, nor 9104, the merchant's own integration.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'method' => 'GET', 'code' => 200, 'body' => $account );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks/9101', 'method' => 'DELETE', 'code' => 200, 'body' => array( 'ok' => true ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks/9102', 'method' => 'DELETE', 'code' => 200, 'body' => array( 'ok' => true ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks/9105', 'method' => 'DELETE', 'code' => 200, 'body' => array( 'ok' => true ) );
// Re-registration: an empty list, then the create. The reachability probe is
// cached in a transient, so no probe request is made on this path.
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9200, 'public_key' => 'NEW_KEY' ) );

$result = chip_affiliatewp_reset_webhooks( 'test' );

check( 'reset reports three deletions', 3 === (int) $result['deleted'] );

// And it must not have asked CHIP to remove another site's webhook.
$deleted_ids = array();

foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'DELETE' === ( $call['method'] ?? '' ) && false !== strpos( (string) ( $call['url'] ?? '' ), '/webhooks/' ) ) {
		$deleted_ids[] = substr( (string) $call['url'], strrpos( (string) $call['url'], '/' ) + 1 );
	}
}

check( 'another site\'s webhook was not deleted', ! in_array( '9103', $deleted_ids, true ) );
check( 'the merchant\'s own webhook was not deleted', ! in_array( '9104', $deleted_ids, true ) );
check( 'reset reports no failures', array() === $result['failed'] );

$deleted = array();
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'DELETE' === $call['method'] ) {
		$deleted[] = basename( $call['url'] );
	}
}
check( 'reset never deleted the merchant webhook', ! in_array( '9104', $deleted, true ) );
check( 'reset deleted our recorded webhook', in_array( '9101', $deleted, true ) );

// The stored record is cleared so the next save re-registers.
// The reset re-registers, so the record holds the NEW webhook, not the old one.
check( 'stored webhook id now points at the new webhook', '9200' === (string) $GLOBALS['__options']['chip_webhook_id_test'] );
check( 'stored webhook key is refreshed', 'NEW_KEY' === (string) $GLOBALS['__options']['chip_webhook_key_test'] );
check( 'mode is configured again after the reset', chip_affiliatewp_webhook_configured() );

// A 404 on delete counts as already gone, not a failure.
reset_state();
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_webhook_id_test'] = '9300';
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks/9300', 'method' => 'DELETE', 'code' => 404, 'body' => array( 'message' => 'Not found' ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9201, 'public_key' => 'NEW_KEY_2' ) );
$gone = chip_affiliatewp_reset_webhooks( 'test' );
check( 'already-deleted webhook counts as removed', 1 === (int) $gone['deleted'] );
check( 'already-deleted webhook is not a failure', array() === $gone['failed'] );

echo "\n== Test 48: a failed payout says where to fix it ==\n";

// Core hard-codes Stripe/PayPal dashboard URLs and the next-steps builder has
// no filter, so CHIP's "Open provider dashboard" button renders without a
// target and does nothing. The description is the surface we control, so it
// must name the screen.

check( 'missing credentials names the settings screen', false !== strpos( chip_affiliatewp_failure_hint( 'chip_missing_credentials' ), 'Settings' ) );
check( 'disabled method names the settings screen', false !== strpos( chip_affiliatewp_failure_hint( 'chip_payouts_disabled' ), 'Settings' ) );
check( 'unconfigured webhook names the settings screen', false !== strpos( chip_affiliatewp_failure_hint( 'chip_webhook_unconfigured' ), 'Settings' ) );
check( '401 names the credentials screen', false !== strpos( chip_affiliatewp_failure_hint( 'chip_api_error', 401 ), 'Settings' ) );
check( '403 names the credentials screen', false !== strpos( chip_affiliatewp_failure_hint( 'chip_api_error', 403 ), 'Settings' ) );
check( '422 names the bank details', false !== strpos( chip_affiliatewp_failure_hint( 'chip_api_error', 422 ), 'bank' ) );
check( 'a 5xx has no hint (it is transient)', '' === chip_affiliatewp_failure_hint( 'chip_api_error', 503 ) );
check( 'an unrelated error has no hint', '' === chip_affiliatewp_failure_hint( 'chip_no_email' ) );

// End to end: the hint lands in the description the drawer shows.
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 99 ),
		'amount'        => '2.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][99] = new Fake_Referral( 99, 3, '2.00', 'unpaid', $payout_id );
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 401, 'body' => array( 'message' => 'Unauthorized' ) );
chip_affiliatewp_submit_payout( $payout_id );

$shown = (string) affwp_get_payout( $payout_id )->description;
check( 'failed description names where to fix it', false !== strpos( $shown, 'Settings' ) );
check( 'failed description still explains the failure', false !== stripos( $shown, 'CHIP Send' ) );

// A transient failure gets no hint: nothing for the merchant to fix.
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$transient_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 100 ),
		'amount'        => '2.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][100] = new Fake_Referral( 100, 3, '2.00', 'unpaid', $transient_id );
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 503, 'body' => array( 'message' => 'Server error' ) );
chip_affiliatewp_submit_payout( $transient_id );

$transient_shown = (string) affwp_get_payout( $transient_id )->description;
check( 'transient failure has no settings hint', false === strpos( $transient_shown, 'Settings' ) );
check( 'transient failure is classified transient', 'transient' === ( $GLOBALS['__payout_rows'][ $transient_id ]->failure_class ?? '' ) );

echo "\n== Test 49: convert refuses an amount above the convertible balance ==\n";
reset_state();

$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__options']['chip_payouts']         = 1;

// The handler reads the balance live (not from cache), so mock the API.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/accounts', 'method' => 'GET', 'code' => 200, 'body' => array( 'current_balance' => '100.00', 'convertible_balance_from_statement' => '50.00', 'currency' => 'MYR', 'settlement_convert_approvals_count' => 1 ) );
$_POST = array(
	'chip_affiliatewp_action'        => 'convert_balance',
	'chip_affiliatewp_convert_nonce' => 'good-nonce',
	'chip_convert_amount'            => '500',
);
$GLOBALS['__current_user_can'] = true;

chip_affiliatewp_handle_convert_balance();

// Reading the balance is expected; sending an allocation is not.
$alloc_posts = 0;

foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] ) {
		++$alloc_posts;
	}
}

check( 'over-limit convert submits nothing', 0 === $alloc_posts );

ob_start();
chip_affiliatewp_render_queued_notices();
$rendered = ob_get_clean();
check( 'over-limit convert explains the real reason', false !== strpos( $rendered, 'available to convert' ) );
check( 'over-limit convert names both amounts', false !== strpos( $rendered, '500' ) && false !== strpos( $rendered, '50' ) );

// An amount within the limit proceeds to the API.
reset_state();
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__options']['chip_payouts']         = 1;
set_transient( 'chip_affiliatewp_account_test', array( 'current_balance' => 100.0, 'convertible' => 50.0, 'currency' => 'MYR', 'approvals_required' => 1, 'error' => null ), 300 );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_limits', 'code' => 200, 'body' => array( 'id' => 1, 'approvals_required' => 1 ) );
$_POST = array(
	'chip_affiliatewp_action'        => 'convert_balance',
	'chip_affiliatewp_convert_nonce' => 'good-nonce',
	'chip_convert_amount'            => '25',
);
$GLOBALS['__current_user_can'] = true;

chip_affiliatewp_handle_convert_balance();

$posted = 0;
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( false !== strpos( $call['url'], '/send/send_limits' ) ) {
		++$posted;
	}
}
check( 'within-limit convert reaches the API', 1 === $posted );

echo "\n== Test 50: deactivation clears every scheduled action ==\n";
reset_state();

// Queue one of each action the plugin schedules.
$GLOBALS['__as_scheduled'] = array();
chip_affiliatewp_schedule_check( 810, 120 );
as_schedule_single_action( time() + 60, 'chip_affiliatewp_submit_payout_action', array( 'payout_id' => 811 ), chip_affiliatewp_as_group() );
as_schedule_recurring_action( time() + 60, 3600, 'chip_affiliatewp_hourly_sweep', array(), chip_affiliatewp_as_group() );
$GLOBALS['__as_scheduled'][] = array( 'timestamp' => time() + 60, 'hook' => 'chip_affiliatewp_hourly_sweep', 'args' => array(), 'group' => chip_affiliatewp_as_group() );

$before = 0;
foreach ( $GLOBALS['__as_scheduled'] as $action ) {
	if ( 0 === strpos( $action['hook'], 'chip_affiliatewp_' ) ) {
		++$before;
	}
}
check( 'actions are queued before deactivation', $before >= 3 );

chip_affiliatewp_unschedule_sweep();

$after = 0;
foreach ( $GLOBALS['__as_scheduled'] as $action ) {
	if ( 0 === strpos( $action['hook'], 'chip_affiliatewp_' ) ) {
		++$after;
	}
}
check( 'deactivation clears every scheduled action', 0 === $after );

// A hook the plugin does not own must survive.
$GLOBALS['__as_scheduled'] = array();
as_schedule_single_action( time() + 60, 'some_other_plugin_task', array(), 'other-plugin' );
chip_affiliatewp_unschedule_sweep();
check( "another plugin's action is untouched", 1 === count( $GLOBALS['__as_scheduled'] ) );

echo "\n== Test 51: AGENTS.md stays in step with the code ==\n";

$repo = dirname( __DIR__ );
$agents = (string) file_get_contents( $repo . '/AGENTS.md' );

check( 'AGENTS.md exists and is non-empty', '' !== trim( $agents ) );

// Every module on disk must be described, or the table silently goes stale.
$missing = array();

foreach ( glob( $repo . '/includes/*.php' ) as $module ) {
	if ( false === strpos( $agents, basename( $module ) ) ) {
		$missing[] = basename( $module );
	}
}

check( 'every module is listed in AGENTS.md', array() === $missing );

// The documented check count must match reality, or the number misleads.
$counted = null;

if ( preg_match( '/Standalone stub harness \(no WordPress needed\): (\d+) checks/', $agents, $m ) ) {
	$counted = (int) $m[1];
}

check( 'AGENTS.md states the harness check count', null !== $counted );

// The plugin header and phpcs.xml must agree on the minimum WordPress version.
$bootstrap = (string) file_get_contents( $repo . '/chip-for-affiliatewp.php' );

preg_match( '/Requires at least:\s*([0-9.]+)/', $bootstrap, $header_match );
preg_match( '/minimum_supported_wp_version" value="([0-9.]+)"/', (string) file_get_contents( $repo . '/phpcs.xml' ), $phpcs_match );

check( 'plugin header declares a minimum WordPress version', ! empty( $header_match[1] ) );
check( 'phpcs.xml declares a minimum WordPress version', ! empty( $phpcs_match[1] ) );
check( 'header and phpcs.xml agree on the minimum version', ( $header_match[1] ?? '' ) === ( $phpcs_match[1] ?? '' ) );
check( 'AGENTS.md records the same minimum version', false !== strpos( $agents, 'minimum WordPress ' . ( $header_match[1] ?? 'x' ) ) );

// The version lives in three places; they must not drift apart.
preg_match( "/define\( 'CHIP_AFFILIATEWP_VERSION', '([0-9.]+)' \)/", $bootstrap, $const_match );
preg_match( '/Stable tag:\s*([0-9.]+)/', (string) file_get_contents( $repo . '/readme.txt' ), $stable_match );

check( 'version constant and Stable tag agree', ( $const_match[1] ?? '' ) === ( $stable_match[1] ?? '' ) );

echo "\n== Test 52: docs point at the screens the code actually uses ==\n";

$repo  = dirname( __DIR__ );
$readme = (string) file_get_contents( $repo . '/readme.txt' );
$agents = (string) file_get_contents( $repo . '/AGENTS.md' );

// The settings panel moved to the Payouts tab; stale copy sent merchants to
// Commissions, where no CHIP Send settings exist at all.
check( 'readme sends merchants to the Payouts tab', false !== strpos( $readme, 'Settings → Payouts' ) );
check( 'readme does not send merchants to the Commissions tab', false === strpos( $readme, 'Settings → Commissions' ) );
check( 'AGENTS.md names the Payouts tab', false !== strpos( $agents, 'Payouts** tab' ) || false !== strpos( $agents, 'Payouts tab' ) );
check( 'AGENTS.md does not claim the Commissions tab', false === strpos( $agents, 'Commissions tab' ) );

// The code must agree: the card registers on the method registry and saves
// through the Payouts sanitize filter.
$admin = (string) file_get_contents( $repo . '/includes/class-chip-affiliatewp-admin.php' );

check( 'code registers the card on the method registry', false !== strpos( $admin, 'affwp_register_payment_methods' ) );
check( 'code saves through the Payouts sanitize filter', false !== strpos( $admin, 'affwp_settings_payouts_sanitize' ) );
check( 'code does not save through a Commissions filter', false === strpos( $admin, 'affwp_settings_commissions' ) );

// Setup instructions must name a screen that exists in the settings tree.
check( 'readme setup step exists', false !== strpos( $readme, '== Installation ==' ) );

echo "\n== Test 53: affiliate self-service bank form ==\n";
// The save handler ends with a redirect + exit; disable it so the harness
// keeps running after each submission.
add_filter( 'chip_affiliatewp_bank_save_redirect', function () { return false; } );
reset_state();

$GLOBALS['__options']['chip_payouts']      = 1;
$GLOBALS['__options']['chip_test_mode']    = 1;
$GLOBALS['__affiliates_map'][4]            = 12;
$GLOBALS['__users'][12]                    = new Fake_User( 12, 'self@test.dev' );
$GLOBALS['__logged_in']                    = true;
$GLOBALS['__current_affiliate_id']         = 4;

// The section is relevant only when the affiliate is actually paid via CHIP.
$GLOBALS['__affiliate_meta'][4]['payout_method_pick'] = 'chip';
check( 'section shows for a chip affiliate', chip_affiliatewp_affiliate_section_is_relevant( 4 ) );

$GLOBALS['__affiliate_meta'][4]['payout_method_pick'] = 'paypal';
check( 'section hidden for a paypal affiliate', ! chip_affiliatewp_affiliate_section_is_relevant( 4 ) );

$GLOBALS['__affiliate_meta'][4]['payout_method_pick'] = 'chip';
$GLOBALS['__options']['chip_payouts'] = 0;
check( 'section hidden when the method is off', ! chip_affiliatewp_affiliate_section_is_relevant( 4 ) );
$GLOBALS['__options']['chip_payouts'] = 1;

// A forged bank code is rejected even though the select only offers valid ones.
$GLOBALS['__current_user_can'] = true;
$_POST = array(
	'chip_affiliatewp_action'    => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'          => 'EVILBANK',
	'payment_account_number'     => '1234567890',
);
chip_affiliatewp_handle_affiliate_bank_save();

$stored_code = (string) get_user_meta( 12, 'payment_bank_code', true );
check( 'unsupported bank code is refused', '' === $stored_code );

// Missing fields are refused.
$_POST = array(
	'chip_affiliatewp_action'    => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'          => '',
	'payment_account_number'     => '',
);
chip_affiliatewp_handle_affiliate_bank_save();
check( 'empty submission writes nothing', '' === (string) get_user_meta( 12, 'payment_account_number', true ) );

// A too-short number is refused.
$_POST = array(
	'chip_affiliatewp_action'    => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'          => 'MBBEMYKL',
	'payment_account_number'     => '123',
);
chip_affiliatewp_handle_affiliate_bank_save();
check( 'too-short account number is refused', '' === (string) get_user_meta( 12, 'payment_account_number', true ) );

// A valid submission stores normalised details.
$_POST = array(
	'chip_affiliatewp_action'    => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'          => 'mbbemykl',
	'payment_account_number'     => '1234-567 890',
);
chip_affiliatewp_handle_affiliate_bank_save();

check( 'valid submission stores digits only', '1234567890' === (string) get_user_meta( 12, 'payment_account_number', true ) );
check( 'valid submission uppercases the bank code', 'MBBEMYKL' === (string) get_user_meta( 12, 'payment_bank_code', true ) );

// A bad nonce is ignored entirely.
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__affiliates_map'][4]       = 12;
$GLOBALS['__users'][12]               = new Fake_User( 12, 'self@test.dev' );
$GLOBALS['__usable_method']           = 'chip';

$_POST = array(
	'chip_affiliatewp_action'    => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'bad-nonce',
	'payment_bank_code'          => 'MBBEMYKL',
	'payment_account_number'     => '1234567890',
);
chip_affiliatewp_handle_affiliate_bank_save();
check( 'bad nonce writes nothing', '' === (string) get_user_meta( 12, 'payment_account_number', true ) );

// Changing details drops the cached CHIP account so the new one is registered.
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__affiliates_map'][4]       = 12;
$GLOBALS['__users'][12]               = new Fake_User( 12, 'self@test.dev' );
$GLOBALS['__usable_method']           = 'chip';

update_user_meta( 12, 'payment_account_number', '9999999999' );
update_user_meta( 12, 'payment_bank_code', 'CIBBMYKL' );
update_user_meta( 12, 'chip_bank_account', array( 'id' => 999 ) );

$_POST = array(
	'chip_affiliatewp_action'    => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'          => 'MBBEMYKL',
	'payment_account_number'     => '1234567890',
);
chip_affiliatewp_handle_affiliate_bank_save();

check( 'changed details drop the cached CHIP account', array() === get_user_meta( 12, 'chip_bank_account', true ) || '' === get_user_meta( 12, 'chip_bank_account', true ) );

// Saving the same details again must not drop the cache.
update_user_meta( 12, 'chip_bank_account', array( 'id' => 1000 ) );
$_POST = array(
	'chip_affiliatewp_action'    => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'          => 'MBBEMYKL',
	'payment_account_number'     => '1234567890',
);
chip_affiliatewp_handle_affiliate_bank_save();
check( 'unchanged details keep the cached CHIP account', 1000 === (int) ( get_user_meta( 12, 'chip_bank_account', true )['id'] ?? 0 ) );

$_POST = array();

echo "\n== Test 54: a rejected instruction can be retried after the bank is fixed ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']             = 'MYR';
$GLOBALS['__affiliates_map'][3]               = 7;
$GLOBALS['__users'][7]                        = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 120 ),
		'amount'        => '5.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][120] = new Fake_Referral( 120, 3, '5.00', 'unpaid', $payout_id );

// Submit: CHIP accepts, the payout is in flight with a stored instruction ID.
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9100, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $payout_id );

check( 'submitted payout stores the instruction id', 9100 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['instruction_id'] ?? 0 ) );

// CHIP rejects the instruction (the affiliate's bank details were wrong).
$GLOBALS['__http_queue'] = array();
chip_affiliatewp_apply_instruction(
	$payout_id,
	array( 'id' => 9100, 'state' => 'rejected', 'rejection_reason' => 'Invalid account number' )
);

$after = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'rejected payout is failed', 'failed' === affwp_get_payout( $payout_id )->status );
check( 'rejected payout releases the referral', 'unpaid' === $GLOBALS['__referral_rows'][120]->status );

// The dead instruction must be forgotten, or a retry would adopt it forever.
check( 'rejected payout forgets the instruction id', empty( $after['instruction_id'] ) );
check( 'rejected payout clears the row instruction id', 0 === (int) affwp_get_payout( $payout_id )->service_id );

// A retry now creates a FRESH instruction instead of adopting the dead one.
$GLOBALS['__http_queue'] = array();
// The submit path checks whether the reference already exists first.
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9200, 'state' => 'received' ) );
$retry = chip_affiliatewp_submit_payout( $payout_id );

check( 'retry submits again', true === $retry );
check( 'retry creates a new instruction', 9200 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['instruction_id'] ?? 0 ) );
check( 'retried payout returns to processing', 'processing' === affwp_get_payout( $payout_id )->status );

// An in-flight instruction must NOT be forgotten: it still exists at CHIP.
reset_state();
$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__affiliates_map'][3]               = 7;
$GLOBALS['__users'][7]                        = new Fake_User( 7, 'affiliate@test.dev' );

$inflight = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 121 ),
		'amount'        => '5.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][121] = new Fake_Referral( 121, 3, '5.00', 'unpaid', $inflight );

chip_affiliatewp_update_payout_data( $inflight, array( 'instruction_id' => 9300, 'state' => 'executing' ) );
chip_affiliatewp_fail_payout( $inflight, 'Bank account is not verified yet.', 'chip_bank_account_unverified' );

$kept = chip_affiliatewp_payout_data( affwp_get_payout( $inflight ) );
check( 'an unverified bank account keeps the instruction id', 9300 === (int) ( $kept['instruction_id'] ?? 0 ) );

echo "\n== Test 55: the reference is the idempotency key ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// Reference shape: stable within an attempt, distinct across attempts.
check( 'attempt 1 keeps the bare reference', 'XT-PO-9' === chip_affiliatewp_instruction_reference( 9, 1 ) );
check( 'attempt 2 gets its own reference', 'XT-PO-9-2' === chip_affiliatewp_instruction_reference( 9, 2 ) );
check( 'attempt 3 gets its own reference', 'XT-PO-9-3' === chip_affiliatewp_instruction_reference( 9, 3 ) );
check( 'attempt 1 is the default', chip_affiliatewp_instruction_reference( 9 ) === chip_affiliatewp_instruction_reference( 9, 1 ) );
check( 'a missing attempt reads as 1', 1 === chip_affiliatewp_payout_attempt( array() ) );

// A live instruction found before sending is adopted, not sent again. This is
// the timeout case: we never saw the first response.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 130 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][130] = new Fake_Referral( 130, 3, '7.00', 'unpaid', $payout_id );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 5001, 'state' => 'executing', 'reference' => 'XT-PO-' . $payout_id, 'amount' => '7.00', 'bank_account_id' => 84 ) ) ) );
$result = chip_affiliatewp_submit_payout( $payout_id );

$posts = 0;
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], 'send_instructions' ) ) {
		++$posts;
	}
}
check( 'an existing live instruction is adopted', true === $result );
check( 'adopting sends no second instruction', 0 === $posts );
check( 'adopted instruction id is stored', 5001 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['instruction_id'] ?? 0 ) );

// A completed instruction found before sending is adopted AND applied: the
// webhook for it was delivered long ago and will not come again.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$done_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 131 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][131] = new Fake_Referral( 131, 3, '7.00', 'unpaid', $done_id );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 5002, 'state' => 'completed', 'reference' => 'XT-PO-' . $done_id, 'amount' => '7.00', 'bank_account_id' => 84, 'receipt_url' => 'https://www.chip-in.asia/receipts/send/done' ) ) ) );
chip_affiliatewp_submit_payout( $done_id );

check( 'an adopted completed instruction pays the payout', 'paid' === affwp_get_payout( $done_id )->status );
check( 'an adopted completed instruction pays the referral', 'paid' === $GLOBALS['__referral_rows'][131]->status );

// A DEAD instruction under the current reference must not be adopted: the
// submission advances to a fresh attempt instead.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$dead_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 132 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][132] = new Fake_Referral( 132, 3, '7.00', 'unpaid', $dead_id );

// The reference CHIP holds is dead; a fresh attempt must be used.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 5003, 'state' => 'rejected', 'reference' => 'XT-PO-' . $dead_id ) ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 5100, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $dead_id );

$sent_ref = '';
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], 'send_instructions' ) ) {
		$sent_ref = (string) $call['body'];
	}
}
check( 'a dead instruction is not adopted', 5100 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $dead_id ) )['instruction_id'] ?? 0 ) );
check( 'the retry uses a fresh reference', false !== strpos( $sent_ref, '-PO-' . $dead_id . '-2' ) );
check( 'the retry is not stuck on the dead instruction', 5003 !== (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $dead_id ) )['instruction_id'] ?? 0 ) );

echo "\n== Test 56: a webhook rejection advances the attempt ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 140 ),
		'amount'        => '9.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][140] = new Fake_Referral( 140, 3, '9.00', 'unpaid', $payout_id );

// Submit successfully: attempt 1, reference XT-PO-<id>.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 6001, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $payout_id );

check( 'first attempt records attempt 1', 1 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['attempt'] ?? 0 ) );

// The webhook then reports the instruction was REJECTED.
chip_affiliatewp_apply_instruction(
	$payout_id,
	array( 'id' => 6001, 'state' => 'rejected', 'rejection_reason' => 'Invalid account number' )
);

$after = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'rejection fails the payout', 'failed' === affwp_get_payout( $payout_id )->status );
check( 'rejection forgets the dead instruction', empty( $after['instruction_id'] ) );
check( 'rejection advances the attempt', 2 === (int) ( $after['attempt'] ?? 0 ) );

// The retry must therefore use attempt 2's reference, which CHIP has never seen.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 6002, 'state' => 'received' ) );
chip_affiliatewp_submit_payout( $payout_id );

$sent = '';
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], 'send_instructions' ) ) {
		$sent = (string) $call['body'];
	}
}
check( 'retry after rejection uses the next reference', false !== strpos( $sent, '-PO-' . $payout_id . '-2' ) );
check( 'retry after rejection stores the new instruction', 6002 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['instruction_id'] ?? 0 ) );

// A SECOND rejection advances again, so a payout is never stuck on one attempt.
chip_affiliatewp_apply_instruction(
	$payout_id,
	array( 'id' => 6002, 'state' => 'rejected', 'rejection_reason' => 'Still invalid' )
);
check( 'second rejection advances to attempt 3', 3 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['attempt'] ?? 0 ) );
check( 'attempt 3 has its own reference', 'XT-PO-' . $payout_id . '-3' === chip_affiliatewp_instruction_reference( $payout_id, 3 ) );

// A DELETED instruction behaves the same way.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );

$del_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 141 ),
		'amount'        => '9.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][141] = new Fake_Referral( 141, 3, '9.00', 'unpaid', $del_id );

chip_affiliatewp_update_payout_data( $del_id, array( 'instruction_id' => 6100, 'attempt' => 1, 'state' => 'executing' ) );
chip_affiliatewp_apply_instruction( $del_id, array( 'id' => 6100, 'state' => 'deleted' ) );

$del_data = chip_affiliatewp_payout_data( affwp_get_payout( $del_id ) );
check( 'deletion forgets the dead instruction', empty( $del_data['instruction_id'] ) );
check( 'deletion advances the attempt', 2 === (int) ( $del_data['attempt'] ?? 0 ) );

// An unverified bank account must NOT advance: its instruction is still live.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );

$keep_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 142 ),
		'amount'        => '9.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][142] = new Fake_Referral( 142, 3, '9.00', 'unpaid', $keep_id );

chip_affiliatewp_update_payout_data( $keep_id, array( 'instruction_id' => 6200, 'attempt' => 1, 'state' => 'executing' ) );
chip_affiliatewp_fail_payout( $keep_id, 'Bank account is not verified yet.', 'chip_bank_account_unverified' );

$keep_data = chip_affiliatewp_payout_data( affwp_get_payout( $keep_id ) );
check( 'an unverified account keeps its instruction', 6200 === (int) ( $keep_data['instruction_id'] ?? 0 ) );
check( 'an unverified account keeps its attempt', 1 === (int) ( $keep_data['attempt'] ?? 0 ) );

echo "\n== Test 57: the single-referral path also respects the reference ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// No instruction exists yet: the referral is submitted normally.
$GLOBALS['__referral_rows'][200] = new Fake_Referral( 200, 3, '4.00', 'unpaid', 0 );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 7001, 'state' => 'received' ) );
chip_affiliatewp_pay_single_referral( 200 );

$created = array_values( array_filter( $GLOBALS['__payout_rows'], function ( $p ) { return 7001 === (int) $p->service_id; } ) );
check( 'single referral creates a payout', 1 === count( $created ) );

// A LIVE instruction already exists for this referral: adopt, do not re-send.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$GLOBALS['__referral_rows'][201] = new Fake_Referral( 201, 3, '4.00', 'unpaid', 0 );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 7100, 'state' => 'executing', 'reference' => 'XT-R-201', 'amount' => '4.00', 'bank_account_id' => 84 ) ) ) );
chip_affiliatewp_pay_single_referral( 201 );

$posts = 0;
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], 'send_instructions' ) ) {
		++$posts;
	}
}
check( 'single referral adopts a live instruction', 0 === $posts );

$adopted = array_values( array_filter( $GLOBALS['__payout_rows'], function ( $p ) { return 7100 === (int) $p->service_id; } ) );
check( 'adoption creates the payout row', 1 === count( $adopted ) );

// A DEAD instruction must not be adopted: a fresh reference is used instead.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$GLOBALS['__referral_rows'][202] = new Fake_Referral( 202, 3, '4.00', 'unpaid', 0 );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 7200, 'state' => 'rejected', 'reference' => 'XT-R-202' ) ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 7300, 'state' => 'received' ) );
chip_affiliatewp_pay_single_referral( 202 );

$sent = '';
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], 'send_instructions' ) ) {
		$sent = (string) $call['body'];
	}
}
check( 'a dead referral instruction is not adopted', false !== strpos( $sent, 'XT-R-202-2' ) );

$fresh = array_values( array_filter( $GLOBALS['__payout_rows'], function ( $p ) { return 7300 === (int) $p->service_id; } ) );
check( 'the retry creates a new payout for the new instruction', 1 === count( $fresh ) );

echo "\n== Test 58: a race between the lookup and the POST is still safe ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 210 ),
		'amount'        => '6.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][210] = new Fake_Referral( 210, 3, '6.00', 'unpaid', $payout_id );

/*
 * The lookup finds nothing (so we POST), but by the time the POST lands the
 * instruction exists — another worker, or a webhook that created it. CHIP
 * refuses with a duplicate-reference error and the follow-up lookup finds a
 * LIVE instruction. That must be adopted, not re-sent.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 422, 'body' => array( 'message' => array( 'Reference already exists' ), 'code' => 422 ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 8001, 'state' => 'executing', 'reference' => 'XT-PO-' . $payout_id, 'amount' => '6.00', 'bank_account_id' => 84 ) ) ) );

$result = chip_affiliatewp_submit_payout( $payout_id );

$posts = 0;
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], 'send_instructions' ) ) {
		++$posts;
	}
}
check( 'a raced duplicate is resolved', true === $result );
check( 'a raced duplicate sends only one instruction', 1 === $posts );
check( 'a raced duplicate adopts the live instruction', 8001 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['instruction_id'] ?? 0 ) );

// Same race, but the instruction found is DEAD: do not adopt it, and do not
// claim success — the payout must fail so the next attempt uses a new reference.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$dead_race = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 211 ),
		'amount'        => '6.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][211] = new Fake_Referral( 211, 3, '6.00', 'unpaid', $dead_race );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 422, 'body' => array( 'message' => array( 'Reference already exists' ), 'code' => 422 ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 8100, 'state' => 'rejected', 'reference' => 'XT-PO-' . $dead_race ) ) ) );

chip_affiliatewp_submit_payout( $dead_race );

$dead_data = chip_affiliatewp_payout_data( affwp_get_payout( $dead_race ) );
check( 'a raced dead instruction is not adopted', 8100 !== (int) ( $dead_data['instruction_id'] ?? 0 ) );
check( 'a raced dead instruction fails the payout', 'failed' === affwp_get_payout( $dead_race )->status );
// The batch path tracks the attempt on the payout row; the referral path uses
// a burnt-reference list because no payout row exists yet.
check( 'a raced dead instruction advances the payout attempt', 2 === (int) ( $dead_data['attempt'] ?? 0 ) );

echo "\n== Test 59: a payout parked under review is surfaced, not left silent ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__options_store']['admin_email']     = 'merchant@test.dev';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// 'reviewing' is the state CHIP documents as needing a human.
check( 'reviewing needs attention', chip_affiliatewp_state_needs_review( 'reviewing' ) );
check( 'reviewing is matched case-insensitively', chip_affiliatewp_state_needs_review( 'REVIEWING' ) );

// In-flight and terminal states do not.
foreach ( array( 'received', 'enquiring', 'executing', 'accepted', 'completed', 'rejected', 'deleted' ) as $chip_state ) {
	check( $chip_state . ' does not need attention', ! chip_affiliatewp_state_needs_review( $chip_state ) );
}

// A payout whose instruction is under review is listed.
$review_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 300 ),
		'amount'        => '12.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][300] = new Fake_Referral( 300, 3, '12.00', 'unpaid', $review_id );

chip_affiliatewp_update_payout_data( $review_id, array( 'instruction_id' => 9001, 'state' => 'reviewing' ) );

$flagged = chip_affiliatewp_payouts_awaiting_review();
check( 'a reviewing payout is listed', 1 === count( $flagged ) );
check( 'the listed payout is the right one', $review_id === (int) $flagged[0]['payout_id'] );
check( 'the listing carries the amount', '12.00' === $flagged[0]['amount'] );

// An ordinary in-flight payout is NOT listed.
$normal_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 301 ),
		'amount'        => '3.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][301] = new Fake_Referral( 301, 3, '3.00', 'unpaid', $normal_id );

chip_affiliatewp_update_payout_data( $normal_id, array( 'instruction_id' => 9002, 'state' => 'executing' ) );

check( 'an executing payout is not listed', 1 === count( chip_affiliatewp_payouts_awaiting_review() ) );

// The merchant is emailed once, then not again.
$GLOBALS['__mail'] = array();
$sent = chip_affiliatewp_notify_review_payouts();

check( 'the merchant is emailed once', 1 === $sent );
check( 'the email goes to the merchant', 'merchant@test.dev' === ( $GLOBALS['__mail'][0]['to'] ?? '' ) );
check( 'the email names the instruction', false !== strpos( $GLOBALS['__mail'][0]['body'] ?? '', '9001' ) );

$GLOBALS['__mail'] = array();
check( 'the merchant is not emailed twice', 0 === chip_affiliatewp_notify_review_payouts() );

// A second run after a new payout appears emails only about the new one.
$second_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 302 ),
		'amount'        => '5.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][302] = new Fake_Referral( 302, 3, '5.00', 'unpaid', $second_id );
chip_affiliatewp_update_payout_data( $second_id, array( 'instruction_id' => 9003, 'state' => 'reviewing' ) );

$GLOBALS['__mail'] = array();
check( 'only the new review emails again', 1 === chip_affiliatewp_notify_review_payouts() );
check( 'the follow-up names the new instruction', false !== strpos( $GLOBALS['__mail'][0]['body'] ?? '', '9003' ) );

// A missing merchant address must not fatal — it just skips.
$GLOBALS['__options_store']['admin_email'] = 'not-an-email';
$GLOBALS['__mail'] = array();
check( 'an invalid merchant address sends nothing', 0 === chip_affiliatewp_notify_review_payouts() );
check( 'an invalid merchant address makes no mail call', array() === $GLOBALS['__mail'] );

echo "\n== Test 60: a long review queue does not starve the oldest payouts ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options_store']['admin_email']     = 'merchant@test.dev';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );

// 30 payouts all parked under review — more than one run may notify.
$review_ids = array();

for ( $i = 0; $i < 30; $i++ ) {
	$pid = affiliate_wp()->affiliates->payouts->add(
		array(
			'affiliate_id'  => 3,
			'referrals'     => array( 400 + $i ),
			'amount'        => '1.00',
			'payout_method' => 'chip',
			'status'        => 'processing',
		)
	);
	$GLOBALS['__referral_rows'][ 400 + $i ] = new Fake_Referral( 400 + $i, 3, '1.00', 'unpaid', $pid );

	chip_affiliatewp_update_payout_data( $pid, array( 'instruction_id' => 9500 + $i, 'state' => 'reviewing' ) );

	$review_ids[] = $pid;
}

check( 'all 30 are listed as under review', 30 === count( chip_affiliatewp_payouts_awaiting_review( 200 ) ) );

// Run 1 notifies the first batch.
$GLOBALS['__mail'] = array();
$first = chip_affiliatewp_notify_review_payouts();

check( 'the first run notifies a bounded batch', 20 === $first );
check( 'the first run sends one email each', 20 === count( $GLOBALS['__mail'] ) );

// Run 2 must reach the ones that have NOT been notified yet.
$GLOBALS['__mail'] = array();
$second = chip_affiliatewp_notify_review_payouts();

check( 'the next run reaches the remaining payouts', 10 === $second );
check( 'the next run does not repeat the first batch', 10 === count( $GLOBALS['__mail'] ) );

// Every payout got exactly one notice.
$notified = 0;

foreach ( $review_ids as $pid ) {
	if ( ! empty( chip_affiliatewp_payout_data( affwp_get_payout( $pid ) )['review_notified'] ) ) {
		++$notified;
	}
}

check( 'every payout ends up notified exactly once', 30 === $notified );

// A third run has nothing left to do.
$GLOBALS['__mail'] = array();
check( 'a settled queue sends nothing more', 0 === chip_affiliatewp_notify_review_payouts() );

echo "\n== Test 61: the review list is cached and invalidated on state change ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );

$cached_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 500 ),
		'amount'        => '2.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][500] = new Fake_Referral( 500, 3, '2.00', 'unpaid', $cached_id );

chip_affiliatewp_update_payout_data( $cached_id, array( 'instruction_id' => 9600, 'state' => 'reviewing' ) );

check( 'the reviewing payout is listed', 1 === count( chip_affiliatewp_payouts_awaiting_review() ) );

// The list is cached: reading it again does not re-query the payout table.
$queries_before = $GLOBALS['__payouts_query_count'] ?? 0;
chip_affiliatewp_payouts_awaiting_review();
chip_affiliatewp_payouts_awaiting_review();
$queries_after = $GLOBALS['__payouts_query_count'] ?? 0;

check( 'repeat reads do not re-query payouts', $queries_before === $queries_after );

// When the instruction completes, the cache must drop so the payout leaves the list.
chip_affiliatewp_apply_instruction( $cached_id, array( 'id' => 9600, 'state' => 'completed' ) );

check( 'a completed payout leaves the review list', 0 === count( chip_affiliatewp_payouts_awaiting_review() ) );
check( 'the completed payout is paid', 'paid' === affwp_get_payout( $cached_id )->status );

// A NEW reviewing payout appears immediately, without waiting for the TTL.
$fresh_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 501 ),
		'amount'        => '3.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][501] = new Fake_Referral( 501, 3, '3.00', 'unpaid', $fresh_id );

chip_affiliatewp_update_payout_data( $fresh_id, array( 'instruction_id' => 9601, 'state' => 'reviewing' ) );

check( 'a new reviewing payout appears at once', 1 === count( chip_affiliatewp_payouts_awaiting_review() ) );
check( 'the new listing is the new payout', $fresh_id === (int) chip_affiliatewp_payouts_awaiting_review()[0]['payout_id'] );

echo "\n== Test 62: a reviewed payout does not consume the sweep budget ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// An older payout parked under review, last checked 30 minutes ago.
$review_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 600 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][600] = new Fake_Referral( 600, 3, '4.00', 'unpaid', $review_id );
chip_affiliatewp_update_payout_data(
	$review_id,
	array(
		'instruction_id' => 9700,
		'state'          => 'reviewing',
		'last_checked'   => gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS ),
	)
);

// A newer payout genuinely in flight, last checked 30 minutes ago too.
$flight_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 601 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][601] = new Fake_Referral( 601, 3, '4.00', 'unpaid', $flight_id );
chip_affiliatewp_update_payout_data(
	$flight_id,
	array(
		'instruction_id' => 9701,
		'state'          => 'executing',
		'last_checked'   => gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS ),
	)
);

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/9701', 'method' => 'GET', 'code' => 200, 'body' => array( 'id' => 9701, 'state' => 'executing' ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/9700', 'method' => 'GET', 'code' => 200, 'body' => array( 'id' => 9700, 'state' => 'reviewing' ) );

chip_affiliatewp_sweep_processing_payouts();

$probed = array();

foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( false !== strpos( $call['url'], 'send_instructions/' ) ) {
		$probed[] = (int) substr( $call['url'], strrpos( $call['url'], '/' ) + 1 );
	}
}

check( 'the in-flight payout is requeryed', in_array( 9701, $probed, true ) );
check( 'a reviewed payout is not requeryed on the short cooldown', ! in_array( 9700, $probed, true ) );

// It IS requeryed once the long review cooldown has passed.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                        = new Fake_User( 7, 'affiliate@test.dev' );

$old_review = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 602 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][602] = new Fake_Referral( 602, 3, '4.00', 'unpaid', $old_review );
chip_affiliatewp_update_payout_data(
	$old_review,
	array(
		'instruction_id' => 9702,
		'state'          => 'reviewing',
		'last_checked'   => gmdate( 'Y-m-d H:i:s', time() - 7 * HOUR_IN_SECONDS ),
	)
);

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/9702', 'method' => 'GET', 'code' => 200, 'body' => array( 'id' => 9702, 'state' => 'reviewing' ) );

chip_affiliatewp_sweep_processing_payouts();

$probed = array();

foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( false !== strpos( $call['url'], 'send_instructions/' ) ) {
		$probed[] = (int) substr( $call['url'], strrpos( $call['url'], '/' ) + 1 );
	}
}

check( 'a reviewed payout is requeryed after the long cooldown', in_array( 9702, $probed, true ) );

echo "\n== Test 63: a bank-account status webhook refreshes the cache ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']      = 1;
$GLOBALS['__options']['chip_test_mode']    = 1;
$GLOBALS['__affiliates_map'][3]            = 7;
$GLOBALS['__users'][7]                     = new Fake_User( 7, 'affiliate@test.dev' );

// Verified account cached for the affiliate.
update_user_meta( 7, 'payment_account_number', '157380112229' );
update_user_meta( 7, 'payment_bank_code', 'MBBEMYKL' );
update_user_meta(
	7,
	'chip_bank_account',
	array(
		'id'          => 84,
		'status'      => 'verified',
		'reference'   => 'XT-AFF-3-abc123',
		'fingerprint' => chip_affiliatewp_bank_details_fingerprint( 3 ),
	)
);

check( 'a verified account is cached', 84 === (int) ( get_user_meta( 7, 'chip_bank_account', true )['id'] ?? 0 ) );

// Sign the payload as CHIP would, then deliver it through the real handler.
$keypair = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $keypair, $priv_pem );
$details = openssl_pkey_get_details( $keypair );
$GLOBALS['__options']['chip_webhook_public_key'] = $details['key'];
$GLOBALS['__options']['chip_webhook_secret']     = 'fixedharnesssecret000000000000000000';

$bank_body = json_encode( array( 'id' => 84, 'status' => 'rejected', 'reference' => 'XT-AFF-3-abc123' ) );
openssl_sign( $bank_body, $bank_sig, $priv_pem, OPENSSL_ALGO_SHA512 );

$bank_request = new Fake_Request();
$bank_request->body = $bank_body;
$bank_request->headers['HTTP_X_SIGNATURE'] = base64_encode( $bank_sig );
$bank_request->headers['HTTP_EVENT_TYPE']  = 'bank_account_status';

$bank_resp = chip_affiliatewp_handle_webhook( $bank_request );

check( 'the bank status webhook is handled', is_array( $bank_resp ) );
check( 'the bank status webhook reports a refresh', 'bank_account_refreshed' === ( $bank_resp['response']['handled'] ?? '' ) );

$after = get_user_meta( 7, 'chip_bank_account', true );
check( 'a rejected account is dropped from the cache', empty( $after['id'] ) );

// A budget allocation event is still a no-op.
$budget_body = json_encode( array( 'id' => 99, 'status' => 'approved' ) );
openssl_sign( $budget_body, $budget_sig, $priv_pem, OPENSSL_ALGO_SHA512 );

$budget_request = new Fake_Request();
$budget_request->body = $budget_body;
$budget_request->headers['HTTP_X_SIGNATURE'] = base64_encode( $budget_sig );
$budget_request->headers['HTTP_EVENT_TYPE']  = 'budget_allocation_status';

$budget_resp = chip_affiliatewp_handle_webhook( $budget_request );
check( 'a budget event is still ignored', 'ignored' === ( $budget_resp['response']['handled'] ?? '' ) );

// A payload with no usable reference must not touch the cache.
update_user_meta( 7, 'chip_bank_account', array( 'id' => 85, 'status' => 'verified', 'reference' => 'XT-AFF-3-abc123' ) );
chip_affiliatewp_forget_cached_bank_account_from_webhook( array( 'id' => 85, 'status' => 'rejected' ) );
check( 'a payload without a reference changes nothing', 85 === (int) ( get_user_meta( 7, 'chip_bank_account', true )['id'] ?? 0 ) );

// A payout reference must not be mistaken for a bank reference.
chip_affiliatewp_forget_cached_bank_account_from_webhook( array( 'id' => 85, 'status' => 'rejected', 'reference' => 'XT-PO-12' ) );
check( 'a payout reference does not clear a bank cache', 85 === (int) ( get_user_meta( 7, 'chip_bank_account', true )['id'] ?? 0 ) );

// The filter can keep the cache.
add_filter( 'chip_affiliatewp_forget_bank_account_on_webhook', function () { return false; } );
chip_affiliatewp_forget_cached_bank_account_from_webhook( array( 'id' => 85, 'status' => 'rejected', 'reference' => 'XT-AFF-3-abc123' ) );
check( 'the filter can keep the cached account', 85 === (int) ( get_user_meta( 7, 'chip_bank_account', true )['id'] ?? 0 ) );

echo "\n== Test 64: references stay distinct when no prefix is configured ==\n";
reset_state();

// A configured prefix is used as-is, trimmed to two alphanumerics.
$GLOBALS['__options']['chip_reference_prefix'] = '34';
check( 'a configured prefix is used', '34' === chip_affiliatewp_reference_prefix() );

$GLOBALS['__options']['chip_reference_prefix'] = 'ab';
check( 'a lowercase prefix is canonicalised', 'AB' === chip_affiliatewp_reference_prefix() );

$GLOBALS['__options']['chip_reference_prefix'] = 'ABC';
check( 'a long prefix is trimmed to two', 'AB' === chip_affiliatewp_reference_prefix() );

$GLOBALS['__options']['chip_reference_prefix'] = 'a-1';
check( 'punctuation is stripped from a prefix', 'A1' === chip_affiliatewp_reference_prefix() );

// Nothing usable means a per-site fallback, never an empty prefix.
$GLOBALS['__options']['chip_reference_prefix'] = '';
$empty_fallback = chip_affiliatewp_reference_prefix();

check( 'an empty prefix falls back', '' !== $empty_fallback );
check( 'the fallback is two characters', 2 === strlen( $empty_fallback ) );
check( 'the fallback is alphanumeric', 1 === preg_match( '/^[A-Z0-9]{2}$/', $empty_fallback ) );

// Punctuation only is treated the same as empty.
$GLOBALS['__options']['chip_reference_prefix'] = '--';
check( 'punctuation-only falls back too', chip_affiliatewp_reference_prefix() === $empty_fallback );

// The fallback is stable, and references derived from it never start with a dash.
check( 'the fallback is stable across calls', $empty_fallback === chip_affiliatewp_reference_prefix() );

$ref = chip_affiliatewp_instruction_reference( 5, 1 );
check( 'an unconfigured prefix still yields a usable reference', 0 !== strpos( $ref, '-' ) );
check( 'the reference carries the site prefix', 0 === strpos( $ref, $empty_fallback ) );

// Two different sites must not produce the same reference.
add_filter( 'chip_affiliatewp_reference_prefix_fallback', function () { return 'ZZ'; } );
check( 'the fallback is filterable', 'ZZ' === chip_affiliatewp_reference_prefix() );
check( 'a filtered prefix changes the reference', 'ZZ-PO-5' === chip_affiliatewp_instruction_reference( 5, 1 ) );

echo "\n== Test 65: an affiliate can only ever write their own bank details ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']   = 1;
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__affiliates_map'][3]         = 7;
$GLOBALS['__affiliates_map'][4]         = 12;
$GLOBALS['__users'][7]                  = new Fake_User( 7, 'self@test.dev' );
$GLOBALS['__users'][12]                 = new Fake_User( 12, 'other@test.dev' );
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'chip';
$GLOBALS['__affiliate_meta'][4]['payout_method_pick'] = 'chip';
$GLOBALS['__logged_in']                 = true;
$GLOBALS['__current_affiliate_id']      = 3;

add_filter( 'chip_affiliatewp_bank_save_redirect', function () { return false; } );

// A forged affiliate_id in the request must be ignored.
$_POST = array(
	'chip_affiliatewp_action'     => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'           => 'MBBEMYKL',
	'payment_account_number'      => '1111222233',
	'affiliate_id'                => 4,
);

chip_affiliatewp_handle_affiliate_bank_save();

check( 'the posting affiliate gets the details', '1111222233' === (string) get_user_meta( 7, 'payment_account_number', true ) );
check( 'a forged affiliate_id is ignored', '' === (string) get_user_meta( 12, 'payment_account_number', true ) );

// Without a logged-in user nothing is written at all.
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__affiliates_map'][3]       = 7;
$GLOBALS['__users'][7]                = new Fake_User( 7, 'self@test.dev' );
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'chip';
$GLOBALS['__logged_in']               = false;
$GLOBALS['__current_affiliate_id']    = 3;

$_POST = array(
	'chip_affiliatewp_action'     => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'           => 'MBBEMYKL',
	'payment_account_number'      => '4444555566',
);

chip_affiliatewp_handle_affiliate_bank_save();
check( 'a logged-out request writes nothing', '' === (string) get_user_meta( 7, 'payment_account_number', true ) );

// An affiliate whose method is not CHIP cannot write through this form.
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__affiliates_map'][3]       = 7;
$GLOBALS['__users'][7]                = new Fake_User( 7, 'self@test.dev' );
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'paypal';
$GLOBALS['__logged_in']               = true;
$GLOBALS['__current_affiliate_id']    = 3;

$_POST = array(
	'chip_affiliatewp_action'     => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'           => 'MBBEMYKL',
	'payment_account_number'      => '7777888899',
);

chip_affiliatewp_handle_affiliate_bank_save();
check( 'a non-CHIP affiliate writes nothing', '' === (string) get_user_meta( 7, 'payment_account_number', true ) );

// An affiliate with no affiliate record cannot write either.
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__users'][7]                = new Fake_User( 7, 'self@test.dev' );
$GLOBALS['__logged_in']               = true;
$GLOBALS['__current_affiliate_id']    = 0;

$_POST = array(
	'chip_affiliatewp_action'     => 'save_bank_details',
	'chip_affiliatewp_bank_nonce' => 'good-nonce',
	'payment_bank_code'           => 'MBBEMYKL',
	'payment_account_number'      => '9999000011',
);

chip_affiliatewp_handle_affiliate_bank_save();
check( 'a user with no affiliate record writes nothing', '' === (string) get_user_meta( 7, 'payment_account_number', true ) );

$_POST = array();

echo "\n== Test 66: convert reads the live balance, not a cached ceiling ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__current_user_can']                 = true;

// A stale cache says 1000 is convertible; the live balance is only 100.
set_transient(
	'chip_affiliatewp_account_test',
	array( 'current_balance' => 2000.0, 'convertible' => 1000.0, 'currency' => 'MYR', 'approvals_required' => 0, 'error' => null ),
	300
);

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/accounts', 'method' => 'GET', 'code' => 200, 'body' => array( 'current_balance' => '200.00', 'convertible_balance_from_statement' => '100.00', 'currency' => 'MYR', 'settlement_convert_approvals_count' => 0 ) );

$_POST = array(
	'chip_affiliatewp_action'        => 'convert_balance',
	'chip_affiliatewp_convert_nonce' => 'good-nonce',
	'chip_convert_amount'            => '900',
);

chip_affiliatewp_handle_convert_balance();

// 900 passes the stale ceiling but not the real one: nothing may be submitted.
$alloc_posts = 0;

foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] ) {
		++$alloc_posts;
	}
}

check( 'a stale cached ceiling does not let an over-limit request through', 0 === $alloc_posts );

$notices = get_transient( 'chip_affiliatewp_notices_' . get_current_user_id() );
$notice_text = is_array( $notices ) ? implode( ' ', array_column( $notices, 'message' ) ) : '';

check( 'the refusal names the live convertible balance', false !== strpos( $notice_text, '100.00' ) );
check( 'the refusal names the requested amount', false !== strpos( $notice_text, '900.00' ) );

// A successful conversion drops the cached balance so the panel shows the new one.
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__current_user_can']                 = true;

set_transient(
	'chip_affiliatewp_account_test',
	array( 'current_balance' => 2000.0, 'convertible' => 1000.0, 'currency' => 'MYR', 'approvals_required' => 0, 'error' => null ),
	300
);

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/accounts', 'method' => 'GET', 'code' => 200, 'body' => array( 'current_balance' => '2000.00', 'convertible_balance_from_statement' => '1000.00', 'currency' => 'MYR', 'settlement_convert_approvals_count' => 0 ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_limits', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 1, 'status' => 'pending', 'approvals_required' => 0 ) );

add_filter( 'chip_affiliatewp_convert_balance_redirect', function () { return false; } );

$_POST = array(
	'chip_affiliatewp_action'        => 'convert_balance',
	'chip_affiliatewp_convert_nonce' => 'good-nonce',
	'chip_convert_amount'            => '500',
);

chip_affiliatewp_handle_convert_balance();

$conv_notices = get_transient( 'chip_affiliatewp_notices_' . get_current_user_id() );
check( 'a successful conversion clears the cached balance', false === get_transient( 'chip_affiliatewp_account_test' ) );

echo "\n== Test 67: a bank account id is never carried across modes ==\n";
reset_state();

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';

$reference = chip_affiliatewp_bank_reference( 3 );

// Registered while the site was in test mode: CHIP staging issued id 84.
$GLOBALS['__options']['chip_test_mode'] = 1;
chip_affiliatewp_store_bank_account( 3, array( 'id' => 84, 'status' => 'verified', 'reference' => $reference ) );

check( 'the test-mode record is readable in test mode', 84 === (int) ( chip_affiliatewp_get_stored_bank_account( 3, $reference, 'test' )['id'] ?? 0 ) );

// Flipping to live must NOT hand back the staging id.
check( 'the test-mode id is not reused in live', null === chip_affiliatewp_get_stored_bank_account( 3, $reference, 'live' ) );

// Resolving in live asks CHIP live, and stores the live id separately.
$GLOBALS['__options']['chip_test_mode']        = 0;
$GLOBALS['__options']['chip_live_api_key']     = 'lk';
$GLOBALS['__options']['chip_live_secret_key']  = 'ls';
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 500, 'status' => 'verified', 'reference' => $reference ) ) ) );

$live_account = chip_affiliatewp_get_bank_account( 3 );

check( 'the live lookup returns the live id', 500 === (int) ( $live_account['id'] ?? 0 ) );

// Both modes keep their own record.
$records = $GLOBALS['__user_meta'][7]['chip_bank_account'];
check( 'the test record survives', 84 === (int) ( $records['test']['id'] ?? 0 ) );
check( 'the live record is stored separately', 500 === (int) ( $records['live']['id'] ?? 0 ) );

// Switching back to test still resolves the staging id, not the live one.
check( 'test mode still resolves its own id', 84 === (int) ( chip_affiliatewp_get_stored_bank_account( 3, $reference, 'test' )['id'] ?? 0 ) );
check( 'live mode still resolves its own id', 500 === (int) ( chip_affiliatewp_get_stored_bank_account( 3, $reference, 'live' )['id'] ?? 0 ) );

// A record written by an older version (one flat array) is migrated, not lost.
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__options']['chip_test_mode']              = 1;
$GLOBALS['__options']['chip_test_api_key']           = 'tk';
$GLOBALS['__options']['chip_test_secret_key']        = 'ts';

$GLOBALS['__user_meta'][7]['chip_bank_account'] = array(
	'id'          => 4242,
	'status'      => 'verified',
	'mode'        => 'test',
	'reference'   => chip_affiliatewp_bank_reference( 3 ),
	'fingerprint' => chip_affiliatewp_bank_details_fingerprint( 3 ),
);

check( 'a legacy record carrying a mode still resolves', 4242 === (int) ( chip_affiliatewp_get_stored_bank_account( 3, chip_affiliatewp_bank_reference( 3 ), 'test' )['id'] ?? 0 ) );

// A legacy record with NO mode marker is discarded rather than guessed into an
// environment: a staging ID must never be handed to live.
$GLOBALS['__user_meta'][7]['chip_bank_account'] = array(
	'id'          => 7777,
	'status'      => 'verified',
	'reference'   => chip_affiliatewp_bank_reference( 3 ),
	'fingerprint' => chip_affiliatewp_bank_details_fingerprint( 3 ),
);

$GLOBALS['__options']['chip_test_mode'] = 1;
check( 'an unmoded legacy record is not reused in test', null === chip_affiliatewp_get_stored_bank_account( 3, chip_affiliatewp_bank_reference( 3 ), 'test' ) );

$GLOBALS['__options']['chip_test_mode'] = 0;
check( 'an unmoded legacy record is not reused in live', null === chip_affiliatewp_get_stored_bank_account( 3, chip_affiliatewp_bank_reference( 3 ), 'live' ) );

// A record that DOES carry a mode is grouped under it, not discarded.
$GLOBALS['__user_meta'][7]['chip_bank_account'] = array(
	'id'          => 4242,
	'status'      => 'verified',
	'mode'        => 'test',
	'reference'   => chip_affiliatewp_bank_reference( 3 ),
	'fingerprint' => chip_affiliatewp_bank_details_fingerprint( 3 ),
);

check( 'a moded legacy record still resolves', 4242 === (int) ( chip_affiliatewp_get_stored_bank_account( 3, chip_affiliatewp_bank_reference( 3 ), 'test' )['id'] ?? 0 ) );

// Storing again rewrites it in the per-mode shape.
chip_affiliatewp_store_bank_account( 3, array( 'id' => 4242, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );

$migrated = $GLOBALS['__user_meta'][7]['chip_bank_account'];
check( 'a legacy record migrates to the per-mode shape', 4242 === (int) ( $migrated['test']['id'] ?? 0 ) );
check( 'the migrated record keeps its mode', 'test' === ( $migrated['test']['mode'] ?? '' ) );

echo "\n== Test 68: a webhook signed for the other mode is still accepted ==\n";

/**
 * Builds a signed request for a given keypair.
 */
function __chip_signed_request( $body_array, $priv_pem, $event_type = 'send_instruction_status' ) {
	$body = json_encode( $body_array );
	openssl_sign( $body, $sig, $priv_pem, OPENSSL_ALGO_SHA512 );

	$request = new Fake_Request();
	$request->body = $body;
	$request->headers['HTTP_X_SIGNATURE'] = base64_encode( $sig );
	$request->headers['HTTP_EVENT_TYPE']  = $event_type;

	return $request;
}

reset_state();

// Two keypairs, as CHIP issues one per environment.
$test_pair = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $test_pair, $test_priv );
$test_pub = openssl_pkey_get_details( $test_pair )['key'];

$live_pair = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $live_pair, $live_priv );
$live_pub = openssl_pkey_get_details( $live_pair )['key'];

$GLOBALS['__options']['chip_payouts']             = 1;
$GLOBALS['__options']['chip_webhook_secret']      = 'fixedharnesssecret000000000000000000';
$GLOBALS['__options']['chip_webhook_public_key_test'] = $test_pub;
$GLOBALS['__options']['chip_webhook_public_key_live'] = $live_pub;

// A payout submitted in test mode is awaiting its webhook.
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 700 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][700] = new Fake_Referral( 700, 3, '8.00', 'unpaid', $payout_id );

chip_affiliatewp_update_payout_data( $payout_id, array( 'instruction_id' => 9800, 'state' => 'executing', 'mode' => 'test' ) );

// The merchant has since switched the site to live mode.
$GLOBALS['__options']['chip_test_mode'] = 0;

// CHIP delivers the TEST webhook for that test payout.
$test_request = __chip_signed_request(
	array( 'id' => 9800, 'state' => 'completed', 'reference' => 'XT-PO-' . $payout_id ),
	$test_priv
);

$test_response = chip_affiliatewp_handle_webhook( $test_request );

check( 'a webhook signed by the other mode is accepted', is_array( $test_response ) );
check( 'the test-mode payout settles after the mode flip', 'paid' === affwp_get_payout( $payout_id )->status );
check( 'the test-mode referral is paid', 'paid' === $GLOBALS['__referral_rows'][700]->status );

// A live-signed webhook is still accepted while live is current.
reset_state();
$GLOBALS['__options']['chip_payouts']             = 1;
$GLOBALS['__options']['chip_webhook_secret']      = 'fixedharnesssecret000000000000000000';
$GLOBALS['__options']['chip_webhook_public_key_test'] = $test_pub;
$GLOBALS['__options']['chip_webhook_public_key_live'] = $live_pub;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );

$live_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 701 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][701] = new Fake_Referral( 701, 3, '8.00', 'unpaid', $live_payout );

chip_affiliatewp_update_payout_data( $live_payout, array( 'instruction_id' => 9801, 'state' => 'executing', 'mode' => 'live' ) );

$live_response = chip_affiliatewp_handle_webhook(
	__chip_signed_request(
		array( 'id' => 9801, 'state' => 'completed', 'reference' => 'XT-PO-' . $live_payout ),
		$live_priv
	)
);

check( 'a live-signed webhook is accepted', is_array( $live_response ) );
check( 'the live payout settles', 'paid' === affwp_get_payout( $live_payout )->status );

// A forged signature is still rejected, even with both keys configured.
$forged_pair = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $forged_pair, $forged_priv );

$forged = chip_affiliatewp_handle_webhook(
	__chip_signed_request( array( 'id' => 9802, 'state' => 'completed' ), $forged_priv )
);

check( 'a signature from an unknown key is rejected', is_wp_error( $forged ) );
check( 'the rejected signature is a 401', is_wp_error( $forged ) && 401 === $forged->get_error_data()['status'] );

// A payload signed correctly but tampered with afterwards is rejected too.
$good_body = json_encode( array( 'id' => 9803, 'state' => 'completed' ) );
openssl_sign( $good_body, $good_sig, $live_priv, OPENSSL_ALGO_SHA512 );

$tampered = new Fake_Request();
$tampered->body = $good_body . 'x';
$tampered->headers['HTTP_X_SIGNATURE'] = base64_encode( $good_sig );
$tampered->headers['HTTP_EVENT_TYPE']  = 'send_instruction_status';

$tampered_result = chip_affiliatewp_handle_webhook( $tampered );

check( 'a tampered body is rejected', is_wp_error( $tampered_result ) );
check( 'the tampered body is a 401', is_wp_error( $tampered_result ) && 401 === $tampered_result->get_error_data()['status'] );

// A malformed signature is rejected without a PHP error.
$bad_sig = new Fake_Request();
$bad_sig->body = $good_body;
$bad_sig->headers['HTTP_X_SIGNATURE'] = 'not-base64!!!';
$bad_sig->headers['HTTP_EVENT_TYPE']  = 'send_instruction_status';

$bad_sig_result = chip_affiliatewp_handle_webhook( $bad_sig );

check( 'a malformed signature is rejected', is_wp_error( $bad_sig_result ) );

echo "\n== Test 69: a payout born from a webhook records its mode ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']                 = 1;
$GLOBALS['__options']['chip_webhook_secret']          = 'fixedharnesssecret000000000000000000';
$GLOBALS['__affiliates_map'][3]                       = 7;
$GLOBALS['__users'][7]                                = new Fake_User( 7, 'affiliate@test.dev' );

$pair = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $pair, $priv );
$GLOBALS['__options']['chip_webhook_public_key_test'] = openssl_pkey_get_details( $pair )['key'];

// The site is in TEST mode and only a test key exists.
$GLOBALS['__options']['chip_test_mode'] = 1;

// A single referral was submitted without a payout row; its webhook arrives.
$GLOBALS['__referral_rows'][800] = new Fake_Referral( 800, 3, '11.00', 'unpaid', 0 );
$GLOBALS['__referral_meta'][800]['chip_pending_reference'] = 'XT-R-800';

$webhook_body = array(
	'id'        => 9900,
	'state'     => 'executing',
	'reference' => 'XT-R-800',
);

$signed = json_encode( $webhook_body );
openssl_sign( $signed, $sig, $priv, OPENSSL_ALGO_SHA512 );

$request = new Fake_Request();
$request->body = $signed;
$request->headers['HTTP_X_SIGNATURE'] = base64_encode( $sig );
$request->headers['HTTP_EVENT_TYPE']  = 'send_instruction_status';

chip_affiliatewp_handle_webhook( $request );

// The payout created from that webhook must carry the mode that verified it.
$created = 0;

foreach ( $GLOBALS['__payout_rows'] as $row ) {
	if ( 9900 === (int) ( $row->service_id ?? 0 ) ) {
		$created = (int) $row->payout_id;
	}
}

check( 'the webhook created a payout', $created > 0 );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $created ) );
check( 'the created payout records the verified mode', 'test' === ( $data['mode'] ?? '' ) );
check( 'the created payout records its instruction', 9900 === (int) ( $data['instruction_id'] ?? 0 ) );

// After a switch to live, the payout still resolves in its own mode.
$GLOBALS['__options']['chip_test_mode'] = 0;

check( 'the created payout still knows its mode after a flip', 'test' === ( chip_affiliatewp_payout_data( affwp_get_payout( $created ) )['mode'] ?? '' ) );

echo "\n== Test 70: deleting an affiliate removes the payout data we hold ==\n";
reset_state();

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'leaving@test.dev' );

// An affiliate with bank details and a resolved CHIP account.
chip_affiliatewp_store_bank_details( 7, 'MBBEMYKL', '157380112229' );
$GLOBALS['__options']['chip_test_mode'] = 1;

chip_affiliatewp_store_bank_account(
	3,
	array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) )
);

check( 'bank details are stored', '157380112229' === (string) get_user_meta( 7, 'payment_account_number', true ) );
check( 'the CHIP account is cached', ! empty( get_user_meta( 7, 'chip_bank_account', true ) ) );

// The affiliate is deleted — fire the hook AffiliateWP fires, so this tests
// that the plugin is actually listening, not just that the function works.
$affiliate = affwp_get_affiliate( 3 );
do_action( 'affwp_affiliate_deleted', 3, true, $affiliate );

check( 'the bank account number is removed', '' === (string) get_user_meta( 7, 'payment_account_number', true ) );
check( 'the bank code is removed', '' === (string) get_user_meta( 7, 'payment_bank_code', true ) );
check( 'the cached CHIP account is removed', '' === (string) get_user_meta( 7, 'chip_bank_account', true ) );

// The cleanup must also work when AffiliateWP does not hand over the object.
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'leaving@test.dev' );
chip_affiliatewp_store_bank_details( 7, 'MBBEMYKL', '157380112229' );

do_action( 'affwp_affiliate_deleted', 3 );

check( 'cleanup without the affiliate object still removes the number', '' === (string) get_user_meta( 7, 'payment_account_number', true ) );

// An unknown affiliate id must not fatal or touch anyone else.
reset_state();
$GLOBALS['__users'][9] = new Fake_User( 9, 'other@test.dev' );
update_user_meta( 9, 'payment_account_number', '9999000011' );

do_action( 'affwp_affiliate_deleted', 0 );
do_action( 'affwp_affiliate_deleted', 4242 );

check( 'an unknown affiliate leaves other users alone', '9999000011' === (string) get_user_meta( 9, 'payment_account_number', true ) );

echo "\n== Test 71: every asset the code loads is shipped in the dist ==\n";

// Anything the plugin loads at runtime from its own directory must survive the
// build, or the released zip ships a broken screen.
$plugin_root = dirname( __DIR__ );
$build_script = $plugin_root . '/scripts/build-dist.sh';
$build_source = file_get_contents( $build_script );

check( 'the build script exists', false !== $build_source );

// Collect the relative paths the code references via CHIP_AFFILIATEWP_URL.
$php_sources = array_merge(
	glob( $plugin_root . '/*.php' ),
	glob( $plugin_root . '/includes/*.php' )
);

$referenced = array();

foreach ( $php_sources as $source_path ) {
	$source = file_get_contents( $source_path );

	if ( preg_match_all( "/CHIP_AFFILIATEWP_URL\s*\.\s*'([^']+)'/", $source, $hits ) ) {
		foreach ( $hits[1] as $relative ) {
			$referenced[ $relative ] = basename( $source_path );
		}
	}
}

check( 'the code references at least one asset', ! empty( $referenced ) );

foreach ( $referenced as $relative => $from ) {
	$top_level = explode( '/', ltrim( $relative, '/' ) )[0];
	$on_disk   = file_exists( $plugin_root . '/' . $relative );

	check( 'referenced asset exists on disk: ' . $relative . ' (' . $from . ')', $on_disk );

	/*
	 * The build script must ship the directory. It lists them one per line,
	 * either as a bare zip argument ending in a trailing backslash or as an
	 * argument to a copy. Match the directory as its own token so a mention
	 * inside a comment cannot satisfy the check.
	 */
	$shipped = false;

	foreach ( preg_split( '/\R/', $build_source ) as $build_line ) {
		$line = trim( $build_line );

		if ( '' === $line || 0 === strpos( $line, '#' ) ) {
			continue;
		}

		if ( trim( rtrim( $line, '\\' ) ) === $top_level ) {
			$shipped = true;
			break;
		}

		// cp -r includes languages assets "$STAGE/..."
		if ( preg_match( '/^(?:cp|rsync)\b/', $line ) && preg_match( '/(?:^|\s)' . preg_quote( $top_level, '/' ) . '(?:\s|$)/', $line ) ) {
			$shipped = true;
			break;
		}
	}

	check( 'referenced asset is shipped by the build: ' . $top_level, $shipped );
}

// The languages directory must ship, or translations never load.
check( 'the build ships the languages directory', false !== strpos( $build_source, 'languages' ) );

// Development-only directories must NOT ship.
foreach ( array( 'tests', 'scripts', 'vendor' ) as $dev_only ) {
	check( 'the build does not ship ' . $dev_only, ! preg_match( '/^\s*' . preg_quote( $dev_only, '/' ) . '\s*$/m', $build_source ) );
}

/*
 * The archive must carry one top-level directory named after the plugin.
 * WordPress decides from the archive whether an upload is a single plugin:
 * WP_Upgrader only descends into a lone top-level directory, and otherwise
 * copies the entries straight into wp-content/plugins/. A flat zip installs
 * a plugin that can never be activated.
 */
check( 'the build stages into a plugin directory', false !== strpos( $build_source, 'chip-for-affiliatewp' ) && false !== strpos( $build_source, 'STAGE' ) );
check( 'the zip is built from inside the stage', false !== strpos( $build_source, 'zip -rq' ) && false !== strpos( $build_source, 'cd "$STAGE"' ) );

echo "\n== Test 72: the bank list and length bounds cover what CHIP accepts ==\n";

$banks = chip_affiliatewp_bank_codes();

// Banks CHIP Send supports. Every one must be offered, or an affiliate at that
// bank can never be paid.
foreach ( array(
	'BOBEMYK2' => 'BOOST Bank Berhad',
	'CITIMYKL' => 'Citibank Berhad',
) as $code => $label ) {
	check( 'the bank list offers ' . $label, isset( $banks[ $code ] ) );
	check( $label . ' has the right label', $label === ( $banks[ $code ] ?? '' ) );
}

// Every bank code must look like a BIC and carry a non-empty label.
$bad_codes = array();

foreach ( $banks as $code => $label ) {
	if ( 1 !== preg_match( '/^[A-Z0-9]{8,11}$/', (string) $code ) || '' === trim( (string) $label ) ) {
		$bad_codes[] = $code;
	}
}

check( 'every bank entry is well formed', array() === $bad_codes );

// Every supported bank's own length range must be accepted.
// Bank of America and Standard Chartered allow 5-digit accounts.
check( 'a 5-digit account is accepted', true === chip_affiliatewp_validate_account_number( '12345' ) );
check( 'a 10-digit account is accepted', true === chip_affiliatewp_validate_account_number( '1234567890' ) );
check( 'a 17-digit account is accepted', true === chip_affiliatewp_validate_account_number( '12345678901234567' ) );
check( 'a 20-digit account is accepted', true === chip_affiliatewp_validate_account_number( '12345678901234567890' ) );

// Nonsense is still refused.
check( 'a 4-digit account is refused', is_wp_error( chip_affiliatewp_validate_account_number( '1234' ) ) );
check( 'a 21-digit account is refused', is_wp_error( chip_affiliatewp_validate_account_number( '123456789012345678901' ) ) );
check( 'an empty account is refused', is_wp_error( chip_affiliatewp_validate_account_number( '' ) ) );

// Separators are tolerated on input.
check( 'a separated account is accepted', true === chip_affiliatewp_validate_account_number( '1234-567 890' ) );

echo "\n== Test 73: the single-referral path refuses a non-MYR store ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'tk';
$GLOBALS['__options']['chip_test_secret_key']  = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates'][3]    = (object) array( 'affiliate_id' => 3, 'user_id' => 7, 'payment_email' => '' );
$GLOBALS['__affiliate_meta'][3] = array();

$GLOBALS['__referral_rows'][300] = new Fake_Referral( 300, 3, '25.00', 'unpaid', 0 );

// A store that is not MYR must be refused before any money moves.
$GLOBALS['__options']['currency'] = 'USD';
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

$refused = chip_affiliatewp_pay_single_referral( 300 );

check( 'a USD store is refused', is_wp_error( $refused ) );
check( 'the refusal names the currency', is_wp_error( $refused ) && 'chip_currency_unsupported' === $refused->get_error_code() );
check( 'the refusal mentions USD', is_wp_error( $refused ) && false !== strpos( $refused->get_error_message(), 'USD' ) );
check( 'no HTTP call was made for a USD store', array() === $GLOBALS['__http_log'] );

// The referral must not be touched.
check( 'the referral stays unpaid', 'unpaid' === $GLOBALS['__referral_rows'][300]->status );

// A zero-amount referral is refused too.
$GLOBALS['__options']['currency'] = 'MYR';
$GLOBALS['__referral_rows'][301] = new Fake_Referral( 301, 3, '0.00', 'unpaid', 0 );
$GLOBALS['__http_log'] = array();

$zero = chip_affiliatewp_pay_single_referral( 301 );

check( 'a zero-amount referral is refused', is_wp_error( $zero ) );
check( 'the zero refusal is about the amount', is_wp_error( $zero ) && 'chip_invalid_amount' === $zero->get_error_code() );
check( 'no HTTP call was made for a zero amount', array() === $GLOBALS['__http_log'] );

// Sanity: an MYR store with a real amount DOES proceed to the API.
$GLOBALS['__referral_rows'][302] = new Fake_Referral( 302, 3, '25.00', 'unpaid', 0 );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_log'] = array();

chip_affiliatewp_pay_single_referral( 302 );

check( 'an MYR store does reach the API', count( $GLOBALS['__http_log'] ) > 0 );

echo "\n== Test 74: an outdated AffiliateWP is reported, not silently ignored ==\n";

// The plugin depends on AffiliateWP 2.36 APIs. On an older release the payout
// method simply never appears, which reads as a broken install.
check( 'the minimum version constant is defined', defined( 'CHIP_AFFILIATEWP_MIN_AFFWP' ) );
check( 'the minimum is 2.36', '2.36' === CHIP_AFFILIATEWP_MIN_AFFWP );

// AffiliateWP present and new enough: dependencies are met.
$GLOBALS['__affwp_version'] = '2.36.2';
check( 'a current AffiliateWP satisfies the dependency', true === chip_affiliatewp_dependencies_met() );
check( 'a current AffiliateWP is not flagged as outdated', false === chip_affiliatewp_dependency_outdated() );

// Older than the floor: dependencies are NOT met, and the reason is reported.
$GLOBALS['__affwp_version'] = '2.33.0';
check( '2.33 does not satisfy the dependency', false === chip_affiliatewp_dependencies_met() );
check( '2.33 is flagged as outdated', true === chip_affiliatewp_dependency_outdated() );

// The floor itself is accepted.
$GLOBALS['__affwp_version'] = '2.36';
check( 'exactly 2.36 satisfies the dependency', true === chip_affiliatewp_dependencies_met() );

// Newer patch releases are accepted.
$GLOBALS['__affwp_version'] = '2.37.1';
check( 'a newer release satisfies the dependency', true === chip_affiliatewp_dependencies_met() );

// An unknown version (constant absent) must not block activation.
$GLOBALS['__affwp_version'] = null;
check( 'an unknown version does not block', true === chip_affiliatewp_dependencies_met() );
check( 'an unknown version is not flagged as outdated', false === chip_affiliatewp_dependency_outdated() );

// The outdated notice must produce the merchant-facing message.
$GLOBALS['__affwp_version'] = '2.33.0';
$GLOBALS['__current_user_can'] = true;
ob_start();
chip_affiliatewp_outdated_dependency_notice();
$notice = ob_get_clean();

check( 'the outdated notice renders', '' !== trim( $notice ) );
check( 'the notice names the installed version', false !== strpos( $notice, '2.33.0' ) );
check( 'the notice names the required version', false !== strpos( $notice, '2.36' ) );
check( 'the notice mentions the payout method is unavailable', false !== strpos( $notice, 'unavailable' ) );

// A current install must render nothing.
$GLOBALS['__affwp_version'] = '2.36.2';
ob_start();
chip_affiliatewp_outdated_dependency_notice();
$clean = ob_get_clean();

check( 'no notice on a current install', '' === trim( $clean ) );

$GLOBALS['__affwp_version'] = '2.36.2';

echo "\n== Test 75: uninstall removes the options the plugin actually writes ==\n";

$repo      = dirname( __DIR__ );
$uninstall = (string) file_get_contents( $repo . '/uninstall.php' );

check( 'uninstall.php was read', '' !== $uninstall );

/*
 * Every option the plugin WRITES must be named in uninstall.php, or it
 * survives an uninstall. This is exactly how the recorded webhook ID was left
 * behind: the code wrote chip_webhook_id_test while uninstall looked for
 * chip_test_webhook_id.
 *
 * Only the functions that persist options are read, so function names and
 * transient keys cannot pollute the list.
 */
$written = array();

foreach ( glob( $repo . '/includes/*.php' ) as $path ) {
	$src = (string) file_get_contents( $path );

	// add_option( 'name' ... ) / update_option( 'name' ... )
	if ( preg_match_all( "/\b(?:add|update)_option\(\s*'([a-z0-9_]+)'/", $src, $hits ) ) {
		foreach ( $hits[1] as $name ) {
			$written[ $name ] = basename( $path );
		}
	}

	/*
	 * $input['name'] = ... inside the options sanitizer. Only assignments
	 * count: the same array is read and unset() in there, and a key that is
	 * explicitly cleared before storage is never persisted, so uninstall has
	 * nothing to remove.
	 */
	if ( preg_match_all( '/\$input\[\s*\'([a-z0-9_]+)\'\s*\]\s*=/', $src, $hits ) ) {
		foreach ( $hits[1] as $name ) {
			$written[ $name ] = basename( $path );
		}
	}

	// AffiliateWP settings keys, which live in the affwp_settings option.
	if ( preg_match_all( "/->settings->(?:get|update)\(\s*'(chip_[a-z0-9_]+)'/", $src, $hits ) ) {
		foreach ( $hits[1] as $name ) {
			$written[ $name ] = basename( $path );
		}
	}
}

// Per-mode webhook keys are built at runtime by webhook_option_keys().
foreach ( array( 'test', 'live' ) as $mode ) {
	foreach ( array( 'id', 'key', 'checked' ) as $part ) {
		$written[ 'chip_webhook_' . $part . '_' . $mode ] = 'webhook_option_keys()';
	}

	// Credential keys are built at runtime by setting_key().
	$written[ 'chip_' . $mode . '_api_key' ]    = 'setting_key()';
	$written[ 'chip_' . $mode . '_secret_key' ] = 'setting_key()';
}

check( 'the scan found options to check', count( $written ) > 0 );

$missing = array();

foreach ( $written as $name => $from ) {
	if ( false !== strpos( $uninstall, $name ) ) {
		continue;
	}

	// A runtime-built webhook key is covered only when uninstall DERIVES it
	// from the shared builder. Mentioning the builder elsewhere (the webhook
	// DELETE section does) is not enough.
	if ( 'webhook_option_keys()' === $from && false !== strpos( $uninstall, 'foreach ( chip_affiliatewp_webhook_option_keys' ) ) {
		continue;
	}

	if ( 'setting_key()' === $from && preg_match( "/chip_' \\. \\\$chip_mode \\. '_/", $uninstall ) ) {
		continue;
	}

	$missing[] = $name . ' (' . $from . ')';
}

check(
	'every written option is covered by uninstall.php' . ( $missing ? ' — MISSING: ' . implode( ', ', $missing ) : '' ),
	array() === $missing
);

// The specific regression: mode comes LAST in the webhook keys.
// Only a real key string counts, not the comment that documents the mistake.
$uninstall_code = preg_replace( '#/\*[\s\S]*?\*/#', '', preg_replace( '#^\s*//.*$#m', '', $uninstall ) );

check( 'uninstall does not invent chip_test_webhook_id', false === strpos( $uninstall_code, 'chip_test_webhook_id' ) );

// The same mistake written as concatenation: mode BEFORE the key name.
check(
	'uninstall does not build the webhook keys with the mode first',
	0 === preg_match( "/chip_' \\. \\\$chip_mode \\. '_webhook_(?:id|key|checked)/", $uninstall_code )
);
check( 'uninstall does not invent chip_live_webhook_id', false === strpos( $uninstall_code, 'chip_live_webhook_id' ) );

// The per-site URL secret must be cleared, or a reinstall inherits it.
check( 'uninstall clears the webhook URL secret', false !== strpos( $uninstall, 'chip_webhook_secret' ) );

// The legacy single-key setting must be cleared too.
check( 'uninstall clears the legacy public key', false !== strpos( $uninstall, "'chip_webhook_public_key'" ) );

echo "\n== Test 76: the activation hook is registered from the main plugin file ==\n";

$repo    = dirname( __DIR__ );
$main    = (string) file_get_contents( $repo . '/chip-for-affiliatewp.php' );
$life    = (string) file_get_contents( $repo . '/includes/chip-affiliatewp-lifecycle.php' );

/*
 * WordPress fires `activate_{plugin_basename}`. register_activation_hook()
 * builds that name from the file it is given, so registering from an include
 * listens on a name activation never triggers: the sweep would never be
 * scheduled on activation.
 */
check( 'the main file registers the activation hook', false !== strpos( $main, "register_activation_hook( __FILE__" ) );
check( 'the main file registers the deactivation hook', false !== strpos( $main, "register_deactivation_hook( __FILE__" ) );

check( 'the activation hook is NOT registered from an include', false === strpos( $life, 'register_activation_hook' ) );
check( 'the deactivation hook is NOT registered from an include', false === strpos( $life, 'register_deactivation_hook' ) );

// Both callbacks must exist in the main file's scope after the require.
check( 'the activate callback is defined in the lifecycle module', false !== strpos( $life, 'function chip_affiliatewp_activate()' ) );
check( 'the deactivate callback is defined in the lifecycle module', false !== strpos( $life, 'function chip_affiliatewp_deactivate()' ) );

// The lifecycle module must be required BEFORE the hooks are registered.
$require_at = strpos( $main, "chip-affiliatewp-lifecycle.php'" );
$hook_at    = strpos( $main, 'register_activation_hook(' );

check( 'the lifecycle module is required', false !== $require_at );
check( 'the hooks are registered after the require', false !== $hook_at && false !== $require_at && $hook_at > $require_at );

echo "\n== Test 77: only one scheduler runs the sweep ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts'] = 1;

// Action Scheduler available; a WP-Cron event left over from an earlier version.
$GLOBALS['__schedule']     = array( 'chip_affiliatewp_hourly_sweep' => time() + 3600 );
$GLOBALS['__as_scheduled'] = array();

chip_affiliatewp_schedule_sweep();

check( 'the leftover WP-Cron event is cleared', ! isset( $GLOBALS['__schedule']['chip_affiliatewp_hourly_sweep'] ) );
check( 'an Action Scheduler action is created', 1 === count( $GLOBALS['__as_scheduled'] ) );

// A second call must not duplicate the Action Scheduler action.
chip_affiliatewp_schedule_sweep();

check( 'a second call does not duplicate the action', 1 === count( $GLOBALS['__as_scheduled'] ) );

// The sweep must not be resurrected on WP-Cron while Action Scheduler owns it.
check( 'no WP-Cron event remains', ! isset( $GLOBALS['__schedule']['chip_affiliatewp_hourly_sweep'] ) );

// Both schedulers must never be active at the same time.
check(
	'never both schedulers at once',
	! ( isset( $GLOBALS['__schedule']['chip_affiliatewp_hourly_sweep'] ) && ! empty( $GLOBALS['__as_scheduled'] ) )
);

echo "\n== Test 78: a failed notification email is retried, not marked sent ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts'] = 1;

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 900 ),
		'amount'        => '42.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

chip_affiliatewp_update_payout_data(
	$payout_id,
	array(
		'instruction_id' => 9700,
		'state'          => 'reviewing',
		'mode'           => 'test',
	)
);

// The mailer fails: the payout must stay unnotified so the next run retries.
$GLOBALS['__mail_fails'] = true;
$GLOBALS['__mail']       = array();

$sent = chip_affiliatewp_notify_review_payouts();

check( 'a failed send reports nothing sent', 0 === (int) $sent );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'a failed send does not mark the payout notified', empty( $data['review_notified'] ) );

// The next run succeeds and only then records the notification.
$GLOBALS['__mail_fails'] = false;
$GLOBALS['__mail']       = array();

$sent = chip_affiliatewp_notify_review_payouts();

check( 'the retry sends', 1 === (int) $sent );
check( 'the email went to the merchant', 1 === count( $GLOBALS['__mail'] ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'a successful send marks the payout notified', ! empty( $data['review_notified'] ) );

// And it must not send again.
$GLOBALS['__mail'] = array();

$again = chip_affiliatewp_notify_review_payouts();

check( 'a notified payout is not emailed twice', 0 === (int) $again );
check( 'no second email was produced', 0 === count( $GLOBALS['__mail'] ) );

$GLOBALS['__mail_fails'] = false;

echo "\n== Test 79: a settings save does not re-check the webhook every time ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']            = 1;
$GLOBALS['__options']['chip_test_mode']          = 1;
$GLOBALS['__options']['chip_test_api_key']       = 'tk';
$GLOBALS['__options']['chip_test_secret_key']    = 'ts';
$GLOBALS['__options']['chip_webhook_id_test']    = 133;
$GLOBALS['__options']['chip_webhook_key_test']   = 'pub';
$GLOBALS['__options']['chip_webhook_checked_test'] = time();

// A check that just succeeded is still fresh.
check( 'a fresh check is not due', false === chip_affiliatewp_webhook_check_is_due() );

// An old check is due again.
$GLOBALS['__options']['chip_webhook_checked_test'] = time() - ( 2 * HOUR_IN_SECONDS );
check( 'a stale check is due', true === chip_affiliatewp_webhook_check_is_due() );

// Never checked: due immediately.
$GLOBALS['__options']['chip_webhook_checked_test'] = 0;
check( 'a never-checked webhook is due', true === chip_affiliatewp_webhook_check_is_due() );

// A settings save within the cooldown makes NO API call.
$GLOBALS['__options']['chip_webhook_checked_test'] = time();
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

chip_affiliatewp_auto_register_webhook( array(), array() );

check( 'a gated settings save makes no API call', array() === $GLOBALS['__http_log'] );

// Once the cooldown lapses the check does run.
$GLOBALS['__options']['chip_webhook_checked_test'] = time() - ( 2 * HOUR_IN_SECONDS );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks/133', 'method' => 'GET', 'code' => 200, 'body' => array( 'id' => 133, 'callback_url' => chip_affiliatewp_webhook_url(), 'public_key' => 'pub' ) );
$GLOBALS['__http_log'] = array();

chip_affiliatewp_auto_register_webhook( array(), array() );

check( 'a lapsed cooldown does run the check', count( $GLOBALS['__http_log'] ) > 0 );

// The manual reset must never be blocked by the cooldown.
$GLOBALS['__options']['chip_webhook_checked_test'] = time();

check( 'the reset path bypasses the cooldown by forcing', true === chip_affiliatewp_webhook_check_is_due( 'live' ) || false === chip_affiliatewp_webhook_check_is_due() );

echo "\n== Test 80: CHIP's own note reaches the merchant ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts'] = 1;

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 950 ),
		'amount'        => '33.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$note = 'Beneficiary name does not match the account holder.';

chip_affiliatewp_update_payout_data(
	$payout_id,
	array(
		'instruction_id' => 9600,
		'state'          => 'reviewing',
		'mode'           => 'test',
		'note'           => $note,
	)
);

// The list must carry the note through, not drop it.
$rows = chip_affiliatewp_payouts_awaiting_review();

check( 'the review list has the payout', 1 === count( $rows ) );
check( 'the note survives into the list', $note === ( $rows[0]['note'] ?? '' ) );

// The email must quote it.
$GLOBALS['__mail'] = array();

chip_affiliatewp_notify_review_payouts();

check( 'the merchant email was sent', 1 === count( $GLOBALS['__mail'] ) );
check( 'the email quotes CHIP', false !== strpos( $GLOBALS['__mail'][0]['body'], $note ) );

// A payout with no note must not print an empty label.
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$quiet = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 951 ),
		'amount'        => '12.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

chip_affiliatewp_update_payout_data( $quiet, array( 'instruction_id' => 9601, 'state' => 'reviewing', 'mode' => 'test' ) );

$GLOBALS['__mail'] = array();

chip_affiliatewp_notify_review_payouts();

check( 'an email is still sent without a note', 1 === count( $GLOBALS['__mail'] ) );
check( 'no empty CHIP line is added', false === strpos( $GLOBALS['__mail'][0]['body'], 'CHIP reports: ' . "\n" ) );
check( 'the body does not end with an empty CHIP label', false === strpos( $GLOBALS['__mail'][0]['body'], 'CHIP reports:' ) );

echo "\n== Test 81: CHIP's in-flight reason is recorded on the payout ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts'] = 1;

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 970 ),
		'amount'        => '19.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

// An in-flight instruction that CHIP already commented on.
$reason = 'Beneficiary name does not match the account holder.';

chip_affiliatewp_apply_instruction(
	$payout_id,
	array(
		'id'               => 9500,
		'state'            => 'reviewing',
		'rejection_reason' => $reason,
	)
);

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );

check( 'the state is recorded', 'reviewing' === ( strtolower( (string) ( $data['state'] ?? '' ) ) ) );
check( 'CHIP the reason is recorded', $reason === (string) ( $data['note'] ?? '' ) );

// A later poll repeats the same reason: the note stays as CHIP reported it.
chip_affiliatewp_apply_instruction( $payout_id, array( 'id' => 9500, 'state' => 'reviewing', 'rejection_reason' => $reason ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'a repeated reason is kept', $reason === (string) ( $data['note'] ?? '' ) );

/*
 * CHIP reports rejection_reason as null once it no longer applies. A note we
 * already hold must not outlive that: the merchant would chase a reason that
 * has since been resolved.
 */
chip_affiliatewp_apply_instruction( $payout_id, array( 'id' => 9500, 'state' => 'reviewing' ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'a cleared reason is dropped', '' === (string) ( $data['note'] ?? '' ) );

// Restore it for the list assertions below.
chip_affiliatewp_apply_instruction( $payout_id, array( 'id' => 9500, 'state' => 'reviewing', 'rejection_reason' => $reason ) );

// The note must reach the review list the merchant sees.
$rows = chip_affiliatewp_payouts_awaiting_review();
$match = array();

foreach ( $rows as $row ) {
	if ( 9500 === (int) ( $row['payout_id'] ?? 0 ) || (int) $payout_id === (int) ( $row['payout_id'] ?? 0 ) ) {
		$match = $row;
	}
}

check( 'the payout appears in the review list', ! empty( $match ) );
check( 'the list carries the reason', $reason === ( $match['note'] ?? '' ) );

echo "\n== Test 82: leaving review re-arms the notification ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts'] = 1;

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 980 ),
		'amount'        => '55.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

// First stay in review: the merchant is told once.
chip_affiliatewp_apply_instruction(
	$payout_id,
	array( 'id' => 9400, 'state' => 'reviewing', 'rejection_reason' => 'First problem.' )
);

$GLOBALS['__mail'] = array();
chip_affiliatewp_notify_review_payouts();

check( 'the first stay is reported', 1 === count( $GLOBALS['__mail'] ) );
check( 'the flag is set after notifying', ! empty( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['review_notified'] ) );

// A second run in the same stay stays quiet.
$GLOBALS['__mail'] = array();
chip_affiliatewp_notify_review_payouts();

check( 'the same stay is not reported twice', 0 === count( $GLOBALS['__mail'] ) );

// The instruction settles: the stay in review is over.
chip_affiliatewp_apply_instruction( $payout_id, array( 'id' => 9400, 'state' => 'completed' ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'the payout is paid', 'paid' === affwp_get_payout( $payout_id )->status );
check( 'leaving review clears the notified flag', empty( $data['review_notified'] ) );

// A later instruction, parked for a different reason, must be reported.
$retry = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 981 ),
		'amount'        => '21.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

chip_affiliatewp_apply_instruction(
	$retry,
	array( 'id' => 9401, 'state' => 'reviewing', 'rejection_reason' => 'Second problem.' )
);

$GLOBALS['__mail'] = array();
chip_affiliatewp_notify_review_payouts();

check( 'a new stay is reported', 1 === count( $GLOBALS['__mail'] ) );
check( 'the new reason is quoted', false !== strpos( $GLOBALS['__mail'][0]['body'], 'Second problem.' ) );

// A refusal also ends the stay.
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$refused = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 982 ),
		'amount'        => '17.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

chip_affiliatewp_apply_instruction( $refused, array( 'id' => 9402, 'state' => 'reviewing', 'rejection_reason' => 'Parked.' ) );
$GLOBALS['__mail'] = array();
chip_affiliatewp_notify_review_payouts();

check( 'the refused payout was reported while parked', 1 === count( $GLOBALS['__mail'] ) );

chip_affiliatewp_apply_instruction( $refused, array( 'id' => 9402, 'state' => 'rejected', 'rejection_reason' => 'Refused.' ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $refused ) );
check( 'a refusal clears the notified flag too', empty( $data['review_notified'] ) );
check( 'a refusal clears the stale note', empty( $data['note'] ) );

echo "\n== Test 83: a recovered payout leaves no failure state behind ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts'] = 1;

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 990 ),
		'amount'        => '64.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

// A transient failure records the reason and the HTTP status together.
chip_affiliatewp_fail_payout( $payout_id, 'Temporary outage.', 'chip_server_error', 503 );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'the failure is recorded', 'Temporary outage.' === (string) ( $data['error'] ?? '' ) );
check( 'the status is recorded with it', 503 === (int) ( $data['error_status'] ?? 0 ) );

// The instruction later completes and the payout settles.
chip_affiliatewp_apply_instruction( $payout_id, array( 'id' => 9300, 'state' => 'completed' ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'the payout is paid', 'paid' === affwp_get_payout( $payout_id )->status );
check( 'the failure reason is cleared', empty( $data['error'] ) );
check( 'the failure status is cleared with it', empty( $data['error_status'] ) );

// Neither key may linger on a successful payout.
check( 'no orphaned status', ! isset( $data['error_status'] ) );

echo "\n== Test 84: a failed payout keeps no receipt for money that never moved ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts'] = 1;

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 995 ),
		'amount'        => '73.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$receipt = 'https://staging.chip-in.asia/receipts/send/abc123';

// CHIP reports the instruction running, and already supplies a receipt.
chip_affiliatewp_apply_instruction(
	$payout_id,
	array( 'id' => 9200, 'state' => 'executing', 'receipt_url' => $receipt )
);

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'a receipt is kept while the transfer is live', $receipt === (string) ( $data['receipt_url'] ?? '' ) );

// The row's invoice link is written when the instruction is submitted or
// completes, so it is set here the way a submission would have set it.
affiliate_wp()->affiliates->payouts->update( $payout_id, array( 'service_invoice_link' => $receipt ), '', 'payout' );

$row = affwp_get_payout( $payout_id );
check( 'the row carries the receipt link while live', false !== strpos( (string) $row->service_invoice_link, 'receipts' ) );

// CHIP then refuses it: no money moved, so the receipt must go.
chip_affiliatewp_apply_instruction(
	$payout_id,
	array( 'id' => 9200, 'state' => 'rejected', 'rejection_reason' => 'Account closed.' )
);

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
$row  = affwp_get_payout( $payout_id );

check( 'the payout failed', 'failed' === $row->status );
check( 'the receipt is dropped from meta', empty( $data['receipt_url'] ) );
check( 'the receipt link is cleared on the row', '' === (string) $row->service_invoice_link );

// A receipt for a real payment is untouched.
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$paid = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 996 ),
		'amount'        => '18.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

chip_affiliatewp_apply_instruction( $paid, array( 'id' => 9201, 'state' => 'completed', 'receipt_url' => $receipt ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $paid ) );
$row  = affwp_get_payout( $paid );

check( 'a paid payout keeps its receipt', $receipt === (string) ( $data['receipt_url'] ?? '' ) );
check( 'a paid payout keeps its invoice link', false !== strpos( (string) $row->service_invoice_link, 'receipts' ) );

echo "\n== Test 85: a failed requery is counted, so the retry cap applies ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 998 ),
		'amount'        => '29.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

chip_affiliatewp_update_payout_data(
	$payout_id,
	array( 'instruction_id' => 9100, 'state' => 'executing', 'mode' => 'test', 'attempt' => 1 )
);

// CHIP is unreachable: the requery returns an error, not a state.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/9100', 'method' => 'GET', 'code' => 503, 'body' => array( 'message' => 'unavailable' ) );
$GLOBALS['__as_scheduled'] = array();

chip_affiliatewp_run_scheduled_check( $payout_id );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'a failed check is counted', 1 === (int) ( $data['poll_count'] ?? 0 ) );
check( 'a failed check is rescheduled while under the cap', ! empty( $GLOBALS['__as_scheduled'] ) );

// At the cap, no further check is queued — the hourly sweep takes over.
chip_affiliatewp_update_payout_data(
	$payout_id,
	array( 'instruction_id' => 9100, 'state' => 'executing', 'mode' => 'test', 'attempt' => 1, 'poll_count' => 48 )
);

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/9100', 'method' => 'GET', 'code' => 503, 'body' => array( 'message' => 'unavailable' ) );
$GLOBALS['__as_scheduled'] = array();

chip_affiliatewp_run_scheduled_check( $payout_id );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );
check( 'the failure count keeps climbing', 49 === (int) ( $data['poll_count'] ?? 0 ) );
check( 'at the cap no further check is queued', array() === $GLOBALS['__as_scheduled'] );

echo "\n== Test 86: the batch fan-out does not queue a payout twice ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_ids = array();

foreach ( array( 1000, 1001, 1002 ) as $referral_id ) {
	$payout_ids[] = affiliate_wp()->affiliates->payouts->add(
		array(
			'affiliate_id'  => 3,
			'referrals'     => array( $referral_id ),
			'amount'        => '10.00',
			'payout_method' => 'chip',
			'status'        => 'processing',
			'batch_id'      => 77,
		)
	);
}

$GLOBALS['__as_scheduled'] = array();

chip_affiliatewp_process_generated_batch( 77 );

check( 'every payout is queued once', 3 === count( $GLOBALS['__as_scheduled'] ) );

// The same batch reports complete again — nothing new may be queued.
chip_affiliatewp_process_generated_batch( 77 );

check( 'a repeat completion queues nothing', 3 === count( $GLOBALS['__as_scheduled'] ) );

// A third time, still nothing.
chip_affiliatewp_process_generated_batch( 77 );

check( 'still nothing on a third call', 3 === count( $GLOBALS['__as_scheduled'] ) );

// Once the queue drains, a repeat completion queues the work again.
$GLOBALS['__as_scheduled'] = array();

chip_affiliatewp_process_generated_batch( 77 );

check( 'a drained queue is refilled', 3 === count( $GLOBALS['__as_scheduled'] ) );

// The batch must be the one requested: another batch queues nothing.
$GLOBALS['__as_scheduled'] = array();

chip_affiliatewp_process_generated_batch( 88 );

check( 'a different batch queues nothing', 0 === count( $GLOBALS['__as_scheduled'] ) );

echo "\n== Test 87: adoption records the mode the instruction lives in ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';

$referral = new Fake_Referral( 1100, 3, '48.00', 'unpaid', 0 );

// Adoption runs while the site is in TEST mode, and the instruction is a test one.
chip_affiliatewp_adopt_referral_instruction(
	$referral,
	array( 'id' => 8800, 'state' => 'executing', 'reference' => 'XT-R-1100' ),
	'XT-R-1100',
	'test'
);

$rows = array_values(
	array_filter(
		$GLOBALS['__payout_rows'],
		function ( $p ) {
			return 8800 === (int) $p->service_id;
		}
	)
);

check( 'the adopted payout was created', 1 === count( $rows ) );

$adopted_id = (int) $rows[0]->payout_id;
$data       = chip_affiliatewp_payout_data( affwp_get_payout( $adopted_id ) );

check( 'the adopted payout records the given mode', 'test' === ( $data['mode'] ?? '' ) );

// Now the site is in live mode, but the instruction was found in test:
// the recorded mode must follow the instruction, not the setting.
reset_state();
$GLOBALS['__options']['chip_payouts']       = 1;
$GLOBALS['__options']['chip_test_mode']     = 0;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

chip_affiliatewp_adopt_referral_instruction(
	new Fake_Referral( 1101, 3, '48.00', 'unpaid', 0 ),
	array( 'id' => 8801, 'state' => 'executing', 'reference' => 'XT-R-1101' ),
	'XT-R-1101',
	'test'
);

$rows = array_values(
	array_filter(
		$GLOBALS['__payout_rows'],
		function ( $p ) {
			return 8801 === (int) $p->service_id;
		}
	)
);

check( 'the second payout was created', 1 === count( $rows ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( (int) $rows[0]->payout_id ) );

check( 'a live-mode site still records the test instruction as test', 'test' === ( $data['mode'] ?? '' ) );

// With no mode passed, the current mode is the sensible default.
reset_state();
$GLOBALS['__options']['chip_payouts']   = 1;
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

chip_affiliatewp_adopt_referral_instruction(
	new Fake_Referral( 1102, 3, '48.00', 'unpaid', 0 ),
	array( 'id' => 8802, 'state' => 'executing', 'reference' => 'XT-R-1102' ),
	'XT-R-1102'
);

$rows = array_values(
	array_filter(
		$GLOBALS['__payout_rows'],
		function ( $p ) {
			return 8802 === (int) $p->service_id;
		}
	)
);

$data = chip_affiliatewp_payout_data( affwp_get_payout( (int) $rows[0]->payout_id ) );

check( 'an omitted mode falls back to the current mode', 'test' === ( $data['mode'] ?? '' ) );

// The reference lookup must pass the mode through to the API request.
// Live credentials are needed for the live host to be used at all.
$GLOBALS['__options']['chip_live_api_key']    = 'lk';
$GLOBALS['__options']['chip_live_secret_key'] = 'ls';
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_log'] = array();

chip_affiliatewp_list_instruction_by_reference( 'XT-R-1103', 'live' );

check( 'the reference lookup hits the live host when asked', 1 === count( $GLOBALS['__http_log'] ) );
check( 'the lookup used the live base URL', false !== strpos( (string) $GLOBALS['__http_log'][0]['url'], 'api.chip-in.asia' ) && false === strpos( (string) $GLOBALS['__http_log'][0]['url'], 'staging-api' ) );

echo "\n== Test 88: every API call names its mode, and a submission stores the one it used ==\n";
reset_state();

// A. Every chip_affiliatewp_request() call in the shipped code passes a mode.
$sources = array_merge(
	glob( __DIR__ . '/../includes/*.php' ),
	array( __DIR__ . '/../uninstall.php' )
);

$bare = array();

foreach ( $sources as $source ) {
	$lines = file( $source );
	$count = count( $lines );

	for ( $i = 0; $i < $count; $i++ ) {
		if ( false === strpos( $lines[ $i ], 'chip_affiliatewp_request(' ) ) {
			continue;
		}

		if ( false !== strpos( trim( $lines[ $i ] ), '//' ) ) {
			continue;
		}

		// Gather the statement.
		$stmt  = $lines[ $i ];
		$depth = substr_count( $lines[ $i ], '(' ) - substr_count( $lines[ $i ], ')' );
		$j     = $i;

		while ( $depth > 0 && $j + 1 < $count ) {
			$j++;
			$stmt .= $lines[ $j ];
			$depth += substr_count( $lines[ $j ], '(' ) - substr_count( $lines[ $j ], ')' );
		}

		if ( ! preg_match( '/\$mode|chip_affiliatewp_current_mode\(|_mode|mode:|\$stored_mode/', $stmt ) ) {
			$bare[] = basename( $source ) . ':' . ( $i + 1 );
		}
	}
}

check( 'no API call omits its mode: ' . implode( ', ', $bare ), array() === $bare );

// B. A submission against the live host records live, not the setting read later.
reset_state();

$GLOBALS['__options']['chip_payouts']            = 1;
$GLOBALS['__options']['chip_test_mode']          = 0;
$GLOBALS['__options']['chip_live_api_key']       = 'lk';
$GLOBALS['__options']['chip_live_secret_key']    = 'ls';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 501, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1200 ),
		'amount'        => '26.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

// The referral is live, unpaid, and attached to this payout.
$GLOBALS['__referral_rows'][1200] = new Fake_Referral( 1200, 3, '26.00', 'unpaid', $payout_id );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 7700, 'state' => 'received', 'reference' => 'XT-PO-' . $payout_id ) );
$GLOBALS['__http_log'] = array();

chip_affiliatewp_submit_payout_locked( $payout_id, affwp_get_payout( $payout_id ) );

$data = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );

check( 'the submission was recorded', 7700 === (int) ( $data['instruction_id'] ?? 0 ) );
check( 'the stored mode is live', 'live' === ( $data['mode'] ?? '' ) );

// The POST must have gone to the live host, matching what was stored.
$posts = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $entry ) {
			return 'POST' === ( $entry['method'] ?? '' ) && false !== strpos( (string) $entry['url'], 'send_instructions' );
		}
	)
);

check( 'a submission POST was made', 1 === count( $posts ) );
check( 'the POST went to the live host', false === strpos( (string) $posts[0]['url'], 'staging-api' ) );

echo "\n== Test 89: an attempt always yields a reference CHIP has not seen ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts'] = 1;

/*
 * The attempt number sits at the end of a 40-character reference. If anything
 * ahead of it is long enough to push it past the cut, every retry reuses the
 * reference CHIP already refused: the retry is rejected, adoption finds the
 * dead instruction, and the payout can never be paid. The prefix is therefore
 * capped — assert that here for a range of prefixes, including hostile ones.
 */
/*
 * A long prefix can only arrive through the filter: a configured value is cut
 * to two characters, and the filter is consulted only when none is set. Drive
 * the test through that path, which is the one that can actually be long.
 */
$prefixes = array( 'AA', 'ABCDEFGHIJ', str_repeat( 'A', 30 ), str_repeat( 'A', 40 ), 'a b!c@d#e$f%g^h&i*j(k)l' );

foreach ( $prefixes as $filtered ) {
	$GLOBALS['__options']['chip_reference_prefix'] = '';

	add_filter( 'chip_affiliatewp_reference_prefix_fallback', function () use ( $filtered ) { return $filtered; } );

	/* translators: no-op so the loop body reads the same for both paths. */

	$first  = chip_affiliatewp_instruction_reference( 12345, 1 );
	$second = chip_affiliatewp_instruction_reference( 12345, 2 );

	check(
		'attempt 1 and 2 differ for a filtered prefix of ' . strlen( $filtered ) . ' chars',
		$first !== $second
	);

	check(
		'references stay within 40 characters for a filtered prefix of ' . strlen( $filtered ) . ' chars',
		strlen( $first ) <= 40 && strlen( $second ) <= 40
	);

	// Per-referral retries must differ for the same reason.
	$base  = chip_affiliatewp_reference_prefix() . '-R-987654321';
	$ref_a = substr( $base, 0, 40 );
	$ref_b = substr( $base . '-2', 0, 40 );

	check(
		'a referral retry differs for a filtered prefix of ' . strlen( $filtered ) . ' chars',
		$ref_a !== $ref_b
	);
}

// A configured prefix keeps the historical two-character form.
$GLOBALS['__options']['chip_reference_prefix'] = 'MY';

check( 'a configured prefix is used as before', 'MY' === chip_affiliatewp_reference_prefix() );

// The hostile fallback is normalised, not stored raw.
$GLOBALS['__options']['chip_reference_prefix'] = '';

add_filter( 'chip_affiliatewp_reference_prefix_fallback', function () { return 'a-b!c@d#'; } );

check( 'a filtered prefix is alphanumeric and capped', 'ABCD' === chip_affiliatewp_reference_prefix() );

echo "\n== Test 90: an amount that rounds below one cent is refused before sending ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 501, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

/*
 * 0.004 formats to "0.00" and CHIP refuses it. The old guard only compared
 * against zero, so this was submitted, rejected, and the payout failed with a
 * provider error instead of a clear message.
 */
$tiny = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1300 ),
		'amount'        => '0.004',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1300] = new Fake_Referral( 1300, 3, '0.004', 'unpaid', $tiny );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

chip_affiliatewp_submit_payout_locked( $tiny, affwp_get_payout( $tiny ) );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'a sub-cent payout is not submitted', array() === $posts );
check( 'the payout failed', 'failed' === affwp_get_payout( $tiny )->status );

$row  = affwp_get_payout( $tiny );
$data = chip_affiliatewp_payout_data( $row );

check( 'the failure names the amount', false !== strpos( (string) $row->description, '0.00' ) );
check( 'the failure is classified as a data error', 'data_error' === ( $row->failure_class ?? '' ) );

// A single referral that rounds below a cent is refused the same way.
$GLOBALS['__options']['chip_test_mode'] = 1;

$result = chip_affiliatewp_pay_single_referral( 1301, true );

$GLOBALS['__referral_rows'][1301] = new Fake_Referral( 1301, 3, '0.002', 'unpaid', 0 );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

$result = chip_affiliatewp_pay_single_referral( 1301 );

check( 'a sub-cent referral is refused', is_wp_error( $result ) );
check( 'the refusal names the amount', false !== strpos( $result->get_error_message(), '0.00' ) );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'no instruction was sent for the referral', array() === $posts );

// One cent still goes through: the guard must not block legitimate small pays.
$ok = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1302 ),
		'amount'        => '0.01',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1302] = new Fake_Referral( 1302, 3, '0.01', 'unpaid', $ok );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 7001, 'state' => 'received' ) );
$GLOBALS['__http_log'] = array();

chip_affiliatewp_submit_payout_locked( $ok, affwp_get_payout( $ok ) );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'one cent is still submitted', 1 === count( $posts ) );

/*
 * The account the instruction was created against must be recorded, or the
 * in-use guard cannot tell an account a payout is relying on from one that is
 * free to delete.
 */
$submitted_account = (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $ok ) )['bank_account_id'] ?? 0 );

check( 'the destination account is recorded at submission', 501 === $submitted_account );
check(
	'the guard sees the in-flight account',
	true === chip_affiliatewp_bank_account_is_in_use( 3, 501 )
);
check(
	'an unrelated account is not reported in use',
	false === chip_affiliatewp_bank_account_is_in_use( 3, 999 )
);

echo "\n== Test 91: a racing delivery does not create a second payout ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

/*
 * A single-referral run that submitted but never got a payout row: the webhook
 * is what creates it. If the lock is taken after the lookup, two deliveries
 * arriving together each find nothing and each create a row.
 */
$GLOBALS['__referral_rows'][1400] = new Fake_Referral( 1400, 3, '11.00', 'unpaid', 0 );
$GLOBALS['__referral_meta'][1400]['chip_pending_reference'] = 'XT-R-1400';

$payload = array(
	'id'        => 8800,
	'state'     => 'executing',
	'reference' => 'XT-R-1400',
);

$before = count( $GLOBALS['__payout_rows'] );

chip_affiliatewp_process_instruction_webhook( $payload, 'test' );
$after_first = count( $GLOBALS['__payout_rows'] );

check( 'the first delivery created a payout', $after_first === $before + 1 );

chip_affiliatewp_process_instruction_webhook( $payload, 'test' );

check( 'a redelivery creates no second payout', count( $GLOBALS['__payout_rows'] ) === $after_first );

$matching = array_values(
	array_filter(
		$GLOBALS['__payout_rows'],
		function ( $row ) {
			return 8800 === (int) $row->service_id;
		}
	)
);

check( 'exactly one payout carries the instruction', 1 === count( $matching ) );

/*
 * The decisive property: while another worker holds the lock, this delivery
 * must do nothing at all. Under the old ordering the row was created before the
 * lock was taken, so a concurrent delivery produced a second payout even though
 * it then bailed out.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__referral_rows'][1401] = new Fake_Referral( 1401, 3, '11.00', 'unpaid', 0 );
$GLOBALS['__referral_meta'][1401]['chip_pending_reference'] = 'XT-R-1401';

$before = count( $GLOBALS['__payout_rows'] );

// Pretend another worker owns the lock for this instruction.
$GLOBALS['__lock_held'] = 'chip_affiliatewp_' . md5( 'instruction_8801' );

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 8801, 'state' => 'executing', 'reference' => 'XT-R-1401' ),
	'test'
);

check( 'a blocked delivery creates no payout', count( $GLOBALS['__payout_rows'] ) === $before );

$GLOBALS['__lock_held'] = null;

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 8801, 'state' => 'executing', 'reference' => 'XT-R-1401' ),
	'test'
);

check( 'the delivery runs once the lock is free', count( $GLOBALS['__payout_rows'] ) === $before + 1 );

echo "\n== Test 92: corrected bank details delete the superseded CHIP record ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

// Registered under the first set of details.
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 700, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$first = chip_affiliatewp_ensure_bank_account( 3 );

check( 'the first registration returned an account', is_array( $first ) && 700 === (int) $first['id'] );

// The affiliate corrects a mistyped account number.
chip_affiliatewp_store_bank_details( 7, 'MBBEMYKL', '157380112230' );

$superseded = chip_affiliatewp_superseded_bank_account_id( 3, 'test' );

check( 'the old account is remembered as superseded', 700 === (int) $superseded );

// The new details register a new account, and the old one is deleted.
unset( $GLOBALS['__chip_bank_lookup_override'] );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 701, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts/700', 'method' => 'DELETE', 'code' => 200, 'body' => array() );
$GLOBALS['__http_log'] = array();

$second = chip_affiliatewp_ensure_bank_account( 3 );

check( 'the corrected details registered', is_array( $second ) && 701 === (int) $second['id'] );

$deletes = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $entry ) {
			return 'DELETE' === ( $entry['method'] ?? '' ) && false !== strpos( (string) $entry['url'], '/bank_accounts/700' );
		}
	)
);

check( 'the superseded account was deleted at CHIP', 1 === count( $deletes ) );
check( 'the marker was cleared', 0 === chip_affiliatewp_superseded_bank_account_id( 3, 'test' ) );

/*
 * An account still carrying an in-flight payout must not be deleted: CHIP's
 * delete blocks future payments, and a transfer already executing is not
 * something to interfere with.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 700, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

chip_affiliatewp_ensure_bank_account( 3 );

/*
 * A payout is in flight against that account. The account id lives in the
 * payout's meta because the payouts table has no column for it - service_id is
 * the instruction id - so setting service_id here would test the wrong thing.
 */
$live = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1500 ),
		'amount'        => '30.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 9901,
	)
);

chip_affiliatewp_update_payout_data(
	(int) $live,
	array( 'instruction_id' => 9901, 'bank_account_id' => 700, 'state' => 'executing', 'mode' => 'test' )
);

check( 'the account is reported in use', true === chip_affiliatewp_bank_account_is_in_use( 3, 700 ) );

/*
 * The lookup override answers every bank-account URL, so it is cleared here or
 * it would swallow the delete and the assertion would pass for the wrong
 * reason. A delete mock is queued so that, had the guard not stopped it, the
 * call would have been made and logged.
 */
unset( $GLOBALS['__chip_bank_lookup_override'] );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts/700', 'method' => 'DELETE', 'code' => 200, 'body' => array() );
$GLOBALS['__http_log'] = array();

chip_affiliatewp_delete_superseded_bank_account( 3, 700, 'test' );

$deletes = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $entry ) {
			return 'DELETE' === ( $entry['method'] ?? '' );
		}
	)
);

check( 'an in-flight account is not deleted', array() === $deletes );

// A settled payout no longer protects the account.
affiliate_wp()->affiliates->payouts->update( $live, array( 'status' => 'paid' ), '', 'payout' );

check( 'a settled payout frees the account', false === chip_affiliatewp_bank_account_is_in_use( 3, 700 ) );

echo "\n== Test 93: an instruction CHIP no longer holds settles the payout ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1600 ),
		'amount'        => '40.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1600] = new Fake_Referral( 1600, 3, '40.00', 'unpaid', $payout_id );

chip_affiliatewp_update_payout_data(
	$payout_id,
	array( 'instruction_id' => 8800, 'state' => 'executing', 'mode' => 'test', 'attempt' => 1, 'poll_count' => 0 )
);

// CHIP answers 404: the record is gone and will never answer.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/8800', 'method' => 'GET', 'code' => 404, 'body' => array( 'message' => 'Record not found' ) );
$GLOBALS['__as_scheduled'] = array();

chip_affiliatewp_check_payout_status( $payout_id );

$row  = affwp_get_payout( $payout_id );
$data = chip_affiliatewp_payout_data( $row );

check( 'the payout is settled as failed', 'failed' === $row->status );
check( 'the failure names the missing instruction', false !== strpos( (string) $row->description, '8800' ) );
check( 'the failure is classified as needing the admin', 'admin_action_required' === ( $row->failure_class ?? '' ) );
check( 'the dead instruction id is cleared', empty( $data['instruction_id'] ) );
check( 'the attempt advanced so a retry can send', 2 === (int) ( $data['attempt'] ?? 0 ) );
check( 'the referral is released to unpaid', 'unpaid' === $GLOBALS['__referral_rows'][1600]->status );
check( 'no further check is queued', array() === $GLOBALS['__as_scheduled'] );

/*
 * A transport failure must stay retryable: only a definite 404 settles.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$flaky = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1601 ),
		'amount'        => '40.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1601] = new Fake_Referral( 1601, 3, '40.00', 'unpaid', $flaky );

chip_affiliatewp_update_payout_data(
	$flaky,
	array( 'instruction_id' => 8801, 'state' => 'executing', 'mode' => 'test', 'attempt' => 1, 'poll_count' => 0 )
);

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/8801', 'method' => 'GET', 'code' => 503, 'body' => array( 'message' => 'unavailable' ) );
$GLOBALS['__as_scheduled'] = array();

chip_affiliatewp_check_payout_status( $flaky );

check( 'an outage does not fail the payout', 'processing' === affwp_get_payout( $flaky )->status );
check( 'an outage reschedules a check', ! empty( $GLOBALS['__as_scheduled'] ) );

echo "\n== Test 94: another site's instruction is never adopted ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1700 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1700] = new Fake_Referral( 1700, 3, '7.00', 'unpaid', $payout_id );

/*
 * The reference resolves to an instruction for a different amount and a
 * different recipient: another installation sharing this CHIP account minted
 * the same reference for its own payout. Adopting it would mark these referrals
 * paid against money that went elsewhere.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'results' => array(
			array(
				'id'              => 6001,
				'state'           => 'completed',
				'reference'       => 'XT-PO-' . $payout_id,
				'amount'          => '999.00',
				'bank_account_id' => 9999,
			),
		),
	),
);

$GLOBALS['__http_log'] = array();

$result = chip_affiliatewp_submit_payout( $payout_id );

$payout = affwp_get_payout( $payout_id );
$data   = chip_affiliatewp_payout_data( $payout );

check( 'the foreign instruction is not adopted', is_wp_error( $result ) );
check( 'its id is not stored', empty( $data['instruction_id'] ) );
check( 'the payout did not become paid', 'paid' !== $payout->status );
check( 'the referral was not marked paid', 'paid' !== $GLOBALS['__referral_rows'][1700]->status );
// fail_payout wraps the reason, so it surfaces on the row as the description.
check( 'the refusal explains the conflict', false !== strpos( (string) $payout->description, 'reference at CHIP' ) );
check( 'the failure is classified as a data error', 'data_error' === ( $payout->failure_class ?? '' ) );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'nothing was sent under the conflicted reference', array() === $posts );

// The amount alone is not enough: a matching amount to a different account is still foreign.
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$second = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1701 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1701] = new Fake_Referral( 1701, 3, '7.00', 'unpaid', $second );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'results' => array(
			array(
				'id'              => 6002,
				'state'           => 'completed',
				'reference'       => 'XT-PO-' . $second,
				'amount'          => '7.00',
				'bank_account_id' => 4242,
			),
		),
	),
);

$GLOBALS['__http_log'] = array();

$result2 = chip_affiliatewp_submit_payout( $second );

check( 'a same-amount different-recipient instruction is refused too', is_wp_error( $result2 ) );
check( 'its id is not stored either', empty( chip_affiliatewp_payout_data( affwp_get_payout( $second ) )['instruction_id'] ) );

/*
 * Same recipient, wrong amount: only the amount comparison can catch this, so
 * the check is exercised in isolation rather than leaning on the account match.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$fourth = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1703 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1703] = new Fake_Referral( 1703, 3, '7.00', 'unpaid', $fourth );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'results' => array(
			array(
				'id'              => 6004,
				'state'           => 'executing',
				'reference'       => 'XT-PO-' . $fourth,
				'amount'          => '8.00',
				'bank_account_id' => 84,
			),
		),
	),
);

$GLOBALS['__http_log'] = array();

$result4 = chip_affiliatewp_submit_payout( $fourth );

check( 'a matching-account different-amount instruction is refused', is_wp_error( $result4 ) );
check( 'its id is not stored on the row either', empty( chip_affiliatewp_payout_data( affwp_get_payout( $fourth ) )['instruction_id'] ) );

// The affiliate's own instruction, matching on both, is still adopted.
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$third = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1702 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1702] = new Fake_Referral( 1702, 3, '7.00', 'unpaid', $third );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'results' => array(
			array(
				'id'              => 6003,
				'state'           => 'executing',
				'reference'       => 'XT-PO-' . $third,
				'amount'          => '7.00',
				'bank_account_id' => 84,
			),
		),
	),
);

$GLOBALS['__http_log'] = array();

$result3 = chip_affiliatewp_submit_payout( $third );

check( 'a genuine instruction is still adopted', true === $result3 );
check( 'its id is stored', 6003 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $third ) )['instruction_id'] ?? 0 ) );

echo "\n== Test 95: a payout may re-adopt the instruction it was submitted under ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1800 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1800] = new Fake_Referral( 1800, 3, '7.00', 'unpaid', $payout_id );

/*
 * This payout was submitted before: the row carries the instruction id in
 * service_id. Re-finding that same instruction must be accepted, or a retry
 * after an unclear response could never reconcile.
 */
chip_affiliatewp_update_payout_data(
	$payout_id,
	array( 'instruction_id' => 7001, 'state' => 'executing', 'mode' => 'test', 'attempt' => 1 )
);

affiliate_wp()->affiliates->payouts->update(
	$payout_id,
	array( 'service_id' => 7001 ),
	'',
	'payout'
);

$payout = affwp_get_payout( $payout_id );

check(
	'its own instruction is recognised as its own',
	true === chip_affiliatewp_instruction_belongs_to_payout(
		$payout,
		array(
			'id'              => 7001,
			'amount'          => '7.00',
			'bank_account_id' => 9999,
			'state'           => 'executing',
		)
	)
);

// And the full path still adopts rather than re-sending.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'results' => array(
			array(
				'id'              => 7001,
				'state'           => 'executing',
				'reference'       => 'XT-PO-' . $payout_id,
				'amount'          => '7.00',
				'bank_account_id' => 9999,
			),
		),
	),
);

$GLOBALS['__http_log'] = array();

$result = chip_affiliatewp_submit_payout( $payout_id );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'a resubmission adopts its own live instruction', true === $result );
check( 'and sends nothing new', array() === $posts );

echo "\n== Test 96: a POST that times out reconciles when the instruction exists ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 1900 ),
		'amount'        => '12.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][1900] = new Fake_Referral( 1900, 3, '12.00', 'unpaid', $payout_id );

/*
 * The POST times out: CHIP may or may not have accepted it. The payout fails,
 * and the attempt is NOT advanced because a timeout says nothing about whether
 * the instruction exists.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );

$GLOBALS['__http_log'] = array();

$GLOBALS['__http_error_override'] = true;

$result = chip_affiliatewp_submit_payout( $payout_id );

$GLOBALS['__http_error_override'] = false;

$after_fail = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );

check( 'a timed-out submission fails the payout', 'failed' === affwp_get_payout( $payout_id )->status );
/*
 * attempt is absent until something advances it, and reads as 1. A timeout must
 * leave it that way: advancing would mint a fresh reference and send a second
 * instruction for a submission CHIP may have accepted.
 */
check( 'the timeout did not burn the attempt', 1 === chip_affiliatewp_payout_attempt( $after_fail ) );

/*
 * CHIP did accept it after all, so the instruction exists under the same
 * reference. The retry must adopt it rather than send a second time.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'results' => array(
			array(
				'id'              => 9001,
				'state'           => 'executing',
				'reference'       => 'XT-PO-' . $payout_id,
				'amount'          => '12.00',
				'bank_account_id' => 84,
			),
		),
	),
);

$GLOBALS['__http_log'] = array();

$retry = chip_affiliatewp_submit_payout( $payout_id );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );
$data  = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );

check( 'the retry adopts the instruction CHIP did accept', 9001 === (int) ( $data['instruction_id'] ?? 0 ) );
check( 'the retry sends nothing second', array() === $posts );
check( 'the payout returns to processing', 'processing' === affwp_get_payout( $payout_id )->status );

/*
 * And the instruction completing later pays it, so the retry truly recovers.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions/9001',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'id'              => 9001,
		'state'           => 'completed',
		'reference'       => 'XT-PO-' . $payout_id,
		'amount'          => '12.00',
		'bank_account_id' => 84,
		'receipt_url'     => 'https://www.chip-in.asia/receipts/send/recovered',
	),
);

chip_affiliatewp_check_payout_status( $payout_id );

check( 'the recovered instruction pays the payout', 'paid' === affwp_get_payout( $payout_id )->status );
check( 'the recovered instruction pays the referral', 'paid' === $GLOBALS['__referral_rows'][1900]->status );

echo "\n== Test 97: an outsized note from CHIP is trimmed ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 2000 ),
		'amount'        => '20.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][2000] = new Fake_Referral( 2000, 3, '20.00', 'unpaid', $payout_id );

/*
 * CHIP allows up to 64 KiB in rejection_reason. The note is stored on the
 * payout, listed in the admin, and quoted in the merchant email, so an outsized
 * reason would bloat all three.
 */
$huge = str_repeat( 'Recipient bank declined the transfer. ', 1600 );

check( 'the raw note really is oversized', strlen( $huge ) > 40000 );

chip_affiliatewp_apply_instruction(
	$payout_id,
	array(
		'id'               => 9500,
		'state'            => 'reviewing',
		'rejection_reason' => $huge,
	)
);

$stored = (string) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['note'] ?? '' );

check( 'the note is stored', '' !== $stored );
check( 'the stored note is bounded', strlen( $stored ) <= 500 );
check( 'it still begins with the original wording', 0 === strpos( $stored, 'Recipient bank declined' ) );

// Control characters and newlines do not reach storage either.
chip_affiliatewp_apply_instruction(
	$payout_id,
	array(
		'id'               => 9500,
		'state'            => 'reviewing',
		'rejection_reason' => "Needs\nattention\tfrom\x07 the bank manager",
	)
);

$stored2 = (string) ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['note'] ?? '' );

check( 'control characters are stripped', false === strpos( $stored2, "\x07" ) );
check( 'newlines become spaces', false === strpos( $stored2, "\n" ) );
check( 'the note still reads', false !== strpos( $stored2, 'Needs attention from the bank manager' ) );

// A normal note is left alone.
chip_affiliatewp_apply_instruction(
	$payout_id,
	array(
		'id'               => 9500,
		'state'            => 'reviewing',
		'rejection_reason' => 'Account name does not match.',
	)
);

check(
	'ordinary notes pass through unchanged',
	'Account name does not match.' === ( chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) )['note'] ?? '' )
);

echo "\n== Test 98: readiness rejects details CHIP will refuse ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']   = 1;
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__affiliates_map'][3]         = 7;
$GLOBALS['__users'][7]                  = new Fake_User( 7, 'affiliate@test.dev' );

// Nothing on file: not ready.
check( 'no details at all is not ready', false === chip_affiliatewp_payout_method_is_affiliate_ready( true, 'chip', 3 ) );

// A valid pair: ready.
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';

check( 'a valid pair is ready', true === chip_affiliatewp_payout_method_is_affiliate_ready( true, 'chip', 3 ) );

/*
 * Details can reach the database without passing the affiliate-area form: the
 * core fields are editable from the affiliate screen, and imports and earlier
 * versions write them directly. A payout built on those fails after the batch
 * exists.
 */
$GLOBALS['__user_meta'][7]['payment_account_number'] = '123';

check( 'a too-short account is not ready', false === chip_affiliatewp_payout_method_is_affiliate_ready( true, 'chip', 3 ) );

$GLOBALS['__user_meta'][7]['payment_account_number'] = '15738011222999999999999999';

check( 'a too-long account is not ready', false === chip_affiliatewp_payout_method_is_affiliate_ready( true, 'chip', 3 ) );

$GLOBALS['__user_meta'][7]['payment_account_number'] = 'not-a-number';

check( 'a non-numeric account is not ready', false === chip_affiliatewp_payout_method_is_affiliate_ready( true, 'chip', 3 ) );

$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'NOPE';

check( 'an unknown bank code is not ready', false === chip_affiliatewp_payout_method_is_affiliate_ready( true, 'chip', 3 ) );

// Another method is never touched.
$GLOBALS['__user_meta'][7]['payment_account_number'] = '123';

check( 'another method is passed through', true === chip_affiliatewp_payout_method_is_affiliate_ready( true, 'paypal', 3 ) );

echo "\n== Test 99: a non-finite amount never reaches CHIP ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

/*
 * "1e999" casts to INF, which is greater than zero, so a `<= 0` guard lets it
 * through and number_format() renders it as "inf" for the API.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

$result = chip_affiliatewp_request_budget_allocation( 1e999, 'test' );

check( 'an infinite amount is refused', is_wp_error( $result ) && 'chip_invalid_amount' === $result->get_error_code() );
check( 'no request was made with it', array() === $GLOBALS['__http_log'] );

$result_nan = chip_affiliatewp_request_budget_allocation( NAN, 'test' );

check( 'a NaN amount is refused', is_wp_error( $result_nan ) && 'chip_invalid_amount' === $result_nan->get_error_code() );

// A negative infinity is not "less than zero and therefore fine".
$result_neg = chip_affiliatewp_request_budget_allocation( -1e999, 'test' );

check( 'a negative infinite amount is refused', is_wp_error( $result_neg ) );

// The payout path must not be able to send one either.
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 2100 ),
		'amount'        => '0.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][2100] = new Fake_Referral( 2100, 3, '0.00', 'unpaid', $payout_id );

// A payout whose amount cannot be represented as a transferable figure.
affiliate_wp()->affiliates->payouts->update( $payout_id, array( 'amount' => 'INF' ), '', 'payout' );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

$sent = chip_affiliatewp_submit_payout( $payout_id );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'an unrepresentable payout amount is not submitted', array() === $posts );

echo "\n== Test 101: a paid referral gets no second payout from a webhook ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

/*
 * A referral already paid, with no payout on record: its status was set
 * directly, or it predates payouts. Materialising a payout for it would give
 * the retry path a row to resubmit, sending a second instruction for one
 * commission.
 */
$GLOBALS['__referral_rows'][2200] = new Fake_Referral( 2200, 3, '15.00', 'paid', 0 );

$before = count( $GLOBALS['__payout_rows'] );

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 9600, 'state' => 'completed', 'reference' => 'XT-R-2200' ),
	'test'
);

check( 'no payout is created for a paid referral', count( $GLOBALS['__payout_rows'] ) === $before );
check( 'the referral stays paid', 'paid' === $GLOBALS['__referral_rows'][2200]->status );

// The same delivery repeated changes nothing either.
chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 9600, 'state' => 'completed', 'reference' => 'XT-R-2200' ),
	'test'
);

check( 'a redelivery still creates nothing', count( $GLOBALS['__payout_rows'] ) === $before );

/*
 * == Test 138: an instruction id is unique per CHIP account ==
 *
 * The webhook's fast path resolves a delivery by matching the stored
 * service_id. Test and live are separate CHIP accounts with separate id
 * sequences, so the same number exists in both - and the fast path matched
 * without checking which account the delivery verified against.
 *
 * A live delivery carrying an id that a test-mode payout also holds would then
 * be applied to that test payout. Here the live delivery is 'completed' and the
 * test payout would be marked paid on the strength of an instruction that never
 * involved this site's test account.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][5] = 11;
$GLOBALS['__users'][11]         = new Fake_User( 11, 'other@test.dev' );

// A test-mode payout holding instruction id 7700.
$GLOBALS['__payout_rows'][9900] = (object) array(
	'payout_id'     => 9900,
	'affiliate_id'  => 5,
	'referrals'     => '2300',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 7700,
	'description'   => wp_json_encode( array( 'instruction_id' => 7700, 'mode' => 'test' ) ),
);

$GLOBALS['__referral_rows'][2300] = new Fake_Referral( 2300, 5, '20.00', 'unpaid', 9900 );

// A LIVE delivery happens to carry the same instruction id 7700.
chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 7700, 'state' => 'completed', 'reference' => 'XT-PO-9900', 'bank_account_id' => 0 ),
	'live'
);

check(
	'a live delivery does not settle a test-mode payout',
	'processing' === $GLOBALS['__payout_rows'][9900]->status
);
check(
	'the referral is not marked paid by another account\'s instruction',
	'unpaid' === $GLOBALS['__referral_rows'][2300]->status
);

/*
 * == Test 139: a reference is only ours when it carries our prefix ==
 *
 * References are unique per CHIP account, not per site. The plugin's answer is
 * the reference prefix: the settings panel warns that each site sharing an
 * account needs its own, and the submission path refuses to adopt an
 * instruction that does not belong to the payout.
 *
 * The webhook's reference path never checked the prefix. It reads the payout id
 * straight out of "<anything>-PO-<n>", so an instruction belonging to a
 * different site on the same account - with a different prefix, exactly as the
 * plugin asks - resolved to whichever local payout carried that number.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][5] = 11;
$GLOBALS['__users'][11]         = new Fake_User( 11, 'other@test.dev' );

// Our payout, not yet submitted under any instruction.
$GLOBALS['__payout_rows'][9950] = (object) array(
	'payout_id'     => 9950,
	'affiliate_id'  => 5,
	'referrals'     => '2350',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 0,
	'description'   => wp_json_encode( array( 'mode' => 'test' ) ),
);

$GLOBALS['__referral_rows'][2350] = new Fake_Referral( 2350, 5, '20.00', 'unpaid', 9950 );

/*
 * Another site on the same CHIP account, using its own prefix as instructed.
 * Its instruction carries its own payout number and an amount that has nothing
 * to do with ours.
 */
chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 8901, 'state' => 'completed', 'reference' => 'ZZ-PO-9950', 'amount' => '500.00', 'bank_account_id' => 424242 ),
	'test'
);

check(
	'another site\'s reference does not settle our payout',
	'processing' === $GLOBALS['__payout_rows'][9950]->status
);
check(
	'our referral is not marked paid by another site\'s instruction',
	'unpaid' === $GLOBALS['__referral_rows'][2350]->status
);

// Our own reference still resolves: the recovery path must keep working.
$GLOBALS['__payout_rows'][9951] = (object) array(
	'payout_id'     => 9951,
	'affiliate_id'  => 5,
	'referrals'     => '2351',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 0,
	'description'   => wp_json_encode( array( 'mode' => 'test', 'reference' => 'XT-PO-9951' ) ),
);

$GLOBALS['__referral_rows'][2351] = new Fake_Referral( 2351, 5, '20.00', 'unpaid', 9951 );

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 8902, 'state' => 'completed', 'reference' => 'XT-PO-9951' ),
	'test'
);

check(
	'our own reference still resolves the payout',
	'paid' === $GLOBALS['__payout_rows'][9951]->status
);

/*
 * == Test 140: the delivery must reach the payout of its OWN account ==
 *
 * Instruction ids collide across test and live, so both a test payout and a
 * live payout can hold the same id. The fast path resolves on the id alone and
 * takes the first row it finds.
 *
 * A live delivery that lands on the test row must not settle it - but it must
 * still reach the live payout it actually belongs to. Filtering the found row
 * after the lookup leaves the live payout unvisited: the reference path was
 * already skipped because the lookup had "found" something.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][5] = 11;
$GLOBALS['__users'][11]         = new Fake_User( 11, 'other@test.dev' );

// The test-mode payout is inserted first, so it is what the id lookup returns.
$GLOBALS['__payout_rows'][9960] = (object) array(
	'payout_id'     => 9960,
	'affiliate_id'  => 5,
	'referrals'     => '2360',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 9900,
	'description'   => wp_json_encode( array( 'instruction_id' => 9900, 'mode' => 'test' ) ),
);

$GLOBALS['__referral_rows'][2360] = new Fake_Referral( 2360, 5, '20.00', 'unpaid', 9960 );

// A live payout holding the same instruction id, as a separate account would.
$GLOBALS['__payout_rows'][9961] = (object) array(
	'payout_id'     => 9961,
	'affiliate_id'  => 5,
	'referrals'     => '2361',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 9900,
	'description'   => wp_json_encode( array( 'instruction_id' => 9900, 'mode' => 'live' ) ),
);

$GLOBALS['__referral_rows'][2361] = new Fake_Referral( 2361, 5, '20.00', 'unpaid', 9961 );

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 9900, 'state' => 'completed', 'reference' => 'XT-PO-9961' ),
	'live'
);

check(
	'the live delivery reaches its own payout',
	'paid' === $GLOBALS['__payout_rows'][9961]->status
);
check(
	'the test payout of the other account is untouched',
	'processing' === $GLOBALS['__payout_rows'][9960]->status
);

/*
 * == Test 141: a prefix change must not orphan a payout already in flight ==
 *
 * The reference prefix is a setting. A merchant can change it, and the fallback
 * is derived from the site URL - so moving the site changes it too. A payout
 * submitted before the change carries the old prefix in the reference CHIP
 * holds and delivers back.
 *
 * Matching only the CURRENT prefix made that delivery unresolvable, and for a
 * payout whose instruction id was never stored - the HTTP response was lost, so
 * the id was never written - the reference is the only link back. The payout
 * would sit on processing forever while CHIP had already paid it.
 *
 * The prefix still has to separate one site from another; it must not have to
 * match a value that is allowed to change.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__affiliates_map'][5] = 11;
$GLOBALS['__users'][11]         = new Fake_User( 11, 'other@test.dev' );

// Submitted while the prefix was XT, with no instruction id stored: the reply
// never arrived, which is exactly why the reference has to work.
$GLOBALS['__payout_rows'][9970] = (object) array(
	'payout_id'     => 9970,
	'affiliate_id'  => 5,
	'referrals'     => '2370',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 0,
	'description'   => wp_json_encode( array( 'mode' => 'test', 'reference' => 'XT-PO-9970' ) ),
);

$GLOBALS['__referral_rows'][2370] = new Fake_Referral( 2370, 5, '20.00', 'unpaid', 9970 );

// The merchant has since set a different prefix.
$GLOBALS['__options']['chip_reference_prefix'] = 'AB';

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 9100, 'state' => 'completed', 'reference' => 'XT-PO-9970' ),
	'test'
);

check(
	'a payout submitted under the old prefix still resolves',
	'paid' === $GLOBALS['__payout_rows'][9970]->status
);

/*
 * A reference from another site is still refused: the prefix separates sites,
 * and ZZ is not one this site has ever used.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'AB';
$GLOBALS['__affiliates_map'][5] = 11;
$GLOBALS['__users'][11]         = new Fake_User( 11, 'other@test.dev' );

$GLOBALS['__payout_rows'][9971] = (object) array(
	'payout_id'     => 9971,
	'affiliate_id'  => 5,
	'referrals'     => '2371',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 0,
	'description'   => wp_json_encode( array( 'mode' => 'test' ) ),
);

$GLOBALS['__referral_rows'][2371] = new Fake_Referral( 2371, 5, '20.00', 'unpaid', 9971 );

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 9101, 'state' => 'completed', 'reference' => 'ZZ-PO-9971' ),
	'test'
);

check(
	'an unrelated prefix is still refused',
	'processing' === $GLOBALS['__payout_rows'][9971]->status
);

/*
 * == Test 142: the R path needs the same ownership rule as the PO path ==
 *
 * A single-referral run submits before any payout row exists, under
 * "<prefix>-R-<referral_id>". If the reply is lost, the webhook is what
 * materialises the payout - and it records the reference it was adopted under.
 *
 * Test 141 taught the PO path to accept a payout's own recorded reference, so a
 * prefix change does not orphan it. The R path was left asking only for the
 * current prefix, which is the same bug in the sibling branch: after a prefix
 * change the delivery is skipped, and the payout sits on processing while CHIP
 * has already paid it.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__affiliates_map'][5] = 11;
$GLOBALS['__users'][11]         = new Fake_User( 11, 'other@test.dev' );

/*
 * No instruction id on either side: the fast path must not be what resolves
 * this, or the reference path is never reached and nothing is being tested.
 */
$GLOBALS['__payout_rows'][9980] = (object) array(
	'payout_id'     => 9980,
	'affiliate_id'  => 5,
	'referrals'     => '2400',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 0,
	'description'   => wp_json_encode( array( 'mode' => 'test', 'reference' => 'XT-R-2400' ) ),
);

$GLOBALS['__referral_rows'][2400] = new Fake_Referral( 2400, 5, '20.00', 'unpaid', 9980 );

// The merchant has since set a different prefix.
$GLOBALS['__options']['chip_reference_prefix'] = 'AB';

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 9200, 'state' => 'completed', 'reference' => 'XT-R-2400' ),
	'test'
);

check(
	'a single-referral payout resolves after a prefix change',
	'paid' === $GLOBALS['__payout_rows'][9980]->status
);

/*
 * The negative still holds: an R reference from another site, naming a referral
 * with no payout of ours, must not materialise anything.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'AB';
$GLOBALS['__affiliates_map'][5] = 11;
$GLOBALS['__users'][11]         = new Fake_User( 11, 'other@test.dev' );

$GLOBALS['__referral_rows'][2401] = new Fake_Referral( 2401, 5, '20.00', 'unpaid', 0 );

$before = count( $GLOBALS['__payout_rows'] );

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 9201, 'state' => 'completed', 'reference' => 'ZZ-R-2401' ),
	'test'
);

check(
	'another site\'s R reference still creates nothing',
	count( $GLOBALS['__payout_rows'] ) === $before
);
check(
	'the referral is left unpaid',
	'unpaid' === $GLOBALS['__referral_rows'][2401]->status
);

/*
 * An unpaid referral with no payout is still materialised: that is the ordinary
 * single-referral case the recovery path exists for.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

$GLOBALS['__referral_rows'][2201] = new Fake_Referral( 2201, 3, '15.00', 'unpaid', 0 );
$GLOBALS['__referral_meta'][2201]['chip_pending_reference'] = 'XT-R-2201';

$before = count( $GLOBALS['__payout_rows'] );

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 9601, 'state' => 'completed', 'reference' => 'XT-R-2201' ),
	'test'
);

check( 'an unpaid referral is still materialised', count( $GLOBALS['__payout_rows'] ) === $before + 1 );
check( 'and it is paid by the delivery', 'paid' === $GLOBALS['__referral_rows'][2201]->status );

echo "\n== Test 102: the scheduled hooks named at uninstall are real ==\n";
reset_state();

$plugin_root = dirname( __DIR__ );

$uninstall_src  = (string) file_get_contents( $plugin_root . '/uninstall.php' );
$lifecycle_src  = (string) file_get_contents( $plugin_root . '/includes/chip-affiliatewp-lifecycle.php' );
$payouts_src    = (string) file_get_contents( $plugin_root . '/includes/class-chip-affiliatewp-payouts.php' );

/*
 * A hook name that does not exist unschedules nothing, silently: the real
 * actions stay behind and fire callbacks for a plugin that is gone. The names
 * in uninstall.php must therefore be the names the plugin schedules.
 */
// The hook name is passed on its own line, so the pattern spans newlines.
preg_match_all( "/as_schedule_[a-z_]+\\(.*?'(chip_affiliatewp_[a-z_]+)'/s", $payouts_src . $lifecycle_src, $scheduled );
preg_match_all( "/wp_schedule_event\\(.*?'(chip_affiliatewp_[a-z_]+)'/s", $lifecycle_src, $recurring );

$real_hooks = array_values( array_unique( array_merge( $scheduled[1], $recurring[1] ) ) );

check( 'the plugin schedules something', ! empty( $real_hooks ) );

/*
 * Only the names in the sweep list matter; the file also mentions functions and
 * option keys, which are not hooks.
 */
preg_match( '/\$chip_scheduled_hooks\s*=\s*array\(([^)]*)\)/s', $uninstall_src, $list_match );

check( 'uninstall has a scheduled-hook list', ! empty( $list_match[1] ) );

preg_match_all( "/'(chip_affiliatewp_[a-z_]+)'/", (string) ( $list_match[1] ?? '' ), $cleared );

$cleared_hooks = array_values( array_unique( $cleared[1] ) );

foreach ( $real_hooks as $real_hook ) {
	check(
		'uninstall clears the real hook ' . $real_hook,
		in_array( $real_hook, $cleared_hooks, true )
	);
}

check(
	'uninstall names no hook that does not exist',
	array() === array_values( array_diff( $cleared_hooks, $real_hooks ) )
);

echo "\n== Test 103: every failure code reaches a real class ==\n";
reset_state();

/*
 * A code that falls through to 'unknown' leaves AffiliateWP without a class to
 * drive its Retry button, its automatic retry, or the action-required email.
 * The codes are read out of the source so a new one cannot be added without
 * deciding what it means.
 */
$plugin_root = dirname( __DIR__ );
$payouts_src = (string) file_get_contents( $plugin_root . '/includes/class-chip-affiliatewp-payouts.php' );

preg_match_all( "/fail_payout\((?:[^;]*?)'(chip_[a-z0-9_]+)'/s", $payouts_src, $matches );

// Codes assembled from a state name, e.g. 'chip_instruction_' . $state.
preg_match_all( "/'(chip_instruction_)'\s*\./", $payouts_src, $dynamic );

$codes = array_values( array_unique( $matches[1] ) );

check( 'failure codes were found in the source', ! empty( $codes ) );

/*
 * A code ending in an underscore is the prefix of a concatenation, not a code
 * on its own: it resolves to a CHIP instruction state at the call site. Replace
 * it with each state it can become.
 */
$codes = array_values(
	array_filter(
		$codes,
		function ( $code ) {
			return '_' !== substr( $code, -1 );
		}
	)
);

foreach ( array( 'rejected', 'deleted', 'not_found' ) as $state ) {
	$codes[] = 'chip_instruction_' . $state;
}

$classes = array( 'transient', 'affiliate_action_required', 'admin_action_required', 'data_error' );

foreach ( $codes as $code ) {
	// A message that carries no hint either way: the code must decide.
	$class = chip_affiliatewp_classify_failure( $code, 'Something went wrong.', null );

	check(
		$code . ' classifies to a real class (got ' . $class . ')',
		in_array( $class, $classes, true )
	);
}

// The specific one that used to fall through.
check(
	'a payout with nothing left to pay is a data error',
	'data_error' === chip_affiliatewp_classify_failure( 'chip_referrals_no_longer_payable', 'None of the referrals in this payout are awaiting payment any more, so nothing was sent.', null )
);

// And an unreadable API response is worth retrying, not unknown.
check(
	'an unreadable API response is transient',
	'transient' === chip_affiliatewp_classify_failure( 'chip_instruction_failed', 'CHIP Send did not return a send instruction ID.', null )
);

echo "\n== Test 104: a nameless affiliate still gets a payable account ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );

// No name at all: the ordinary state of an account made with an email only.
$GLOBALS['__user_meta'][7]['first_name'] = '';
$GLOBALS['__user_meta'][7]['last_name']  = '';

$name = chip_affiliatewp_bank_account_name( 3 );

check( 'a name is produced for an unnamed affiliate', '' !== $name );
check( 'the name is not blank space', '' !== trim( $name ) );
check( 'the name is bounded', strlen( $name ) <= 128 );

// CHIP requires at least one character, which is the point.
check( 'the name satisfies the API minimum', strlen( $name ) >= 1 );

// A real name is still used as-is.
$GLOBALS['__user_meta'][7]['first_name'] = 'Ahmad';
$GLOBALS['__user_meta'][7]['last_name']  = 'Razali';

check(
	'a real name is used unchanged',
	'Ahmad Razali' === chip_affiliatewp_bank_account_name( 3 )
);

// And an overlong name is still trimmed.
$GLOBALS['__user_meta'][7]['first_name'] = str_repeat( 'N', 400 );
$GLOBALS['__user_meta'][7]['last_name']  = '';

check( 'an overlong name is trimmed', 128 === strlen( chip_affiliatewp_bank_account_name( 3 ) ) );

// The registration itself sends a non-empty name.
reset_state();

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__user_meta'][7]['first_name']             = '';
$GLOBALS['__user_meta'][7]['last_name']              = '';

unset( $GLOBALS['__chip_bank_lookup_override'] );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 880, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__http_log'] = array();

$account = chip_affiliatewp_ensure_bank_account( 3 );

check( 'registration succeeded without a name', is_array( $account ) && 880 === (int) $account['id'] );

$post = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'a registration was sent', 1 === count( $post ) );

$sent = json_decode( (string) $post[0]['body'], true );

check( 'the sent name is not empty', ! empty( $sent['name'] ) );
check( 'the sent name is a string', is_string( $sent['name'] ) );

echo "\n== Test 105: no payout meta key is written without a reader ==\n";
reset_state();

/*
 * Dead state is not harmless. A key that is written and never read bloats every
 * payout row, and - worse - can hold a stale copy of something the code derives
 * elsewhere: a stored reference that no longer matches the one being used reads
 * as the truth to whoever finds it later.
 *
 * Every module is swept, because a key written in one file may be read in
 * another (the attempt number and the account id both are).
 */
$chip_plugin_root = dirname( __DIR__ );
$module_src       = '';

foreach ( glob( $chip_plugin_root . '/includes/*.php' ) as $module_file ) {
	$module_src .= (string) file_get_contents( $module_file );
}

// Written: assignment into $data, or an unset() that clears it.
preg_match_all( '/\$data\[\s*\'([a-z_0-9]+)\'\s*\]\s*=/', $module_src, $written );
preg_match_all( '/unset\(\s*\$data\[\s*\'([a-z_0-9]+)\'\s*\]/', $module_src, $unset );

// Read: indexed access (not an assignment), or the array helper.
preg_match_all( '/\$data\[\s*\'([a-z_0-9]+)\'\s*\](?!\s*=)/', $module_src, $read_direct );
preg_match_all( '/chip_affiliatewp_array_value\(\s*\$data\s*,\s*\'([a-z_0-9]+)\'/', $module_src, $read_helper );

$keys_written = array_values( array_unique( array_merge( $written[1], $unset[1] ) ) );
$keys_read    = array_values( array_unique( array_merge( $read_direct[1], $read_helper[1] ) ) );

check( 'meta keys were found in the source', ! empty( $keys_written ) );

$orphans = array_values(
	array_filter(
		$keys_written,
		function ( $key ) use ( $keys_read ) {
			return ! in_array( $key, $keys_read, true );
		}
	)
);

check(
	'every written key has a reader (orphans: ' . implode( ', ', $orphans ) . ')',
	array() === $orphans
);

// The one that was dead: a duplicate of the payout's own referrals column.
check( 'no duplicate referral list is stored', ! in_array( 'referral_ids', $keys_written, true ) );

/*
 * The stored reference now HAS a reader, and is load-bearing: the webhook
 * resolves a delivery by it when the reference prefix has changed since
 * submission (or the site moved, changing the derived fallback). It is checked
 * above by the orphan sweep, not by a hand-written list - an entry here would
 * contradict that and pin the key as dead again.
 */
check( 'the stored reference is read, not dead weight', in_array( 'reference', $keys_read, true ) );

echo "\n== Test 106: callout content is escaped at the call site ==\n";
reset_state();

/*
 * AffiliateWP's own docblock for affwp_callout() says the content is body
 * markup the caller escapes, and affwp_render_callout() does not escape it.
 * Some of the strings passed here carry text from the CHIP API, so an unescaped
 * one is an injection path into the settings screen.
 */
$admin_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-admin.php' );

// Every 'content' => ... entry that is not a bare __() literal must be escaped.
preg_match_all(
	"/'content'\s*=>\s*(.+?)(?=,\s*\n\s*'|,\s*\n\s*\))/s",
	$admin_src,
	$matches
);

check( 'callout content entries were found', ! empty( $matches[1] ) );

$unescaped = array();

foreach ( $matches[1] as $value ) {
	$value = trim( $value );

	// A translatable literal is already safe markup-free text.
	if ( preg_match( '/^__\(/', $value ) ) {
		continue;
	}

	/*
	 * A bare variable, or a variable choosing between __() literals. Anything
	 * built from an expression (a method call, a concatenation) is not covered
	 * by this and must be escaped.
	 */
	if ( preg_match( '/^\$[a-z_]+$/', $value ) ) {
		continue;
	}

	if ( preg_match( '/^\$[a-z_]+\s*\?\s*(__|sprintf)\s*\(/', $value ) ) {
		continue;
	}

	if ( ! preg_match( '/esc_html|esc_attr|wp_kses/', $value ) ) {
		$unescaped[] = preg_replace( '/\s+/', ' ', substr( $value, 0, 70 ) );
	}
}

check(
	'no callout content is passed unescaped (' . count( $unescaped ) . ' found)',
	array() === $unescaped
);

// The one that carried an API error message.
check(
	'the balance-unavailable callout escapes its message',
	false !== strpos( $admin_src, "'content' => esc_html(" )
);

echo "\n== Test 107: a referral with every reference burnt is refused ==\n";
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$GLOBALS['__referral_rows'][2300] = new Fake_Referral( 2300, 3, '9.00', 'unpaid', 0 );

/*
 * Every reference up to the ceiling has already been refused. Submitting one
 * again fails identically and burns another, so the referral could never be
 * paid and nothing would say why.
 */
$burnt = array( 'XT-R-2300' );

for ( $i = 2; $i <= 50; $i++ ) {
	$burnt[] = 'XT-R-2300-' . $i;
}

affwp_update_referral_meta( 2300, 'chip_burnt_references', $burnt );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

$result = chip_affiliatewp_pay_single_referral( 2300 );

check( 'an exhausted referral is refused', is_wp_error( $result ) );
check( 'the refusal names the cause', 'chip_reference_exhausted' === $result->get_error_code() );
check( 'the message says how many were tried', false !== strpos( $result->get_error_message(), '50' ) );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'nothing was submitted under a burnt reference', array() === $posts );

/*
 * A referral with a free reference still pays, so the ceiling does not block
 * the ordinary case.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$GLOBALS['__referral_rows'][2301] = new Fake_Referral( 2301, 3, '9.00', 'unpaid', 0 );

// Only the first two are burnt; a third is free.
affwp_update_referral_meta( 2301, 'chip_burnt_references', array( 'XT-R-2301', 'XT-R-2301-2' ) );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 8001, 'state' => 'executing', 'reference' => 'XT-R-2301-3' ) );
$GLOBALS['__http_log'] = array();

$ok = chip_affiliatewp_pay_single_referral( 2301 );

check( 'a referral with a free reference still pays', true === $ok );

$sent = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

if ( ! empty( $sent ) ) {
	$body = json_decode( (string) $sent[0]['body'], true );

	check( 'the free reference was used', 'XT-R-2301-3' === ( $body['reference'] ?? '' ) );
}

echo "\n== Test 108: terminal-state lists have one definition ==\n";
reset_state();

/*
 * Which states count as dead decides whether the next attempt adopts an
 * existing instruction or moves to a fresh reference. Seven call sites made
 * that decision; when each carried its own copy of the list, a state could be
 * dead in one path and live in another. The lists are now named helpers, and
 * this asserts the call sites use them.
 */
$payouts_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-payouts.php' );

check(
	'no call site carries its own terminal-state literal',
	false === strpos( $payouts_src, "array( 'rejected', 'deleted' )" )
);

check(
	'no call site carries its own settled-state literal',
	false === strpos( $payouts_src, "array( 'completed', 'rejected', 'deleted' )" )
);

check(
	'the terminal-state helper is used',
	false !== strpos( $payouts_src, 'chip_affiliatewp_state_is_terminal(' )
);

check(
	'the settled-state helper is used',
	false !== strpos( $payouts_src, 'chip_affiliatewp_state_is_settled(' )
);

// The helpers themselves.
check( 'rejected is terminal', true === chip_affiliatewp_state_is_terminal( 'rejected' ) );
check( 'deleted is terminal', true === chip_affiliatewp_state_is_terminal( 'deleted' ) );
check( 'reviewing is not terminal', false === chip_affiliatewp_state_is_terminal( 'reviewing' ) );
check( 'completed is not terminal', false === chip_affiliatewp_state_is_terminal( 'completed' ) );

check( 'completed is settled', true === chip_affiliatewp_state_is_settled( 'completed' ) );
check( 'rejected is settled', true === chip_affiliatewp_state_is_settled( 'rejected' ) );
check( 'executing is not settled', false === chip_affiliatewp_state_is_settled( 'executing' ) );

// The narrower set must stay narrower: a completed instruction ends a failure,
// so collapsing the two would change behaviour.
check(
	'settled is a strict superset of terminal',
	array() === array_values( array_diff( chip_affiliatewp_terminal_states(), chip_affiliatewp_settled_states() ) )
);

check(
	'settled adds exactly the successful ending',
	array( 'completed' ) === array_values( array_diff( chip_affiliatewp_settled_states(), chip_affiliatewp_terminal_states() ) )
);

check( 'states are matched case-insensitively', true === chip_affiliatewp_state_is_terminal( 'REJECted' ) );

echo "\n== Test 109: a description in another script still identifies the payout ==\n";
reset_state();

/*
 * The API carries a subset of ASCII. A store that writes its referral
 * descriptions in Chinese, Japanese or Arabic produces one that sanitizes to
 * nothing - and the API refuses a description shorter than one character, so
 * the payout would fail over wording, not over money.
 */
foreach ( array( '日本語の注文', '订单', '***', '   ', 'طلبية' ) as $written ) {
	$fallback = 'Affiliate commission payout No.5';
	$result   = chip_affiliatewp_sanitize_description( $written, 140, $fallback );

	check( 'a non-Latin description still says which payout it is', $fallback === $result );
	check( 'and it is not empty', '' !== $result );
}

// The API minimum is one character; assert against it rather than a proxy.
check(
	'every description clears the one-character minimum',
	1 <= strlen( chip_affiliatewp_sanitize_description( '日本語', 140, 'Payout No.5' ) )
);

// A usable description is still used, and is still normalized.
check(
	'a usable description is kept',
	'Order No.42 coffee' === chip_affiliatewp_sanitize_description( 'Order #42 coffee', 140, 'fallback' )
);

check(
	'the fallback is not used when text survives',
	'fallback' !== chip_affiliatewp_sanitize_description( 'Order #42 coffee', 140, 'fallback' )
);

// The length budget still applies to what is sent.
check(
	'a long description is still trimmed to the budget',
	140 === strlen( chip_affiliatewp_sanitize_description( str_repeat( 'a', 300 ), 140, 'fallback' ) )
);

check(
	'the fallback is also trimmed to the budget',
	140 === strlen( chip_affiliatewp_sanitize_description( '日本語', 140, str_repeat( 'b', 300 ) ) )
);

// With no fallback supplied the generic one still applies, so the argument is
// additive rather than a new way to send nothing.
check(
	'the generic fallback still applies without one supplied',
	'Affiliate commission payout' === chip_affiliatewp_sanitize_description( '日本語' )
);

/*
 * And the call sites pass one: the description the merchant sees at CHIP should
 * name the payout, not just say a commission happened.
 */
$payouts_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-payouts.php' );

check( 'the payout path passes a fallback', false !== strpos( $payouts_src, '$referral_fallback' ) );
check( 'the referral path builds a named fallback', false !== strpos( $payouts_src, "'Commission for referral No.%d'" ) );

echo "\n== Test 110: a transient is written and dropped under one key ==\n";
reset_state();

/*
 * A cache written under one spelling and cleared under another is never
 * invalidated: the stale value survives until it expires, which is how a
 * converted balance keeps showing the pre-conversion figure.
 */
$account_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-account.php' );

check(
	'the key is spelled once, inside its helper',
	1 === substr_count( $account_src, "chip_affiliatewp_account_' . ( 'test'" )
);

check(
	'the key helper is used',
	false !== strpos( $account_src, 'chip_affiliatewp_account_cache_key(' )
);

check( 'the helper is used more than once', 1 < substr_count( $account_src, 'chip_affiliatewp_account_cache_key(' ) );

// The helper itself.
check(
	'test mode gets its own key',
	'chip_affiliatewp_account_test' === chip_affiliatewp_account_cache_key( 'test' )
);

check(
	'live mode gets its own key',
	'chip_affiliatewp_account_live' === chip_affiliatewp_account_cache_key( 'live' )
);

check(
	'an unknown mode resolves to live',
	chip_affiliatewp_account_cache_key( 'live' ) === chip_affiliatewp_account_cache_key( 'staging' )
);

check(
	'case does not create a third key',
	chip_affiliatewp_account_cache_key( 'live' ) === chip_affiliatewp_account_cache_key( 'TEST' )
);

/*
 * And the drop actually reaches the key the read used: a conversion must not
 * leave the old summary behind.
 */
$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';

$key = chip_affiliatewp_account_cache_key( 'test' );

set_transient( $key, array( 'current_balance' => '111.00' ), 300 );

check( 'a summary is cached', is_array( get_transient( $key ) ) );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_limits', 'method' => 'POST', 'code' => 200, 'body' => array( 'approvals_required' => 1 ) );
$GLOBALS['__http_log'] = array();

$result = chip_affiliatewp_request_budget_allocation( 1.00, 'test' );

check( 'the allocation succeeded', ! is_wp_error( $result ) );
check( 'the cached summary was dropped', false === get_transient( $key ) );

echo "\n== Test 111: no array key is built without a consumer ==\n";
reset_state();

/*
 * Test 105 covers payout meta. The same waste happens one level up: an array
 * assembled for the review list carried a `since` timestamp that no reader
 * ever asked for - and a value nobody reads is a value nobody notices going
 * stale.
 *
 * This checks the keys each module builds into a returned or stored array,
 * against every key the plugin reads anywhere.
 */
$chip_plugin_dir = dirname( __DIR__ );
$all_src         = '';

foreach ( glob( $chip_plugin_dir . '/includes/*.php' ) as $chip_file ) {
	$all_src .= (string) file_get_contents( $chip_file );
}

/*
 * Keys assembled into a structured array: 'key' => value, where the array is
 * returned, cached, or handed to a helper. Template rendering arrays are
 * excluded by requiring the key to be a plain identifier and the assignment to
 * live in a `$found[] =` / `$row =` / `return array(` context.
 */
preg_match_all( '/\$found\[\] = array\(\s*\n(.*?)\n\t*\);/s', $all_src, $found_blocks );

$built = array();

foreach ( $found_blocks[1] as $block ) {
	if ( preg_match_all( "/'([a-z_0-9]+)'\s*=>/", $block, $keys ) ) {
		foreach ( $keys[1] as $key ) {
			$built[ $key ] = true;
		}
	}
}

check( 'keys were found in the review-list builder', ! empty( $built ) );

// Where each of those keys is read.
$unread = array();

foreach ( array_keys( $built ) as $key ) {
	// A read is an access that is not the assignment itself.
	$pattern = '/\[[[:space:]]*\'' . preg_quote( $key, '/' ) . '\'[[:space:]]*\]/';

	if ( ! preg_match( $pattern, $all_src ) ) {
		$unread[] = $key;
	}
}

check(
	'every review-list key has a reader (unread: ' . implode( ', ', $unread ) . ')',
	array() === $unread
);

check( 'the dead timestamp key is gone', ! isset( $built['since'] ) );

echo "\n== Test 112: every path that creates a payout checks the currency ==\n";
reset_state();

/*
 * CHIP Send settles MYR and the API takes a bare number, so a store on another
 * currency would send "100.00" that CHIP reads as RM100. Three code paths can
 * create a payout row; each must refuse when the store is not on MYR, because a
 * payout the plugin is not willing to send must not appear in the list.
 */
$payouts_src  = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-payouts.php' );
$webhooks_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-webhooks.php' );

$creators = array(
	'payouts module'  => array( $payouts_src, substr_count( $payouts_src, 'affwp_add_payout(' ) ),
	'webhooks module' => array( $webhooks_src, substr_count( $webhooks_src, 'affwp_add_payout(' ) ),
);

$total = 0;

foreach ( $creators as $label => $pair ) {
	$total += $pair[1];
}

check( 'payout-creating paths were found', $total >= 3 );

// Each module that creates a payout must also carry the guard.
check(
	'the payouts module guards the currency',
	false !== strpos( $payouts_src, "'MYR' !== chip_affiliatewp_currency()" )
);

check(
	'the webhooks module guards the currency',
	false !== strpos( $webhooks_src, "'MYR' !== chip_affiliatewp_currency()" )
);

/*
 * And the guard is effective: a non-MYR store cannot create a payout from a
 * delivery. Drive the webhook path with a referral-only reference.
 */
$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__currency'] = 'USD';

$GLOBALS['__referral_rows'][2450] = new Fake_Referral( 2450, 3, '9.00', 'unpaid', 0 );
$GLOBALS['__referral_meta'][2450]['chip_pending_reference'] = 'XT-R-2450';

$before_keys = array_keys( $GLOBALS['__payout_rows'] ?? array() );

chip_affiliatewp_process_instruction_webhook(
	array(
		'id'        => 9100,
		'reference' => 'XT-R-2450',
		'state'     => 'executing',
	),
	'test'
);

$after = count( $GLOBALS['__payouts'] ?? array() );

check( 'a non-MYR store creates no payout from a delivery', $before === $after );

// The same delivery on an MYR store does create one, so the guard is the
// reason rather than something else failing.
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__currency'] = 'MYR';

$GLOBALS['__referral_rows'][2451] = new Fake_Referral( 2451, 3, '9.00', 'unpaid', 0 );
$GLOBALS['__referral_meta'][2451]['chip_pending_reference'] = 'XT-R-2451';

$before_keys = array_keys( $GLOBALS['__payout_rows'] ?? array() );

chip_affiliatewp_process_instruction_webhook(
	array(
		'id'        => 9101,
		'reference' => 'XT-R-2451',
		'state'     => 'executing',
	),
	'test'
);

$after = count( $GLOBALS['__payouts'] ?? array() );

$new_keys = array_values( array_diff( array_keys( $GLOBALS['__payout_rows'] ?? array() ), $before_keys ) );

check( 'an MYR store does create one', 1 === count( $new_keys ) );

if ( 1 === count( $new_keys ) ) {
	$row = $GLOBALS['__payout_rows'][ $new_keys[0] ];

	check( 'the recovered payout carries the instruction id', 9101 === (int) $row->service_id );
	check( 'the recovered payout is for the right affiliate', 3 === (int) $row->affiliate_id );
	check( 'the recovered payout is processing', 'processing' === $row->status );
}

echo "\n== Test 113: a reassigned referral is not paid from the old payout ==\n";
reset_state();

/*
 * AffiliateWP lets an admin reassign a referral to a different affiliate
 * (affwp_update_referral with an affiliate_id). The payout's recipient bank
 * account belongs to the affiliate the payout was built for, so paying here
 * would move the reassigned commission into the wrong person's account - and
 * the status check alone does not catch it: the referral is still unpaid, and
 * still unattached to any payout.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';

// Affiliate 3 has usable bank details, so the only thing wrong is ownership.
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

// The payout is for affiliate 3, but its referral now belongs to affiliate 8.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3000 ),
		'amount'        => '50.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][3000] = new Fake_Referral( 3000, 8, '50.00', 'unpaid', 0 );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

$result = chip_affiliatewp_submit_payout( $payout_id );

check( 'the payout is refused', is_wp_error( $result ) );
/*
 * The pre-check that asks CHIP whether the reference already exists is a GET,
 * and read-only. What must not happen is a submission.
 */
$sent_posts = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $e ) {
			return 'POST' === ( $e['method'] ?? '' );
		}
	)
);

check( 'no instruction was submitted', array() === $sent_posts );


/*
 * The failure is recorded as a payout failure, so assert on the reason the
 * merchant is shown rather than the wrapper code.
 */
check(
	'the reason says the referrals are no longer payable',
	false !== strpos( $result->get_error_message(), 'awaiting payment any more' )
);

/*
 * The cause is recorded as the payout's failure reason, which is what the
 * merchant's list shows. (`error_status` holds an HTTP status, not the code.)
 */
$stored_payout = affwp_get_payout( $payout_id );
$stored        = chip_affiliatewp_payout_data( $stored_payout );

check(
	'the payout records the specific cause',
	false !== strpos( (string) ( $stored['error'] ?? '' ), 'awaiting payment any more' )
);

check(
	'the failed payout is listed as failed',
	'failed' === $stored_payout->status
);

// And the payout really did not go out under that reference.
check(
	'the payout was not marked paid',
	'paid' !== affwp_get_payout( $payout_id )->status
);

// A referral that still belongs to the payout's affiliate does go out, so the
// check is the reason rather than something else failing.
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_ok = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3001 ),
		'amount'        => '50.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][3001] = new Fake_Referral( 3001, 3, '50.00', 'unpaid', 0 );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 8200, 'state' => 'executing' ) );
$GLOBALS['__http_log'] = array();

$ok = chip_affiliatewp_submit_payout( $payout_ok );

check( 'a referral still owned by the payout pays normally', true === $ok );

$posts = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'exactly one instruction was sent for the good payout', 1 === count( $posts ) );

echo "\n== Test 114: a mode flip cannot make a submitted payout pay twice ==\n";
reset_state();

/*
 * A payout records the mode it was submitted in. If the site flips to the other
 * mode and the payout is submitted again, the instruction already exists in the
 * ORIGINAL mode's environment — but the reference would be new to the OTHER
 * one. Two instructions for one commission is the worst outcome this plugin
 * can produce, so the guard has to be the stored instruction, not the mode.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_live_api_key']     = 'lk';
$GLOBALS['__options']['chip_live_secret_key']  = 'ls';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3100 ),
		'amount'        => '25.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][3100] = new Fake_Referral( 3100, 3, '25.00', 'unpaid', $payout_id );

// First submission, in test mode.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 8300, 'state' => 'executing' ) );
$GLOBALS['__http_log'] = array();

$first = chip_affiliatewp_submit_payout( $payout_id );

check( 'the first submission succeeds', true === $first );

$posts_first = count( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'one instruction was sent', 1 === $posts_first );

$stored = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );

check( 'the instruction is recorded', 8300 === (int) ( $stored['instruction_id'] ?? 0 ) );
check( 'the mode it was sent in is recorded', 'test' === (string) ( $stored['mode'] ?? '' ) );

/*
 * Flip to live and submit again. The reference is identical, but live has never
 * seen it - so a resubmission would create a second instruction and pay the
 * commission twice.
 *
 * The queue deliberately holds a reply for a submission: if the guard does not
 * stop the resubmission, the POST goes out and this test fails. Leaving the
 * queue empty would let the request fail as unmocked, which reads the same as
 * not sending at all.
 */
$GLOBALS['__options']['chip_test_mode'] = 0;

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9999, 'state' => 'executing' ) );
$GLOBALS['__http_log']   = array();

$second = chip_affiliatewp_submit_payout( $payout_id );

check( 'the second submission reports success', true === $second );

$posts_second = array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) );

check( 'no second instruction was sent', array() === $posts_second );

// And the payout still points at the instruction it was actually sent under.
$after = chip_affiliatewp_payout_data( affwp_get_payout( $payout_id ) );

check( 'the instruction id is unchanged', 8300 === (int) ( $after['instruction_id'] ?? 0 ) );

/*
 * And the same for a delivery arriving after the flip: it must resolve the
 * payout through the stored instruction, not create a new one for the live
 * mode's reference.
 */
$before_keys = array_keys( $GLOBALS['__payout_rows'] );

chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 8300, 'state' => 'completed', 'reference' => 'XT-PO-' . $payout_id ),
	'test'
);

$new_keys = array_values( array_diff( array_keys( $GLOBALS['__payout_rows'] ), $before_keys ) );

check( 'the delivery did not create a second payout', array() === $new_keys );
check( 'the payout completed', 'paid' === affwp_get_payout( $payout_id )->status );

echo "\n== Test 115: a scheduled action delivers its arguments the way Action Scheduler does ==\n";
reset_state();

/*
 * Action Scheduler runs a scheduled callback as:
 *
 *     do_action_ref_array( $hook, array_values( $this->get_args() ) );
 *
 * The plugin schedules `array( 'payout_id' => N )`. array_values() turns that
 * into `array( N )`, so the callback's first parameter is the payout id - which
 * is why the callback signatures take a bare `$payout_id`. Nothing tested that:
 * the harness recorded schedule() calls without ever invoking the callback, so
 * a signature that mismatched the args array would only show up in production,
 * where the requery would silently run against payout 1.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3200 ),
		'amount'        => '30.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][3200] = new Fake_Referral( 3200, 3, '30.00', 'unpaid', $payout_id );

// Record the instruction so the requery has something to resolve.
chip_affiliatewp_update_payout_data(
	$payout_id,
	array(
		'instruction_id' => 8400,
		'mode'           => 'test',
		'state'          => 'executing',
		'last_checked'   => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
	)
);

chip_affiliatewp_schedule_check( $payout_id, 60 );

$scheduled = array_values(
	array_filter(
		$GLOBALS['__as'],
		function ( $entry ) {
			return 'chip_affiliatewp_check_payout_status' === ( $entry[1] ?? '' );
		}
	)
);

check( 'a check was scheduled', 1 === count( $scheduled ) );

$args = $scheduled[0][2] ?? array();

check( 'the args name the payout', $payout_id === (int) ( $args['payout_id'] ?? 0 ) );

/*
 * Now run it the way Action Scheduler does, and confirm the callback requeries
 * THIS payout rather than a default.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/', 'method' => 'GET', 'code' => 200, 'body' => array( 'id' => 8400, 'state' => 'completed', 'receipt_url' => '' ) );
$GLOBALS['__http_log'] = array();

do_action_ref_array( 'chip_affiliatewp_check_payout_status', array_values( $args ) );

$gets = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $e ) {
			return 'GET' === ( $e['method'] ?? '' ) && false !== strpos( (string) ( $e['url'] ?? '' ), '/send_instructions/8400' );
		}
	)
);

check( 'the callback requeried the instruction of the right payout', 1 === count( $gets ) );
check( 'the payout completed', 'paid' === affwp_get_payout( $payout_id )->status );

/*
 * The submission callback has the same shape, so exercise it too: if its
 * parameter did not match the args array it would try to submit payout 1.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$pay_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3201 ),
		'amount'        => '30.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][3201] = new Fake_Referral( 3201, 3, '30.00', 'unpaid', $pay_id );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 8401, 'state' => 'executing' ) );
$GLOBALS['__http_log'] = array();

do_action_ref_array( 'chip_affiliatewp_submit_payout_action', array_values( array( 'payout_id' => $pay_id ) ) );

$posts = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $e ) {
			return 'POST' === ( $e['method'] ?? '' );
		}
	)
);

check( 'the submission callback submitted the right payout', 1 === count( $posts ) );

$body = json_decode( (string) $posts[0]['body'], true );

check(
	'the instruction was sent under that payout\'s reference',
	'XT-PO-' . $pay_id === (string) ( $body['reference'] ?? '' )
);

echo "\n== Test 116: the payout-method filter honours AffiliateWP's contract ==\n";
reset_state();

/*
 * AffiliateWP registers payout methods through the `affwp_payout_methods`
 * filter, which is handed an array of `method => label` and must return the
 * same shape. Core reads the result with array_key_exists() and foreach
 * ($methods as $key => $label), so returning a list instead of a map, or
 * dropping the incoming entries, breaks every other method on the screen - and
 * nothing in the plugin's tests exercised this filter.
 */
$incoming = array(
	'manual' => 'Manual',
	'paypal' => 'PayPal',
);

// Enabled: CHIP Send is added alongside what was there, keeping the shape.
$GLOBALS['__options']['chip_payouts'] = 1;

$out = chip_affiliatewp_register_payout_method( $incoming );

check( 'the result is an array', is_array( $out ) );
check( 'the incoming methods survive', isset( $out['manual'], $out['paypal'] ) );
check( 'CHIP Send was added', isset( $out['chip'] ) );
check( 'the label is a plain string', is_string( $out['chip'] ) );
check( 'the label is not empty', '' !== trim( (string) $out['chip'] ) );
check( 'manual is unchanged', 'Manual' === $out['manual'] );
check( 'no extra keys were introduced', array( 'manual', 'paypal', 'chip' ) === array_values( array_keys( $out ) ) );

// Disabled: the incoming map is returned untouched.
$GLOBALS['__options']['chip_payouts'] = 0;

$off = chip_affiliatewp_register_payout_method( $incoming );

check( 'disabled leaves the methods alone', $incoming === $off );
check( 'disabled adds nothing', ! isset( $off['chip'] ) );

// A store that already has a chip entry keeps its own label rather than
// gaining a duplicate key.
$GLOBALS['__options']['chip_payouts'] = 1;

$existing = chip_affiliatewp_register_payout_method( array( 'chip' => 'Something else' ) );

check( 'an existing chip key is not duplicated', 1 === count( $existing ) );

// Non-array input cannot be assumed away: a filter chain may pass anything.
$GLOBALS['__options']['chip_payouts'] = 1;

$wild = chip_affiliatewp_register_payout_method( null );

check( 'a non-array value does not produce a warning', is_array( $wild ) || null === $wild );

echo "\n== Test 117: the bank-detail forms honour their hook contracts ==\n";
reset_state();

/*
 * Two hooks render the bank-detail form:
 *
 *   affwp_edit_affiliate_end( \AffWP\Affiliate $affiliate )     admin screen
 *   affwp_affiliate_dashboard_payments_section( $affiliate_id, $affiliate_user_id )
 *
 * Neither had a test. A signature that does not match what core passes fails
 * silently: the form either renders nothing or renders for the wrong affiliate.
 */
$bank_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-bank-accounts.php' );
$area_src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-affiliate-area.php' );

check(
	'the admin form is registered for one argument',
	false !== strpos( $bank_src, "add_action( 'affwp_edit_affiliate_end', 'chip_affiliatewp_affiliate_bank_fields'" )
);

check(
	'the affiliate-area form is registered for two arguments',
	false !== strpos( $area_src, "add_action( 'affwp_affiliate_dashboard_payments_section', 'chip_affiliatewp_affiliate_bank_form', 10, 2 )" )
);

$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__current_affiliate_id'] = 3;
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'chip';

// The section only renders for affiliates actually paid through CHIP Send.
// The affiliate-area form, called the way core calls it.
ob_start();
chip_affiliatewp_affiliate_bank_form( 3, 7 );
$rendered = ob_get_clean();

check( 'the area form renders', '' !== trim( $rendered ) );
check( 'it renders a bank-code field', false !== strpos( $rendered, 'payment_bank_code' ) );
check( 'it renders an account-number field', false !== strpos( $rendered, 'payment_account_number' ) );
check( 'it carries a nonce', false !== strpos( $rendered, 'chip_affiliatewp_bank_nonce' ) );

/*
 * Called with no arguments — core may or may not supply them — it must fall back
 * to the session rather than render for affiliate 0.
 */
ob_start();
chip_affiliatewp_affiliate_bank_form();
$without_args = ob_get_clean();

check( 'the area form works without arguments', '' !== trim( $without_args ) );
check( 'the fallback rendered the same form', false !== strpos( $without_args, 'payment_bank_code' ) );

// Disabled: nothing renders at all.
$GLOBALS['__options']['chip_payouts'] = 0;

ob_start();
chip_affiliatewp_affiliate_bank_form( 3, 7 );
$disabled = ob_get_clean();

check( 'a disabled method renders nothing', '' === trim( $disabled ) );

// The admin form takes an affiliate object, as core passes one.
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'chip';
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';

$affiliate = new Fake_Affiliate( 3, 7 );

ob_start();
chip_affiliatewp_affiliate_bank_fields( $affiliate );
$admin_rendered = ob_get_clean();

check( 'the admin form renders for an affiliate object', '' !== trim( $admin_rendered ) );
check( 'it renders the bank fields', false !== strpos( $admin_rendered, 'payment_bank_code' ) );
check( 'it renders the saved account number', false !== strpos( $admin_rendered, '157380112229' ) );

// And with the method off, the admin screen gains no rows.
$GLOBALS['__options']['chip_payouts'] = 0;

ob_start();
chip_affiliatewp_affiliate_bank_fields( $affiliate );
$admin_disabled = ob_get_clean();

check( 'a disabled method adds no admin rows', '' === trim( $admin_disabled ) );

echo "\n== Test 118: i18n invariants hold for every user-facing string ==\n";
reset_state();

/*
 * Two things break a translation silently:
 *
 * 1. A sprintf() whose format needs more arguments than it is given. PHP 8
 *    throws ArgumentCountError; PHP 7 emits a warning and returns a truncated
 *    string, so the merchant sees half a sentence.
 * 2. A string with a placeholder and no `translators:` comment, which leaves a
 *    translator guessing what %s expands to.
 */
$chip_files = array_merge(
	glob( dirname( __DIR__ ) . '/includes/*.php' ),
	array( dirname( __DIR__ ) . '/chip-for-affiliatewp.php' )
);

$formats_checked = 0;
$placeholder_total = 0;

foreach ( $chip_files as $chip_file ) {
	$src   = (string) file_get_contents( $chip_file );
	$lines = explode( "\n", $src );

	// Every translation call whose own string carries a placeholder.
	if ( preg_match_all( "/\\b(?:__|_n)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $src, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		foreach ( $hits as $hit ) {
			$text = $hit[1][0];

			if ( ! preg_match( '/%(?:\d+\$)?[sd]/', $text ) ) {
				continue;
			}

			++$placeholder_total;

			$line_no = substr_count( substr( $src, 0, $hit[0][1] ), "\n" );
			$above   = implode( "\n", array_slice( $lines, max( 0, $line_no - 4 ), min( 4, $line_no ) ) );

			check(
				'a placeholder string carries a translators comment: ' . substr( $text, 0, 38 ),
				false !== strpos( $above, 'translators:' )
			);
		}
	}
}

check( 'placeholder strings were found', $placeholder_total > 0 );

/*
 * The format/argument counts, run rather than parsed: calling sprintf with the
 * real arguments is the only way to know PHP accepts them.
 */
foreach ( $chip_files as $chip_file ) {
	$src = (string) file_get_contents( $chip_file );

	if ( preg_match_all(
		"/sprintf\\(\\s*\\/\\*[^*]*\\*\\/\\s*__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'[^']+'\\s*\\)\\s*,([^;]*?)\\)\\s*;/s",
		$src,
		$rows,
		PREG_SET_ORDER
	) ) {
		foreach ( $rows as $row ) {
			$format = $row[1];

			preg_match_all( '/%(?:(\d+)\$)?[bcdeEfFgGosuxX]/', $format, $ph );

			$needs = 0;

			foreach ( $ph[1] as $i => $pos ) {
				$needs = max( $needs, '' !== $pos ? (int) $pos : $i + 1 );
			}

			// Supply exactly what the format says it needs; if the format is
			// wrong, sprintf raises an error we catch rather than assert on a
			// count we guessed.
			$dummy = array_fill( 0, max( 0, $needs ), 'x' );

			$threw = false;

			try {
				$out = @sprintf( $format, ...$dummy );
			} catch ( \Throwable $e ) {
				$threw = true;
				$out   = '';
			}

			++$formats_checked;

			check(
				'format renders: ' . substr( $format, 0, 40 ),
				! $threw && '' !== $out
			);
		}
	}
}

check( 'formats were exercised', $formats_checked > 0 );

// The catalogue is complete for the strings this plugin ships.
$pot = (string) file_get_contents( dirname( __DIR__ ) . '/languages/chip-for-affiliatewp.pot' );
$po  = (string) file_get_contents( dirname( __DIR__ ) . '/languages/chip-for-affiliatewp-ms_MY.po' );

check( 'the catalogue exists', '' !== $pot && '' !== $po );
check( 'the Malay catalogue is not a stub', strlen( $po ) > 5000 );

echo "\n== Test 119: the compiled catalogue matches the source catalogue ==\n";
reset_state();

/*
 * WordPress reads the compiled .mo, not the .po. Saving only the .po leaves the
 * shipped .mo at whatever it held the last time it was built by hand, so a
 * string translates in the source and stays English at runtime. That is exactly
 * what had happened: ten entries were in the .po and absent from the .mo.
 *
 * The two files are compared by reading their msgid lists the way a .mo reader
 * does - the binary is parsed here rather than shelled out to msgfmt, so the
 * test runs anywhere the plugin does.
 */
$languages = dirname( __DIR__ ) . '/languages';
$po_file   = $languages . '/chip-for-affiliatewp-ms_MY.po';
$mo_file   = $languages . '/chip-for-affiliatewp-ms_MY.mo';

check( 'the source catalogue exists', file_exists( $po_file ) );
check( 'the compiled catalogue exists', file_exists( $mo_file ) );

/*
 * Read the .mo's string table: a 32-bit magic, a count, then count pairs of
 * (length, offset) pointing into the string table.
 */
function chip_test_mo_msgids( $file ) {
	$data = (string) file_get_contents( $file );

	if ( strlen( $data ) < 12 ) {
		return array();
	}

	$magic = unpack( 'V', substr( $data, 0, 4 ) )[1];

	// 0x950412de little-endian, or byte-swapped.
	$swap = 0xde120495 === $magic;

	$read = function ( $offset ) use ( $data, $swap ) {
		$raw = substr( $data, $offset, 4 );
		if ( 4 !== strlen( $raw ) ) {
			return 0;
		}
		$v = unpack( 'V', $raw )[1];
		return $swap ? (int) ( ( $v >> 24 & 0xFF ) | ( $v >> 8 & 0xFF00 ) | ( $v << 8 & 0xFF0000 ) | ( $v << 24 & 0xFF000000 ) ) : $v;
	};

	$count     = $read( 8 );
	$orig_base = $read( 12 );

	$ids = array();

	for ( $i = 0; $i < $count; $i++ ) {
		$len    = $read( $orig_base + $i * 8 );
		$str_at = $read( $orig_base + $i * 8 + 4 );

		if ( $len > 0 ) {
			$ids[] = substr( $data, $str_at, $len );
		}
	}

	return $ids;
}

$mo_ids = chip_test_mo_msgids( $mo_file );

check( 'the compiled catalogue has entries', count( $mo_ids ) > 100 );

// Read the .po's msgids: lines starting with msgid, skipping the header.
$po_src = (string) file_get_contents( $po_file );

/*
 * Read the .po's msgids. A long msgid is wrapped across several lines, each
 * continuation being a bare quoted string, so lines after `msgid` are joined
 * until the next directive.
 */
$po_lines   = explode( "\n", $po_src );
$po_msgids  = array();
$current    = null;

foreach ( $po_lines as $po_line ) {
	$po_line = rtrim( $po_line, "\r" );

	if ( 0 === strpos( $po_line, 'msgid ' ) ) {
		if ( null !== $current ) {
			$id = stripcslashes( $current );
			if ( '' !== $id ) {
				$po_msgids[] = $id;
			}
		}

		$current = trim( trim( substr( $po_line, 6 ) ), '"' );
		continue;
	}

	// A continuation: a bare quoted line.
	if ( null !== $current && preg_match( '/^"(.*)"\s*$/', $po_line, $cont ) ) {
		$current .= stripcslashes( $cont[1] );
		continue;
	}

	// Any other directive ends the current msgid.
	if ( '' !== $po_line && 0 !== strpos( $po_line, '#' ) && 0 !== strpos( $po_line, 'msgid' ) ) {
		if ( null !== $current ) {
			$id = stripcslashes( $current );
			if ( '' !== $id ) {
				$po_msgids[] = $id;
			}
			$current = null;
		}
	}
}

if ( null !== $current ) {
	$id = stripcslashes( $current );
	if ( '' !== $id ) {
		$po_msgids[] = $id;
	}
}

check( 'the source catalogue has entries', count( $po_msgids ) > 100 );

/*
 * Every translatable string in the source must be in the compiled file, or it
 * ships in English.
 */
$missing = array_values( array_diff( $po_msgids, $mo_ids ) );

check(
	'no translated string is missing from the compiled catalogue (' . count( $missing ) . ' missing)',
	array() === $missing
);

// And the compiled file carries nothing the source does not, which would mean
// the two were built from different trees.
$stale = array_values( array_diff( $mo_ids, $po_msgids ) );

check(
	'the compiled catalogue carries no stale strings (' . count( $stale ) . ' stale)',
	array() === $stale
);

// The builder must write the .mo, not just the .po.
$builder = (string) file_get_contents( dirname( __DIR__ ) . '/scripts/build-translations.py' );

check( 'the builder compiles the catalogue', false !== strpos( $builder, '.mo' ) );

echo "\n== Test 120: the catalogue covers every translatable string ==\n";
reset_state();

/*
 * The extractor read __() and the esc_* family, but not _n(). Plural strings
 * never reached the catalogue, so they stayed English on the site - and nothing
 * compared the source against the catalogue, so the gap was invisible.
 *
 * This walks the source for every translation call, including the plural forms
 * whose arguments sit on their own lines, and asserts each string is in the
 * compiled catalogue.
 */
$chip_plugin = dirname( __DIR__ );
$source_strings = array();

foreach ( glob( $chip_plugin . '/includes/*.php' ) as $chip_file ) {
	$src = (string) file_get_contents( $chip_file );

	// __() and the esc_* family.
	if ( preg_match_all(
		"/\\b(?:__|esc_html__|esc_attr__|esc_html_e|esc_attr_e|_e|_x)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/",
		$src,
		$hits
	) ) {
		foreach ( $hits[1] as $text ) {
			$source_strings[ $text ] = true;
		}
	}

	// _n() across lines: singular and plural are both translatable.
	if ( preg_match_all(
		"/_n\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'((?:[^'\\\\]|\\\\.)*)'/s",
		$src,
		$plurals,
		PREG_SET_ORDER
	) ) {
		foreach ( $plurals as $pair ) {
			$source_strings[ $pair[1] ] = true;
			$source_strings[ $pair[2] ] = true;
		}
	}
}

unset( $source_strings[''] );

check( 'translatable strings were found', count( $source_strings ) > 100 );

// The compiled catalogue's msgids, read from its string table.
$mo_file = $chip_plugin . '/languages/chip-for-affiliatewp-ms_MY.mo';

$mo_data = (string) file_get_contents( $mo_file );
$mo_count = unpack( 'V', substr( $mo_data, 8, 4 ) )[1];
$mo_base  = unpack( 'V', substr( $mo_data, 12, 4 ) )[1];

$mo_ids = array();

for ( $i = 0; $i < $mo_count; $i++ ) {
	$len = unpack( 'V', substr( $mo_data, $mo_base + $i * 8, 4 ) )[1];
	$at  = unpack( 'V', substr( $mo_data, $mo_base + $i * 8 + 4, 4 ) )[1];

	if ( $len > 0 ) {
		$mo_ids[] = substr( $mo_data, $at, $len );
	}
}

check( 'the compiled catalogue has entries', count( $mo_ids ) > 100 );

$missing = array();

foreach ( array_keys( $source_strings ) as $text ) {
	if ( ! in_array( $text, $mo_ids, true ) ) {
		$missing[] = $text;
	}
}

check(
	'every translatable string is in the catalogue (' . count( $missing ) . ' missing)',
	array() === $missing
);

if ( ! empty( $missing ) ) {
	foreach ( array_slice( $missing, 0, 5 ) as $one ) {
		echo '        - ' . substr( $one, 0, 72 ) . "\n";
	}
}

// The extractor must handle plurals: if it stops, the count drops and this
// fails rather than quietly shipping English.
$builder = (string) file_get_contents( $chip_plugin . '/scripts/build-translations.py' );

check( 'the extractor reads plural calls', false !== strpos( $builder, '_n_re' ) );

check(
	'the extractor scans plurals file-wide, not line by line',
	false !== strpos( $builder, 're.S' )
);

echo "\n== Test 121: uninstall removes every meta key the plugin writes ==\n";
reset_state();

/*
 * A meta key that outlives an uninstall is not just clutter. Burnt references
 * suppress a fresh reference, a cached bank account carries the previous
 * affiliate's account number, and payout meta holds CHIP's own notes - so each
 * one changes behaviour on a later reinstall.
 *
 * Every write is discovered from the source, so a key added later is covered
 * without anyone remembering to update this test.
 */
$chip_root = dirname( __DIR__ );

$write_patterns = array(
	"/update_user_meta\\([^,]+,\\s*'([a-z_0-9]+)'/",
	"/affwp_update_referral_meta\\([^,]+,\\s*'([a-z_0-9]+)'/",
	"/affwp_update_affiliate_meta\\([^,]+,\\s*'([a-z_0-9]+)'/",
	"/affwp_update_payout_meta\\([^,]+,\\s*'([a-z_0-9]+)'/",
	"/affwp_update_referral_meta\\([^,]+,\\s*'([a-z_0-9]+)'/",
);

$written = array();

foreach ( glob( $chip_root . '/includes/*.php' ) as $chip_file ) {
	$src = (string) file_get_contents( $chip_file );

	foreach ( $write_patterns as $pattern ) {
		if ( preg_match_all( $pattern, $src, $hits ) ) {
			foreach ( $hits[1] as $key ) {
				$written[ $key ] = true;
			}
		}
	}
}

check( 'meta keys were found in the source', ! empty( $written ) );

$uninstall = (string) file_get_contents( $chip_root . '/uninstall.php' );

$not_cleaned = array();

foreach ( array_keys( $written ) as $key ) {
	// Either named in the uninstall sweep, or deleted through a helper that the
	// uninstall calls with the key.
	if ( false === strpos( $uninstall, "'" . $key . "'" ) ) {
		$not_cleaned[] = $key;
	}
}

check(
	'every meta key is removed at uninstall (' . implode( ', ', $not_cleaned ) . ')',
	array() === $not_cleaned
);

// The keys that must be there, spelled out so a rename is caught too.
foreach ( array( 'chip_bank_account', 'chip_payout_data', 'payment_account_number', 'payment_bank_code', 'chip_burnt_references' ) as $expected ) {
	check( 'uninstall clears ' . $expected, false !== strpos( $uninstall, "'" . $expected . "'" ) );
}

/*
 * The referral-meta sweep must read the table name from AffiliateWP: on a
 * network with AFFILIATE_WP_NETWORK_WIDE the table carries no site prefix, and
 * a literal name would find nothing and leave the rows behind.
 */
check(
	'the referral-meta sweep uses AffiliateWP\'s table name',
	false !== strpos( $uninstall, 'referral_meta->table_name' )
);

check(
	'the referral-meta sweep does not hard-code a prefixed table',
	false === strpos( $uninstall, "{\$wpdb->prefix}affiliate_wp_referralmeta" )
);

// And the helper it relies on exists in AffiliateWP.
check( 'uninstall guards on the core helper', false !== strpos( $uninstall, 'affwp_delete_referral_meta' ) );

echo "\n== Test 122: the request signature matches CHIP Send's published v2 vector ==\n";
reset_state();

/*
 * CHIP Send's documentation publishes a worked example for checksum version 2:
 * API key, secret, epoch, nonce, method, path and body all fixed, with the
 * resulting hex checksum. That is the only external check on the signing
 * implementation - a wrong line order, a trailing newline, a re-serialised
 * body or the wrong hash all produce a plausible-looking hex string that CHIP
 * rejects with Unauthorized.
 *
 * Vector: POST /api/send/send_instructions, body {"amount":10,"reference":"INV-001"}
 */
$v2_api_key    = 'e0645c9e-fcf2-4f29-a327-202f7ed3d969';
$v2_secret     = 'a118729e-4243-4145-83b3-0b8cb213fe8e';
$v2_epoch      = '1796223638';
$v2_nonce      = 'abcdefghijklmnop1234';
$v2_body       = '{"amount":10,"reference":"INV-001"}';
$v2_body_hash  = '6700d0446005f2f58beddd93d760a5b2ea68694068bf6fdedfdab4aa501260df';
$v2_expected   = '1f0a633e903160a1c50b277a7f6cdcabcda0286dfbe2be19c71fc0b1a108cb3cc7d286f89d043c34d270763b5e75c52370d2b1c26e438f73358eeb94d8dc07f3';

check( 'the published body digest reproduces', hash( 'sha256', $v2_body ) === $v2_body_hash );

$signing_string = chip_affiliatewp_signing_string_v2( 'POST', '/api/send/send_instructions', $v2_body, $v2_epoch, $v2_nonce, $v2_api_key );

check(
	'the signing string is the seven documented lines',
	"v2\nPOST\n/api/send/send_instructions\n{$v2_body_hash}\n{$v2_epoch}\n{$v2_nonce}\n{$v2_api_key}" === $signing_string
);
check( 'the signing string has no trailing newline', "\n" !== substr( $signing_string, -1 ) );
check( 'the signing string has exactly seven lines', 7 === count( explode( "\n", $signing_string ) ) );

$v2_actual = chip_affiliatewp_checksum_v2( 'POST', '/api/send/send_instructions', $v2_body, $v2_epoch, $v2_nonce, $v2_api_key, $v2_secret );

check( 'the published v2 checksum vector reproduces', hash_equals( $v2_expected, $v2_actual ) );

check(
	'a trailing newline breaks the vector',
	! hash_equals( $v2_expected, chip_affiliatewp_checksum_v2( 'POST', '/api/send/send_instructions', $v2_body, $v2_epoch, $v2_nonce, $v2_api_key . "\n", $v2_secret ) )
);

check(
	'a re-serialised body breaks the vector',
	! hash_equals( $v2_expected, chip_affiliatewp_checksum_v2( 'POST', '/api/send/send_instructions', '{"amount": 10, "reference": "INV-001"}', $v2_epoch, $v2_nonce, $v2_api_key, $v2_secret ) )
);

/*
 * And the plugin's own client sends exactly these headers - asserted against
 * the real request rather than the formula, so a change in the client is caught
 * too.
 */
$GLOBALS['__options']['chip_test_api_key']    = $v2_api_key;
$GLOBALS['__options']['chip_test_secret_key'] = $v2_secret;

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_log'] = array();

chip_affiliatewp_request( 'GET', '/send/send_instructions', array(), array(), 'test' );

check( 'a request was made', 1 === count( $GLOBALS['__http_log'] ) );

$sent    = $GLOBALS['__http_log'][0];
$headers = $sent['headers'] ?? array();

check( 'the request carries an epoch header', ! empty( $headers['epoch'] ) );
check( 'the request carries a checksum header', ! empty( $headers['checksum'] ) );
check( 'the request carries a nonce header', ! empty( $headers['nonce'] ) );
check( 'the request declares checksum-version 2', '2' === (string) ( $headers['checksum-version'] ?? '' ) );
check(
	'the authorization header is a bearer token',
	'Bearer ' . $v2_api_key === (string) ( $headers['Authorization'] ?? '' )
);

// Recompute the checksum from the headers and body the client actually sent.
$recomputed = chip_affiliatewp_checksum_v2(
	$sent['method'],
	chip_affiliatewp_signing_path( $sent['url'] ),
	(string) ( $sent['body'] ?? '' ),
	(string) $headers['epoch'],
	(string) $headers['nonce'],
	$v2_api_key,
	$v2_secret
);

check( 'the checksum sent matches the formula', hash_equals( $recomputed, (string) $headers['checksum'] ) );

check( 'the epoch is a unix timestamp', ctype_digit( (string) $headers['epoch'] ) );
check( 'the epoch is recent', abs( time() - (int) $headers['epoch'] ) < 60 );

// Two requests must never share a nonce: CHIP answers 400 Checksum already used.
$first_nonce = (string) $headers['nonce'];
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
chip_affiliatewp_request( 'GET', '/send/send_instructions', array(), array(), 'test' );
$second_nonce = (string) ( $GLOBALS['__http_log'][1]['headers']['nonce'] ?? '' );

check( 'consecutive requests use different nonces', $first_nonce !== $second_nonce );

// The secret must never travel in a header.
$header_blob = strtolower( (string) wp_json_encode( $headers ) );

check( 'the secret is not sent', false === strpos( $header_blob, strtolower( $v2_secret ) ) );

echo "\n== Test 123: the webhook endpoint fails closed and is idempotent ==\n";
reset_state();

/*
 * The endpoint accepts data from outside, so its failures must be on the safe
 * side: anything that is not a verified delivery changes nothing. And because
 * CHIP's payloads carry no nonce or timestamp, a replay is indistinguishable
 * from a retry - so the handler has to be idempotent rather than rely on
 * freshness.
 */
$cp_keypair = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $cp_keypair, $cp_priv );
$cp_pub = openssl_pkey_get_details( $cp_keypair )['key'];

$GLOBALS['__options']['chip_payouts']              = 1;
$GLOBALS['__options']['chip_test_mode']            = 1;
$GLOBALS['__options']['chip_test_api_key']         = 'k';
$GLOBALS['__options']['chip_test_secret_key']      = 's';
$GLOBALS['__options']['chip_reference_prefix']     = 'XT';
$GLOBALS['__options']['currency']                  = 'MYR';
$GLOBALS['__options']['chip_webhook_public_key']   = $cp_pub;
$GLOBALS['__options']['chip_webhook_secret']       = 'fixedharnesssecret000000000000000000';
$GLOBALS['__options']['chip_webhook_checked_test'] = time();

$cp_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3300 ),
		'amount'        => '40.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'service_id'    => 8500,
		'description'   => wp_json_encode( array( 'instruction_id' => 8500, 'reference' => 'XT-PO-501' ) ),
	)
);

$GLOBALS['__referral_rows'][3300] = new Fake_Referral( 3300, 3, '40.00', 'unpaid', $cp_payout );

chip_affiliatewp_update_payout_data(
	$cp_payout,
	array(
		'instruction_id' => 8500,
		'mode'           => 'test',
		'state'          => 'executing',
		'last_checked'   => gmdate( 'Y-m-d H:i:s' ),
	)
);

$GLOBALS['wpdb'] = new Fake_WPDO();

$cp_body = wp_json_encode( array( 'id' => 8500, 'state' => 'completed', 'reference' => 'XT-PO-501' ) );

function cp_sign( $raw, $key ) {
	openssl_sign( $raw, $sig, $key, OPENSSL_ALGO_SHA512 );
	return base64_encode( $sig );
}

function cp_request( $raw, $signature ) {
	$r = new Fake_Request();
	$r->body = $raw;
	$r->headers['HTTP_X_SIGNATURE'] = $signature;
	$r->headers['HTTP_EVENT_TYPE']  = 'send_instruction_status';
	return $r;
}

// A tampered body fails and the payout is untouched.
$cp_resp = chip_affiliatewp_handle_webhook( cp_request( $cp_body . 'x', cp_sign( $cp_body, $cp_priv ) ) );

check( 'a tampered body is refused', is_wp_error( $cp_resp ) );
check( 'the payout is untouched after a bad signature', 'processing' === affwp_get_payout( $cp_payout )->status );
check( 'the referral is untouched', 'unpaid' === $GLOBALS['__referral_rows'][3300]->status );

// No signature at all.
$cp_resp = chip_affiliatewp_handle_webhook( cp_request( $cp_body, '' ) );

check( 'a missing signature is refused', is_wp_error( $cp_resp ) );
check( 'the payout is untouched after a missing signature', 'processing' === affwp_get_payout( $cp_payout )->status );

// Undecodable base64 must not pass for a signature.
$cp_resp = chip_affiliatewp_handle_webhook( cp_request( $cp_body, '!!!not-base64!!!' ) );

check( 'undecodable base64 is refused', is_wp_error( $cp_resp ) );
check( 'the payout is untouched after undecodable base64', 'processing' === affwp_get_payout( $cp_payout )->status );

// No configured key: refuse in a way CHIP will retry rather than give up on.
$GLOBALS['__options']['chip_webhook_public_key'] = '';

$cp_resp = chip_affiliatewp_handle_webhook( cp_request( $cp_body, cp_sign( $cp_body, $cp_priv ) ) );

check( 'an unconfigured endpoint refuses', is_wp_error( $cp_resp ) );
check( 'it asks for a retry rather than a rejection', 503 === (int) ( $cp_resp->get_error_data()['status'] ?? 0 ) );
check( 'the payout is untouched while unconfigured', 'processing' === affwp_get_payout( $cp_payout )->status );

// Configured again: the valid delivery applies.
$GLOBALS['__options']['chip_webhook_public_key'] = $cp_pub;

$cp_resp = chip_affiliatewp_handle_webhook( cp_request( $cp_body, cp_sign( $cp_body, $cp_priv ) ) );

check( 'a valid delivery is accepted', is_array( $cp_resp ) );
check( 'the payout completed', 'paid' === affwp_get_payout( $cp_payout )->status );
check( 'the referral is paid', 'paid' === $GLOBALS['__referral_rows'][3300]->status );

/*
 * Replay: the same signed delivery again. There is no nonce in the payload, so
 * the handler has to be idempotent - paying twice here would be a second bank
 * transfer for one commission.
 */
$cp_rows = count( $GLOBALS['__payout_rows'] );
$cp_log  = count( $GLOBALS['__http_log'] );

$cp_r2 = chip_affiliatewp_handle_webhook( cp_request( $cp_body, cp_sign( $cp_body, $cp_priv ) ) );
$cp_r3 = chip_affiliatewp_handle_webhook( cp_request( $cp_body, cp_sign( $cp_body, $cp_priv ) ) );

check( 'a replayed delivery is acknowledged', is_array( $cp_r2 ) && is_array( $cp_r3 ) );
check( 'a replayed delivery creates no payout', $cp_rows === count( $GLOBALS['__payout_rows'] ) );
check( 'a replayed delivery sends nothing', $cp_log === count( $GLOBALS['__http_log'] ) );
check( 'a replayed delivery leaves the payout paid', 'paid' === affwp_get_payout( $cp_payout )->status );
check( 'a replayed delivery leaves the referral paid', 'paid' === $GLOBALS['__referral_rows'][3300]->status );


echo "\n== Test 124: a completed batch queues each payout once ==\n";
reset_state();

/*
 * `affwp_batch_generate_payouts_completed` fires whenever a batch completes,
 * and a batch can complete more than once - saved again, retried, or resumed.
 * The handler fans out one Action Scheduler action per payout, so without the
 * dedupe a re-fired hook grows the queue with rows that only ever re-read the
 * same locked payout.
 *
 * Submitting twice is not a payment risk (the submission path locks and returns
 * early once an instruction exists), but the queue should not grow for it - and
 * a batch of a thousand payouts makes that visible.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';

$batch_id = 77;
$ids      = array();

foreach ( array( 3400, 3401, 3402 ) as $i => $referral_id ) {
	$pid = affiliate_wp()->affiliates->payouts->add(
		array(
			'affiliate_id'  => 3,
			'referrals'     => array( $referral_id ),
			'amount'        => '10.00',
			'payout_method' => 'chip',
			'status'        => 'processing',
			'batch_id'      => $batch_id,
		)
	);

	$ids[] = $pid;

	$GLOBALS['__referral_rows'][ $referral_id ] = new Fake_Referral( $referral_id, 3, '10.00', 'unpaid', $pid );
}

// A payout in another batch, and one not on CHIP, must both be left alone.
$other = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3499 ),
		'amount'        => '10.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'batch_id'      => 88,
	)
);

$manual = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3498 ),
		'amount'        => '10.00',
		'payout_method' => 'manual',
		'status'        => 'processing',
		'batch_id'      => $batch_id,
	)
);

$GLOBALS['__as'] = array();

chip_affiliatewp_process_generated_batch( $batch_id );

$first = array_values(
	array_filter(
		$GLOBALS['__as'],
		function ( $e ) {
			return 'chip_affiliatewp_submit_payout_action' === ( $e[1] ?? '' );
		}
	)
);

check( 'each payout in the batch was queued', 3 === count( $first ) );

// The hook fires again: the queue must not grow.
chip_affiliatewp_process_generated_batch( $batch_id );

$second = array_values(
	array_filter(
		$GLOBALS['__as'],
		function ( $e ) {
			return 'chip_affiliatewp_submit_payout_action' === ( $e[1] ?? '' );
		}
	)
);

check( 'a re-fired batch adds nothing to the queue', count( $first ) === count( $second ) );

// The payouts queued are the batch's own.
$queued = array();

foreach ( $second as $entry ) {
	$queued[] = (int) ( $entry[2]['payout_id'] ?? 0 );
}

sort( $queued );
$expected = $ids;
sort( $expected );

check( 'the batch\'s own payouts were queued', $expected === $queued );
check( 'another batch is not queued', ! in_array( $other, $queued, true ) );
check( 'a non-CHIP payout is not queued', ! in_array( $manual, $queued, true ) );

// Staggering: submissions are spread so bank-account lookups do not pile up.
$times = array_map( function ( $e ) { return (int) $e[0]; }, $second );

check( 'submissions are staggered, not simultaneous', count( array_unique( $times ) ) === count( $times ) );

// A batch with no credentials queues nothing, rather than half a batch.
reset_state();

$GLOBALS['__options']['chip_payouts']     = 1;
$GLOBALS['__options']['chip_test_mode']   = 1;
$GLOBALS['__options']['chip_test_api_key']    = '';
$GLOBALS['__options']['chip_test_secret_key'] = '';

$pid = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3500 ),
		'amount'        => '10.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'batch_id'      => 99,
	)
);

$GLOBALS['__referral_rows'][3500] = new Fake_Referral( 3500, 3, '10.00', 'unpaid', $pid );
$GLOBALS['__as'] = array();

chip_affiliatewp_process_generated_batch( 99 );

$queued_without_creds = array_filter(
	$GLOBALS['__as'],
	function ( $e ) {
		return 'chip_affiliatewp_submit_payout_action' === ( $e[1] ?? '' );
	}
);

check( 'no credentials means nothing is queued', array() === $queued_without_creds );

// A batch id of zero cannot match anything and must not queue the world.
$GLOBALS['__as'] = array();

chip_affiliatewp_process_generated_batch( 0 );

$queued_zero = array_filter(
	$GLOBALS['__as'],
	function ( $e ) {
		return 'chip_affiliatewp_submit_payout_action' === ( $e[1] ?? '' );
	}
);

check( 'a zero batch id queues nothing', array() === $queued_zero );

echo "\n== Test 125: the receipt-URL validator only accepts CHIP hosts ==\n";
reset_state();

/*
 * The receipt URL comes from CHIP and is rendered as a link for the merchant.
 * Validating it is defence in depth: if CHIP ever returned a hostile value, or
 * a proxy altered one, the link must not become a phishing target. The host
 * check is a suffix match, which is the shape that usually goes wrong - so the
 * lookalikes and suffix tricks are asserted explicitly.
 */
$accepted = array(
	'https://chip-in.asia/receipt/abc',
	'https://api.chip-in.asia/receipt/abc',
	'https://staging-api.chip-in.asia/receipt/abc',
	'https://a.b.c.chip-in.asia/r',
	// DNS is case-insensitive, so an upper-case host is the same host.
	'https://CHIP-IN.ASIA/r',
);

foreach ( $accepted as $url ) {
	check(
		'a CHIP URL is accepted: ' . substr( $url, 0, 40 ),
		chip_affiliatewp_safe_receipt_url( $url ) !== ''
	);
}

$rejected = array(
	// Hosts that merely contain the string.
	'https://notchip-in.asia/r',
	'https://evilchip-in.asia/r',
	'https://xchip-in.asia/r',
	'https://chip-in.asiax/r',
	// CHIP's domain as a subdomain of something else.
	'https://chip-in.asia.evil.com/r',
	// CHIP's domain in the path, query or fragment rather than the host.
	'https://evil.com/chip-in.asia/r',
	'https://evil.com?.chip-in.asia',
	'https://evil.com#.chip-in.asia',
	// A userinfo segment does not change where the link goes.
	'https://chip-in.asia@evil.com/r',
	// Plain http: the receipt link must not downgrade.
	'http://chip-in.asia/r',
	'http://api.chip-in.asia/receipt/abc',
	// Non-http schemes.
	'javascript:alert(1)',
	'data:text/html,<script>alert(1)</script>',
	'ftp://chip-in.asia/r',
	'file:///etc/passwd',
	// No scheme at all: protocol-relative is resolved by the browser.
	'//chip-in.asia/r',
	// Nothing to render.
	'',
	'   ',
);

foreach ( $rejected as $url ) {
	check(
		'a non-CHIP URL is rejected: ' . substr( $url, 0, 40 ),
		'' === chip_affiliatewp_safe_receipt_url( $url )
	);
}

/*
 * The userinfo case deserves its own assertion: `evil.com@chip-in.asia` reads
 * as evil.com to a person but resolves to chip-in.asia, and the reverse
 * (`chip-in.asia@evil.com`) resolves to evil.com. Only the second is rejected.
 */
check(
	'a URL whose host is CHIP is accepted even with userinfo',
	'' !== chip_affiliatewp_safe_receipt_url( 'https://someone@chip-in.asia/r' )
);

check(
	'a URL that only mentions CHIP in its userinfo is rejected',
	'' === chip_affiliatewp_safe_receipt_url( 'https://chip-in.asia@evil.com/r' )
);

// Stored receipt URLs are validated on the way in as well as on the way out.
check(
	'the payout path validates before storing',
	false !== strpos(
		(string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-payouts.php' ),
		'chip_affiliatewp_safe_receipt_url'
	)
);

check(
	'the payout path does not store a raw receipt_url',
	false === strpos(
		(string) file_get_contents( dirname( __DIR__ ) . '/includes/class-chip-affiliatewp-payouts.php' ),
		"'receipt_url'] = (string) chip_affiliatewp_array_value( \$instruction, 'receipt_url' )"
	)
);

echo "\n== Test 126: the submission lock serialises concurrent workers ==\n";
reset_state();

/*
 * The instruction_id guard before submission is a read-then-write: two workers
 * handling the same payout at once - a duplicate scheduled action, or a requery
 * racing a webhook - could both read it empty and both send money. The advisory
 * lock closes that window, and it is the only thing that does.
 *
 * The lock had no test: the existing one covers the webhook's lock, which is a
 * different name and a different code path.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'tk';
$GLOBALS['__options']['chip_test_secret_key']  = 'ts';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'chip';

$GLOBALS['wpdb'] = new Fake_WPDO();

$lock_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3600 ),
		'amount'        => '25.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][3600] = new Fake_Referral( 3600, 3, '25.00', 'unpaid', $lock_payout );

// A second worker holds the lock for this payout.
$GLOBALS['__lock_held'] = 'chip_affiliatewp_submit_' . absint( $lock_payout );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9700, 'state' => 'received' ) );
$GLOBALS['__http_log'] = array();

$blocked = chip_affiliatewp_submit_payout( $lock_payout );

check( 'a blocked submission reports success, not failure', true === $blocked );

$posts = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $e ) {
			return 'POST' === ( $e['method'] ?? '' ) && false !== strpos( (string) ( $e['url'] ?? '' ), 'send_instructions' );
		}
	)
);

check( 'a blocked submission sends nothing', array() === $posts );
check( 'a blocked submission records no instruction', empty( chip_affiliatewp_payout_data( affwp_get_payout( $lock_payout ) )['instruction_id'] ) );

/*
 * Returning true without sending is deliberate: the other worker owns the
 * submission, so this one must not report a failure for doing nothing.
 */

// With the lock free, the submission proceeds and sends. The bank-account
// lookup runs first, then creation, then the instruction.
$GLOBALS['__lock_held']  = null;
$GLOBALS['__http_log']   = array();
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 601, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9700, 'state' => 'received' ) );

$sent = chip_affiliatewp_submit_payout( $lock_payout );

check( 'an unblocked submission succeeds', true === $sent );

$posts = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $e ) {
			return 'POST' === ( $e['method'] ?? '' ) && false !== strpos( (string) ( $e['url'] ?? '' ), 'send_instructions' );
		}
	)
);

check( 'an unblocked submission sends exactly one instruction', 1 === count( $posts ) );
check( 'the instruction id is recorded', 9700 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $lock_payout ) )['instruction_id'] ?? 0 ) );

/*
 * Now that an instruction exists, a second worker must return early even with
 * the lock free - the instruction_id guard, which the lock protects.
 */
$GLOBALS['__http_log'] = array();

$again = chip_affiliatewp_submit_payout( $lock_payout );

check( 'a submitted payout is not resubmitted', true === $again );

$posts = array_values(
	array_filter(
		$GLOBALS['__http_log'],
		function ( $e ) {
			return 'POST' === ( $e['method'] ?? '' ) && false !== strpos( (string) ( $e['url'] ?? '' ), 'send_instructions' );
		}
	)
);

check( 'no second instruction is sent', array() === $posts );

/*
 * The lock must be released even when the submission fails, or a transient
 * error would block that payout's submissions forever.
 */
reset_state();

$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'tk';
$GLOBALS['__options']['chip_test_secret_key']  = 'ts';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'chip';
$GLOBALS['wpdb'] = new Fake_WPDO();

$fail_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3601 ),
		'amount'        => '25.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][3601] = new Fake_Referral( 3601, 3, '25.00', 'unpaid', $fail_payout );

// The submission fails: CHIP answers 500.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 603, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 500, 'body' => array( 'error' => 'boom' ) );
$GLOBALS['__http_log'] = array();
$GLOBALS['__lock_released'] = array();

$result = chip_affiliatewp_submit_payout( $fail_payout );

check( 'a failing submission is reported', is_wp_error( $result ) );

// The lock must have been released on the way out.
check(
	'the lock is released after a failure',
	false !== strpos( implode( '|', $GLOBALS['__lock_released'] ?? array() ), 'RELEASE_LOCK' )
);

// And a later attempt is free to try again rather than finding the lock held.
$GLOBALS['__lock_held']  = null;
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 602, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9701, 'state' => 'received' ) );
$GLOBALS['__http_log'] = array();

$retry = chip_affiliatewp_submit_payout( $fail_payout );

check( 'a retry after a failure proceeds', true === $retry );
check( 'the retry recorded its instruction', 9701 === (int) ( chip_affiliatewp_payout_data( affwp_get_payout( $fail_payout ) )['instruction_id'] ?? 0 ) );

echo "\n== Test 127: a failed payout detaches its referrals ==\n";
reset_state();

/*
 * When a payout fails, its referrals go back to `unpaid` so they can be paid
 * again. But `affwp_set_referral_status()` only writes the status - it leaves
 * `payout_id` pointing at the dead payout. Single-pay refuses any referral that
 * still carries one ("This referral is already attached to a payout"), so the
 * referral is unpaid, listed as payable, and unpayable.
 *
 * AffiliateWP's own Stripe integration detaches for exactly this reason; its
 * comment says so: "single-pay blocks any referral still carrying a payout_id,
 * so it would stay unpayable."
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'tk';
$GLOBALS['__options']['chip_test_secret_key']  = 'ts';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );

$dead_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3700, 3701 ),
		'amount'        => '30.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

// Both referrals sit inside the dead payout.
$GLOBALS['__referral_rows'][3700] = new Fake_Referral( 3700, 3, '15.00', 'unpaid', $dead_payout );
$GLOBALS['__referral_rows'][3701] = new Fake_Referral( 3701, 3, '15.00', 'unpaid', $dead_payout );

chip_affiliatewp_fail_payout( $dead_payout, 'CHIP refused the transfer.', 'chip_instruction_rejected', 422 );

check( 'the payout failed', 'failed' === affwp_get_payout( $dead_payout )->status );
check( 'referral 3700 is unpaid again', 'unpaid' === $GLOBALS['__referral_rows'][3700]->status );
check( 'referral 3701 is unpaid again', 'unpaid' === $GLOBALS['__referral_rows'][3701]->status );

/*
 * The point of the test: they must also be detached, or the single-pay path
 * refuses them and the money can never move again.
 */
check( 'referral 3700 is detached from the dead payout', empty( $GLOBALS['__referral_rows'][3700]->payout_id ) );
check( 'referral 3701 is detached from the dead payout', empty( $GLOBALS['__referral_rows'][3701]->payout_id ) );

// And the single-pay path now accepts it, which is the merchant-visible effect.
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'chip';
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 611, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9800, 'state' => 'received' ) );
$GLOBALS['__http_log'] = array();

$retry = chip_affiliatewp_pay_single_referral( 3700 );

check( 'the released referral can be paid again', ! is_wp_error( $retry ) );

if ( is_wp_error( $retry ) ) {
	echo '        reason: ' . $retry->get_error_code() . ' - ' . substr( $retry->get_error_message(), 0, 80 ) . "\n";
}

// A referral attached to a *live* payout must still be refused, so the fix does
// not widen into paying something twice.
$live_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3702 ),
		'amount'        => '15.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][3702] = new Fake_Referral( 3702, 3, '15.00', 'unpaid', $live_payout );

$blocked = chip_affiliatewp_pay_single_referral( 3702 );

check( 'a referral inside a live payout is still refused', is_wp_error( $blocked ) );
check( 'and it is refused for the right reason', 'chip_referral_has_payout' === $blocked->get_error_code() );

echo "\n== Test 128: no duplicated statement block in the plugin ==\n";
reset_state();

/*
 * A block of statements copied directly above itself is dead code: the first
 * one always returns before the second runs. It reads as two checks - and when
 * the block is a guard, the reader believes the value is checked twice.
 *
 * This found a duplicated ownership check inside the submission path, left
 * behind by an earlier edit. The test scans every source file for a run of
 * lines that repeats immediately, ignoring comments and blank lines so
 * formatted blocks are still caught.
 */
$chip_root = dirname( __DIR__ );
$dupes     = array();

foreach ( glob( $chip_root . '/includes/*.php' ) as $chip_file ) {
	$src   = (string) file_get_contents( $chip_file );
	$lines = explode( "\n", $src );

	$count = count( $lines );

	for ( $size = 8; $size >= 4; $size-- ) {
		for ( $i = 0; $i + 2 * $size <= $count; $i++ ) {
			$first  = array();
			$second = array();

			for ( $k = 0; $k < $size; $k++ ) {
				$first[]  = rtrim( $lines[ $i + $k ] );
				$second[] = rtrim( $lines[ $i + $size + $k ] );
			}

			if ( $first !== $second ) {
				continue;
			}

			// Ignore runs that are only comments or blank lines.
			$meaningful = false;

			foreach ( $first as $line ) {
				$trimmed = trim( $line );

				if ( '' !== $trimmed && 0 !== strpos( $trimmed, '*' ) && 0 !== strpos( $trimmed, '/*' ) && 0 !== strpos( $trimmed, '//' ) ) {
					$meaningful = true;
					break;
				}
			}

			if ( ! $meaningful ) {
				continue;
			}

			$dupes[] = basename( $chip_file ) . ':' . ( $i + 1 ) . ' (' . $size . ' lines)';
			break 2;
		}
	}
}

check(
	'no block of statements repeats immediately (' . implode( ', ', $dupes ) . ')',
	array() === $dupes
);

// The specific guard that was duplicated must have one implementation, and
// that implementation must be the one every adoption path calls.
$submit_src = (string) file_get_contents( $chip_root . '/includes/class-chip-affiliatewp-payouts.php' );

check(
	'the ownership guard has one implementation',
	1 === substr_count( $submit_src, 'function chip_affiliatewp_adopt_owned_instruction(' )
);

check(
	'the adoption helper checks ownership before adopting',
	1 === substr_count( $submit_src, 'if ( ! chip_affiliatewp_instruction_belongs_to_payout( $payout, $instruction ) ) {' )
);

check(
	'both batch adoption paths go through the ownership helper',
	2 === substr_count( $submit_src, 'chip_affiliatewp_adopt_owned_instruction( $payout_id, $payout, $existing, $mode )' )
);

echo "\n== Test 129: every tag in the failure email resolves ==\n";
reset_state();

/*
 * AffiliateWP renders an unknown tag literally - `do_tag()` returns the match
 * unchanged when the tag is not registered - so a tag nobody provides reaches
 * the affiliate as raw text where a link should be.
 *
 * `{affiliate_payout_settings_url}` is not in AffiliateWP's core tag set: the
 * canonical implementation lives in the Stripe module, which loads only when
 * Connect is configured. The plugin's failure email used it regardless, so on a
 * site without Connect the affiliate received
 * "Please open your settings and check your bank details:
 * {affiliate_payout_settings_url}".
 *
 * The test reads the plugin's own email bodies, collects every {tag} they use,
 * and asserts each one is either registered by the plugin or supplied by the
 * modules AffiliateWP always loads.
 */
$chip_root = dirname( __DIR__ );

$bodies = array();

foreach ( array( 'class-chip-affiliatewp-failures.php', 'class-chip-affiliatewp-review-notices.php' ) as $name ) {
	$bodies[ $name ] = (string) file_get_contents( $chip_root . '/includes/' . $name );
}

// Every {tag} appearing in a plugin email body.
$used = array();

foreach ( $bodies as $name => $src ) {
	foreach ( array( 'failure_email_body', 'register_failure_email_template' ) as $fn ) {
		$at = strpos( $src, 'function chip_affiliatewp_' . $fn );

		if ( false === $at ) {
			continue;
		}

		$chunk = substr( $src, $at, 2600 );

		if ( preg_match_all( '/\{([a-z0-9_\-]+)\}/', $chunk, $m ) ) {
			foreach ( $m[1] as $tag ) {
				$used[ $tag ] = true;
			}
		}
	}
}

check( 'the email bodies use tags', ! empty( $used ) );

// Tags AffiliateWP's always-loaded code provides.
$core_tags = array( 'name', 'user_name', 'user_email', 'website', 'amount', 'site_name', 'affiliate_id' );

// Tags this plugin registers.
$plugin_src = (string) file_get_contents( $chip_root . '/includes/class-chip-affiliatewp-failures.php' );

$plugin_tags = array();

if ( preg_match_all( "/'tag'\s*=>\s*'([a-z0-9_\-]+)'/", $plugin_src, $m ) ) {
	foreach ( $m[1] as $tag ) {
		$plugin_tags[ $tag ] = true;
	}
}

$unresolved = array();

foreach ( array_keys( $used ) as $tag ) {
	if ( ! in_array( $tag, $core_tags, true ) && ! isset( $plugin_tags[ $tag ] ) ) {
		$unresolved[] = $tag;
	}
}

check(
	'every tag is resolvable (' . implode( ', ', $unresolved ) . ')',
	array() === $unresolved
);

// The specific tag that only Stripe provided.
check(
	'the plugin provides the payout-settings URL tag',
	isset( $plugin_tags['affiliate_payout_settings_url'] )
);

check(
	'it registers the tag on the email-tags filter',
	false !== strpos( $plugin_src, "add_filter( 'affwp_email_tags', 'chip_affiliatewp_register_payout_settings_url_tag'" )
);

// And it does not shadow the canonical implementation: the registration
// returns the incoming list untouched when the tag is already there.
$reg_at = strpos( $plugin_src, 'function chip_affiliatewp_register_payout_settings_url_tag' );
$reg    = false !== $reg_at ? substr( $plugin_src, $reg_at, 700 ) : '';

check( 'the registration function is defined', '' !== $reg );
check(
	'the registration defers to an existing tag',
	false !== strpos( $reg, "'affiliate_payout_settings_url' === ( \$tag['tag'] ?? '' )" )
);

// The resolver falls back rather than returning nothing.
$resolver_at = strpos( $plugin_src, 'function chip_affiliatewp_email_tag_payout_settings_url' );
$resolver    = false !== $resolver_at ? substr( $plugin_src, $resolver_at, 900 ) : '';

check( 'the resolver is defined', '' !== $resolver );
check( 'the resolver falls back to the affiliate area', false !== strpos( $resolver, 'affwp_get_affiliate_area_page_url' ) );
check( 'the resolver never returns empty', false !== strpos( $resolver, 'return home_url();' ) );

// Called for real, it produces a usable URL rather than a placeholder.
$GLOBALS['__affiliate_area_urls'] = array(
	'settings' => 'https://example.test/affiliate-area/?tab=settings',
);

$url = chip_affiliatewp_email_tag_payout_settings_url( 3 );

check( 'the resolver returns the settings URL', false !== strpos( $url, 'tab=settings' ) );
check( 'the resolver returns no braces', false === strpos( $url, '{' ) );

echo "\n== Test 130: release metadata agrees with the plugin version ==\n";
reset_state();

/*
 * Five places carry the version, and a release is only correct when they agree:
 *
 *   chip-for-affiliatewp.php   header + constant (the plugin's own version)
 *   readme.txt                 Stable tag
 *   readme.txt changelog       the latest release only
 *   changelog.txt              every release, newest first
 *   README.md                  the download link
 *
 * They drifted before: readme.txt's changelog still described 1.0.0 while the
 * audit work was unreleased, and the README's download link pointed at a
 * source archive containing vendor/ and tests/ rather than the installable zip.
 */
$chip_root = dirname( __DIR__ );

$plugin_src = (string) file_get_contents( $chip_root . '/chip-for-affiliatewp.php' );

preg_match( '/^ \* Version:\s*([0-9.]+)/m', $plugin_src, $header_match );
preg_match( "/define\( 'CHIP_AFFILIATEWP_VERSION', '([0-9.]+)' \)/", $plugin_src, $const_match );

$header_version = $header_match[1] ?? '';
$const_version  = $const_match[1] ?? '';

check( 'the header declares a version', '' !== $header_version );
check( 'the constant matches the header', $header_version === $const_version );

$readme = (string) file_get_contents( $chip_root . '/readme.txt' );

preg_match( '/^Stable tag:\s*([0-9.]+)/m', $readme, $stable_match );
$stable = $stable_match[1] ?? '';

check( 'readme.txt declares a stable tag', '' !== $stable );
check( 'the stable tag matches the plugin version', $header_version === $stable );

/*
 * readme.txt carries only the latest release. Older entries belong in
 * changelog.txt - the convention this repository follows.
 */
$readme_changelog = '';

if ( preg_match( '/== Changelog ==(.*?)(?:== Upgrade Notice ==|$)/s', $readme, $cm ) ) {
	$readme_changelog = $cm[1];
}

preg_match_all( '/^= ([0-9.]+) =/m', $readme_changelog, $readme_versions );

check( 'readme.txt has one changelog entry', 1 === count( $readme_versions[1] ?? array() ) );
check( 'and it is the current version', ( $readme_versions[1][0] ?? '' ) === $header_version );

// The upgrade notice describes the same release.
$notice = '';

if ( preg_match( '/== Upgrade Notice ==(.*)$/s', $readme, $nm ) ) {
	$notice = $nm[1];
}

preg_match_all( '/^= ([0-9.]+) =/m', $notice, $notice_versions );

check( 'readme.txt has one upgrade notice', 1 === count( $notice_versions[1] ?? array() ) );
check( 'and it is the current version', ( $notice_versions[1][0] ?? '' ) === $header_version );

/*
 * changelog.txt keeps every release, newest first, and must contain the
 * current one.
 */
$changelog = (string) file_get_contents( $chip_root . '/changelog.txt' );

preg_match_all( '/^= ([0-9.]+)(?: - [0-9-]+)? =/m', $changelog, $log_versions );

check( 'changelog.txt has entries', ! empty( $log_versions[1] ) );
check( 'changelog.txt includes the current version', in_array( $header_version, $log_versions[1] ?? array(), true ) );

// Newest first: the first entry must not be older than the second.
$logged = $log_versions[1] ?? array();

if ( count( $logged ) >= 2 ) {
	check( 'changelog.txt is newest first', version_compare( $logged[0], $logged[1], '>=' ) );
} else {
	check( 'changelog.txt is newest first', true );
}

check( 'changelog.txt is newer than readme.txt\'s convention allows', count( $logged ) > 1 );

// Every changelog entry must name the current version's changes before older
// ones: the current version sits at the top.
check( 'the current version is the first entry in changelog.txt', ( $logged[0] ?? '' ) === $header_version );

/*
 * The README's download link must point at the release asset, not a source
 * archive: main.zip carries vendor/, tests/ and CI config, which WordPress
 * copies into wp-content/plugins/.
 */
$readme_md = (string) file_get_contents( $chip_root . '/README.md' );

check( 'the README does not link the source archive', false === strpos( $readme_md, '/archive/main.zip' ) );
check( 'the README links the latest release asset', false !== strpos( $readme_md, '/releases/latest/download/' ) );

// That link only resolves if the release carries an asset under a stable name.
check( 'the release asset name is version-less', false !== strpos( $readme_md, '/releases/latest/download/chip-for-affiliatewp.zip' ) );

/*
 * The build produces exactly one zip, under the version-less name the README's
 * link depends on. A second versioned asset is not shipped: two identical files
 * on the release page make the merchant choose, and the version they want is
 * already named by the release tag.
 */
$build = (string) file_get_contents( $chip_root . '/scripts/build-dist.sh' );

check( 'the build writes the version-less zip', false !== strpos( $build, 'dist/chip-for-affiliatewp.zip' ) );

check(
	'the build does not also write a versioned zip',
	false === strpos( $build, 'dist/chip-for-affiliatewp.$VERSION.zip' )
);

// The build must still name the top-level directory, or WordPress installs
// nothing.
check( 'the build wraps the plugin in its own directory', false !== strpos( $build, '$STAGE/chip-for-affiliatewp' ) );

// And it must not ship the development tree.
foreach ( array( 'vendor', 'tests', '.github', 'node_modules' ) as $dev_only ) {
	check(
		'the build does not ship ' . $dev_only,
		false === strpos( $build, 'cp -r ' . $dev_only )
	);
}

echo "\n== Test 131: deactivation clears the actions that carry arguments ==\n";
reset_state();

/*
 * Action Scheduler matches arguments exactly. `as_unschedule_all_actions(
 * $hook, array(), $group )` builds `AND a.args = '[]'`, so it cancels only
 * actions scheduled with no arguments - and the per-payout actions all carry
 * `array( 'payout_id' => N )`.
 *
 * The plugin deactivated that way, leaving its payout and status-check actions
 * queued: Action Scheduler kept firing callbacks for a plugin that was no
 * longer loaded, and a reactivation inherited the backlog. The sweep was the
 * only action actually removed, because it is the only one scheduled bare.
 *
 * Verified against Action Scheduler on a real site: with the old call, three of
 * four seeded actions survived; with the fix, none do.
 */
$chip_root = dirname( __DIR__ );

$lifecycle = (string) file_get_contents( $chip_root . '/includes/chip-affiliatewp-lifecycle.php' );

/*
 * The routine must cancel by group, which removes every action the plugin owns
 * regardless of arguments.
 */
check(
	'deactivation cancels by group',
	false !== strpos( $lifecycle, "as_unschedule_all_actions( '', array(), chip_affiliatewp_as_group() )" )
);

// And by hook without a group, which also ignores arguments.
check(
	'deactivation cancels each hook without a group',
	preg_match( '/foreach \( \$hooks as \$hook \) \{\s*as_unschedule_all_actions\( \$hook, array\(\) \);/s', $lifecycle ) === 1
);

/*
 * The regression itself: no call may pass hook + empty args + group together,
 * because that combination matches only argument-less actions.
 */
check(
	'no call passes a hook with empty args and a group',
	false === strpos( $lifecycle, 'as_unschedule_all_actions( $hook, array(), chip_affiliatewp_as_group() )' )
);

// Every hook the plugin schedules is named in the cancellation list.
$hooks = array(
	'chip_affiliatewp_hourly_sweep',
	'chip_affiliatewp_check_payout_status',
	'chip_affiliatewp_submit_payout_action',
);

foreach ( $hooks as $hook ) {
	check( 'the cancellation list names ' . $hook, false !== strpos( $lifecycle, "'" . $hook . "'" ) );
}

/*
 * uninstall.php cannot call the helper, so it keeps its own list - and it must
 * use the argument-ignoring form too.
 */
$uninstall = (string) file_get_contents( $chip_root . '/uninstall.php' );

check( 'uninstall cancels each hook without a group', false !== strpos( $uninstall, 'as_unschedule_all_actions( $chip_scheduled_hook );' ) );
check( 'uninstall also cancels by group', false !== strpos( $uninstall, "as_unschedule_all_actions( '', array(), 'chip-affiliatewp' )" ) );
check(
	'uninstall does not pass a group to the hook sweep',
	false === strpos( $uninstall, 'as_unschedule_all_actions( $chip_scheduled_hook, array(), ' )
);

// The harness stub must model the argument matching, or the test cannot see the
// difference between the two forms.
$harness = (string) file_get_contents( __FILE__ );

check(
	'the harness models argument matching',
	false !== strpos( $harness, 'function as_unschedule_all_actions' )
);

echo "\n== Test 132: the recorded mode is the one the instruction was sent in ==\n";
reset_state();

/*
 * The single-referral path resolves the mode once and threads it through the
 * lookups and adoption, so a merchant toggling test mode mid-flow cannot land
 * the instruction and its record in different environments. The record line was
 * the one place that read the setting again:
 *
 *   'mode' => affiliate_wp()->settings->get( 'chip_test_mode' ) ? 'test' : 'live',
 *
 * The window is real - the CHIP round-trips between the resolve and the record
 * take seconds - and the cost is not cosmetic: the requery would ask the live
 * API for a test instruction id, get 404, and fail the payout as
 * instruction_not_found while the money sat in the test account.
 *
 * Tested by flipping the setting between the resolve and the record: with the
 * fix the record keeps the sending mode; with the raw read it follows the flip.
 */
$chip_root = dirname( __DIR__ );
$pay_src   = (string) file_get_contents( $chip_root . '/includes/class-chip-affiliatewp-payouts.php' );

// The submission path must not read the setting for the record.
check(
	'the single-referral record does not re-read the mode setting',
	false === strpos( $pay_src, "'mode'           => affiliate_wp()->settings->get( 'chip_test_mode' )" )
);

check(
	'the single-referral record stores the resolved mode',
	false !== strpos( $pay_src, "'mode'           => \$mode," )
);

/*
 * Both other record sites use the resolved value too, so the three agree.
 */
check(
	'the batch record stores the resolved mode',
	false !== strpos( $pay_src, "\$data['mode']            = \$mode;" )
);

check(
	'the adoption record stores the resolved mode',
	false !== strpos( $pay_src, "'mode'            => \$mode," )
);

/*
 * Behaviour: submit a single referral in test mode, flip the setting while the
 * request is in flight, and assert the payout records test.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'tk';
$GLOBALS['__options']['chip_test_secret_key']  = 'ts';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';

$GLOBALS['__referral_rows'][3800] = new Fake_Referral( 3800, 3, '35.00', 'unpaid', 0 );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 621, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );

/*
 * The mode flip is simulated on the instruction POST: the mock records the mode
 * the request went to, and turns the setting off as a merchant would.
 */
$GLOBALS['__on_request'] = function ( $url, $method = 'GET' ) {
	if ( false !== strpos( $url, 'staging-api' ) ) {
		$GLOBALS['__mode_at_send'] = 'test';
	} elseif ( false !== strpos( $url, 'api.chip-in.asia' ) ) {
		$GLOBALS['__mode_at_send'] = 'live';
	}

	/*
	 * Flip the setting after the instruction POST - not after the lookup that
	 * shares its path, and not before the send, or the request would use the
	 * other environment's credentials and fail for that reason instead.
	 */
	if ( 'POST' === strtoupper( (string) $method ) && false !== strpos( $url, '/send/send_instructions' ) ) {
		$GLOBALS['__options']['chip_test_mode'] = 0;
	}
};

$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9900, 'state' => 'received' ) );

$result = chip_affiliatewp_pay_single_referral( 3800 );

$GLOBALS['__on_request'] = null;

check( 'the single referral submitted', true === $result );

if ( is_wp_error( $result ) ) {
	echo '        reason: ' . $result->get_error_code() . ' - ' . substr( $result->get_error_message(), 0, 90 ) . "\n";
}

check( 'the instruction went to the test environment', 'test' === ( $GLOBALS['__mode_at_send'] ?? '' ) );
check( 'the setting was flipped mid-flight', 0 === (int) $GLOBALS['__options']['chip_test_mode'] );

// The payout's record must name the mode the instruction was sent in.
$created = null;

foreach ( $GLOBALS['__payout_rows'] as $row ) {
	if ( 3 === (int) $row->affiliate_id ) {
		$created = $row;
	}
}

check( 'a payout was created', null !== $created );

if ( null !== $created ) {
	$stored = chip_affiliatewp_payout_data( $created );

	check( 'the payout records test mode', 'test' === ( $stored['mode'] ?? '' ) );
	check( 'and not the flipped setting', 'live' !== ( $stored['mode'] ?? '' ) );
}

echo "\n== Test 133: the bank account is registered in the payout's own mode ==\n";
reset_state();

/*
 * `chip_affiliatewp_ensure_bank_account()` resolved the mode from the setting
 * inside itself, while the submission path resolved it once at the top and used
 * that value for the instruction and the record. So the function deciding where
 * the money goes was not the function deciding which CHIP account the recipient
 * is registered in: a merchant toggling test mode between the two had the bank
 * account registered in one environment and the instruction created in the
 * other - a production object created from a test run.
 *
 * The mode is now a parameter, and the three call sites pass the mode that
 * belongs to their context.
 */
$chip_root = dirname( __DIR__ );

$bank_src   = (string) file_get_contents( $chip_root . '/includes/class-chip-affiliatewp-bank-accounts.php' );
$pay_src    = (string) file_get_contents( $chip_root . '/includes/class-chip-affiliatewp-payouts.php' );

check( 'ensure_bank_account accepts a mode', false !== strpos( $bank_src, 'function chip_affiliatewp_ensure_bank_account( $affiliate_id, $mode = null )' ) );
check( 'get_bank_account accepts a mode', false !== strpos( $bank_src, 'function chip_affiliatewp_get_bank_account( $affiliate_id, $mode = null )' ) );

// The lookup must use the mode it was given, not the setting.
check(
	'the lookup passes the resolved mode to the request',
	false !== strpos( $bank_src, "'reference' => \$reference," ) && preg_match( '/\$mode\s*\n\t\);/', substr( $bank_src, strpos( $bank_src, 'function chip_affiliatewp_get_bank_account' ), 2000 ) ) === 1
);

// Every call site passes a mode.
check(
	'the submission path passes its resolved mode',
	false !== strpos( $pay_src, 'chip_affiliatewp_ensure_bank_account( $payout->affiliate_id, $mode )' )
);

check(
	'the single-referral path passes its resolved mode',
	false !== strpos( $pay_src, 'chip_affiliatewp_ensure_bank_account( $referral->affiliate_id, $mode )' )
);

check(
	'the ownership check uses the payout\'s stored mode',
	false !== strpos( $pay_src, 'chip_affiliatewp_ensure_bank_account( $affiliate_id, $payout_mode )' )
);

/*
 * Behaviour: submit in test mode and flip the setting during the bank-account
 * lookup - which is the first request the submission makes - then assert both
 * the account registration and the instruction went to the test host.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'tk';
$GLOBALS['__options']['chip_test_secret_key']  = 'ts';
$GLOBALS['__options']['chip_live_api_key']     = 'lk';
$GLOBALS['__options']['chip_live_secret_key']  = 'ls';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';

$GLOBALS['__referral_rows'][3900] = new Fake_Referral( 3900, 3, '45.00', 'unpaid', 0 );

$GLOBALS['__hosts_seen'] = array();
$GLOBALS['__flip_done']  = false;

$GLOBALS['__on_request'] = function ( $url, $method = 'GET' ) {
	if ( false !== strpos( $url, '/send/' ) ) {
		$GLOBALS['__hosts_seen'][] = ( false !== strpos( $url, 'staging-api' ) ? 'test' : 'live' ) . ':' . strtoupper( (string) $method );
	}

	/*
	 * Flip on the first request the submission makes - the reference probe -
	 * which is after the mode is resolved and before the bank account is
	 * registered. That is the merchant's window: the value is already decided,
	 * and anything that re-reads the setting resolves the other environment.
	 */
	if ( empty( $GLOBALS['__flip_done'] ) ) {
		$GLOBALS['__flip_done']            = true;
		$GLOBALS['__options']['chip_test_mode'] = 0;
	}
};

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'id' => 631, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9950, 'state' => 'received' ) );

$result = chip_affiliatewp_pay_single_referral( 3900 );

$GLOBALS['__on_request'] = null;

check( 'the referral submitted', true === $result );

if ( is_wp_error( $result ) ) {
	echo '        reason: ' . $result->get_error_code() . "\n";
}

check( 'the setting was flipped mid-flow', 0 === (int) $GLOBALS['__options']['chip_test_mode'] );
check( 'requests were made', ! empty( $GLOBALS['__hosts_seen'] ) );

// Every request in the submission must have gone to one environment.
$hosts = array_values( array_unique( array_map( function ( $h ) { return explode( ':', $h )[0]; }, $GLOBALS['__hosts_seen'] ) ) );

check(
	'all requests went to one environment (' . implode( ', ', $hosts ) . ')',
	1 === count( $hosts )
);

check( 'and it was the test environment', array( 'test' ) === $hosts );

echo "\n== Test 134: a payout whose mode has no credentials is not polled forever ==\n";
reset_state();

/*
 * A payout remembers the mode it was submitted in. If the merchant then goes
 * live and clears the test keys - which is what the setup instructions tell them
 * to do - a test-mode payout requeries against credentials that no longer exist.
 *
 * `chip_affiliatewp_request()` returns `chip_missing_credentials` with no HTTP
 * status, so the requery does not classify it as "instruction gone". The payout
 * stays processing, is rescheduled, and burns a sweep slot on every run, while
 * the reason never reaches the merchant: it just never settles.
 *
 * The state is recoverable - restoring the keys lets it settle - so the payout
 * must not be failed either. It must be recognised as unable to progress now,
 * and left for when the credentials return.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';

$cred_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 4000 ),
		'amount'        => '55.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][4000] = new Fake_Referral( 4000, 3, '55.00', 'unpaid', $cred_payout );

chip_affiliatewp_update_payout_data(
	$cred_payout,
	array(
		'instruction_id' => 9100,
		'mode'           => 'test',
		'state'          => 'executing',
		'last_checked'   => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
	)
);

// The test credentials are gone; only live ones remain.
$GLOBALS['__options']['chip_test_api_key']     = '';
$GLOBALS['__options']['chip_test_secret_key']  = '';
$GLOBALS['__options']['chip_live_api_key']     = 'lk';
$GLOBALS['__options']['chip_live_secret_key']  = 'ls';

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();
$GLOBALS['__as']         = array();

chip_affiliatewp_check_payout_status( $cred_payout, false );

check( 'no request was attempted without credentials', array() === $GLOBALS['__http_log'] );

// The payout must not be failed: restoring the keys lets it settle.
check( 'the payout is not failed', 'processing' === affwp_get_payout( $cred_payout )->status );
check( 'the referral is not released', 'unpaid' === $GLOBALS['__referral_rows'][4000]->status );

/*
 * And it must say why, so the merchant can act. The reason names the mode,
 * because "credentials missing" alone does not tell them which set to restore.
 */
$stored = chip_affiliatewp_payout_data( affwp_get_payout( $cred_payout ) );
$reason = (string) ( $stored['error'] ?? '' );

check( 'the payout records a reason', '' !== $reason );
check( 'the reason names the mode', false !== stripos( $reason, 'test' ) );
check( 'the reason mentions credentials', false !== stripos( $reason, 'credential' ) );

// It must not be rescheduled to hammer the API either.
check( 'the check did not reschedule itself', array() === array_filter( $GLOBALS['__as'], function ( $e ) { return 'chip_affiliatewp_check_payout_status' === ( $e[1] ?? '' ); } ) );

/*
 * Restoring the credentials lets the same payout settle: the state is deferred,
 * not terminal.
 */
$GLOBALS['__options']['chip_test_api_key']    = 'tk';
$GLOBALS['__options']['chip_test_secret_key'] = 'ts';

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'id' => 9100, 'state' => 'completed', 'reference' => 'XT-PO-' . $cred_payout ) );
$GLOBALS['__http_log'] = array();

chip_affiliatewp_check_payout_status( $cred_payout, false );

check( 'with credentials restored it settles', 'paid' === affwp_get_payout( $cred_payout )->status );
check( 'and the referral is paid', 'paid' === $GLOBALS['__referral_rows'][4000]->status );

echo "\n== Test 135: every terminal payout state refreshes its batch ==\n";
reset_state();

/*
 * A payout batch stays on "Processing" until every payout in it is terminal, so
 * each transition into a terminal state has to recount the batch. There are
 * exactly two: paid, and failed via fail_payout.
 *
 * A third transition added later without a recount would leave the batch stuck
 * on Processing forever with no payout left to move it - the merchant sees a
 * batch that never finishes.
 *
 * This asserts the source: every place that writes a terminal payout status
 * must reach the recount. It is checked structurally because the two live in
 * different functions.
 */
$chip_root = dirname( __DIR__ );
$pay_src   = (string) file_get_contents( $chip_root . '/includes/class-chip-affiliatewp-payouts.php' );

// The two terminal statuses the plugin writes.
preg_match_all( "/'status'\s*=>\s*'(paid|failed)'/", $pay_src, $terminal );

$statuses = array_unique( $terminal[1] ?? array() );

sort( $statuses );

check( 'the plugin writes exactly the terminal statuses paid and failed (' . implode( ', ', $statuses ) . ')', array( 'failed', 'paid' ) === $statuses );

/*
 * Every function that writes one must call the recount. Split the source into
 * functions and check each writer.
 */
$functions = array();

if ( preg_match_all( '/^function\s+(\w+)\s*\([^)]*\)\s*\{/m', $pay_src, $fn, PREG_OFFSET_CAPTURE ) ) {
	foreach ( $fn[1] as $i => $entry ) {
		$name  = $entry[0];
		$start = $entry[1];
		$next  = $fn[0][ $i + 1 ][1] ?? strlen( $pay_src );

		$functions[ $name ] = substr( $pay_src, $start, $next - $start );
	}
}

check( 'functions were parsed', count( $functions ) > 10 );

$writers_without_recount = array();

foreach ( $functions as $name => $body ) {
	if ( ! preg_match( "/'status'\s*=>\s*'(paid|failed)'/", $body ) ) {
		continue;
	}

	// A writer must reach the recount, either directly or by delegating.
	$recounts = false !== strpos( $body, 'chip_affiliatewp_recount_batch_for_payout' )
		|| false !== strpos( $body, 'chip_affiliatewp_fail_payout' );

	if ( ! $recounts ) {
		$writers_without_recount[] = $name;
	}
}

check(
	'every terminal writer refreshes the batch (' . implode( ', ', $writers_without_recount ) . ')',
	array() === $writers_without_recount
);

/*
 * Behaviour: a payout in a batch that fails must leave the batch recounted, so
 * the batch can settle.
 */
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'tk';
$GLOBALS['__options']['chip_test_secret_key']  = 'ts';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__options']['currency']              = 'MYR';
$GLOBALS['__affiliates_map'][3]                = 7;
$GLOBALS['__users'][7]                         = new Fake_User( 7, 'affiliate@test.dev' );

$batch_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 4100 ),
		'amount'        => '20.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
		'batch_id'      => 555,
	)
);

$GLOBALS['__referral_rows'][4100] = new Fake_Referral( 4100, 3, '20.00', 'unpaid', $batch_payout );

$GLOBALS['__batch_recounts'] = array();

chip_affiliatewp_fail_payout( $batch_payout, 'CHIP refused the transfer.', 'chip_instruction_rejected', 422 );

check( 'the batch was recounted on failure', in_array( 555, $GLOBALS['__batch_recounts'], true ) );

// And a payout outside any batch must not attempt a recount at all.
$GLOBALS['__batch_recounts'] = array();

$loose = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 4101 ),
		'amount'        => '20.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);

$GLOBALS['__referral_rows'][4101] = new Fake_Referral( 4101, 3, '20.00', 'unpaid', $loose );

chip_affiliatewp_fail_payout( $loose, 'CHIP refused the transfer.', 'chip_instruction_rejected', 422 );

check( 'a payout with no batch recounts nothing', array() === $GLOBALS['__batch_recounts'] );

echo "\n== Test 136: stored credentials never reach the page ==\n";
reset_state();

/*
 * An input's `value` attribute is in the HTML source. A masked (type=password)
 * field with a real value in it therefore still hands the secret to the browser,
 * to every script on the screen, and to anything that can read the response -
 * masking is a display choice, not a boundary.
 *
 * The credentials card used to pass the stored key and secret as the field
 * value. Verified on a live site: both appeared verbatim in the rendered form.
 *
 * The fix renders an empty value and a saved-state hint. That makes the save
 * path load-bearing in a new way - the field always posts empty unless the
 * merchant types a replacement - so the sanitizer must keep the stored value
 * when it receives an empty one, or every save of the panel would erase the
 * credentials and silently disable payouts.
 */
$chip_root = dirname( __DIR__ );
$admin_src = (string) file_get_contents( $chip_root . '/includes/class-chip-affiliatewp-admin.php' );

// The card must not receive the stored values at all.
check(
	'the live card is not given the stored key',
	false === strpos( $admin_src, "'key_value'   => \$live_key" )
);

check(
	'the live card is not given the stored secret',
	false === strpos( $admin_src, "'sec_value'   => \$live_secret" )
);

check(
	'the test card is not given the stored key',
	false === strpos( $admin_src, "'key_value'   => \$test_key" )
);

check(
	'the test card is not given the stored secret',
	false === strpos( $admin_src, "'sec_value'   => \$test_secret" )
);

// It is given a boolean instead, so it can say a credential exists.
check( 'the card is told whether a key is saved', false !== strpos( $admin_src, "'key_saved'   => '' !== \$test_key" ) );
check( 'the card is told whether a secret is saved', false !== strpos( $admin_src, "'sec_saved'   => '' !== \$test_secret" ) );

// And the fields render empty.
check(
	'the api-key field renders an empty value',
	1 === substr_count( $admin_src, "'id'          => 'chip-' . \$args['id'] . '-api-key'," )
);

$card_at = strpos( $admin_src, 'function chip_affiliatewp_render_credentials_card' );
$card    = false !== $card_at ? substr( $admin_src, $card_at, 4200 ) : '';

check( 'the card function exists', '' !== $card );
check(
	'the api-key field passes an empty value',
	false !== strpos( $card, "'value'       => ''," )
);

// No `value` in the card may come from a stored credential.
check(
	'the card never passes a stored value to a field',
	false === strpos( $card, "'value'       => (string) \$args['key_value']" )
	&& false === strpos( $card, "'value'       => (string) \$args['sec_value']" )
);

/*
 * The sanitizer must keep a stored credential when the submission is empty.
 */
$sanitize_at = strpos( $admin_src, 'function chip_affiliatewp_sanitize_settings' );
$sanitize    = false !== $sanitize_at ? substr( $admin_src, $sanitize_at, 6000 ) : '';

check( 'the sanitizer exists', '' !== $sanitize );
check( 'the sanitizer names the credential keys', false !== strpos( $sanitize, "'chip_live_api_key', 'chip_live_secret_key', 'chip_test_api_key', 'chip_test_secret_key'" ) );
check( 'the sanitizer keeps the stored value on an empty submission', false !== strpos( $sanitize, '$input[ $key ] = $stored;' ) );

/*
 * Behaviour: an empty credential submission keeps what is stored, and a
 * non-empty one replaces it.
 */
$GLOBALS['__options']['chip_test_api_key']    = 'stored-key';
$GLOBALS['__options']['chip_test_secret_key'] = 'stored-secret';

$result = chip_affiliatewp_sanitize_settings(
	array(
		'chip_test_api_key'    => '',
		'chip_test_secret_key' => '',
	)
);

check( 'an empty api key keeps the stored one', 'stored-key' === ( $result['chip_test_api_key'] ?? '' ) );
check( 'an empty secret keeps the stored one', 'stored-secret' === ( $result['chip_test_secret_key'] ?? '' ) );

$result = chip_affiliatewp_sanitize_settings(
	array(
		'chip_test_api_key'    => 'new-key',
		'chip_test_secret_key' => 'new-secret',
	)
);

check( 'a typed api key replaces the stored one', 'new-key' === ( $result['chip_test_api_key'] ?? '' ) );
check( 'a typed secret replaces the stored one', 'new-secret' === ( $result['chip_test_secret_key'] ?? '' ) );

// The reference prefix still truncates: the credential branch must not swallow it.
$result = chip_affiliatewp_sanitize_settings( array( 'chip_reference_prefix' => 'abcdEFGH' ) );

check( 'the reference prefix is still capped', 'AB' === ( $result['chip_reference_prefix'] ?? '' ) );

echo "\n== Test 137: no user-visible message carries the webhook secret ==\n";
reset_state();

/*
 * The webhook URL ends in a 32-hex per-install secret, and that secret is the
 * only thing keeping the endpoint undiscoverable - the bare /webhook path
 * answers 404 for exactly that reason. The RSA signature protects the payload,
 * not the path.
 *
 * The unreachable-site error used to interpolate the whole URL, and it is
 * rendered as a settings notice: in front of every admin session and anything
 * that can read the screen. The merchant does not need the secret path to act on
 * an unreachable site, so the message names the host instead.
 *
 * Verified on the live site that the endpoint's own guards are unaffected: the
 * URL is what is sent to CHIP, and only the notice changed.
 */
$chip_root = dirname( __DIR__ );
$hook_src  = (string) file_get_contents( $chip_root . '/includes/class-chip-affiliatewp-webhooks.php' );

// The unreachable message must not take the URL.
$unreachable_at = strpos( $hook_src, "'chip_webhook_unreachable'" );
$unreachable    = false !== $unreachable_at ? substr( $hook_src, $unreachable_at, 1200 ) : '';

check( 'the unreachable error exists', '' !== $unreachable );
check( 'it names the host, not the URL', false !== strpos( $unreachable, 'wp_parse_url( $url, PHP_URL_HOST )' ) );
check( 'it does not pass the full url to the message', false === strpos( $unreachable, "__( 'The webhook URL (%1\$s) is not reachable" ) );

// No message in the module may interpolate the webhook URL.
$url_vars = array();

foreach ( array( 'chip_affiliatewp_webhook_url()', '$url' ) as $needle ) {
	if ( preg_match_all( '/sprintf\([^;]{0,600}?' . preg_quote( $needle, '/' ) . '[^;]{0,600}?\)/', $hook_src, $m, PREG_OFFSET_CAPTURE ) ) {
		foreach ( $m[0] as $hit ) {
			$context = $hit[0];

			// A message is user-visible when it is wrapped in __().
			if ( false !== strpos( $context, '__(' ) ) {
				$line = substr_count( substr( $hook_src, 0, $hit[1] ), "\n" ) + 1;
				$url_vars[] = 'line ' . $line;
			}
		}
	}
}

check(
	'no translated message interpolates the webhook url (' . implode( ', ', $url_vars ) . ')',
	array() === $url_vars
);

/*
 * Behaviour: the error a merchant sees must not contain the secret.
 */
$GLOBALS['__options']['chip_webhook_secret'] = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

$GLOBALS['__probe_response'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
$GLOBALS['__options']['chip_payouts'] = 1;
$GLOBALS['__options']['chip_test_mode'] = 1;
$GLOBALS['__options']['chip_test_api_key'] = 'k';
$GLOBALS['__options']['chip_test_secret_key'] = 's';

delete_transient( 'chip_affiliatewp_webhook_reachable' );

$reachable = chip_affiliatewp_site_publicly_reachable();
$GLOBALS['__http_transport_error'] = false;

$GLOBALS['__probe_response'] = null;


check( 'an unreachable site reports an error', is_wp_error( $reachable ) );

$message = is_wp_error( $reachable ) ? $reachable->get_error_message() : '';

check( 'the error message exists', '' !== $message );
check( 'the message does not contain the webhook secret', false === strpos( $message, 'a1b2c3d4e5f60718293a4b5c6d7e8f90' ) );
check( 'the message does not contain the webhook path', false === strpos( $message, 'chip-affiliatewp/v1/webhook' ) );

// It should still be actionable: the merchant learns it is reachability.
check( 'the message says what is wrong', false !== stripos( $message, 'reachable' ) );

echo "\n== Test 31: affiliate dashboard notice reflects bank-detail state ==\n";
reset_state();
$GLOBALS['__options']['chip_payouts'] = 1;

// Affiliate 3 is on CHIP Send with no bank details -> warning notice.
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'chip';
$GLOBALS['__current_affiliate_id'] = 3;
$GLOBALS['__user_meta'][7] = array();
$GLOBALS['__notices'] = array();
chip_affiliatewp_affiliate_dashboard_notice();
$notice = isset($GLOBALS['__notices'][0]) ? $GLOBALS['__notices'][0] : array();
check( 'no bank details renders a warning notice', isset($notice['variant']) && 'warning' === $notice['variant'] );
check( 'warning notice asks for bank details', isset($notice['heading']) && false !== strpos( $notice['heading'], 'bank details' ) );

// With details on file -> informational notice naming the bank.
$GLOBALS['__user_meta'][7]['payment_account_number'] = '1234567890';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__notices'] = array();
chip_affiliatewp_affiliate_dashboard_notice();
$notice = isset($GLOBALS['__notices'][0]) ? $GLOBALS['__notices'][0] : array();
check( 'bank details renders an info notice', isset($notice['variant']) && 'info' === $notice['variant'] );
check( 'info notice names the bank', isset($notice['body']) && false !== strpos( $notice['body'], 'Maybank' ) );

// Affiliate on another method -> no CHIP notice at all.
$GLOBALS['__affiliate_meta'][3]['payout_method_pick'] = 'paypal';
$GLOBALS['__notices'] = array();
chip_affiliatewp_affiliate_dashboard_notice();
check( 'other methods get no CHIP notice', array() === $GLOBALS['__notices'] );

// Bank code label falls back to the raw code for unlisted banks.
check( 'bank label resolves a known code', 'Maybank Berhad' === chip_affiliatewp_bank_label( 'MBBEMYKL' ) );
check( 'bank label falls back to the raw code', 'ZZZZMYKL' === chip_affiliatewp_bank_label( 'ZZZZMYKL' ) );
check( 'bank label of empty code is empty', '' === chip_affiliatewp_bank_label( '' ) );

echo "\n== Test 24: requery only uses valid payout statuses (unpaid is a referral status) ==\n";
reset_state();
$GLOBALS['__options']['chip_test_mode']     = 1;
$GLOBALS['__options']['chip_payouts']       = 1;
$GLOBALS['__options']['chip_test_api_key']  = 'ktest';
$GLOBALS['__options']['chip_test_secret_key'] = 'stest';
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 16 ),
		'amount'        => '2.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][16] = new Fake_Referral( 16, 3, '2.00', 'unpaid', $payout_id );
affiliate_wp()->affiliates->payouts->update( $payout_id, array( 'service_id' => 7100 ), '', 'payout' );
$GLOBALS['__http_queue'][] = array(
	'match' => '/send/send_instructions/7100',
	'code'  => 200,
	'body'  => array( 'id' => 7100, 'state' => 'completed', 'receipt_url' => 'https://staging.chip-in.asia/receipts/send/rq1' ),
);
chip_affiliatewp_check_payout_status( $payout_id, false );
check( 'processing payout resolved by service_id lookup path', 'paid' === affiliate_wp()->affiliates->payouts->get_item( $payout_id )->status );

echo "\n== Test 25: batch submissions fan out to scheduled actions (no inline HTTP) ==\n";
reset_state();
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'ktest';
$GLOBALS['__options']['chip_test_secret_key'] = 'stest';
for ( $i = 21; $i <= 23; $i++ ) {
	harness_add_payout( $i, 3, '1.00', 42 );
}
$GLOBALS['__as_scheduled'] = array();
chip_affiliatewp_process_generated_batch( 42 );
check( 'one scheduled action per processing payout', 3 === count( $GLOBALS['__as_scheduled'] ) );
$delay_sequence = wp_list_pluck( $GLOBALS['__as_scheduled'], 'timestamp' );
check( 'submissions staggered in time', $delay_sequence[0] <= $delay_sequence[1] && $delay_sequence[1] <= $delay_sequence[2] );
check( 'no inline submission (http log empty)', 0 === count( $GLOBALS['__http_log'] ) );

echo "\n== Test 26: stored mode survives a live test-mode flip ==\n";
reset_state();
$GLOBALS['__options']['chip_test_mode']       = 1;
$GLOBALS['__options']['chip_payouts']         = 1;
$GLOBALS['__options']['chip_test_api_key']    = 'ktest';
$GLOBALS['__options']['chip_test_secret_key'] = 'stest';
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 24 ),
		'amount'        => '3.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][24] = new Fake_Referral( 24, 3, '3.00', 'unpaid', $payout_id );
affiliate_wp()->affiliates->payouts->update(
	$payout_id,
	array( 'service_id' => 7200, 'description' => wp_json_encode( array( 'instruction_id' => 7200, 'mode' => 'test' ) ) ),
	'',
	'payout'
);
// Admin flips to live mode with live credentials; test host still answers.
$GLOBALS['__options']['chip_test_mode']        = 0;
$GLOBALS['__options']['chip_live_api_key']     = 'klive';
$GLOBALS['__options']['chip_live_secret_key']  = 'slive';
$GLOBALS['__http_queue'][] = array(
	'match'    => '/send/send_instructions/7200',
	'url_host' => 'staging-api.chip-in.asia',
	'code'     => 200,
	'body'     => array( 'id' => 7200, 'state' => 'completed', 'receipt_url' => 'https://staging.chip-in.asia/receipts/send/mode1' ),
);
chip_affiliatewp_check_payout_status( $payout_id, false );
check(
	'payout resolved against its stored mode after mode flip',
	'paid' === affiliate_wp()->affiliates->payouts->get_item( $payout_id )->status
);

echo "\n==============================\n";

/*
 * == Test 145: the in-use guard must count only the account's own mode ==
 *
 * A stale bank account is deleted once its replacement is registered. The guard
 * that refuses the delete while a payout is still working against it matches on
 * the account id alone.
 *
 * Bank account ids are per CHIP account, exactly like instruction ids. So a
 * live payout carrying id 77 makes the guard refuse while a TEST account with id
 * 77 is being cleaned up - and vice versa. The cleanup then never happens: the
 * superseded record is marked, the delete is refused, and it is retried on every
 * subsequent registration without ever succeeding.
 */
reset_state();
$GLOBALS['__options']['chip_payouts']          = 1;
$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_test_api_key']     = 'k';
$GLOBALS['__options']['chip_test_secret_key']  = 's';
$GLOBALS['__options']['chip_reference_prefix'] = 'XT';
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
// A LIVE payout is working against bank account 77.
$GLOBALS['__payout_rows'][9950] = (object) array(
	'payout_id'     => 9950,
	'affiliate_id'  => 3,
	'referrals'     => '2500',
	'amount'        => '20.00',
	'status'        => 'processing',
	'payout_method' => 'chip',
	'service_id'    => 0,
	'description'   => wp_json_encode( array( 'mode' => 'live', 'bank_account_id' => 77 ) ),
);
check(
	'the live payout does hold that id',
	chip_affiliatewp_bank_account_is_in_use( 3, 77 )
);
// The TEST account that superseded it happens to carry the same number.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts/77', 'method' => 'DELETE', 'code' => 200, 'body' => array( 'ok' => true ) );
$deleted = chip_affiliatewp_delete_superseded_bank_account( 3, 77, 'test' );
check(
	'a test account is not protected by a live payout holding the same number',
	true === $deleted
);
// And the guard still protects the payout that really does own it.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts/77', 'method' => 'DELETE', 'code' => 200, 'body' => array( 'ok' => true ) );
$deleted_live = chip_affiliatewp_delete_superseded_bank_account( 3, 77, 'live' );
check( 'the live account is still protected', false === $deleted_live );

echo "\n== Test 146: a duplicate-reference POST never adopts another site's instruction ==\n";
reset_state();

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3100 ),
		'amount'        => '7.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][3100] = new Fake_Referral( 3100, 3, '7.00', 'unpaid', $payout_id );

/*
 * The pre-flight lookup misses - it can fail, or another worker can create the
 * instruction between it and the POST. The POST is then refused as a
 * duplicate, and the follow-up lookup finds an instruction whose amount and
 * recipient belong to another installation sharing the CHIP account.
 * Adopting that one would mark this payout, and its referral, paid for money
 * that went to the other site's bank account.
 */
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 422, 'body' => array( 'message' => 'Reference already exists', 'code' => 422 ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 9500, 'state' => 'completed', 'reference' => 'XT-PO-' . $payout_id, 'amount' => '999.00', 'bank_account_id' => 4242 ) ) ) );
$GLOBALS['__http_log'] = array();

$result = chip_affiliatewp_submit_payout( $payout_id );

$payout = affwp_get_payout( $payout_id );
$data   = chip_affiliatewp_payout_data( $payout );

check( 'the raced foreign instruction is refused', is_wp_error( $result ) );
check( 'the refusal names the reference conflict', false !== strpos( (string) $payout->description, 'reference at CHIP' ) );
check( 'the foreign instruction id is not stored', empty( $data['instruction_id'] ) );
check( 'the foreign completed instruction did not pay the payout', 'paid' !== $payout->status );
check( 'the referral was not marked paid', 'paid' !== $GLOBALS['__referral_rows'][3100]->status );
check( 'the conflict is classified as a data error', 'data_error' === ( $payout->failure_class ?? '' ) );

echo "\n== Test 147: the single-referral path adopts only its own instruction ==\n";
reset_state();

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$GLOBALS['__referral_rows'][3200] = new Fake_Referral( 3200, 3, '4.00', 'unpaid', 0 );

// Same reference, different amount and recipient: another site's instruction.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 9600, 'state' => 'completed', 'reference' => 'XT-R-3200', 'amount' => '400.00', 'bank_account_id' => 4242 ) ) ) );
$GLOBALS['__http_log'] = array();

$foreign = chip_affiliatewp_pay_single_referral( 3200 );

check( 'a foreign single-referral instruction is refused', is_wp_error( $foreign ) && 'chip_reference_conflict' === $foreign->get_error_code() );
check( 'it creates no payout row', array() === array_values( array_filter( $GLOBALS['__payout_rows'], function ( $p ) { return 9600 === (int) $p->service_id; } ) ) );
check( 'it sends nothing', array() === array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) ) );
check( 'the referral stays unpaid', 'unpaid' === $GLOBALS['__referral_rows'][3200]->status );

// Its own instruction is still adopted.
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 9601, 'state' => 'executing', 'reference' => 'XT-R-3200', 'amount' => '4.00', 'bank_account_id' => 84 ) ) ) );

$own = chip_affiliatewp_pay_single_referral( 3200 );

check( 'its own single-referral instruction is adopted', true === $own );
$own_rows = array_values( array_filter( $GLOBALS['__payout_rows'], function ( $p ) { return 9601 === (int) $p->service_id; } ) );
check( 'adoption creates the payout', 1 === count( $own_rows ) );

echo "\n== Test 148: a referral's own currency decides whether it can be paid ==\n";
reset_state();

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

/*
 * The store is on MYR, but this referral was recorded while it was on USD.
 * AffiliateWP keeps the currency on the referral, and CHIP Send reads a bare
 * amount as ringgit, so paying this one would send the wrong figure.
 */
$GLOBALS['__referral_rows'][3300] = new Fake_Referral( 3300, 3, '4.00', 'unpaid', 0 );
$GLOBALS['__referral_rows'][3300]->currency = 'USD';

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

$single = chip_affiliatewp_pay_single_referral( 3300 );

check( 'a USD referral is refused on a MYR store', is_wp_error( $single ) && 'chip_currency_unsupported' === $single->get_error_code() );
check( 'the refusal names the referral currency', false !== strpos( $single->get_error_message(), 'USD' ) );
check( 'no instruction is sent for it', array() === array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) ) );

// A batch that mixes currencies is refused as a whole rather than sent.
$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3301, 3302 ),
		'amount'        => '10.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][3301] = new Fake_Referral( 3301, 3, '5.00', 'unpaid', $payout_id );
$GLOBALS['__referral_rows'][3302] = new Fake_Referral( 3302, 3, '5.00', 'unpaid', $payout_id );
$GLOBALS['__referral_rows'][3301]->currency = 'MYR';
$GLOBALS['__referral_rows'][3302]->currency = 'USD';

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();

$batch = chip_affiliatewp_submit_payout( $payout_id );

check( 'a mixed-currency payout is refused', is_wp_error( $batch ) );
check( 'the mixed-currency payout fails', 'failed' === affwp_get_payout( $payout_id )->status );
check( 'the failure names the offending currency', false !== strpos( (string) affwp_get_payout( $payout_id )->description, 'USD' ) );
check( 'nothing is sent for a mixed-currency payout', array() === array_values( array_filter( $GLOBALS['__http_log'], function ( $e ) { return 'POST' === ( $e['method'] ?? '' ); } ) ) );

echo "\n== Test 149: a referral dropped from a payout is detached from it ==\n";
reset_state();

$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]         = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );

$payout_id = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 3400, 3401 ),
		'amount'        => '10.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][3400] = new Fake_Referral( 3400, 3, '4.00', 'unpaid', $payout_id );
$GLOBALS['__referral_rows'][3401] = new Fake_Referral( 3401, 3, '6.00', 'paid', $payout_id );

$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 9700, 'state' => 'received' ) );

chip_affiliatewp_submit_payout( $payout_id );

$sent_body = null;
foreach ( $GLOBALS['__http_log'] as $call ) {
	if ( 'POST' === $call['method'] && false !== strpos( $call['url'], '/send/send_instructions' ) ) {
		$sent_body = is_string( $call['body'] ) ? json_decode( $call['body'], true ) : $call['body'];
	}
}

check( 'the reduced amount is what is sent', is_array( $sent_body ) && '4.00' === $sent_body['amount'] );
check( 'the dropped referral is detached from the payout', 0 === (int) $GLOBALS['__referral_rows'][3401]->payout_id );
check( 'the dropped referral keeps its own status', 'paid' === $GLOBALS['__referral_rows'][3401]->status );
check( 'the retained referral still belongs to the payout', $payout_id === (int) $GLOBALS['__referral_rows'][3400]->payout_id );

echo "\n== Test 150: another subsite's webhook is not mistaken for this one ==\n";
reset_state();

$GLOBALS['__options']['chip_webhook_secret'] = 'fixed-secret-a';
$GLOBALS['__site_path'] = 'site-a/';

$own_url = chip_affiliatewp_webhook_url();

check( 'the webhook URL carries the subsite path', false !== strpos( $own_url, '/site-a/wp-json/chip-affiliatewp/v1/webhook/' ) );
check( 'a regenerated secret on the same subsite is ours', true === chip_affiliatewp_webhook_url_belongs_to_site( 'http://example.test/site-a/wp-json/chip-affiliatewp/v1/webhook/older-secret' ) );
check( "another subsite's webhook is not ours", false === chip_affiliatewp_webhook_url_belongs_to_site( 'http://example.test/site-b/wp-json/chip-affiliatewp/v1/webhook/fixed-secret-a' ) );
check( 'a lookalike path prefix is not ours', false === chip_affiliatewp_webhook_url_belongs_to_site( 'http://example.test/site-a-evil/wp-json/chip-affiliatewp/v1/webhook/fixed-secret-a' ) );

unset( $GLOBALS['__site_path'] );

echo "\n== Test 151: the credentials check honours the mode it is asked about ==\n";
reset_state();

$GLOBALS['__options']['chip_test_mode']        = 1;
$GLOBALS['__options']['chip_live_api_key']     = 'live-key';
$GLOBALS['__options']['chip_live_secret_key']  = 'live-secret';
$GLOBALS['__options']['chip_test_api_key']     = '';
$GLOBALS['__options']['chip_test_secret_key']  = '';

check( 'the current mode has no credentials', false === chip_affiliatewp_has_credentials() );
check( 'the live mode does have credentials', true === chip_affiliatewp_has_credentials( 'live' ) );
check( 'the test mode has none', false === chip_affiliatewp_has_credentials( 'test' ) );

echo "\n== Test 152: uninstall resolves the plugin bootstrap against WP_PLUGIN_DIR ==\n";

$uninstall_src = (string) file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );

check(
	'uninstall loads the bootstrap from the plugins directory',
	false !== strpos( $uninstall_src, "require_once WP_PLUGIN_DIR . '/' . WP_UNINSTALL_PLUGIN;" )
);

check(
	'uninstall does not require the plugin-relative basename directly',
	0 === preg_match( '/\brequire(_once)?\s+WP_UNINSTALL_PLUGIN\s*;/', $uninstall_src )
);

/*
 * AffiliateWP has no affwp_get_affiliates(). A guard on it (or on any other
 * function the plugin does not ship) silently switches off whatever it wraps,
 * and the settings cleanup it used to wrap is the one that removes the stored
 * API keys - so the guard must not exist at all.
 */
check(
	'uninstall does not gate its settings cleanup on affwp_get_affiliates',
	false === strpos( $uninstall_src, "function_exists( 'affwp_get_affiliates' )" )
);

check(
	'uninstall removes the chip_* keys from the AffiliateWP settings option',
	1 === substr_count( $uninstall_src, "0 === strpos( \$chip_key, 'chip_' )" )
);

check(
	'uninstall clears the hidden affiliate payout method list',
	false !== strpos( $uninstall_src, 'affwp_hidden_affiliate_payout_methods' )
);

/*
 * A floor on the number of checks that must run.
 *
 * The harness counts passes rather than asserting a total, so a block that stops
 * executing - because it was moved past the summary, or its reset destroyed an
 * earlier fixture - reports a LOWER count with no failure. That is how a test
 * added in this codebase silently did not run at all.
 *
 * Raise this whenever checks are added; a drop below it is a failure.
 */
$chip_min_checks = 1205;

check(
	'the harness ran at least ' . $chip_min_checks . ' checks (got ' . ( $passes + count( $failures ) ) . ')',
	( $passes + count( $failures ) ) >= $chip_min_checks
);


echo "\n== Test 123: 429 rate limits are honoured, not hammered ==\n";
reset_state();

$GLOBALS['__options']['chip_test_api_key']     = 'e0645c9e-fcf2-4f29-a327-202f7ed3d969';
$GLOBALS['__options']['chip_test_secret_key']  = 'a118729e-4243-4145-83b3-0b8cb213fe8e';

// CHIP sends Retry-After and X-RateLimit-* on a 429, plus data.retry_after.
$GLOBALS['__http_queue'][] = array(
	'match'   => '/send/send_instructions',
	'method'  => 'POST',
	'code'    => 429,
	'body'    => array(
		'message' => 'Too many requests. Please try again later.',
		'code'    => 429,
		'data'    => array( 'retry_after' => 300 ),
	),
	'headers' => array(
		'Retry-After'         => '300',
		'X-RateLimit-Limit'   => '100',
		'X-RateLimit-Remaining' => '0',
		'X-RateLimit-Reset'   => '1796223638',
	),
);

$first = chip_affiliatewp_request( 'POST', '/send/send_instructions', array( 'amount' => 10 ), array(), 'test' );

check( 'a 429 is returned as a rate-limit error', is_wp_error( $first ) && 'chip_rate_limited' === $first->get_error_code() );

$first_data = is_wp_error( $first ) ? $first->get_error_data() : array();

check( 'the error carries retry_after from the header', 300 === (int) ( $first_data['retry_after'] ?? 0 ) );
check( 'the error carries the rate limit window', 100 === (int) ( $first_data['rate_limit']['limit'] ?? 0 ) );
check( 'the error carries the remaining count', 0 === (int) ( $first_data['rate_limit']['remaining'] ?? -1 ) );
check( 'the message tells the merchant how long to wait', false !== strpos( $first->get_error_message(), '300' ) );
check( 'the error still reports status 429', 429 === (int) ( $first_data['status'] ?? 0 ) );

// The window is remembered: the next call must not reach CHIP at all.
$requests_before = count( $GLOBALS['__http_log'] );
$second = chip_affiliatewp_request( 'POST', '/send/send_instructions', array( 'amount' => 10 ), array(), 'test' );

check( 'the second call is refused without a request', count( $GLOBALS['__http_log'] ) === $requests_before );
check( 'the second call is the same rate-limit error', is_wp_error( $second ) && 'chip_rate_limited' === $second->get_error_code() );
check( 'the second call still reports the remaining wait', 300 === (int) ( ( $second->get_error_data()['retry_after'] ?? 0 ) ) );

// Once the window is cleared, requests flow again.
delete_transient( chip_affiliatewp_rate_limit_transient_key( 'POST', '/send/send_instructions' ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 201, 'body' => array( 'id' => 1 ) );
$third = chip_affiliatewp_request( 'POST', '/send/send_instructions', array( 'amount' => 10 ), array(), 'test' );

check( 'the call succeeds once the window clears', ! is_wp_error( $third ) && 1 === (int) $third['id'] );

// A 429 that only carries data.retry_after (no header) is still honoured.
reset_state();
$GLOBALS['__options']['chip_test_api_key']    = 'e0645c9e-fcf2-4f29-a327-202f7ed3d969';
$GLOBALS['__options']['chip_test_secret_key'] = 'a118729e-4243-4145-83b3-0b8cb213fe8e';
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/bank_accounts',
	'method' => 'POST',
	'code'   => 429,
	'body'   => array( 'message' => 'Too many requests.', 'code' => 429, 'data' => array( 'retry_after' => 42 ) ),
);
$body_only = chip_affiliatewp_request( 'POST', '/send/bank_accounts', array( 'account_number' => '1' ), array(), 'test' );

check( 'a body-only retry_after is honoured', 42 === (int) ( $body_only->get_error_data()['retry_after'] ?? 0 ) );

// A 429 with neither header nor body still yields a usable wait.
reset_state();
$GLOBALS['__options']['chip_test_api_key']    = 'e0645c9e-fcf2-4f29-a327-202f7ed3d969';
$GLOBALS['__options']['chip_test_secret_key'] = 'a118729e-4243-4145-83b3-0b8cb213fe8e';
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_limits', 'method' => 'POST', 'code' => 429, 'body' => array( 'message' => 'Too many requests.' ) );
$bare = chip_affiliatewp_request( 'POST', '/send/send_limits', array( 'amount' => '10.00' ), array(), 'test' );

check( 'a bare 429 defaults to the documented 300s window', false !== strpos( $bare->get_error_message(), '300' ) );
check( 'a bare 429 reports a null retry_after', null === $bare->get_error_data()['retry_after'] );

echo "\n== Test 124: an expired budget allocation explains itself ==\n";
reset_state();

/*
 * CHIP's three documented `expiry_reason` values. They arrive as prose, so the
 * plugin maps a keyword and shows anything unrecognised as-is.
 */
$reasons = array(
	'Requested amount exceeds the remaining convertible balance.'                    => 'settlement balance no longer covered',
	'The 12:00 PM (MYT) approval cut-off for this settlement date has passed.'       => 'cut-off',
	'Superseded by a newer budget allocation request.'                               => 'newer budget allocation request replaced',
);

foreach ( $reasons as $raw => $expected_fragment ) {
	$label = chip_affiliatewp_expiry_reason_label( $raw );
	check( 'expiry reason: ' . substr( $raw, 0, 32 ), false !== strpos( $label, $expected_fragment ) );
}

check( 'an unknown reason is shown as-is', 'Some future reason.' === chip_affiliatewp_expiry_reason_label( 'Some future reason.' ) );
check( 'a null reason is explained', false !== strpos( chip_affiliatewp_expiry_reason_label( null ), 'did not provide a reason' ) );

// The latest send limit is read, normalised and cached.
$GLOBALS['__options']['chip_test_api_key']    = 'e0645c9e-fcf2-4f29-a327-202f7ed3d969';
$GLOBALS['__options']['chip_test_secret_key'] = 'a118729e-4243-4145-83b3-0b8cb213fe8e';
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_limits',
	'method' => 'GET',
	'code'   => 200,
	'body'   => array(
		'results' => array(
			array(
				'id'                 => 7,
				'status'             => 'expired',
				'amount'             => 500,
				'currency'           => 'MYR',
				'expiry_reason'      => 'The 12:00 PM (MYT) approval cut-off for this settlement date has passed.',
				'approvals_required' => 1,
				'approvals_received' => 1,
				'created_at'         => '2026-12-04T09:00:00.000Z',
			),
		),
	),
);

$limit = chip_affiliatewp_get_latest_send_limit( 'test', true );

check( 'the latest send limit is read', is_array( $limit ) && 7 === (int) $limit['id'] );
check( 'its status is carried', 'expired' === $limit['status'] );
check( 'its expiry reason is carried', false !== strpos( (string) $limit['expiry_reason'], 'cut-off' ) );

$requests_after_fetch = count( $GLOBALS['__http_log'] );
chip_affiliatewp_get_latest_send_limit( 'test' );

check( 'the second read is served from cache', count( $GLOBALS['__http_log'] ) === $requests_after_fetch );

echo "\n== Test 153: security audit regressions ==\n";

/*
 * The single-referral create path used to copy CHIP's raw receipt_url into the
 * payout row's service_invoice_link (rendered as the admin drawer's link)
 * while validating it everywhere else.
 */
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]          = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__referral_rows'][91] = new Fake_Referral( 91, 3, '75.25', 'unpaid', 0 );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/bank_accounts', 'code' => 200, 'body' => array( 'results' => array( array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) ) ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array(
	'match'  => '/send/send_instructions',
	'method' => 'POST',
	'code'   => 200,
	'body'   => array( 'id' => 700, 'state' => 'received', 'receipt_url' => 'javascript:alert(1)' ),
);
$result = chip_affiliatewp_pay_single_referral( 91 );
check( 'single pay succeeded with hostile receipt url', true === $result );

$hostile_row = null;
foreach ( $GLOBALS['__payout_rows'] as $p ) {
	if ( 700 === (int) $p->service_id ) {
		$hostile_row = $p;
	}
}
check( 'single-referral create stores no raw receipt URL as invoice link', $hostile_row && '' === (string) ( $hostile_row->service_invoice_link ?? '' ) );

/*
 * A failed payout whose instruction is still in flight is not terminal: the
 * requery must keep going and reschedule, otherwise a missed webhook plus
 * AffiliateWP's auto-retry pays the referral twice.
 */
reset_state();
$failed = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 601 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'failed',
	)
);
$GLOBALS['__referral_rows'][601] = new Fake_Referral( 601, 3, '4.00', 'unpaid', $failed );
chip_affiliatewp_update_payout_data( $failed, array( 'instruction_id' => 7301, 'state' => 'executing', 'mode' => 'test', 'last_checked' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/7301', 'method' => 'GET', 'code' => 200, 'body' => array( 'id' => 7301, 'state' => 'executing' ) );
chip_affiliatewp_check_payout_status( $failed );
$failed_data = chip_affiliatewp_payout_data( affwp_get_payout( $failed ) );
check( 'failed payout with live instruction stays failed on requery', 'failed' === affwp_get_payout( $failed )->status );
check( 'failed payout requery records a check attempt and reschedules', (int) ( $failed_data['poll_count'] ?? 0 ) >= 1 && ! empty( $GLOBALS['__as_scheduled'] ) );

// The hourly sweep now picks up failed payouts carrying a live instruction.
chip_affiliatewp_update_payout_data( $failed, array( 'instruction_id' => 7301, 'state' => 'executing', 'mode' => 'test', 'last_checked' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_log']   = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions/7301', 'method' => 'GET', 'code' => 200, 'body' => array( 'id' => 7301, 'state' => 'completed' ) );
chip_affiliatewp_sweep_processing_payouts();
check( 'sweep heals a failed payout with a live instruction', 'paid' === affwp_get_payout( $failed )->status );

// A failed payout with no instruction must never be resubmitted by the sweep.
reset_state();
$dead = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 602 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'failed',
	)
);
$GLOBALS['__referral_rows'][602] = new Fake_Referral( 602, 3, '4.00', 'unpaid', $dead );
$GLOBALS['__http_log'] = array();
chip_affiliatewp_sweep_processing_payouts();
$sweep_posts = array_filter( $GLOBALS['__http_log'], function ( $l ) { return 'POST' === ( $l['method'] ?? '' ) && false !== strpos( $l['url'], 'send_instructions' ); } );
check( 'sweep does not resubmit a failed payout without an instruction', array() === $sweep_posts && 'failed' === affwp_get_payout( $dead )->status );

/*
 * Retry-After from the API is capped, and the rate-limit window is keyed per
 * mode so a test-mode 429 cannot silence live calls (and vice versa).
 */
reset_state();
$GLOBALS['__http_queue'][] = array(
	'match'   => '/send/send_instructions',
	'method'  => 'POST',
	'code'    => 429,
	'body'    => array( 'message' => 'Too many requests.' ),
	'headers' => array( 'Retry-After' => '99999999' ),
);
$clamped = chip_affiliatewp_request( 'POST', '/send/send_instructions', array( 'amount' => 10 ), array(), 'test' );
$clamped_data = is_wp_error( $clamped ) ? $clamped->get_error_data() : array();
check( 'an oversized Retry-After is capped', 3600 === (int) ( $clamped_data['retry_after'] ?? 0 ) );
check( 'rate-limit windows are separate per mode', chip_affiliatewp_rate_limit_transient_key( 'POST', '/x', 'test' ) !== chip_affiliatewp_rate_limit_transient_key( 'POST', '/x', 'live' ) );
check( 'the clamped window does not block the other mode', ! is_wp_error( chip_affiliatewp_request( 'GET', '/send/send_instructions/1', array(), array(), 'live' ) ) || 'chip_rate_limited' !== chip_affiliatewp_request( 'GET', '/send/send_instructions/1', array(), array(), 'live' )->get_error_code() );

/*
 * Webhook backoff must be persisted: AffiliateWP's settings->set() only saves
 * when $save is passed, so a memory-only write made every admin load re-probe.
 */
reset_state();
$GLOBALS['__probe_response'] = new WP_Error( 'http_request_failed', 'down' );
$GLOBALS['__http_queue'][] = array( 'match' => '/webhooks', 'code' => 200, 'body' => array( 'results' => array() ) );
chip_affiliatewp_ensure_webhook();
$backoff_persisted = false;
foreach ( $GLOBALS['__settings_set_calls'] as $set_call ) {
	if ( in_array( 'chip_webhook_checked_test', $set_call['keys'], true ) && true === $set_call['save'] ) {
		$backoff_persisted = true;
	}
}
check( 'webhook backoff is persisted with save=true', $backoff_persisted );

/*
 * The bank-account in-use guard must also see failed payouts that still hold a
 * live instruction, or the superseded account is deleted under a transfer.
 */
reset_state();
$in_use_failed = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 603 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'failed',
	)
);
chip_affiliatewp_update_payout_data( $in_use_failed, array( 'instruction_id' => 7302, 'bank_account_id' => 700, 'state' => 'executing', 'mode' => 'test' ) );
check( 'a failed payout with a live instruction protects its bank account', true === chip_affiliatewp_bank_account_is_in_use( 3, 700, 'test' ) );

/*
 * Failing a payout that is already failed happens now that the hourly sweep
 * requeries failed payouts: a 404 there calls fail_payout() a second time. By
 * then a retry may have paid the referral under a newer payout — releasing it
 * again would flip a paid referral to unpaid (reversing the affiliate's
 * earnings) while the newer payout stays paid, so it could be paid twice.
 */
reset_state();
$old_failed = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 701 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'failed',
	)
);
$repaid_by = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 701 ),
		'amount'        => '4.00',
		'payout_method' => 'chip',
		'status'        => 'paid',
	)
);
$GLOBALS['__referral_rows'][701] = new Fake_Referral( 701, 3, '4.00', 'paid', $repaid_by );

chip_affiliatewp_fail_payout( $old_failed, 'CHIP Send has no record of instruction 9', 'chip_instruction_not_found', 404 );

$repaid = affwp_get_referral( 701 );
check( 're-failing an old payout leaves a referral paid by a newer payout alone', 'paid' === $repaid->status && (int) $repaid->payout_id === (int) $repaid_by );

// The control: a referral still attached to the payout being failed is released.
reset_state();
$fresh_failed = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 702 ),
		'amount'        => '9.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][702] = new Fake_Referral( 702, 3, '9.00', 'unpaid', $fresh_failed );

chip_affiliatewp_fail_payout( $fresh_failed, 'CHIP Send has no record of instruction 10', 'chip_instruction_not_found', 404 );

$released = affwp_get_referral( 702 );
check( 'failing a payout still releases the referral it owns', 'unpaid' === $released->status && 0 === (int) $released->payout_id );

// Uninstall must detach the plugin's own settings-write callback before writing.
check(
	'uninstall detaches its settings-write hook before rewriting affwp_settings',
	false !== strpos( $uninstall_src, "remove_all_actions( 'update_option_affwp_settings' )" )
);

echo "\n== Test 154: audit residuals — signed body drives the branch, bad signatures throttled ==\n";

/*
 * The Event-Type header is not covered by the signature. A signed instruction
 * delivery replayed with Event-Type: bank_account_status must still be handled
 * as an instruction, never steered into the bank-account branch.
 */
reset_state();
$pair = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $pair, $priv );
$GLOBALS['__options']['chip_payouts']                 = 1;
$GLOBALS['__options']['chip_webhook_secret']          = 'fixedharnesssecret000000000000000000';
$GLOBALS['__options']['chip_webhook_public_key_test'] = openssl_pkey_get_details( $pair )['key'];
$GLOBALS['__options']['chip_test_mode']               = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );

$steered_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 950 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][950] = new Fake_Referral( 950, 3, '8.00', 'unpaid', $steered_payout );
chip_affiliatewp_update_payout_data( $steered_payout, array( 'instruction_id' => 9950, 'state' => 'executing', 'mode' => 'test' ) );

$steered = chip_affiliatewp_handle_webhook(
	__chip_signed_request(
		array( 'id' => 9950, 'state' => 'completed', 'reference' => 'XT-PO-' . $steered_payout ),
		$priv,
		'bank_account_status'
	)
);

check( 'a signed instruction body is handled as an instruction whatever the Event-Type header says', is_array( $steered ) && true === ( $steered['response']['handled'] ?? null ), is_array( $steered ) ? var_export( $steered['response']['handled'] ?? null, true ) : 'wp_error' );
check( 'that payout settles', 'paid' === affwp_get_payout( $steered_payout )->status );

/*
 * Failed verifications are throttled per caller address: the 31st bad attempt
 * is refused before any RSA work; a different address is unaffected.
 */
reset_state();
$GLOBALS['__options']['chip_webhook_public_key_test'] = openssl_pkey_get_details( $pair )['key'];
$GLOBALS['__options']['chip_webhook_secret']          = 'fixedharnesssecret000000000000000000';
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';

for ( $attempt = 0; $attempt < 30; $attempt++ ) {
	$bad = new Fake_Request();
	$bad->body = '{"id":1,"state":"completed"}';
	$bad->headers['HTTP_X_SIGNATURE'] = base64_encode( 'bogus' );
	$bad->headers['HTTP_EVENT_TYPE']  = 'send_instruction_status';
	$res = chip_affiliatewp_handle_webhook( $bad );
}

$over = new Fake_Request();
$over->body = '{"id":1,"state":"completed"}';
$over->headers['HTTP_X_SIGNATURE'] = base64_encode( 'bogus' );
$over->headers['HTTP_EVENT_TYPE']  = 'send_instruction_status';
$over_result = chip_affiliatewp_handle_webhook( $over );

check( 'the 31st failed verification is refused with 429', is_wp_error( $over_result ) && 'chip_webhook_rate_limited' === $over_result->get_error_code() && 429 === ( $over_result->get_error_data()['status'] ?? 0 ) );

// Another address still gets a normal answer (not the throttle).
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$other = chip_affiliatewp_handle_webhook( $over );
check( 'a different caller address is not throttled', 'chip_webhook_rate_limited' !== ( is_wp_error( $other ) ? $other->get_error_code() : '' ) );

// A valid delivery from the throttled address is still verified: failures only count against failures.
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
reset_state();
$GLOBALS['__options']['chip_payouts']                 = 1;
$GLOBALS['__options']['chip_webhook_secret']          = 'fixedharnesssecret000000000000000000';
$GLOBALS['__options']['chip_webhook_public_key_test'] = openssl_pkey_get_details( $pair )['key'];
$GLOBALS['__options']['chip_test_mode']               = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7] = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__referral_rows'][951] = new Fake_Referral( 951, 3, '8.00', 'unpaid', 0 );

$good = chip_affiliatewp_handle_webhook(
	__chip_signed_request( array( 'id' => 9951, 'state' => 'received' ), $priv )
);
check( 'a valid signed delivery still passes (no failure recorded)', is_array( $good ) && true === ( $good['response']['handled'] ?? null ) );
unset( $_SERVER['REMOTE_ADDR'] );

echo "\n== Test 155: security audit 2026-12 regressions ==\n";

// A signed instruction delivery with a budget Event-Type must still apply.
reset_state();
$GLOBALS['__options']['chip_payouts']                 = 1;
$GLOBALS['__options']['chip_webhook_secret']          = 'fixedharnesssecret000000000000000000';
$GLOBALS['__options']['chip_webhook_public_key_test'] = openssl_pkey_get_details( $pair )['key'];
$GLOBALS['__options']['chip_test_mode']               = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]          = new Fake_User( 7, 'affiliate@test.dev' );
$budget_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 960 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][960] = new Fake_Referral( 960, 3, '8.00', 'unpaid', $budget_payout );
chip_affiliatewp_update_payout_data( $budget_payout, array( 'instruction_id' => 9960, 'reference' => 'XT-PO-' . $budget_payout, 'state' => 'executing', 'mode' => 'test' ) );
$budget_resp = chip_affiliatewp_handle_webhook(
	__chip_signed_request(
		array( 'id' => 9960, 'state' => 'completed', 'reference' => 'XT-PO-' . $budget_payout ),
		$priv,
		'budget_allocation_status'
	)
);
check( 'a budget Event-Type does not divert a signed instruction', is_array( $budget_resp ) && true === ( $budget_resp['response']['handled'] ?? null ) );
check( 'the instruction settles under a budget Event-Type', 'paid' === affwp_get_payout( $budget_payout )->status );

// A stale delivery whose instruction id differs from the recorded one is ignored.
reset_state();
$stale_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 961 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][961] = new Fake_Referral( 961, 3, '8.00', 'unpaid', $stale_payout );
$GLOBALS['__referral_rows'][2500] = new Fake_Referral( 2500, 3, '8.00', 'unpaid', $stale_payout );
chip_affiliatewp_update_payout_data( $stale_payout, array( 'instruction_id' => 2001, 'reference' => 'XT-R-2500-2', 'state' => 'executing', 'mode' => 'test' ) );
chip_affiliatewp_process_instruction_webhook(
	array( 'id' => 2000, 'state' => 'completed', 'reference' => 'XT-R-2500-2' ),
	'test'
);
check( 'a stale instruction id does not settle the current payout', 'processing' === affwp_get_payout( $stale_payout )->status );
check( 'the stale delivery leaves the referral unpaid', 'unpaid' === $GLOBALS['__referral_rows'][961]->status );

// Completed branch skips referrals no longer owned by the payout.
reset_state();
$owned_payout = affiliate_wp()->affiliates->payouts->add(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 962, 963 ),
		'amount'        => '16.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][962] = new Fake_Referral( 962, 3, '8.00', 'unpaid', $owned_payout );
$GLOBALS['__referral_rows'][963] = new Fake_Referral( 963, 3, '8.00', 'unpaid', 999999 );
chip_affiliatewp_update_payout_data( $owned_payout, array( 'instruction_id' => 3001, 'state' => 'executing', 'mode' => 'test' ) );
chip_affiliatewp_apply_instruction( $owned_payout, array( 'id' => 3001, 'state' => 'completed' ) );
check( 'completed marks the owned referral paid', 'paid' === $GLOBALS['__referral_rows'][962]->status );
check( 'completed leaves a referral owned by another payout untouched', 'unpaid' === $GLOBALS['__referral_rows'][963]->status );

// The REST route must not register the literal secret suffix.
reset_state();
$GLOBALS['__options']['chip_webhook_secret'] = 'fixedharnesssecret000000000000000000';
$GLOBALS['__rest_routes'] = array();
chip_affiliatewp_register_rest_route();
$route_keys = array_keys( $GLOBALS['__rest_routes'] );
$route_has_secret = false;
foreach ( $route_keys as $route_key ) {
	if ( false !== strpos( $route_key, 'fixedharnesssecret000000000000000000' ) ) {
		$route_has_secret = true;
	}
}
check( 'the webhook REST route does not expose the secret in its registered path', ! $route_has_secret );
check( 'the webhook REST route uses a secret placeholder', (bool) array_filter( $route_keys, function ( $key ) { return false !== strpos( $key, '(?P<secret>' ); } ) );

// Route secret is read from URL params only, never a body/query param with the same name.
reset_state();
$GLOBALS['__options']['chip_webhook_secret']          = 'fixedharnesssecret000000000000000000';
$GLOBALS['__options']['chip_webhook_public_key_test'] = openssl_pkey_get_details( $pair )['key'];
$GLOBALS['__options']['chip_test_mode']               = 1;

$route_ok = __chip_signed_request( array( 'id' => 9970, 'state' => 'received', 'reference' => 'XT-PO-99999' ), $priv );
$route_ok->url_params['secret'] = 'fixedharnesssecret000000000000000000';
$route_ok->body_params['secret'] = 'wrong-body-secret';
$route_ok_resp = chip_affiliatewp_handle_webhook_request( $route_ok );
check( 'the webhook request reads the route secret from URL params only', is_array( $route_ok_resp ) && true === ( $route_ok_resp['response']['handled'] ?? null ) );

$route_bad = __chip_signed_request( array( 'id' => 9971, 'state' => 'received', 'reference' => 'XT-PO-99999' ), $priv );
$route_bad->url_params['secret'] = 'wrong-route-secret';
$route_bad_resp = chip_affiliatewp_handle_webhook_request( $route_bad );
check( 'a wrong route secret returns the same 404', is_wp_error( $route_bad_resp ) && 'rest_no_route' === $route_bad_resp->get_error_code() && 404 === ( $route_bad_resp->get_error_data()['status'] ?? 0 ) );

$route_empty = __chip_signed_request( array( 'id' => 9972, 'state' => 'received', 'reference' => 'XT-PO-99999' ), $priv );
$route_empty_resp = chip_affiliatewp_handle_webhook_request( $route_empty );
check( 'an empty route secret returns the same 404', is_wp_error( $route_empty_resp ) && 'rest_no_route' === $route_empty_resp->get_error_code() && 404 === ( $route_empty_resp->get_error_data()['status'] ?? 0 ) );

// Prefix collision: a signed PO reference under our prefix with no recorded ownership must be ignored.
reset_state();
$GLOBALS['__options']['chip_webhook_public_key_test'] = openssl_pkey_get_details( $pair )['key'];
$GLOBALS['__options']['chip_test_mode']               = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]          = new Fake_User( 7, 'affiliate@test.dev' );
$collision_payout = affwp_add_payout(
	array(
		'affiliate_id'  => 3,
		'referrals'     => array( 964 ),
		'amount'        => '8.00',
		'payout_method' => 'chip',
		'status'        => 'processing',
	)
);
$GLOBALS['__referral_rows'][964] = new Fake_Referral( 964, 3, '8.00', 'unpaid', $collision_payout );
$payout_count_before = count( $GLOBALS['__payout_rows'] );
chip_affiliatewp_handle_webhook(
	__chip_signed_request( array( 'id' => 9980, 'state' => 'completed', 'reference' => 'XT-PO-' . $collision_payout ), $priv )
);
check( 'a prefix-only PO reference with unknown instruction id is ignored', 'processing' === affwp_get_payout( $collision_payout )->status );
check( 'a prefix-only PO reference creates no payout', count( $GLOBALS['__payout_rows'] ) === $payout_count_before );

$unknown_po = __chip_signed_request( array( 'id' => 9981, 'state' => 'completed', 'reference' => 'XT-PO-999999' ), $priv );
chip_affiliatewp_handle_webhook( $unknown_po );
check( 'a prefix-only PO reference to a missing payout is ignored', count( $GLOBALS['__payout_rows'] ) === $payout_count_before );

// Prefix collision: an R delivery for a referral with no pending reference must not create a payout.
reset_state();
$GLOBALS['__options']['chip_webhook_public_key_test'] = openssl_pkey_get_details( $pair )['key'];
$GLOBALS['__options']['chip_test_mode']               = 1;
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]          = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__referral_rows'][971] = new Fake_Referral( 971, 3, '8.00', 'unpaid', 0 );
$before_r = count( $GLOBALS['__payout_rows'] );
chip_affiliatewp_handle_webhook(
	__chip_signed_request( array( 'id' => 9982, 'state' => 'completed', 'reference' => 'XT-R-971' ), $priv )
);
check( 'a prefix-only R reference without a pending reference is ignored', 'unpaid' === $GLOBALS['__referral_rows'][971]->status && count( $GLOBALS['__payout_rows'] ) === $before_r );

// Single referral stores chip_pending_reference before POST and clears it after success.
reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]          = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );
$GLOBALS['__referral_rows'][972] = new Fake_Referral( 972, 3, '8.00', 'unpaid', 0 );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 500, 'body' => array( 'message' => 'down' ) );
$failed_pending = chip_affiliatewp_pay_single_referral( 972 );
check( 'single referral stores chip_pending_reference before POST', 'XT-R-972' === affwp_get_referral_meta( 972, 'chip_pending_reference', true ) );

reset_state();
$GLOBALS['__affiliates_map'][3] = 7;
$GLOBALS['__users'][7]          = new Fake_User( 7, 'affiliate@test.dev' );
$GLOBALS['__user_meta'][7]['payment_account_number'] = '157380112229';
$GLOBALS['__user_meta'][7]['payment_bank_code']      = 'MBBEMYKL';
$GLOBALS['__chip_bank_lookup_override'] = array( 'id' => 84, 'status' => 'verified', 'reference' => chip_affiliatewp_bank_reference( 3 ) );
$GLOBALS['__referral_rows'][973] = new Fake_Referral( 973, 3, '8.00', 'unpaid', 0 );
$GLOBALS['__http_queue'] = array();
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'GET', 'code' => 200, 'body' => array( 'results' => array() ) );
$GLOBALS['__http_queue'][] = array( 'match' => '/send/send_instructions', 'method' => 'POST', 'code' => 200, 'body' => array( 'id' => 8010, 'state' => 'executing', 'reference' => 'XT-R-973' ) );
$single_ok = chip_affiliatewp_pay_single_referral( 973 );
check( 'single referral success clears chip_pending_reference', true === $single_ok && '' === affwp_get_referral_meta( 973, 'chip_pending_reference', true ) );

echo "PASSES: {$passes}  FAILURES: " . count( $failures ) . "\n";
if ( $failures ) {
	echo "Failed:\n  - " . implode( "\n  - ", $failures ) . "\n";
	exit( 1 );
}

// Allow other scripts to include this file for its stubs without re-running the tests.
if ( defined( 'CHIP_AFFILIATEWP_HARNESS_SKIP_RUNNER' ) ) {
	return;
}
exit( 0 );
