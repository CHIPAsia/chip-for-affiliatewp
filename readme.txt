=== CHIP for AffiliateWP ===
Contributors: wanzulnet
Tags: affiliatewp, affiliates, payouts, chip send, malaysia
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 7.1
Stable tag: 1.2.5
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Pay affiliate commissions with CHIP Send — money goes straight to each affiliate's Malaysian bank account.

== Description ==

CHIP for AffiliateWP adds CHIP Send as a payout method for [AffiliateWP](https://affiliatewp.com/). When you pay a referral — a single referral from the Referrals screen, or a full payout batch — the plugin sends the money through CHIP Send to the affiliate's verified bank account.

How settlement works:

* Payouts move through statuses just like the money moves: a payout is created as *Processing*, stays *Processing* while CHIP Send handles the transfer, and flips to *Paid* only when CHIP confirms the instruction completed. Rejected transfers fail safely and their referrals are released back to unpaid so you can retry.
* The plugin registers and verifies its own CHIP Send webhook automatically — delivery signatures are checked with RSA before anything is acted on. If a webhook delivery is ever missed, an hourly requery keeps payout status in step with CHIP.
* Every payout carries a unique reference, so a retry can never send the same money twice.

Requires a CHIP Send account with API credentials. Contact your CHIP account manager to get set up.

= Affiliate bank details =

Set each affiliate's **Bank Code** and **Bank Account Number** on the Edit Affiliate screen. Affiliates without bank details are skipped safely — nothing is sent and nothing is marked paid.

= Supported banks =

All Malaysian banks and e-wallets supported by CHIP Send FPX payouts, including Maybank, CIMB, Public Bank, RHB, Hong Leong, Bank Islam, Touch 'n Go eWallet, GX Bank, and more.

== Installation ==

1. Install [AffiliateWP](https://affiliatewp.com/) and activate it (**2.36 or newer required**). This plugin uses AffiliateWP's payment-method registry, single-referral payout handlers, and payout metadata API, all of which arrived in 2.36. On an older release the payout method will not appear in the Payouts tab.
2. Upload the plugin zip via **Plugins → Add New → Upload Plugin** and activate.
3. Go to **AffiliateWP → Settings → Payouts → CHIP Send**:
   * Tick **CHIP Send** to enable the payout method.
   * Tick **CHIP Send Test Mode** and fill in the Test API Key and Test Secret Key while evaluating; switch to the Live keys when going live.
4. Ensure each affiliate has bank details set before paying them.
5. Pay unpaid referrals as usual (a single *Pay* action on the Referrals screen, or a payout batch). The webhook registers itself automatically once credentials are saved.

== Frequently Asked Questions ==

= How do payouts get confirmed? =

Both a CHIP Send webhook (verified with RSA signatures) and a scheduled requery watch every in-flight payout. Whichever sees the final state first records it; the other becomes a harmless no-op. Money is only marked paid when CHIP reports the transfer completed.

= Is it safe to retry a failed payout? =

Yes. Each payout has a single unique reference at CHIP Send. If an instruction already exists for it, the plugin adopts the existing instruction instead of creating a second one, so retries cannot double-pay.

= What happens if the site is unreachable when the webhook registers? =

Nothing is registered — a webhook that cannot reach the site would only gather delivery failures. Setup is retried later automatically, and payouts still settle through hourly requery in the meantime.

= Where do I find the API keys? =

In the CHIP portal under Control → Settings → Applications. The secret key is used only for signing requests on your server; it is never sent to CHIP.

== Changelog ==

= 1.2.5 =
* Security: webhook instruction deliveries are now bound to the payout's recorded instruction id and reference, so a redelivered or replayed event for a superseded attempt cannot fail or settle the current live payout.
* Security: PO and R webhook references no longer trust the 2-character reference prefix alone; ownership requires the payout's recorded reference/instruction id (or the single-referral pending reference), closing cross-site reference collisions.
* Security: a completed instruction only marks referrals that are still unpaid, belong to the payout's affiliate, and are not attached to another payout; skipped referral IDs are logged for reconciliation.
* Security: the webhook route uses a secret placeholder and reads the secret from the URL path only, so the per-site secret is not exposed in the WordPress REST index and a body/query secret cannot override it.
* Security: an unsigned Event-Type header can no longer divert a signed instruction delivery into the ignored branch.
* Fixed: single-referral submissions store their pending reference before sending and clear it once the payout owns the referral or the reference is burnt (including lost-response webhook recovery); retry-suffixed references (prefix-PO-id-n, prefix-R-id-n) resolve.
* Fixed: added RYT Bank (SCCHMYKL) to the supported bank list.

== Upgrade Notice ==

= 1.2.5 =
Hardens webhook ownership and payout state application against stale or cross-site deliveries, hides the webhook path secret from the REST index, and adds RYT Bank to the supported bank list. No settings, keys or payment-method configuration need re-entering.
