# AGENTS.md

This file provides guidance to AI coding agents (OpenCode, Claude Code,
Codex, Cursor, …) working on this repository.

## Project Overview

**CHIP for AffiliateWP** adds CHIP Send as a payout method for
[AffiliateWP](https://affiliatewp.com/) (premium plugin, not on WordPress.org).
When an operator pays a referral (single or batch), the plugin issues a CHIP Send
send instruction to the affiliate's verified bank account and tracks the transfer
to completion.

- **Pure PHP** WordPress plugin — no JS build step, no Composer runtime deps.
- Minimum PHP 7.1, minimum WordPress 7.1.
- Minimum AffiliateWP 2.36 (`CHIP_AFFILIATEWP_MIN_AFFWP`). The payment-method
  registry, single-referral payout handlers, and the payout metadata API are all
  2.36 features; an older release is detected at runtime and reported as an
  outdated dependency rather than a silently missing payout method.
- Text domain: `chip-for-affiliatewp`, declared via the `Text Domain` and
  `Domain Path` plugin headers. Translations load just in time; there is no
  `load_plugin_textdomain()` call (WordPress 4.6+ loads from the headers, and
  Plugin Check flags the manual call as discouraged).
- AffiliateWP requirement is documented in `readme.txt` (Installation), not via
  the wp.org-only `Requires Plugins` header. AffiliateWP is a premium plugin,
  so the dependency is enforced at runtime (`chip_affiliatewp_dependencies_met`)
  with an admin notice rather than by the header.

## Architecture

### Plugin bootstrap
`chip-for-affiliatewp.php` defines constants (`CHIP_AFFILIATEWP_*`), registers
the text domain, and includes the modules from `includes/`. There are no
classes — the plugin follows CHIP house style of namespaced procedural
functions, all prefixed `chip_affiliatewp_`.

### Modules (`includes/`)

| File | Responsibility |
|---|---|
| `chip-affiliatewp-functions.php` | Shared helpers (array access, safe substring, UTC timestamp parsing, currency lookup, money formatting, receipt-URL validation, WP_Error HTTP-status extraction). |
| `class-chip-affiliatewp-api.php` | CHIP Send API client. Every request is signed with checksum **version 2**: headers `epoch`, `nonce`, `checksum-version: 2` and an HMAC-SHA512 `checksum` over the seven-line signing string `v2 / method / path+query / SHA256(body) / epoch / nonce / api_key`. Version 1 (which signed only `{epoch}{api_key}` and was replayable) is not implemented — there is no fallback filter. A `429` is remembered for `Retry-After` seconds so calls fail fast instead of hammering. Base URL switches between `https://api.chip-in.asia/api` (live) and `https://staging-api.chip-in.asia/api` (test mode). |
| `class-chip-affiliatewp-account.php` | Account balance and budget allocation: reads `current_balance` / `convertible_balance_from_statement` / `settlement_convert_approvals_count`, cached in a transient (5 min success, 2 min failure), and requests a conversion via `POST /send/send_limits`. |
| `class-chip-affiliatewp-bank-accounts.php` | Affiliate bank details (Edit Affiliate screen fields + save hook) and CHIP Send bank-account sync. The bank-account ID is cached in affiliate user meta against a fingerprint of the details; the reference is derived from digits only, so `1234-567 890` and `1234567890` resolve to one account. |
| `class-chip-affiliatewp-payouts.php` | Payout state machine: submit (advisory-locked), instruction adoption on duplicate-reference rejection, state application (`completed`→paid, `rejected/deleted`→failed + referrals unpaid), scheduled requery, hourly sweep, batch fan-out (one Action Scheduler action per payout, staggered 5s). Payout state lives in payout meta (`chip_payout_data`), not the description column. |
| `class-chip-affiliatewp-webhooks.php` | Per-site random webhook URL (`/wp-json/chip-affiliatewp/v1/webhook/{32-hex-secret}`), reachability-gated auto-registration (reuse/repoint/PATCH before POST), per-mode public-key capture, inbound signature verification, mode-aware reconciliation. |
| `class-chip-affiliatewp-webhook-reset.php` | Finds and deletes the webhooks this plugin owns (recorded ID, plugin name, or this site's callback URL) for a mode, then registers again — the Webhook card's Reset button. Other webhooks in the merchant's CHIP account are never touched. |
| `class-chip-affiliatewp-affiliate-area.php` | Affiliate-facing bank details form on the affiliate area's Settings tab (`affwp_affiliate_dashboard_payments_section`), with a nonce-protected `init` save handler. The affiliate can only ever write their own details — the affiliate ID comes from the session, never the request. |
| `class-chip-affiliatewp-review-notices.php` | Payouts CHIP has parked under `reviewing` — documented as needing a human. Lists them on the settings panel and emails the merchant once per payout, since nothing at CHIP will move them and no other code path reports them. |
| `class-chip-affiliatewp-failures.php` | Registers the failure classifier and failure-email template with AffiliateWP. Classification branches on the HTTP status (5xx and 429 transient; other 4xx need the admin) with message-text fallbacks; appends an actionable hint to a failed payout's description. |
| `class-chip-affiliatewp-admin.php` | Settings panel on the **Payouts** tab (`affwp_settings_payouts_sanitize`), the method card and its enable toggle, balance card with budget conversion, webhook status card with the reset button, notices, hook registrations. |
| `chip-affiliatewp-lifecycle.php` | Activation schedules the hourly sweep; deactivation clears every action the plugin schedules (sweep, payout checks, queued submissions) via Action Scheduler with a WP-Cron fallback. |

### Money-flow invariants (do not break these)

1. **Fail-closed**: a payout only becomes `paid` when CHIP Send reports the
   instruction `completed` (webhook or requery). Everything else stays
   `processing`. `rejected`/`deleted` → payout `failed` and referrals return to
   `unpaid`.
2. **Idempotency**: every payout maps to exactly one CHIP Send instruction via a
   deterministic reference (`{prefix}-PO-{payout_id}` or `{prefix}-R-{referral_id}`).
   A retry hitting a duplicate-reference rejection adopts the existing
   instruction instead of creating a second one, but only after the ownership
   check (`chip_affiliatewp_adopt_owned_instruction()` / its single-referral
   twin) confirms it is this payout's: a reference is unique per CHIP account,
   not per site, so a duplicate can belong to another installation that shares
   the credentials. A payout requerying an instruction it already submitted
   must never resubmit.
3. **Signature before data**: inbound payloads are processed only after
   `openssl_verify` (RSA-SHA512 over the raw body, base64 `X-Signature`)
   succeeds. Missing key → 503; bad signature → 401; both fail closed.
4. **Mode isolation**: payouts remember the mode they were submitted in
   (`mode` in payout meta) and requery against that mode even if the site-wide
   mode flipped afterwards. Webhook public keys are resolved per mode too:
   test and live are separate webhook objects with separate keys.
5. **Eligibility is re-checked before the money moves**: a referral must still
   be `unpaid` *and* still belong to the payout being sent (its `payout_id` is
   empty or this payout). A revoked or reassigned referral is dropped; if none
   remain, the payout fails and the referrals are released rather than
   partially paid.
6. **MYR only**: CHIP Send pays in MYR, and the API takes a bare amount with no
   currency field. A payout is refused when the store currency is not MYR —
   otherwise a USD store would send `100.00` and CHIP would pay RM100. Each
   referral's own stored currency is checked too (AffiliateWP records one per
   referral), so a store that switched currency cannot pay an older referral
   from the previous currency as ringgit.
7. **Stored timestamps are UTC**: every timestamp is written with `gmdate()`, so
   it must be read with `chip_affiliatewp_parse_utc()`. `strtotime()` would
   interpret it in the site's local timezone and skew cooldowns by the UTC
   offset (in Malaysia, a 10-minute cooldown would never apply).
8. **Deactivation and uninstall leave nothing behind**: deactivation clears all
   three scheduled actions; uninstall removes the settings keys, the per-mode
   webhook record, the affiliate bank-account cache, and this method's entry in
   AffiliateWP's hidden-methods option.

### Webhook URL secret

The REST route path carries a per-site secret suffix
(`/webhook/{32-hex}`) generated once per install via `random_bytes(16)` —
same pattern as chip-for-givewp's callback passphrase. Requests to the bare
`/webhook` path are answered 404 so scanners cannot discover the endpoint.
The real endpoint still verifies the CHIP RSA signature on every delivery.

## Development

### Test harness

```bash
php -f tests/test-harness.php
```

Standalone stub harness (no WordPress needed): 1230 checks covering checksum
signing, amount formatting, webhook signature verification (valid, tampered,
missing), webhook reset ownership, payout state transitions,
idempotency/replay, failed-payout healing, eligibility re-checks, currency
refusal, UTC timestamp parsing across timezones, failure classification by HTTP
status, batch fan-out scheduling, deactivation cleanup, and mode flips. Keep it
green on every change; add a check for any bug fixed.

The harness stubs the minimal WP/AffiliateWP surface — when adding a call to a
new WP function inside plugin modules, stub it in `tests/test-harness.php`.

A floor asserts the number of checks that ran. The harness counts passes rather
than checking a total, so a block that stops executing reports a LOWER count with
no failure - a test added here once sat after the summary and never ran. Raise
`$chip_min_checks` whenever checks are added.

Assert on the **reason** for a failure, not just `is_wp_error()`. An unmocked
HTTP call is also a `WP_Error`, so a bare `is_wp_error()` check passes even
while the plugin is attempting a send. Verify a new guard actually bites by
removing it and confirming the test fails.

### Translations

```bash
/usr/local/lib/hermes-agent/venv/bin/python3 scripts/build-translations.py
```

Regenerates the `.pot`, the ms_MY `.po` and the compiled `.mo`. Sources are
discovered with a glob over `includes/*.php`, so a new module is picked up
automatically — a hand-maintained list silently drops its strings.

### Distribution build

```bash
bash scripts/build-dist.sh    # -> dist/chip-for-affiliatewp.zip
```

The name carries no version so `releases/latest/download/chip-for-affiliatewp.zip`
always resolves to the newest one. The script copies an explicit list — the plugin PHP,
`uninstall.php`, `readme.txt`, `changelog.txt`, `LICENSE`, and `includes/`, `languages/`,
`assets/` — and nothing else: no tests, `README.md`, `scripts/`, `.github/`, `composer.json`
or `phpcs.xml`. Update that list when a runtime file or directory is added; there is no
`.distignore`.

### Version

Defined in three places — bump together:
- `chip-for-affiliatewp.php` — header `Version:` + `CHIP_AFFILIATEWP_VERSION`
- `readme.txt` — `Stable tag`
- New changelog entry in `changelog.txt` (the `readme.txt` changelog keeps only the current release)

## WordPress.org compliance notes

- **`readme.txt` carries only the current release.** WordPress.org renders the
  changelog from `readme.txt`, so it must hold exactly one version entry;
  `changelog.txt` keeps the full history.
- readme.txt follows the full WordPress readme format (headers, description,
  installation, FAQ, changelog, upgrade notice); `Requires at least` and
  `Tested up to` both track the current WordPress major release.
- Author: CHIP IN SDN BHD (https://chip-in.asia); contributors list the
  wordpress.org username.
- i18n: all user-facing strings use `__('…', 'chip-for-affiliatewp')`; the text
  domain is declared in the plugin headers (`Text Domain`, `Domain Path`), so
  WordPress loads translations just in time. There is deliberately no
  `load_plugin_textdomain()` call — Plugin Check flags it as discouraged.
- Coding standards: `vendor/bin/phpcs --standard=phpcs.xml .` must report zero
  errors and zero warnings. `phpcs.xml` pins `minimum_supported_wp_version` to
  the same version as the plugin header.
- Plugin Check (the wp.org review tool) reports zero errors against the built
  dist zip. Its remaining warnings are benign: `trademarked_term "wp"` comes
  from the product name AffiliateWP, and the unprefixed-variable warnings point
  at `uninstall.php`, where the plugin's own `chip_*` locals are read as
  globals because the file defines no functions.
- Internal infrastructure hostnames, credentials, and test data must never be
  committed. `staging-api.chip-in.asia` in the API client is a public product
  endpoint (test-mode base URL), not an internal leak.