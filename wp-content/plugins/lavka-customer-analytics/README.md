# Lavka Customer Analytics

Version 0.21.0. Initial production launch 2026-10-11: plugin active, collection enabled,
debug disabled after acceptance. Analytics notice published independently of the
full store privacy draft. Guest consent/refusal, mobile UI, product/cart/checkout
network checks and aggregate Google Realtime receipt verified; no real order/payment
was submitted. Late/offline payment delivery and wholesale browser acceptance remain
outside this verified launch. Exact evidence/limits are in the canonical document.

Owns consent-gated storefront GA4 events, checkout attribution snapshots and anonymous
Woo order analysis. Does not modify prices, stock, allocation, checkout validation,
payments, Folio documents or advertising accounts. Uses HPOS-compatible Woo CRUD.

Canonical operator procedure and release gates:
[Customer analytics](../../../docs/CUSTOMER_ANALYTICS.md).

## Standalone signup diagnostics (0.21.0)

The `psu_registration_outcome` server hook accepts fixed outcomes from Paint Shop UX.
The existing local administrator view shows daily and weekly totals. No client
event, new storage schema or GA4 request is involved. See the [definitions and limits](../../../docs/CUSTOMER_ANALYTICS.md#signup-guard).
Run `php tests/registration-health.php` with synthetic fixtures.

## Checkout form coverage (0.20.0)

For current opt-ins the existing Woo form carries two booleans about tag loading.
The server records one of four aggregate outcomes even when validation fails.
No new HTTP requests, form blocking, automatic script retry or database migration.
See [coverage semantics](../../../docs/CUSTOMER_ANALYTICS.md).
Test with `php tests/checkout-outcomes.php`, `php tests/checkout-health-view.php`
and `node tests/consent.cjs` using local fixtures.

## Background diagnostics (0.19.0)

The closed set of daily counters distinguishes Media Cloud, sync, manager and
support activity. A separate table counts malformed legacy Woo options reads.
The Media Cloud timer guard loads only with its own admin script. It pauses on
a lost session or an explicit rejection of that pulse and resumes on re-login.
Run `php tests/ajax-rejections.php`, `php tests/options-errors.php` and
`node tests/background-poll.cjs`. See [interpretation](../../../docs/CUSTOMER_ANALYTICS.md#supervisor-integrity).

## Page checks, AJAX rejections and observed zeros (0.18.0)

The early inline page check pairs a late footer marker with startup of the
supervisor and availability of jQuery. With updated consent, the first queue
read includes the signed page kind and three flags. A missing startup can
report once at window load using a counter-only request. No script can report
a page cut before its own bootstrap. The separate server observer classifies
final WordPress AJAX 400/403 responses using a closed set of groups and causes.
The delivery report distinguishes absent observations from measured zeros.
A rejected recalculation, including invalid JSON on HTTP 200, cannot also
contribute a successful timing. Cancellations are excluded.

See [interpretation and limits](../../../docs/CUSTOMER_ANALYTICS.md#supervisor-integrity)
and [release checks](../../../docs/OPERATIONS_RUNBOOK.md#lca-018).
Run `php tests/page-check.php`, `php tests/ajax-rejections.php`,
`php tests/checkout-health-view.php`, `php tests/checkout-report.php`,
`node tests/page-check.cjs` and `node tests/review-outcomes.cjs`.

## Checkout health and retry receipts (0.17.0)

The storefront prints its configuration and a deferred script at
`wp_body_open`. WP's footer queue remains the fallback. Consent controls
still wait for the DOM. Loading this local file does not grant consent.

The classic checkout observer records one attempt and one outcome per
observed request. Validation failures also increment a subset counter.
The existing daily upsert stores totals only. See the [operator definitions](../../../docs/CUSTOMER_ANALYTICS.md#supervisor-checkout).

For detailed analytics consent, a queue read with a valid observation and
random batch key claims one receipt and updates daily counts in the same
InnoDB transaction. It runs only in the collector, outside checkout.
The receipt holds a SHA-256 digest of a random batch key and an expiry only.
It contains no account, order, topic, URL, device, Woo session or Google IDs.
Expiry is three minutes. The daily WordPress cleanup removes expired rows.
The unique key suppresses replays until cleanup. The browser retries once,
withdrawing cancels the pending retry and a write failure can retry just
the counters without consuming newly queued events. Older clients without a
batch and installations awaiting [schema verification](../../../docs/OPERATIONS_RUNBOOK.md#lca-017)
retain one-shot collection.

Run `php tests/checkout-outcomes.php`, `php tests/checkout-health-view.php`,
`php tests/observation-retry.php`, `node tests/early-loader.cjs` and
`node tests/observation-retry.cjs`. For an installed local WooCommerce also run
`WP_ROOT=/path/to/local/wp php tests/checkout-outcomes-woo.php`. The latter
uses the local Woo class with in-memory dependencies and never loads wp-config.

## Cash on delivery server outcomes (0.16.0)

The `pc_folio_cod_outcome` server hook accepts a single fixed label. The five
local metrics are `cod_accepted`, `cod_success`, `cod_incomplete`, `cod_replay`
and `cod_busy`. The COD handler reports incomplete requests at WordPress
shutdown priority 1, before the existing aggregate flush at 10. A successful
response includes a redirect. It gives no evidence that the shopper saw the
page or paid. Counters can overlap and do not identify orders or people.

The store analytics switch and existing `lca_health` schema must be active.
These operational totals cover all groups independently of the visitor's
analytics choice. No form fields, identifiers, per-request rows, consent
changes, browser tracking or Google export. The normal 35-day retention
and `manage_options` visibility apply. No migration or backfill is needed.
Run `php tests/cod-health.php`, `php tests/event-delivery.php` and
`php tests/coverage.php` offline. See [COD interpretation and verification](../../../docs/CUSTOMER_ANALYTICS.md#cod-health).

## Consented hand-off and search observations (0.15.0)

On a resumed Woo checkout, reset the attribution fields on that order before
applying the current decision. A guest order attached without a login can
recover its event only in the originating Woo session with a valid order and
association proof. Old guest references without proof expire within 30 minutes.
The browser validates the payment event separately and can recheck on an
otherwise empty receipt page. Closing the tab can still prevent delivery.

The existing queue read carries a signed, fixed form or search outcome only
with updated permission. For retry handling since 0.17.0 see above. The admin
summary separates permissions, form observations, Google script readiness,
purchase preparation and acceptance. Search misses use the store dictionary
when available. Never put customer queries, IDs or payment references in
these counters. See [coverage and limitations](../../../docs/CUSTOMER_ANALYTICS.md#coverage-search).
Run `php tests/coverage.php`, `php tests/order-events-guest.php`,
`node tests/consent.cjs` and `node tests/order-events.cjs` in this directory.

## Inline analytics preferences (0.13.0)

The consent panel and its settings button scroll with the page on every
eligible storefront view. They share a slot at the end of the product summary,
below the purchase controls, SKU and any cooperation link. In categories and
search results the slot follows the list and pagination. Other views use the
end of the main content unless a dedicated slot exists under the home banner,
makers contact options, cart or checkout form. The controls stay outside Woo
forms and cart fragments. A search or a change in consent leaves the purchase
controls in place. Consent rules, permissions and event names are unchanged.

Run `node tests/consent.cjs`, `node tests/makers.cjs` and
`node tests/mobile-checkout.cjs` in isolated Chrome. See the
[placement and verification guide](../../../docs/CUSTOMER_ANALYTICS.md#inline-consent).

## Maker and cooperation offers (0.12.0)

Show consent and preferences inline below the shop banner or landing page hero
actions. Require updated analytics consent for
[maker and placement events](../../../docs/CUSTOMER_ANALYTICS.md#maker-events).
Only the fixed offer and location keys determine event names. Count a link
when at least half is visible. Guest messages stay in PCOE. Skip guest form
controls and omit this plugin’s frontend on guest POST responses.
Send GA4 events through the existing sanitized storefront path and batch just the
keys to PCOE with a dedicated nonce and same-origin keepalive. Discard pending
events on withdrawal. No new browser storage, account tracking or ad permissions.
Test in offline Chrome with `node tests/makers.cjs` and run `php tests/model.php`.

## Checkout retries and order outcomes (0.10.0)

The server maps Woo validation codes to a fixed vocabulary shared by the two
reports. Checkout sends only these codes. The browser never parses the text of
notices or the contents of checkout fields. A failed recalculation and a failed
submission have different outcomes. A superseded request is ignored.

With granted_v2, lca_problems holds a start time, shopper segment and bounded
cause codes in tab storage. The next checkout in the same segment can resume
the chain until 30 minutes from the first problem. Success or withdrawal clears
it. Basic consent keeps the previous document-only scope. The additional
checkout_diag_v2, checkout_interrupted, checkout_retry, checkout_review_fixed
and checkout_recovered events require updated consent. Every accepted checkout still follows Woo's
normal redirect without waiting for analytics.

Only periods with a checkout_interrupted event trigger an additional closed GA4
user funnel in the admin report. The first step counts affected users. The second
requires checkout_recovered within 1800 seconds. Use GA's first-step abandonment
metric for missing acceptances. Missing or limited data stays unavailable.

With separate support log permission the existing lca_issues table groups
checkout issues by actor and tab reference. Only Woo can mark order creation.
The new retry marker requires allow2. The report distinguishes waiting from
no matching order after 30 minutes. A missing match cannot prove abandonment.
There is no new database schema or Google dimension. See the
[report guide](../../../docs/CUSTOMER_ANALYTICS.md#checkout-retries).

## Checkout and payment evidence (0.9.0)

`order-events.php` captures the saved lines before Folio splits the order.
The classic checkout success response carries a consented purchase for the
current buyer. The browser queues the event before leaving for the account or
bank. The original WooCommerce redirect runs immediately even if the tag fails.
The private account remains outside storefront tracking.

The WooCommerce report separately counts original web orders and verified
WayForPay approvals by order creation date, including approvals after the
browser closes. Card totals include shipping where charged and precede refunds.
See [order and payment evidence](../../../docs/CUSTOMER_ANALYTICS.md#order-events)
for payment scope, report filters and release checks.

## Compact consent and order coverage (0.8.0)

The first prompt has two equal choices. Customize reveals details and the
separate support checkbox. Closing the prompt leaves the current choice intact.
A blocked cookie cannot start analytics. The wholesale guide section is supplied
by `pc_wholesale_help_after_sections` with a role-gated link from the panel.

The existing summary uses all original classic checkout orders. The sum of
segment counts includes the unknown segment and gives the number with a consent
snapshot. Compare that with known devices. No new tracking, database fields
or Google configuration are required. See the [coverage guide](../../../docs/CUSTOMER_ANALYTICS.md#consent-coverage).
Run PHP tests `model.php` and `checkout-report.php`, then `tests/consent.cjs`,
`tests/browser.cjs`, `tests/issues.cjs` and `scripts/test-wholesale-cart.cjs`
from the repository with Chrome and Playwright.

## Script fault categories and search waits (0.7.0)

`assets/script-faults.js` runs inline before jQuery for eligible storefront pages.
The updated analytics grant enables classification of up to three distinct
script and error pairs. Only fixed codes leave the browser. The device report
uses the existing Rank Math connection and also separates a busy search from
a click with no observed response. No support record or raw stack is sent.
See [diagnostics](../../../docs/CUSTOMER_ANALYTICS.md) and run
`tests/shop-diagnostics.cjs` plus `tests/checkout-report.php`.

## Cart and device report (0.5.1)

Cart and checkout consent controls use normal document flow outside forms and
replaceable totals. Catalog behavior stays unchanged. Test with
`node scripts/test-wholesale-cart.cjs` from the repository root. See
[cart QA](../../../docs/CART_LAYOUT_QA.md) for the offline fixtures.

The device report reads fixed cart signals using its existing GA4 event query
and a new cache namespace. A page may both encounter an error and recover.
Only event names, never the contents of the support event, are used for these
counts. A separate WooCommerce breakdown counts failed and cancelled checkout
roots by known device and consented segment. No additional schema is required.

## Warehouse events (0.6.0)

The wholesale cart sends local support signals with the updated optional
checkbox only. Warehouse and mode changes use the server response to
`pc_set_alloc_pref`. The cart guard reports a marked removal after Woo
confirms zero. A warning episode records one representative SKU regardless of
cart size. Clearing the warning requires a nonempty cart with checkout available.
The administrative summary uses distinct accounts per outcome within the same
flow. No new schema, GA4 event, location identifier or payment signal is needed.
See [event rules](../../../docs/CUSTOMER_ANALYTICS.md) and run the offline
wholesale cart and support tests before releasing the three components together.

## Store-only support journal

Version 0.5.0 adds WooCommerce → Customer issues for administrators. First non-AJAX
admin access with enabled analytics provisions the per-site lca_issues table.
The optional checkbox requires granted_v2 and lca_support=allow2. Existing
allow1 consent still covers the original support codes only. The usual
analytics permission alone never starts the journal. Withdrawal stops collection.
Client reports are hints. Only Woo's checkout_order_created hook can add an order
marker. The order must belong to the current shopper and be an original checkout
order. Confirmation here does not measure payment.

The local issue action uses a nonce, a Woo session and bounded numeric fields.
Up to 40 rows per account or guest session per 30 minutes are allowed for incident
requests. The UI can send a separate nonblocking request on an exception or recovery.
Routine quantity edits without corrections need no support request. A random same-tab
reference is combined with the server-side actor using an HMAC. The browser does
not supply customer or order IDs. The admin view associates events with orders
within the same flow, with a 15-second delivery allowance. Display expires at 14 days.
The existing daily wp_scheduled_delete hook removes expired rows. Keep cleanup in
mind on rollback. See the [runbook](../../../docs/CUSTOMER_ANALYTICS.md).

Checkout causes are deduplicated separately for GA4 and the support journal.
Only a new occurrence after support opt-in is eligible. A repeated cause is
logged once per page and active support reference. If tab storage is unavailable
but both consent cookies are set, the current page can still correlate the
problem and the order in memory until success, withdrawal, expiry or navigation.
The collector returns 500 on a failed insert. Once admin_init verifies the
nullable event_key and its unique index, the browser may retry once in this
document with the same delivery_id after a transport error, an unreadable
response or HTTP 408/500/502/503/504. The verified row is acknowledged on a
duplicate, including after the rate limit. Permission, scope and flow must
still match. Legacy clients use single writes. Checkout never waits. A successful order without an eligible incident normally
has no journal entry. Check Woo consent coverage separately.

Offline tests use `php wp-content/plugins/lavka-customer-analytics/tests/issues.php`
with PDO SQLite and `node wp-content/plugins/lavka-customer-analytics/tests/issues.cjs`
with Playwright and WP_JQUERY. No production data is used.

## Configuration and lifecycle

`lca_settings` option: `enabled` (strict true/1, default false), `measurement_id`
(valid GA4 stream ID, default empty), `debug` (default false), `notice_page_id`
(environment-specific published analytics notice; otherwise existing privacy URL).
No API secret needed
for browser events. The optional local journal has a versioned admin migration and uses the existing WordPress daily cleanup hook. Activation with analytics disabled remains inert.
Deploy manifest policy `manual`: uploading files does not activate or enable collection.

With explicit enablement, a runtime option filter disables **only Rank Math's GA
snippet**. The production launch also persists its install flag OFF for safe rollback.
This plugin loads the Google tag
only with `lca_consent=granted` or `granted_v2`. No consent means no Google request from this module.
Other advertising plugins/tags are outside this control and must be audited before release.

Consent UI: English msgids, UK/RU catalogs. Refusal does not block shopping.
Choice expires after 180 days. Preferences can change it; withdrawal stops events,
clears source/seen session storage and the module's first-party GA cookies.
The six-month cookie contains only the choice, not an identity. GA4 identifiers remain
pseudonymous, not proof of full anonymization. Owner review of the privacy policy and
Google stream enhanced measurement is a mandatory production gate. An independently
published analytics-specific notice can explain this collection while the full store
policy remains a draft; it must not claim unverified financial/log/backup retention.
Version 0.2 sets GA cookies to 180 days with `cookie_update=false`, checks consent
cookie before each own event, and excludes PUMB/NovaPay payment returns as attribution
sources. GA4 data retention and cookie expiry are distinct settings.
Scoped launch: `scripts/launch-customer-analytics.php`, preview by default; public notice
content is supplied privately outside Git. With explicit production approval the
operator snapshots finite prior settings, publishes only the analytics notice,
persists Rank Math `install_code=false`, activates the plugin and enables its stream.
That persisted flag prevents deactivation from reviving uncontrolled tracking.
Full WordPress privacy page, orders, payments and financial retention remain unchanged.

## Event contract

- Standard: `page_view`, `view_item_list`, `select_item`, `view_item`, `add_to_cart`,
  `remove_from_cart`, `view_cart`, `begin_checkout`, `add_shipping_info`,
  `add_payment_info`, `purchase`, `view_search_results`.
- Custom: `catalog_filter`, `checkout_submit`, `checkout_error`, `payment_confirmed`.
- Event scope: `customer_segment` retail/wholesale, currency, item SKU/Woo fallback,
  public name, quantity and current ex-tax price. Receipt prices use saved line totals.
- `purchase` records a placed order. It can be sent on checkout success,
  on an authorized receipt or by same-session recovery.
- `payment_confirmed` requires the original order to pass
  `pc_folio_order_has_verified_wayforpay_payment()`. Order status, bank return,
  a general payment hook and a paid date alone are insufficient.
- No customer names, contact details, raw user IDs, full addresses, full referrer URLs,
  URL queries, order keys, raw search queries or error messages exported. Search sends
  `catalog_query_redacted`, result count and empty-result flag. Filters send only the
  finite set of filter names, not arbitrary input values.
- Standard catalog loop includes hidden public product data. Quick-order adapter reads
  only displayed public SKU/name, no locale-dependent price parsing.
- GA page location strips queries; receipt uses `/analytics/order-receipt/` and neutral
  title. Account, balances, customer documents, admin and payment pages excluded.
- Staff with management/product/pricing/workshop capabilities excluded.
- Exact purchase transaction ID `woo-<root id>` enables GA4 purchase deduplication.
  Browser session/in-memory markers prevent common repeated receipt/consent emissions.

Successful Woo add/remove/quantity hooks enqueue events in the current Woo session,
not button-click listeners. Supported custom requests: cart guard, quick bulk order,
PCOE file import/draft-to-cart, customer document repeat, customer draft apply/waitlist.
Manager operations and CLI are excluded. Failed validation has no successful add event.
Storefront AJAX/next public page flushes this queue through same-session, nonce-protected
`lca_events`; no public order-data endpoint. Queue TTL 30 minutes, cap 100 events.
Since 0.14.1, the Woo line increase directly inside add_to_cart belongs to the
successful add hook. Standalone increments and decrements keep their own events.
A transient failure permits one same-token queue read in this document. The
session may replay the last nonempty batch for 90 seconds to its original owner.
Order entries store references only and recheck consent, status and ownership.
Expired or overwritten batches leave the live queues intact for the next normal
request. The server discards a cached batch on acknowledgement, replacement,
withdrawal, owner change or expiry at the next read. Cart events and order
references keep the original 30-minute eligibility limit. A receipt token in
tab storage or document memory is returned on a later read within 30 minutes.
No extra success request or automatic retry to Google. A tab closing, storage
restrictions, blockers, parallel requests and late approvals still limit coverage.

The administrator sees WordPress-day counters from lca_health. They cover all
shoppers, with one atomic increment per populated request at shutdown. Only day,
a fixed metric and count are stored. No identifiers. wp_scheduled_delete keeps
35 local days. The admin migration also verifies the journal upgrade. See
[delivery interpretation and rollback](../../../docs/CUSTOMER_ANALYTICS.md#supervisor-check).
Run tests/event-delivery.php, tests/cart-events.php, tests/event-delivery.cjs and
tests/issue-delivery.cjs offline. The browser fixtures intercept external traffic.
An overlapping cart mutation now schedules one more queue read after the current
one finishes. Synchronous Woo signals share a single read. No cart mutation is
retried. Run `tests/browser.cjs` with `WP_JQUERY` pointing to WordPress jQuery.

## Category filters and consented diagnostics (0.4.0)

In 0.4.1 the storefront also listens for Paint Shop UX 1.9.6's
`psu_review_blocked`. The report counts `ux_blocked_checkout` once per checkout
page under the existing diagnostics grant. The signal has no pointer or form
payload. See [the report guide](../../../docs/CUSTOMER_ANALYTICS.md).

The WooCommerce report filters both GA4 API calls by the registered event segment
and splits only the order snapshots that have consent. The cache key includes
the segment. Partial responses are not treated as complete counts. The first
table keeps the full denominator. New original orders under granted_v2 can
carry local _lca_kind and _lca_group codes. Group labels resolve in the admin
report. These fields are never exported to GA4 or inferred from current profiles.

Legacy grants retain the previous scope. Choosing Allow on the revised prompt
enables bounded ux_ events via the existing tag. Updated help and the notice
page describe these measurements. Clocks use same-tab sessionStorage for steps
within 30 minutes. Errors, quiet clicks and rapid repeats are coarse signals,
not precise failure counts. Only successful cart and review recalculations are
timed, capped at three each per document. No remote replay or raw inputs.
For event definitions and acceptance see the operator guide linked above.
The cart payload is reused from view_cart or begin_checkout.

## Shopping by device (0.3.2)

The existing WooCommerce page `lca-checkout-funnel` compares computers, phones and
tablets. The catalog and cart table uses nine existing event names in the same GA4
eventCount request. Event counts include repeated actions and batched lists.
The operational total counts original checkout orders across all statuses in the
same loop as before. Attribution and card breakdowns require a consent snapshot
and a known device. No extra collection, advertising tag or storefront request.
Use the separate low-priority HTTPS summary in the operator guide for response
codes. It runs outside WordPress and has no access to the order database.

Version 0.4.2 groups those same original checkout orders by current WooCommerce
status and creation period. Pending payment, on hold, failed, cancelled and other
are mutually exclusive. This store-wide summary ignores the category filter.
It reads no attribution fields for opted-out orders and sends nothing to GA4.
Status can change after the reporting period. A cancellation alone gives no
reason for stopping checkout. Older snapshots show a dash for missing counts.

The admin submenu under WooCommerce requires `manage_options`. The two seven-day
periods end on the selected completed day. The closed funnel counts users who
completed steps in sequence. Independent checkout events count occurrences.
The Woo card percentage uses eligible WayForPay orders as its denominator.

Since 0.14.0, opening the report reads current WooCommerce totals via paginated
CRUD and cached GA4 aggregates only. Missing weeks load sequentially through
`wp_ajax_lca_checkout_ga` with the same capability and a nonce bound to the
segment and end date. Each request fetches at most one week through Rank Math,
with a nonblocking database lock per site, segment and week. A manual button
remains available if JavaScript is disabled or a request fails. An error leaves
the WooCommerce tables intact. Unavailable GA4 measurements display a dash.
Successful weeks are cached for 15 minutes by property, stream, segment and both
dates. An incomplete week is retained for one minute so the other week can load.
If a warning persists, check the selected property and stream, then reload after
a minute. No new storefront requests or customer records are involved.

Check locally with `php tests/checkout-report.php`,
`php tests/checkout-report-async.php` and `node tests/checkout-report-async.cjs`
from this plugin directory. The last test uses Playwright and Chrome offline.

`checkout_diag_ready` measures coverage. A finite `checkout_issue_*` event is sent
once per cause until success or reset. With updated consent the retry window
can span a reload in the same tab. A successful Woo response generates one
checkout_resumed_* per recorded cause. The terms checkbox signal is a correction.
The checkout_accepted event records acceptance. The checkout_card_continue
event records a successful WayForPay checkout response
with a redirect. No URL, field value, server error message, customer identifier or bank
form is sent by these signals. Existing `checkout_error` and `checkout_submit` remain
available for comparison. Case categories use event names and need no GA custom
dimension registration. See the operator guide linked above for eligibility and gaps.

In 0.3.1 classic checkout counts attempts on Woo's checkout_place_order hook or
the synchronous psu_terms_blocked signal. A native submit can precede both in
the same click. Listening on that event too caused duplicate counts in Chrome.
Test the full sequence with a button click in tests/checkout-diagnostics.cjs.

## Storage and limits

- `_lca_segment`, `_lca_consent`, `_lca_source`, `_lca_medium`, `_lca_campaign`,
  `_lca_device`: consented checkout snapshot. Campaign tokens limited and phone/email-like
  values rejected; campaign naming must never include personal data.
- `_lca_payment_confirmed_at` is retired. Existing values are preserved and
  ignored for payment confirmation.
- Split children inherit attribution at their normal Woo save, but **never** payment
  evidence. Receipt uses child totals OR unsplit order totals, not both. Foreign customer,
  currency, child relation, failed/invalid split or unauthorized key blocks receipt events.
- Woo session key `lca_checkout_pending` holds up to three order references for
  recovery for 30 minutes. The existing nonce-protected event queue rechecks
  consent and ownership. An open receipt can retry pending card evidence three
  times. Browser delivery can still miss late approvals. Use Woo for totals.
  Server-side Measurement Protocol, offline payments, refunds and historical
  GA4 backfill are outside the scope of this version.
- GA4 maximum 200 items is exposed by `items_truncated`; full aggregate value retained.
  Large wholesale baskets cannot be treated as complete item-level GA4 accounting.
- No destructive uninstall. Disabling/deactivating stops hooks/collection but retains
  audit metadata in orders. Restore previous tracking deliberately; deactivation makes
  Rank Math's persisted snippet setting effective again; production launch leaves
  that setting OFF. Never restore it automatically on rollback.

## Verification

```bash
python3 -B scripts/tests/test_storefront_http_summary.py
php wp-content/plugins/lavka-customer-analytics/tests/checkout-report.php
php wp-content/plugins/lavka-customer-analytics/tests/model.php
php wp-content/plugins/lavka-customer-analytics/tests/order-events.php
node wp-content/plugins/lavka-customer-analytics/tests/order-events.cjs
php wp-content/plugins/lavka-customer-analytics/tests/sales-report.php
node wp-content/plugins/lavka-customer-analytics/tests/browser.cjs
node wp-content/plugins/lavka-customer-analytics/tests/checkout-diagnostics.cjs
node wp-content/plugins/lavka-customer-analytics/tests/mobile-checkout.cjs
node wp-content/plugins/lavka-customer-analytics/tests/shop-diagnostics.cjs
wp eval-file wp-content/plugins/lavka-customer-analytics/tests/runtime.php
```

The order browser test uses Playwright and the installed WooCommerce classic
checkout script. Set `WP_WOO_CHECKOUT` to its path for a separate installation.
Browser tests use synthetic pages and intercept Google requests. `PLAYWRIGHT_MODULE`
can point to the installed supported runtime. Runtime test refuses non-local environments
and uses only ephemeral filters and an unsaved WC_Order. No real emails, orders,
payments, customer mutations or Folio writes in tests.

Local verification 2026-10-10: 32 model assertions, 12 report fixtures, 15 WordPress/Woo
runtime assertions and 22 synthetic desktop/mobile assertions; PHP/JS syntax and
documentation structure/impact checks passed. The generic skill-frontmatter validator
could not run because PyYAML is absent in the available Python runtimes; SKILL.md
frontmatter itself was not changed. Those results preceded the live launch.
Read-only release preflight: `scripts/audit-analytics-release.php` (from repository
root). Latest gate status and the required independent Search Console ownership
proof before replacing Rank Math's snippet are in the canonical operator document.
0.2 regression 11.10: 34 model, 12 report, 26 synthetic desktop/mobile assertions
passed, together with 15 local Woo runtime assertions. Live acceptance followed:
Google Realtime contains `view_item_list`, `view_item`, `select_item`,
`view_search_results`, `add_to_cart`, `view_cart`, `begin_checkout`.
This is an aggregate inventory, not a count of this tester's actions or all customers.
