<?php
/**
 * Uninstall cleanup for CHIP for AffiliateWP.
 *
 * Removes plugin settings (including stored API keys) and deletes the
 * auto-registered CHIP Send webhook so CHIP stops delivering to this site.
 *
 * @package CHIPforAffiliateWP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Load the plugin bootstrap so chip_affiliatewp_request() and the settings
// object are available. During uninstall the plugin is not active, so include
// AffiliateWP's core loader first (same guard as the plugin header requires).
if ( defined( 'WP_PLUGIN_DIR' ) ) {
	$chip_affwp_core = WP_PLUGIN_DIR . '/affiliate-wp/affiliate-wp.php';

	if ( file_exists( $chip_affwp_core ) ) {
		include_once $chip_affwp_core;
	}
}

// WP_UNINSTALL_PLUGIN is the plugin's basename relative to the plugins
// directory (for example `chip-for-affiliatewp/chip-for-affiliatewp.php`), not
// an absolute path. A bare `require` resolves against the current working
// directory — `/wp-admin` for a plugin deletion, the shell's directory for
// WP-CLI — so it misses the file and fatal-errors before any cleanup below
// runs. Resolve it against WP_PLUGIN_DIR, the way WordPress does itself.
if ( defined( 'WP_PLUGIN_DIR' ) ) {
	require_once WP_PLUGIN_DIR . '/' . WP_UNINSTALL_PLUGIN;
}

/*
 * Settings keys, per mode where the plugin stores them per mode.
 *
 * The webhook keys are built by chip_affiliatewp_webhook_option_keys(), which
 * puts the mode LAST (`chip_webhook_id_test`). Listing them by hand as
 * `chip_test_webhook_id` looks right and matches nothing, so the recorded
 * webhook ID and its public key survived an uninstall. Derive them from the
 * same builder instead of copying the shape.
 */
$chip_option_names = array();

foreach ( array( 'test', 'live' ) as $chip_mode ) {
	$chip_option_names[] = 'chip_' . $chip_mode . '_api_key';
	$chip_option_names[] = 'chip_' . $chip_mode . '_secret_key';
	$chip_option_names[] = 'chip_' . $chip_mode . '_webhook_setup';

	// The same keys the plugin writes, rather than a hand-copied guess.
	if ( function_exists( 'chip_affiliatewp_webhook_option_keys' ) ) {
		foreach ( chip_affiliatewp_webhook_option_keys( $chip_mode ) as $chip_key_name ) {
			$chip_option_names[] = $chip_key_name;
		}
	} else {
		$chip_option_names[] = 'chip_webhook_id_' . $chip_mode;
		$chip_option_names[] = 'chip_webhook_key_' . $chip_mode;
		$chip_option_names[] = 'chip_webhook_checked_' . $chip_mode;
	}

	// Per-mode manual public key (optional, admin-entered).
	$chip_option_names[] = 'chip_webhook_public_key_' . $chip_mode;
}

$chip_option_names = array_merge(
	$chip_option_names,
	array(
		'chip_payouts',
		'chip_test_mode',
		'chip_reference_prefix',
		'chip_send_recipient_receipt',
		// The legacy single-key setting and the per-site URL secret.
		'chip_webhook_public_key',
		'chip_webhook_secret',
		// Standalone options the plugin writes outside AffiliateWP's settings.
		'chip_affiliatewp_review_cache_version',
	)
);

// Best effort: delete the CHIP Send webhooks this plugin registered so the
// site stops receiving webhook deliveries. Failures are ignored — the
// webhook can also be removed from the CHIP portal manually.
if ( class_exists( 'Affiliate_WP' ) && function_exists( 'chip_affiliatewp_request' ) ) {
	foreach ( array( 'test', 'live' ) as $chip_target_mode ) {
		// The recorded ID, read through the same keys the plugin writes to.
		if ( ! function_exists( 'chip_affiliatewp_webhook_option_keys' ) ) {
			continue;
		}

		$chip_keys       = chip_affiliatewp_webhook_option_keys( $chip_target_mode );
		$chip_webhook_id = (string) affiliate_wp()->settings->get( $chip_keys['id'], '' );

		if ( '' === $chip_webhook_id ) {
			continue;
		}

		chip_affiliatewp_request(
			'DELETE',
			'/webhooks/' . rawurlencode( $chip_webhook_id ),
			array(),
			array(),
			$chip_target_mode
		);
	}
}

/*
 * The settings and hidden-method cleanup needs the settings option, not any
 * AffiliateWP function. It used to sit behind a function_exists() guard that
 * also required an affwp_get_affiliates() which AffiliateWP never defines, so
 * the whole block was skipped on every install: the API keys, the reference
 * prefix and the webhook records survived an uninstall. Nothing here calls
 * AffiliateWP, so there is nothing to guard.
 */
// Remove chip_* keys from the AffiliateWP settings option.
$chip_affwp_settings = get_option( 'affwp_settings', array() );

if ( is_array( $chip_affwp_settings ) ) {
	$chip_changed = false;

	foreach ( array_keys( $chip_affwp_settings ) as $chip_key ) {
		if ( is_string( $chip_key ) && 0 === strpos( $chip_key, 'chip_' ) ) {
			unset( $chip_affwp_settings[ $chip_key ] );
			$chip_changed = true;
		}
	}

	if ( $chip_changed ) {
		/*
		 * Detach the plugin's own update_option_affwp_settings callback
		 * before writing: if AffiliateWP is inactive during uninstall its
		 * Settings object has not refreshed yet, and the plugin callback
		 * would re-save the pre-clean array through ensure_webhook(),
		 * resurrecting the very keys being removed.
		 */
		remove_all_actions( 'update_option_affwp_settings' );
		update_option( 'affwp_settings', $chip_affwp_settings );
	}
}

/*
 * The "let affiliates choose" toggle adds this method to AffiliateWP's
 * hidden-methods option. Left behind, it would keep CHIP hidden from
 * affiliates on a later reinstall, when the setting no longer exists to
 * turn it back on.
 */
$chip_hidden = get_option( 'affwp_hidden_affiliate_payout_methods', array() );

if ( is_array( $chip_hidden ) && in_array( 'chip', $chip_hidden, true ) ) {
	update_option( 'affwp_hidden_affiliate_payout_methods', array_values( array_diff( $chip_hidden, array( 'chip' ) ) ) );
}

foreach ( $chip_option_names as $chip_option_name ) {
	delete_option( $chip_option_name );
}

// Remove the payout data this plugin stores against each affiliate: the cached
// CHIP Send account record, and the bank details it was resolved from.
foreach ( array( 'chip_bank_account', 'chip_bank_account_superseded', 'payment_account_number', 'payment_bank_code' ) as $chip_meta_key ) {
	$chip_users = get_users(
		array(
			'meta_key' => $chip_meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off uninstall sweep.
			'fields'   => 'ID',
			'number'   => 0,
		)
	);

	foreach ( $chip_users as $chip_user_id ) {
		delete_user_meta( (int) $chip_user_id, $chip_meta_key );
	}
}

/*
 * Remove the payout meta this plugin stores against each payout.
 *
 * `chip_payout_data` carries the CHIP instruction id, the reference, and CHIP's
 * own note about the instruction — payout-level records that outlive the plugin
 * otherwise. The payouts are read through AffiliateWP's own store rather than a
 * hand-written query, so this keeps working if the schema moves.
 */
if ( class_exists( 'Affiliate_WP' ) && function_exists( 'affwp_delete_payout_meta' ) ) {
	$chip_payouts = affiliate_wp()->affiliates->payouts->get_payouts(
		array(
			'payout_method' => 'chip',
			'number'        => 5000,
			'fields'        => 'ids',
		)
	);

	foreach ( (array) $chip_payouts as $chip_payout_id ) {
		affwp_delete_payout_meta( (int) $chip_payout_id, 'chip_payout_data' );
	}
}

/**
 * Remove the referral meta this plugin stores.
 *
 * `chip_burnt_references` records the references CHIP has refused for a
 * referral. Left behind, it would suppress a fresh reference on a later
 * reinstall, so the first attempt for an affected referral would reuse a
 * reference CHIP has permanently refused. `chip_pending_reference` is the
 * reference stored before a single-referral submission; it must not survive
 * into a fresh install either.
 *
 * The table name is read from AffiliateWP rather than spelled out: on a network
 * with `AFFILIATE_WP_NETWORK_WIDE` the meta table carries no site prefix, and a
 * literal name would find nothing and silently leave the rows behind.
 */
if ( class_exists( 'Affiliate_WP' ) && function_exists( 'affwp_delete_referral_meta' ) && ! empty( affiliate_wp()->referral_meta->table_name ) ) {
	global $wpdb;

	$chip_meta_table = affiliate_wp()->referral_meta->table_name;

	foreach ( array( 'chip_burnt_references', 'chip_pending_reference' ) as $chip_referral_key ) {
		$chip_referral_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off uninstall sweep, nothing to cache.
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name comes from AffiliateWP itself.
				"SELECT referral_id FROM {$chip_meta_table} WHERE meta_key = %s",
				$chip_referral_key
			)
		);

		foreach ( (array) $chip_referral_ids as $chip_referral_id ) {
			affwp_delete_referral_meta( (int) $chip_referral_id, $chip_referral_key );
		}
	}
}

// Clear cached account summaries and queued notices.
global $wpdb;

$chip_transients = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off uninstall sweep, nothing to cache.
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_chip_affiliatewp_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_chip_affiliatewp_' ) . '%'
	)
);

foreach ( $chip_transients as $chip_transient ) {
	$chip_key = preg_replace( '/^_transient(_timeout)?_/', '', (string) $chip_transient );

	delete_transient( $chip_key );
}

/*
 * Clear scheduled actions owned by the plugin.
 *
 * The hook names are the ones the plugin actually schedules. `uninstall.php`
 * cannot call the plugin's own helper (it is not loaded), so the list is kept
 * here in step with `chip_affiliatewp_unschedule_sweep()`. A name that does not
 * exist is silently deleted from nothing, leaving the real actions behind to
 * fire callbacks for a plugin that is gone.
 */
$chip_scheduled_hooks = array(
	'chip_affiliatewp_submit_payout_action',
	'chip_affiliatewp_check_payout_status',
	'chip_affiliatewp_hourly_sweep',
);

foreach ( $chip_scheduled_hooks as $chip_scheduled_hook ) {
	wp_clear_scheduled_hook( $chip_scheduled_hook );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		/*
		 * `$args` empty with no group cancels every action on the hook
		 * regardless of its arguments, which is what the per-payout actions
		 * carry. Passing a group here instead would match only actions with
		 * empty args, and the payout actions would survive.
		 */
		as_unschedule_all_actions( $chip_scheduled_hook );
	}
}

// And everything in this plugin's own Action Scheduler group, covering a hook
// an older version scheduled that the list above does not name.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'chip-affiliatewp' );
}
