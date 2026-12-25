# Threat model: CHIP for AffiliateWP
<!-- threat-model-format: 1 -->

## System
CHIP for AffiliateWP is a WordPress plugin that adds CHIP Send as an AffiliateWP payout method for Malaysia. It runs inside a WordPress site with AffiliateWP and lets an operator pay single referrals or batches to affiliates' bank accounts through the CHIP Send API. It exposes an operator settings/payout panel, an affiliate-area bank-details form, Action Scheduler payout jobs and an hourly sweep, and a public REST webhook endpoint with a per-site secret path. The repository has a GitHub Actions CI workflow for PHP syntax checks, the PHP test harness, and PHPCS; no deploy workflow is defined. The repository also ships a standalone PHP test harness and a distribution build script.

## Principals
- P1 Unauthenticated visitor or logged-in affiliate: can reach public REST routes and the affiliate area, submit affiliate-area bank details, and observe responses/errors.
- P2 CHIP Send service: controls signed webhook bodies and API responses after TLS and HMAC-checksum authentication; trusted for payout instruction state, bank verification, and account balance for the configured credentials.
- P3 WordPress administrator / AffiliateWP operator: manages the payout method settings, balance conversion, webhook reset, and payout submission through the admin UI and AffiliateWP payout flows.
- P4 Other WordPress users or affiliates on the same site: cannot see the operator settings, another affiliate's bank details, or another affiliate's payouts.
- P5 Repository contributor (assumed): changes code outside the deployed site; deployment controls are outside this repository.

## Assets
- A1 CHIP Send API credentials and webhook public keys: disclosure allows querying or moving payouts against the merchant's CHIP account or forging/replaying payout state transitions.
- A2 Payout state and referral state: marking an instruction paid, failed, or completed controls whether an affiliate is paid and whether referrals are released or marked paid.
- A3 Affiliate bank details and personal data: account holder name, bank code, account number, email, and payout amounts.
- A4 Plugin settings: API key/secret, test-mode toggle, reference prefix, webhook URL/secret and registration records, balance conversion state.

## Wanted
- W1 An unauthenticated caller changes a payout or referral state, or triggers a payout, without a valid CHIP webhook signature or operator capability. Where: S3, S4.
- W2 A logged-in affiliate reads or changes another affiliate's bank details, payout, or referral data through the affiliate area or public routes. Where: S2, S4.
- W3 Operator, affiliate, or external input reaches SQL, HTML/script output, email content, an outbound CHIP Send request, or a redirect without required validation, escaping, authorization, or nonce checks. Where: S1, S2, S3, S4.
- W4 CHIP API credentials, bank account numbers, payout data, or signed webhook secrets are disclosed through logs, errors, responses, exported data, or outbound API client behavior. Where: S1, S2, S5.
- W5 A replay, race, duplicate reference, mode flip, or failed ownership check causes duplicate payouts, a payout marked paid without CHIP completion, or referrals released/marked paid incorrectly. Where: S3, S4, S5.
- W6 A CHIP Send request is replayed or tampered, or signature/checksum verification is bypassed. Where: S4, S5.

## Not wanted
- N1 None stated by the repository owners for this first draft.

## Validation
- V1 A finding names the lower-trust principal, the request or input they control, the exact file and symbol on the path, the missing or bypassed control, and the concrete payout, credential, or data outcome.
- V2 Source review is read-only. State assumptions where WordPress, AffiliateWP, Action Scheduler, a proxy, or deployed settings are outside this repository; do not treat an unverified deployed setting as a fact.
- V3 A payout-state finding must point to the code that changes payout/referral state and the input that reaches it; a theoretical weakness with no reachable path is a lead, not a confirmed finding.

## Surfaces
### S1 Operator settings, balance conversion, and webhook reset
- paths: `includes/class-chip-affiliatewp-admin.php`, `includes/class-chip-affiliatewp-account.php`, `includes/class-chip-affiliatewp-webhook-reset.php`
- reached by: P3, P1 (if admin actions are reachable without capability)
- input: AffiliateWP settings POST (`affwp_settings[...]`), balance conversion/reset POST fields and nonces, admin notices, gateway settings, action URLs.
- invariants:
  - I1 Balance conversion and webhook reset handlers require the operator capability and a valid nonce before performing the action. Enforced: `chip_affiliatewp_handle_convert_balance`, `chip_affiliatewp_handle_reset_webhook`.
  - I2 Settings sanitization only accepts known CHIP fields, coerces the values, and keeps the payout-method toggle out of `affwp_settings`. Enforced: `chip_affiliatewp_sanitize_settings`.
  - I3 Admin notices and settings output escape dynamic values for their HTML context. Enforced: `chip_affiliatewp_render_queued_notices`, `chip_affiliatewp_admin_notices`, admin panel renderers.
- sinks: AffiliateWP settings option writes, CHIP account conversion request, webhook delete/register, admin HTML output, redirects.

### S2 Affiliate-area bank details
- paths: `includes/class-chip-affiliatewp-affiliate-area.php`, `includes/class-chip-affiliatewp-bank-accounts.php`
- reached by: P1 (logged-in affiliate), P4
- input: affiliate-area form POST (account holder, bank code, account number), nonce, affiliate session identity, stored bank details and account cache.
- invariants:
  - I1 The affiliate-area save handler requires a valid nonce and derives the affiliate ID from the current session, never from a request-supplied affiliate ID. Enforced: `chip_affiliatewp_handle_affiliate_bank_save`.
  - I2 Bank details are validated/sanitized and can only be written to the current affiliate's own metadata. Enforced: `chip_affiliatewp_save_bank_details`, `chip_affiliatewp_store_bank_details`, `chip_affiliatewp_affiliate_bank_form`.
  - I3 Bank account syncing caches a CHIP account ID only against a fingerprint of the affiliate's bank details, and derives the Send reference from digits only. Enforced: `chip_affiliatewp_ensure_bank_account`, `chip_affiliatewp_bank_details_fingerprint`.
- sinks: affiliate user meta, CHIP Send bank-account create/update calls, affiliate-area HTML output, account ID cache.

### S3 Payout submission, state machine, and scheduling
- paths: `includes/class-chip-affiliatewp-payouts.php`, `includes/class-chip-affiliatewp-admin.php`, `includes/class-chip-affiliatewp-failures.php`, `includes/class-chip-affiliatewp-review-notices.php`, `includes/chip-affiliatewp-lifecycle.php`
- reached by: P3 (single/batch payout), internal Action Scheduler/WP-Cron, P2 (state application), P1 (public hooks if reachable)
- input: payout/referral IDs from AffiliateWP, payout meta, payout amount/currency, affiliate bank account cache, settings, webhook/requery state, scheduled action arguments.
- invariants:
  - I1 A payout becomes `paid` only when CHIP Send reports the instruction `completed` (webhook or requery); rejected/deleted becomes failed and releases referrals. A completed instruction only marks referrals that are still `unpaid`, belong to the payout's affiliate, and are not attached to another payout. Enforced: `chip_affiliatewp_apply_instruction`, `chip_affiliatewp_check_payout_status`, `chip_affiliatewp_process_instruction_webhook`.
  - I2 Payout submission is idempotent per payout/referral reference with an ownership check before adopting a duplicate-reference instruction; a payout already submitted/processing is never resubmitted. A delivery is bound to the payout's recorded instruction id and reference, so stale attempt events are ignored. Enforced: `chip_affiliatewp_submit_payout`, `chip_affiliatewp_adopt_owned_instruction`, `chip_affiliatewp_payout_matches_delivery`, `chip_affiliatewp_referral_reference_matches`.
  - I3 Eligibility and MYR currency are re-checked before money moves, and a payout only runs for referrals that are still unpaid and belong to it. Enforced: `chip_affiliatewp_submit_payout_locked`.
  - I4 Batch/single payout actions and scheduled jobs require operator capability for UI triggers; scheduled jobs only act on payout/referral IDs from their own queued action. Enforced: `chip_affiliatewp_process_bulk_payout`, `chip_affiliatewp_run_scheduled_submission`, `chip_affiliatewp_sweep_processing_payouts`.
- sinks: CHIP Send instruction create/cancel, payout meta/status updates, referral status updates, Action Scheduler actions, failure emails, admin notices.

### S4 REST webhook listener and reconciliation
- paths: `includes/class-chip-affiliatewp-webhooks.php`, `includes/class-chip-affiliatewp-webhook-reset.php`
- reached by: P1 (public `/wp-json/chip-affiliatewp/v1/webhook/...`), P2 (signed CHIP webhook)
- input: REST route path secret, raw request body, `X-Signature`, stored per-mode public key, event payload (instruction ID, reference, status, bank data), route registration records.
- invariants:
  - I1 The bare `/webhook` path answers 404; the real endpoint is registered with a placeholder and requires the per-site 32-hex secret suffix, then verifies the RSA-SHA512 signature over the raw body before processing payload data. Enforced: `chip_affiliatewp_register_rest_route`, `chip_affiliatewp_handle_webhook_request`, `chip_affiliatewp_handle_webhook`.
  - I2 Webhook public keys are resolved per mode and verification fails closed on a missing key (503) or bad signature (401). Enforced: inline verification in `chip_affiliatewp_handle_webhook`, webhook handlers.
  - I3 A webhook reconciles only the instruction/reference matching this site's recorded payout/referral and mode; it does not create or alter another site's payout. Enforced: `chip_affiliatewp_process_instruction_webhook`, `chip_affiliatewp_apply_instruction`, `chip_affiliatewp_payout_matches_delivery`, `chip_affiliatewp_referral_reference_matches`.
  - I4 Webhook registration/reset only deletes webhooks owned by this plugin/site (recorded ID, plugin name, or callback URL) and never another webhook in the merchant account. Enforced: `chip_affiliatewp_handle_reset_webhook`, `chip_affiliatewp_reset_webhooks`, `chip_affiliatewp_find_own_webhooks`.
- sinks: REST response codes/bodies, payout meta/status updates, referral status updates, webhook record option updates, outbound webhook registration/deletion.

### S5 CHIP Send API client, account balance, and outbound requests
- paths: `includes/class-chip-affiliatewp-api.php`, `includes/class-chip-affiliatewp-account.php`, `includes/class-chip-affiliatewp-bank-accounts.php`, `includes/chip-affiliatewp-functions.php`
- reached by: P3 (settings/balance/payout actions), internal payout jobs, P2 (API response)
- input: API base URL/mode, API key/secret from settings, request method/path/body, epoch/nonce/checksum inputs, CHIP API response/status, Retry-After, account balance.
- invariants:
  - I1 Every CHIP Send request is signed with checksum v2 and sends credentials only in the configured headers; version 1 replayable signing is not accepted. Enforced: `chip_affiliatewp_request`, `chip_affiliatewp_checksum_v2`.
  - I2 TLS verification is enabled for live and staging API base URLs, and 429 responses fail fast for Retry-After seconds. Enforced: `chip_affiliatewp_request`.
  - I3 Shared helpers escape/format money and validate receipt URLs and timestamps as UTC; no secret is written to logs or stored payout/referral data. Enforced: `includes/chip-affiliatewp-functions.php`, `chip_affiliatewp_parse_utc`, `chip_affiliatewp_safe_receipt_url`.
- sinks: outbound CHIP Send requests (bank accounts, instructions, balance, conversion), account/balance transient caches, helper output.

## Global invariants
- G1 Only a signature-verified CHIP webhook or an authenticated CHIP API requery may mark a payout paid. Enforced: `chip_affiliatewp_handle_webhook`, `chip_affiliatewp_check_payout_status`.
- G2 Payout submission is idempotent per deterministic reference and never sends a second instruction for the same payout/referral after a duplicate-reference rejection unless ownership proves the existing instruction is this payout's. Enforced: `chip_affiliatewp_submit_payout`, `chip_affiliatewp_adopt_owned_instruction`.
- G3 The affiliate-area bank-details handler derives the affiliate identity from the session and requires a nonce; bank account IDs are cached only against a matching details fingerprint. Enforced: `chip_affiliatewp_handle_affiliate_bank_save`, `chip_affiliatewp_ensure_bank_account`.
