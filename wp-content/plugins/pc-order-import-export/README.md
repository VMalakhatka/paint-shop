# Wholesale Price List

<a id="maker-inquiries"></a>

## Maker requests in Conversations

The [makers page](../../../docs/MAKERS_LANDING.md) uses `Conversations::maker_url()`.
Enable customer registration in My Account and the existing PCOE chat. The form
requires an eligible signed-in customer, the chat nonce and a maker nonce bound
to the request UUID. The original conversation transaction sets `_pcoe_maker_lead`
only on creation. A retry with the same request ID reuses the thread. Ordinary
conversations, previous subjects and contacts outside the form are excluded.
The transient `pcoe_maker_return_{ID}` lasts up to one day only for a separate
login after registration. No new table, scheduled job, sales role or coupon is needed.

The primary maker buttons open the native Woo registration first. The login switch works
without JavaScript. Only a verified maker form on successful Woo registration fires
`pcoe_maker_registered`. The shared signup, password and role policies stay intact.

The alternate guest form requires the PSU opt-in filter, a published makers page,
the standard landing block and a signed-out visitor. `MakerGuest` checks origin,
nonce, consent and one contact. Its hidden, private `pcoe_maker_guest` records
store protected contact, message and consent fields in the existing WordPress
tables. An opaque key deduplicates identical submissions for 24 hours.
Hashed transient counters limit new requests per contact (3) and network
address (8) with a ten-minute cooldown. A shared lock and InnoDB transaction
protect the save. No outbound notification or customer is created.

`MakerInbox` uses `view=messages&maker_guests=1` in the customer workspace.
Require `manage_woocommerce` even for a detail page. Each status action also
checks a nonce bound to the private request and current answer timestamp.
The manager contacts the visitor directly. The daily `wp_scheduled_delete`
action purges records after 30 days even when the form is off. Check
`php tests/maker-guest-offline.php` and `php tests/maker-inbox-offline.php`.

`MakerFunnel` accepts the seven existing keys plus four placement events for each
of four offers, all with consent, from
[`lavka-customer-analytics`](../../../docs/CUSTOMER_ANALYTICS.md#maker-events).
Registration and guest receipt are server-only counters. The private, non-autoloaded options
`_pcoe_maker_day_YYYY-MM-DD_key` hold atomic totals by site day with no click IDs.
Read them by prefix in the restricted report, never via cached `get_option`.
The core daily `wp_scheduled_delete` hook prunes days older than today minus 29.
No individual histories are backfilled.

`MakerPeriods` compares the last 7 and 30 site-local calendar days including today.
Read up to 1,000 marked requests in the longer period. For each period use the
first request per account as the start of its order window. The order and payment
rates use distinct applicants. Both windows share a paged Woo scan in batches of
50, with 500 candidate parents and up to 500 child lookups, 20 per split.
`MakerOrders` requires linked, same-account and same-currency active children
on split checkouts. Exclude cancellations, failures and refunded orders.
Only `pc_folio_order_has_verified_wayforpay_payment` supplies paid evidence.
Two checkouts and two distinct verified transactions are separate outcomes.
Unavailable or truncated results display a dash. The waiting view omits periods.
Run `php tests/maker-funnel-offline.php` for the event collector and retention.

`MakerReport` is read on demand in `pcoe-customers&view=messages&maker_report=1`
by users with `manage_woocommerce`. The waiting filter is `maker_waiting=1`.
Count private marked threads, distinct customer IDs and missing replies globally.
Use GMT for the first public staff response and elapsed seconds. Localize dates
for display. Queue and page metrics use at most 20 threads, with oldest first in
the waiting view. Refresh the report to update elapsed time.

Woo CRUD reads up to 21 candidate orders per row from the request time (inclusive)
to the next request by the same customer (exclusive), using Woo creation time.
On equal timestamps the later request ID and earliest eligible order ID win.
Only customer checkout and Store API parent orders count, with current status.
Exclude unsent drafts, admin orders, execution copies and warehouse children.
A split checkout parent now marked `pc-draft` with recorded child IDs still counts.
Deleted orders and guest orders without the same customer ID cannot be attributed.
Ambiguous or failed lookups stay unknown and are omitted from the page ratio.
The report reads existing store records without copying conversation text into analytics.
Run `php tests/maker-inquiry-offline.php` with and without `retry`, then
`php tests/maker-report-offline.php` and `php tests/manager-help.php --makers`
(the guide check also needs local WordPress core and the canonical guide).

## Customer assortment report

Open **Assortment report** in My Account or from a wholesale customer's manager card. A personal Folio organisation and one current wholesale role are required. The report ranks public catalogue SKUs by the number of other organisations with positive net shipments over 30, 90, 180 or 365 days. The group uses linked Woo price roles. The network includes retail. Sources are published Paint_Ua movement facts and a private Java quantity supplement for remaining warehouses, including warehouses without economic snapshots. The period ends on the last common available day up to yesterday. Unavailable data prevents report creation. Archived document copies, orders, invoices and transfers are outside the sales calculation.

The private report preserves the recipient and ranked catalogue selection. Each view checks the current link, role, product visibility and prices. A manager can email the complete report under the mailing exclusion lock. Unknown mail transport outcomes need journal review. The customer or manager can create a regular draft with quantities from one page. Draft receipts deduplicate retries. Integration coverage: `tests/assortment-isolated.php` on a disposable WooCommerce installation.

Turnover shares use signed Folio invoice quantities and actual amounts from all SKUs in the selected scope, including the report customer's own movements. Returns reduce both measures. The saved report keeps only relative weights. For nonpositive denominators, the table shows a dash and the workbook leaves that numeric cell empty. Pre-upgrade reports remain readable and can be regenerated with weights. XLSX download and manager attachment use all visible rows, current customer prices and numeric percentage cells. Excel delivery respects mailing exclusions and has its own retry receipt.

## NP order preparation adapter (2026-10-18, local)

`ManagerOrderDetails` emits `pcoe_manager_order_shipments` for the displayed saved
order. NP owns rendering, authorization, custom shipment tables and all commands.
`CustomerApproval::shipment_preferences` serves explicit manager import only:
exact owner/order, confirmed status and full current snapshot revision are required.
It does not save, overwrite the profile, or treat a Folio bundle as a Woo approval.
No TTN creation or service notifications are enabled in this preparation release.
Manager workflow and remaining gates: `docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-preparation`.

## Catalogue draft mode (2026-10-16)

`CatalogDraft` owns a separate customer planning path for every signed-in role.
It does not bypass any Woo purchase/checkout stock validator. The catalogue and
product page expose Purchase/Draft, an owned editable-draft selector and creation;
the wholesale table uses the same per-product form. Guests keep the old UI.
Stock and warehouse filters are ignored only for draft browsing; private, hidden,
password-protected and hidden-category-only products are not accepted. Simple
products and explicit variable attributes (including wildcard variations) are
supported. Non-inventory technical quantity bound: positive integer <=999999999.
Role pricing is read through `ManagerWorkspace::customer_price`; browser prices
are never accepted. Missing/invalid prices are rejected, not saved as free goods.

State: `_pcoe_catalog_mode` and `_pcoe_catalog_draft` in user meta. Data remains
ordinary HPOS-compatible `pc-draft` orders, no separate tables/migration. Selection
requires ownership and `ManagerWorkspace::editable`, including the Folio document
and manager-command guards. Writes use the same per-order named DB lock as manager
and legacy Folio commands, Woo transactions and persistent request receipts
(`_pcoe_catalog_request_<sha256>` in order meta; creation receipts in user meta).
Repeated identical request keys return the prior result; a different payload with
the same key fails. The UI never automatically retries an uncertain write. Editor
revisions reject stale replacements; add operations accumulate quantities under
the lock. Old allocation stamps are removed from edited lines, not recalculated.

No cart, stock, reservation, paid status, invoice, Folio request or customer email
is created by this path. Existing explicit draft processing remains responsible
for checking current availability/prices and preview/apply. It is not silently
invoked by adding a product. Existing manager-supplied prices on untouched rows
remain unchanged; a new addition to a matching row uses the current customer price.

Local regression: `tests/catalog-draft-local.php` via WP CLI, synthetic user and
products with cleanup and blocked outbound HTTP/mail. Browser test:
`tests/catalog-draft-ui.cjs` uses an opt-in local fixture produced by
`PCOE_CATALOG_FIXTURE=/tmp/pcoe-catalog-fixture.json`; remove it afterwards with
`PCOE_CATALOG_CLEANUP` pointing to that file and the same PHP test. Never run these
tests on production. Fixture contains a temporary synthetic login cookie and must
not be committed or shared.

Verified locally: 38 persistence/security/role-price/variation-transfer checks;
real HTTP browser scenarios at 390 and 1280 px (guest denial, mode switching,
creation, selection, zero-stock addition, variant selection and quantity edits).
Existing allocation-policy and draft-purpose regressions also pass. No live
checkout, payment or Folio document was created. Synthetic records were removed.

Deploy existing `pc-order-import-export`, `paint-shop-ux` and changed MU files
(`psu-search-filters.php`, `pc-wholesale-quick-order.php`, `pc-wholesale-help.php`
and help translations). No new plugin or Java change. Public help code and
`docs/WHOLESALE_CUSTOMER_GUIDE_UK.md` are updated; production validation pending.
Rollback restores these files; existing drafts remain ordinary `pc-draft` orders.
Logged-in pages must stay outside shared page caches, as with account/cart pages.

## XLSX download compatibility (2026-10-09)

`Exporter::send_xlsx()` uses `setCellValue()` with A1 coordinates, compatible
with the installed PhpSpreadsheet 5.1.0. The removed
`setCellValueByColumnAndRow()` caused a fatal error on production order/cart
XLSX downloads. Header/row order, quantities, prices, allocation modes,
authorization and CSV fallback are unchanged. No dependency update is needed.

Run `php wp-content/plugins/pc-order-import-export/tests/exporter-xlsx.php`.
The test invokes the actual terminating download handler in child processes and
reads its XLSX output back: Unicode, leading-zero barcode, numeric values, empty
rows and columns beyond Z. It also tests CSV fallback without the XLSX library.
Only synthetic data and temporary files are used; no orders or database writes.

Deploy the existing `pc-order-import-export` plugin, then check an authorized
order download and cart download in both allocation modes. No Java changes,
activation or DB migration. Production deployment is left to the owner;
rollback is restoring the previous plugin files (which restores the known XLSX
compatibility bug). Customer-facing instructions/buttons are unchanged.

## Cart tools on tablets and desktop (2026-10-21)

`Ui::inline_css()` hides `.pcoe-export`, `.pcoe-import` and
`.pcoe-cart-to-draft` only inside `body.woocommerce-cart` at widths up to 767px.
From 768px the complete export/import/save-to-draft block remains available.
The rule covers classic, block and empty carts; it does not hide account import,
order export, the separate price list or checkout. There is no device detection,
JS toggle, endpoint restriction, new setting or data migration. Resizing keeps
form state and the existing export mode. The existing wrapping export selector
still applies to other pages on phones.

Verified in the local browser on 2026-10-21: filled cart at 390/767/768/1024/1280px,
empty cart at 390/768px, checkout remains visible and no horizontal overflow.
The export mode selected on tablet survives switching to phone width. The filled
cart fixture exists only in memory; no checkout, import, export, draft save or
production mutation was performed. PHP lint and documentation validation passed.
The existing `tests/mobile-export.spec.cjs` now expects hidden cart controls on
320/360/390/767px and visible controls on 768/1280px; its syntax was checked,
while this task's browser acceptance used CUA.

The customer guide, help code, UK/RU translations and tablet screenshot are
updated together. Deploy `pc-order-import-export` plus `pc-wholesale-help` and
its assets/translations. Production deployment/acceptance is pending. Rollback
restores those files; no database action is needed.

## Conditional frontend assets (2026-09-27)

`Ui::enqueue_page_assets()` loads `pcoe-js`, translations and inline styles on
cart pages, authenticated account orders/view-order and order-received pages.
The cart import/export, account import and order export renderers also ensure
assets for custom placements; late styles print once and the script stays in the
footer. Home, catalog, product cards and account login/dashboard no longer load
the import bundle unless a renderer actually needs it. Manager workspace and
waiting-list assets retain their independent owners and hooks.

This changes asset delivery only, not customer actions, imports, prices or Folio.
No customer-guide/help/i18n change is required. Regression tests live in
`paint-shop-ux/tests/conditional-assets-*`; browser import requests are mocked,
so these tests do not claim an end-to-end import or financial acceptance.

## Background email — single-customer pilot

Enabled for the authorized production pilot on 2026-09-13 (commit `7e02c40`).
One explicit test email was accepted by the configured transport; the next scan
produced no duplicate. Existing customer demand was preserved. Inbox delivery
and an actual stock-arrival event still require acceptance. Owner: `WaitlistMail.php`; no new table or mail provider.
Uses the configured WordPress mail transport. Enable `pcoe_waitlist_mail_enabled=yes`
and the selected customer's `email_enabled=true` in their waiting-list state.
Customer consent is separate from draft tracking and can be withdrawn in the account.
The pilot owner explicitly authorized email for the existing test account; do not
backfill consent for any other customer. The email address always comes from that
account, never the browser or a versioned constant.

`pcoe_waitlist_mail_tick` runs on a 15-minute WP schedule. A targeted server cron
calls only that action as well, so absence of site traffic does not prevent checks.
Do not run all Woo cron jobs to drive this feature. Disable either the waiting list
or the master email switch to stop sending; user opt-out pauses that user's messages.

Read shared selling-location stock only after a `lavka_sync_last_to` cursor no older
than 24 hours and outside an active `lavka-sync` lock. Unknown stock never rearms an
arrival episode. First observed positive stock sends an availability notice (not a
claim of a new shipment), including requested and available quantities. Any positive
quantity qualifies, so partial availability is reported. Continued positive stock,
including increases, does not send again. Observed zero rearms the episode with a
24-hour minimum interval per product. Snoozed/removed/closed draft requests are
excluded. No cart or session is loaded by the scanner, and no order or stock is changed.

The existing per-user CAS row stores `mail_observed`, `mail_log`, `email_enabled`
and `email_consent_at`. A digest contains up to 20 products. Its durable `claimed`
record is saved before calling `wp_mail`. Concurrent scans cannot claim the same
revision. Recheck consent, pilot identity, active demand and stock readiness before
transport. Completion merges only journal status into fresh state, preserving
concurrent customer edits. A crash leaves `claimed` (unknown); false means `failed`;
true means `accepted`, not delivered. Failed/unknown attempts pause sending pending
operator review and are never automatically retried. Do not erase claims to retry.
Cancellation after claim is logged and does not send. This is not an atomic transaction
with the remote mail provider; do not claim exactly-once delivery.

Manager journal: WooCommerce → Waiting list. Shows time, status and SKUs; underlying
records contain quantities and a recipient hash, not message bodies or raw addresses.
`pcoe_waitlist_mail_health` records the last scan and reason for a pause. The bounded
pilot journal stops sending at 100 records; archival/review UI is a later expansion
requirement. `WaitlistMail::send_test()` is CLI-only, uses a fixed claim key, and sends
an explicitly labelled test email once. It does not assert any stock arrival.

Validation: offline episode transitions plus isolated real WordPress/MariaDB tests
in `tests/waitlist-mail-isolated.php` with intercepted mail: consent, background guest
context, partial stock, nested concurrent scan, deduplication, snooze, stale cursor,
removal, transport false/exception, durable unknown claim, test replay and schedule.
Production recipient delivery requires inbox verification; acceptance alone is insufficient.

## Customer waiting list — stage 1

Prepared in the isolated worktree on 2026-09-12. Disabled by default. Production rollout is limited to one explicitly selected pilot customer.
The initial rollout made no mail or Folio calls; background email is described above. Tests used a disposable MariaDB 11.4
and fresh WordPress/WooCommerce with synthetic records and blocked HTTP/mail.
Owner: `Waitlist.php` (account UI/actions), `WaitlistStore.php` (state),
`WaitlistModel.php` (quantity, grouping and reason rules). No new plugin is needed;
the existing plugin is already in the deploy manifest.

### Setup and storage

After an isolated runtime test and release approval, deploy this plugin and the
wholesale help/translations together. In WooCommerce → Waiting list, a manager
with `manage_woocommerce` selects an existing wholesale customer by email and explicitly enables the feature. The POST requires a
nonce and creates `<wp_prefix>pcoe_waitlist` using dbDelta, then registers the
account endpoint and flushes rewrite rules. No schema work occurs on a customer GET.
`pcoe_waitlist_schema=1`, `pcoe_waitlist_enabled=yes`, the wholesale role gate and
`pcoe_waitlist_pilot_user_id` gate all customer features, help, assets and direct POST.
Only the configured customer ID is allowed. A missing/deleted pilot denies everyone.
No email address or customer ID is embedded in code or versioned documentation.

One private row per Woo customer contains a bounded JSON state (200 sources), a
primary customer key and a monotonic revision. The small dedicated table provides
an atomic initial insert and compare-and-swap update, which a non-unique user-meta
key does not guarantee. It is not an analytics projection. No arbitrary customer
ID comes from the browser. Deleting a WordPress user removes their waiting-list row.
Backup this table with WordPress; automatic retention/export tooling is a later gate.

Explicit sources contain product ID, requested/current quantity, created timestamp,
reason, active state, snooze time, and optional draft/item IDs. Related pieces of a
partial transfer share an intent ID and sum; overlapping independent evidence uses
the largest quantity, not a sum. This conservative overlap rule is a pilot default.
Draft subscriptions use live owned draft remainders. Removed/closed draft lines
stop contributing, and the customer can remove those inactive sources.

`_pcoe_track_waitlist` and `_pcoe_track_consent_at` are written through Woo CRUD only
after explicit consent. A manager creating a customer's draft cannot infer consent.
`_pcoe_demand_event` order meta is an append-only pair per processing attempt:
`started` preserves source rows before cart replacement/item mutation;
`cart_prepared` records requested/planned/cart_added/remaining and reason. UUID links
the pair; algorithm version is 1 and timestamps are UTC. An unmatched started event
has unknown outcome. `cart_added` never means purchased or fulfilled. The reason
separates `stock_shortage`, `stock_unknown`, `not_purchasable`, `cart_rejected`,
`cart_adjusted`, `allocation_restricted`, and `none`; do not backfill old residuals as proven shortage.

### Current customer behavior

Shared wholesale role gate, current-user ownership, POST+nonce, server-side input
validation. Product entry is by exact SKU (variation SKU for variable products),
whole quantities 1–100000. Availability is shared across customers and uses the
existing selling-location mapping; unknown stock remains unknown. Account dashboard
and waiting list show current availability when opened, not a fabricated arrival
event. Background email is available through the separate pilot switches described above.

Cart addition is additive, validates current stock, existing cart quantity, purchase
limits/pack step and the selected allocation mode. Current prices come from Woo.
Draft addition creates a pc-draft without Folio writes; an existing tracked draft
is reused by directing the customer to its source link instead of creating a copy.
Snooze is seven days with an explicit early-resume action; removal deletes this
request, allowing a future explicit request. Missing catalogue products can still
be removed. Updating an existing manual SKU replaces its requested quantity.

A cart/draft transfer claims the revision with a persistent pending receipt before
the Woo mutation. Parallel/stale forms are rejected. A crash leaves the receipt;
the customer must inspect cart/drafts and explicitly acknowledge it. No blind
retry, cron repair or replay is implemented. WordPress state and Woo mutations are
not a distributed transaction. Successful cart additions leave demand tracked;
cart quantity suppresses repeat addition while it remains in the current cart.

### Release limitations and verification

This is a first implementation for an isolated pilot, not the complete recommendation
MVP. Automatic settlement from Folio expense invoices, later Woo purchases, untracked
drafts and open/split orders remains outstanding. Customers must manually remove
fulfilled requests. This limitation is visible in the interface. Tracking notices
can reappear after checkout until settlement is implemented. Customer history,
popular-product suggestions, arrival news and price-change mail are planned in
[the project plan](../../../docs/CUSTOMER_RECOMMENDATIONS_PLAN.md).

Offline checks: `php tests/waitlist-offline.php` exercises grouping, quantities,
reason classification, role/guest gates, draft ownership/remainders, consent and
revision conflicts using a SQLite adapter. It does not prove MariaDB/dbDelta or
real Woo cart/order behavior. `tests/waitlist-isolated.php` additionally passed
on a fresh WordPress and disposable MariaDB: dbDelta, CAS, real cart/draft transfer,
partial quantity filters, rejected additions, durable source evidence, consent,
GET/nonce rejection and read-only rendering. Full-theme/import acceptance remains.
The actual rendered PHP was visually inspected at desktop and 390px mobile widths
in a standalone fixture; this is not a full production-theme/browser test.
Before activation, verify on an isolated WordPress
database: setup/disable, UK/RU, roles/nonces, opt-in imports, simultaneous forms,
partial add/rejection, timeout recovery, variable products, allocation modes,
cart-to-draft clearing, draft reuse, desktop/mobile and user deletion. External
HTTP/mail must be blocked in the test environment.

Rollback: disable the feature first, then restore plugin/help/translations together.
The table and order meta remain for recovery; do not drop them in uninstall/deploy.
For the selected pilot only, the processing workflow calls the normal add-to-cart validation filter and
uses the quantity actually present in the cart after quantity filters, distributing
it across duplicate product rows before changing draft remainders.
No Java deployment, price recalculation, real document creation or mail is required.
The single-customer production pilot was enabled on 2026-09-12. Scoped code/help
release, schema setup and all-user access enumeration passed. Production runtime
checks covered add/snooze/resume/remove, read-only rendering, pilot help and denied
nonpilot/guest POST; the test list was left empty. No cart/order/stock changes or
mail/Folio operations were performed in production. Full authenticated browser
acceptance remains with the pilot customer. See the operations runbook.

## Price list

Owner: `inc/PriceList.php`; authenticated AJAX action `pcoe_price_list`, nonce
`pcoe_price_list`. Uses the shared `pc_wholesale_customer_can_access()` allow-list.
No caller-selected user, role or contract. The download is private/no-store and
the temporary XLSX is deleted, including on shutdown. No Folio request is made.

Buttons appear beside import in My Account / Orders and both empty and full carts.
The customer workflow is in
[the wholesale guide](../../../docs/WHOLESALE_CUSTOMER_GUIDE_UK.md#повний-прайс-для-замовлення).

## Data Contract

- Whole published catalogue: simple products and variations with SKUs whose
  parent is published and visible in the catalogue, within visible categories.
  Zero-stock products in those categories remain;
  hidden/search-only products and variable parent rows are excluded.
- One price uses the current Woo customer price pipeline (`get_price()` and
  `wc_get_price_to_display()`), the same role mapping as the storefront. No Java
  contract change is required. Unknown prices are blank, not zero.
- Selling locations come from `lavka_get_locations_mapping_for_java()`, matched
  by Folio codes 1 and 5 (Kyiv and Odesa), not editable names or local term IDs.
  Their mapped groups are already reflected in `_stock_at_<term_id>`. Transit
  locations are not added separately. Both selling mappings must be present.
  Stock sums positive quantities per location. A missing or non-numeric source
  leaves the total blank. A sales hold in `pc-stock-availability.php` reports
  zero in the account export, mailing snapshot and waiting list for the SKU.
  Variation stock falls back only when it uses parent-managed stock.
- GTIN uses `psu_product_display_barcode()`; SKU/GTIN/text cells are explicit
  strings, preserving leading zeros and preventing spreadsheet formula injection.
- Keyset batches of 250 avoid front-end pagination and search limits; only the
  per-request object cache is flushed between batches, never persistent cache.

## Import Safety

The sheet follows the `product_cat` tree with coloured category headings and Excel
row outlines (summary above, maximum seven nested outline levels). Categories use
the same alphabetical ordering as storefront tiles. Each product is written once:
assigned visible Yoast primary category wins, otherwise the deepest assigned
visible category, with alphabetical category order as a stable tie-breaker.
Variations use their parent's categories. Within each group,
configured supplier priority wins, then product name and ID.

Category visibility comes from `PSU_Category_Menu::index()` in `paint-shop-ux`:
excluded branches and descendants, and categories without catalogue-visible products,
are omitted. Hidden-only/unassigned products are not moved into Other products;
multi-category products may use a visible branch instead. Resolve the shared index
once per download; do not maintain a second exclusion setting or cache customer data.
Missing/unavailable visibility provider fails the download rather than exporting
an unrestricted catalogue. Main headers use dark burgundy `800000`, subgroups
use `D9B3B3`/`F2E6E6`; the order column stays yellow. No schema/import change.
Offline check: `tests/price-list-visibility.php` (set `PCOE_AUTOLOAD` to the shared
Composer autoloader when testing an isolated worktree). It exercises the actual
storefront category index, visibility changes, variations and XLSX save/reload.
Checked locally 2026-10-05; deployment needs no new plugin, activation or migration.

Header row/column keys stay unchanged. Category rows have no SKU or quantity, so
existing import skips them. Collapsed rows are still imported when filled. There
is no sheet-wide AutoFilter/sort, which would detach headings from their products.

`Helpers` recognizes `Order quantity` / `Замовити` / `Заказать` and the combined
stock header. It requires the explicit SKU and order columns. It does not fall
back to stock/price columns, ignores unchosen rows, rejects invalid quantities,
and matches SKUs before barcodes for this format. Formulas are not evaluated in
the downloaded price-list format. Do not rename/delete its headers.

Customer draft imports always use live account prices, even if price-list
headers were renamed. Custom file prices are accepted only for managers in the
generic import format, never in a recognized price list. Existing generic
CSV/XLSX matching retains GTIN-first semantics.

Cart import is additive and respects Woo availability/allocation; draft import
keeps requested quantities without reserving stock. Neither operation creates a
Folio document. The cart report stays visible until manual refresh. Pending
buttons block repeated clicks; mutation requests are never retried automatically.
After a network failure, inspect cart/orders before importing again.

## Verification And Deployment

Run `tests/price-list.php` via WP-CLI only on paint.local. It creates and deletes
isolated users/products/drafts, blocks external HTTP/mail, and checks role and
nonce gates, workbook roundtrip, barcode formatting, stock and draft repricing.

Local grouped-catalogue check on 2026-09-12: 8,576 unique products plus 1,752
category headings, about 10 seconds, 331 MiB PHP peak with a 512 MiB limit.
Production capacity/timeout must be checked
after deployment; local timing is not a production guarantee. Existing 180-second
PHP export allowance does not override a reverse-proxy timeout. Catalogue rows
are read live, not as an atomic inventory snapshot, and do not reserve stock.

Deploy this plugin, translations and the updated wholesale help together. No new
plugin activation, schema migration or Java deployment is needed. Smoke-test as
partner and opt: download, edit a few quantities, import to a draft, compare current
prices. Use only an approved test account for cart/order writes on production.
Rollback the release files together; existing drafts and orders are not deleted.


## Customer conversations — stage 1 (2026-09-27)

`Conversations` owns account/admin UI, nonce-protected text forms and polling;
`ConversationStore` owns private records, access checks, assignment and queue states.
It is an isolated module of this already-deployed plugin. Enable explicitly in
Customer workspace → Conversations → Chat settings (manage_options), default off.
No schema migration or Java changes. Requires InnoDB posts/postmeta and MySQL/MariaDB
advisory locks; source-of-truth operations stay with existing Woo/Folio owners.
See [operator setup, storage, checks and rollback](../../../docs/OPERATIONS_RUNBOOK.md#чат-клиента-и-очередь-обращений--этап-1-2026-09-27).

Text only; one conversation per customer/Woo order or independent general topics.
The first manager public reply claims an unassigned thread. Customer reply reopens
closed conversations; internal notes never reach customers. Sends use actor/request
idempotency, owner checks and a transaction; stale assignment revisions are rejected.
The browser polls only the latest message page while visible, without replacing the
composer. Email, uploads and standalone Folio binding are not implemented.
Telegram is a separately enabled adapter described below.
Local regression: `tests/conversations.php` (intercepted HTTP/mail, disposable records).


## Telegram adapter — stage 2 (2026-09-27)

`TelegramSettings`, `TelegramStore`, and `TelegramBridge` attach a private Telegram
bot to the existing canonical conversations. Default off, explicitly configure from
the manager Conversations tab as administrator. No new plugin or Java changes.
An isolated bot, public HTTPS webhook and running WordPress cron are required.
`pcoe_telegram_config` holds the encrypted token (AES-GCM with WP auth salt),
webhook secret, bot identity, enabled flag and owning site URL. No secrets in Git.
An explicit setup creates the InnoDB `{prefix}pcoe_telegram` table; deploy does not.

A one-use 15-minute deep link only proposes the binding; the customer confirms the
Telegram identity from the authenticated website account. Reply mappings include
bot, peer and binding generation; unknown replies never guess a Woo order.
Public manager replies enqueue atomically with the canonical message. Internal
notes never leave the website. Telegram acceptance is not a read/approval receipt.
Network uncertainty stays unknown and is not retried blindly. Token rotation is
supported for the same bot; changing bots requires a separate migration.

[Setup, privacy boundaries, queue, recovery and rollback](../../../docs/OPERATIONS_RUNBOOK.md#telegram-в-клиентской-переписке--этап-2-2026-09-27).
Local mock integration: `wp eval-file wp-content/plugins/pc-order-import-export/tests/telegram.php`.
All HTTP/mail are intercepted. A real bot round trip remains a release acceptance
step after deploy and operator configuration. See the customer `messages` help anchor.

### Manager Telegram (2026-09-27)

`TelegramManagers` adds personal manager bindings in the same Conversations UI and
bot. Staff need `manage_woocommerce`; only administrators change global bot config.
The stored audience and live capabilities are checked during binding, receipt and
delivery. Existing bindings without an audience remain customer-only.
Customer messages go to both assigned managers or, when waiting and unassigned,
all linked managers. Public manager replies also notify their colleague, with the
author's name, without echoing back to the author. Both can reply in their own name;
the primary manager remains responsible. `CustomerManagers` owns the primary and
optional additional manager defaults in customer user meta `_pcoe_chat_team`.
New threads inherit the pair; an explicit checkbox replaces both managers in all
open threads (maximum 200, atomic defaults/assignments/audit/outbox). Closed threads
keep their assignment. Individual thread overrides never change customer defaults.
The per-thread `_chat_secondary` defaults to zero for existing conversations.
Take request uses the canonical thread lock and assignment audit. Telegram
replies require a delivered message mapping and current assignment; no implicit
customer selection, private notes, or closed-thread replies. Reassignment enqueues
public context transactionally and invalidates previous recipients' pending cards.
`/threads` and `/queue` show ten recent relevant cards; each card rechecks its scope
before delivery. Disconnect/reconnect invalidates earlier reply and callback maps.
No DDL, new token, or Java change is required. Saving customer defaults requires
InnoDB posts/postmeta/usermeta. The existing client and single-manager channels are
confirmed on production by the owner; paired managers await deploy and live checks.
`tests/telegram.php` includes `tests/telegram-managers.php` and
`tests/customer-managers.php` (149 total checks, including removal, role loss,
colleague replies, optimistic revisions and bulk rollback).
The runbook above covers setup, operator acceptance and rollback.
# Manager contextual documentation

Wholesale onboarding (2026-10-02): `#register-wholesale` documents the existing
administrator-assisted workflow, separate role/Folio mapping, invitation after
verification and password-reset email. It does not grant new capabilities or
send email. Production Shop manager lacks create_users/edit_users/promote_users;
customer balance/documents currently require opt or partner, not every quick-order role.

Tab help is grouped in `.pcoe-help-tab` and the navigation uses scoped flex
layout: never insert ungrouped inline help among WordPress floated `.nav-tab`
elements. Regression tests include core `wp-admin/css/common.css` and verify
tab/help pairing and wrap at 320–1100 px (2026-09-29).

The manager guide lives at `admin.php?page=pcoe-customers&view=help` and requires
`manage_woocommerce`. Canonical Ukrainian instructions:
`docs/MANAGER_CUSTOMER_GUIDE_UK.md` in the project root. `ManagerHelp.php` renders
English gettext sources, with dedicated `pcoe-manager-help` UK/RU catalogs.
`assets/manager-help.js` maps stable selectors and `data-pcoe-help` to exact
anchors, preserves forms by opening a new tab, and handles AJAX without duplicate
links. Related approval, balance and debtors admin screens are explicitly gated.
No customer data, bot configuration or financial mutation is part of this help.
Update guide, translations, anchors and tests together. Tests:
`php wp-content/plugins/pc-order-import-export/tests/manager-help.php` and
`node scripts/test-manager-help.cjs` (PLAYWRIGHT_MODULE may select the runtime).


## Manager draft checkout and reserved orders — 2026-09-29

The primary draft action prepares customer Woo orders with accounting Folio
accounts and reservation. A website location is a group of Folio warehouses;
selected-only keeps every warehouse in that group and Java applies its priorities.
Whole-list non-accounting export is a separate collapsed action with its fixed
warehouse displayed. It does not inspect stock or create a reserved Woo order.
Previously the shared warehouse selector was silently ignored for this action.

`ManagerOrderFlow` supplies action-specific preview/confirmation labels and actual
linked Woo results. Apply requires the preview's mode, and an accounts preview
must contain a reserved document. Starting another preview clears the previous
confirmation, including on failure. Java still checks final stock during apply;
the preview does not guarantee or reserve quantities. Completed non-accounting
drafts offer a new working copy without resetting the original operation.
Only actual reserved child orders offer the customer-confirmation shortcut;
shortages are identified separately. No approval request is sent automatically.
No Java change, schema migration or production data correction is included.

Operator instructions: `docs/MANAGER_CUSTOMER_GUIDE_UK.md` (prepare/apply),
published by `ManagerHelp.php`; customer confirmation note in
`docs/WHOLESALE_CUSTOMER_GUIDE_UK.md` and `pc-wholesale-help.php`.
Validation: `tests/manager-workspace.php` includes `tests/manager-order-flow.php`
(53 integration assertions, all external HTTP/email mocked).

Browser regression with real synthetic form markup (network blocked):

```sh
PCOE_ORDER_FLOW_UI_FIXTURE=/tmp/pcoe-flow.json wp eval-file wp-content/plugins/pc-order-import-export/tests/manager-workspace.php --skip-themes
node wp-content/plugins/pc-order-import-export/tests/manager-order-flow-ui.cjs /tmp/pcoe-flow.json
```

`PLAYWRIGHT_MODULE` can select the bundled Playwright installation. The integration
harness requires `paint.local`, blocks HTTP/email and deletes its temporary data.
Screenshots are written beside the fixture; none is a production order.


## Customer confirmation link routing — 2026-09-29

The MU `pc-account-tweaks.php` root-account redirect exempts `pcoe_approval`
and `approval_page` while `CustomerApproval` is available. Approval ownership,
role checks and consent remain in the plugin. Existing approval URLs keep their
IDs; opening a link does not confirm it. Deploy the MU file together with help
translations; no Java change, data migration or rewrite flush is required.

Run `wp eval-file wp-content/plugins/pc-order-import-export/tests/customer-approval-http.php --skip-themes`
on `paint.local` for thirteen real HTTP checks, including customer isolation,
the ordinary root redirect and idempotent confirmation with mocked email. The
loopback PHP server permits reads and confirmation POSTs for its sole test fixture,
outbound HTTP/mail and cron disabled, creates temporary records and cleans up.
`PCOE_APPROVAL_HTTP_HTML=/tmp/approval.html` optionally exports the owner's HTML
for offline visual review. Operator details: `docs/OPERATIONS_RUNBOOK.md`,
customer instructions: `docs/WHOLESALE_CUSTOMER_GUIDE_UK.md` and published help.


## Approval contacts and notifications — 2026-09-29

`ApprovalContacts` reads only the signed-in owner's Woo profile/current/recent
order contacts, including saved Nova Poshta destinations. Native Woo form fields
support browser autocomplete; selection is editable and never runs checkout or
updates profile/order/shipment data. Only final preferences enter the approval.

`ApprovalNotifications` provides a manager-only nonce/revision-checked email
button addressed to the owning WP profile email. Mail event claims are durable;
same-request replay is idempotent and unknown transport outcomes block resending.
Customer confirmation emails the current manager pair plus the requesting manager
(current capability checked, deduplicated). Email acceptance is distinct from
delivery. A notification error cannot discard the saved consent.
Connected managers also get a Telegram job with scope `approval`; delivery checks
the approval revision, confirmed timestamp, current membership and binding. It
uses the existing queue and sends no chat reply on the customer's behalf.

Checks: `tests/approval-contacts-notifications.php`, `tests/approval-telegram.php`
(included by `tests/telegram.php`), `tests/customer-approval-http.php` and existing
approval tests. `tests/approval-contacts-ui.cjs` checks the exported HTTP owner HTML
offline (saved contact switching, manual entry, disabled methods, consent and
desktop/mobile layout). Run WP integration tests only on paint.local; HTTP/mail are mocked.
Canonical instructions: manager/customer guides and OPERATIONS_RUNBOOK.md.
Deploy the plugin, help MU file and translation catalogs; no Java or DDL change.


## Nova Poshta on customer confirmation — 2026-09-29

PCOE owns authorization, saved consent and ten-minute delivery estimate receipts.
PNPM reuses its recipient directory/point card, tariff service and delivery policy.
`DocumentShipmentBuilder` reads saved order allocation or uniquely mapped Folio
warehouses; it never allocates current stock. The customer sees carrier/store/customer
amounts, parcels and fallback-weight warnings. A receipt is invalidated by changes to
destination, document, parcel inputs, policy or owner; non-permitted COD is rejected.
Estimates remain separate from Woo totals and do not create shipments. Existing
packaging/volumetric-weight limitations remain; a manager checks final charges.
Deploy both plugins, MU help and translations together. No migration or new secret.
Operator/rollback: `docs/OPERATIONS_RUNBOOK.md`, customer confirmation section.
Local tests: PCOE `tests/approval-delivery.php`, `tests/approval-delivery-ui.cjs`,
existing confirmation HTTP and PNPM point-directory/card regressions. HTTP/mail
are intercepted; production verification remains pending deployment.
# Customer profile permissions (2026-10-02)

`CustomerPermissions` extends the existing manager workspace through runtime
capability filters; no persistent role migration. Single-site shop managers with
`manage_woocommerce` can edit/promote customer-only accounts and use core profile,
password-reset and Folio mapping controls. Customer roles are restricted to
customer/opt/partner/opt_osn/schule and read-only role capabilities. Mixed staff
roles and individually elevated customers fail closed. Self-promotion, account
deletion/removal and admin account creation are not granted. Core role allow-list,
nonce and target checks remain responsible for writes; no direct user-meta API.
Registration remains the My Account flow. Existing manager order/document actions
retain their own authorization and confirmation requirements.

Test: `php wp-content/plugins/pc-order-import-export/tests/customer-permissions.php`.
Operator guide, verification and deployment/rollback scope:
`docs/MANAGER_CUSTOMER_GUIDE_UK.md#register-wholesale`. Published 2026-10-02 from
88abdda with owner approval; six files byte-verified and runtime permissions/help
checked read-only. No customer writes or email-delivery tests were performed.

## Excel attachments for customer confirmation — 2026-10-04

On a fresh pending approval, managers can choose **Email Excel file for
confirmation** beside the existing link-only button. Both use the existing
nonce, ownership/revision checks and durable mail-event journal. One request key
cannot send twice, even if the posted format changes. The recipient is the owning
WP profile email; Reply-To is the sending manager. The email retains the account
confirmation link and explains that an email reply does not confirm the order.

`ApprovalWorkbook` exports the saved approval snapshot using the site's existing
PhpSpreadsheet dependency. The first sheet contains the order/document, with each
linked Folio document on a separate sheet. Stored line amounts and document totals
are preserved, with no repricing or double addition of linked document totals.
Text is explicit string data (including formula-like product names and leading
zero SKUs); quantities/prices/amounts are numeric. Known linked Folio numbers and
dates come from the existing saved Woo document metadata. Missing dates are not
inferred. This is a review copy, not a new payment invoice.

The private system-temporary attachment is named for the approval and revision,
passed synchronously to wp_mail, and deleted on success/failure/exception; shutdown
cleanup covers interrupted execution. Generation failure sends nothing. Missing
PhpSpreadsheet leaves link-only sending available. Unknown mail outcome still
blocks resending until investigated. Rollback: restore these plugin/help files;
old requests and mail journal entries remain readable. No schema/Java changes.

Local check: `wp eval-file wp-content/plugins/pc-order-import-export/tests/approval-excel.php --skip-themes`
with HTTP and email intercepted; optional `PCOE_APPROVAL_EXCEL_PREVIEW` points to
an existing private directory for synthetic workbook/panel HTML previews.
Regression: `tests/approval-contacts-notifications.php`, `tests/customer-approval.php`
and `tests/manager-help.php`. Canonical manager/customer guides and their on-site
UK/RU help were updated; deployment and production verification remain separate.

## Manager email mailings (2026-10-05)

`BroadcastUi` / `broadcast-view.php` add the Mailings workspace tab for
`manage_woocommerce`. The explicit preview/start flow supports plain text, a
full site price list, or a mini price list limited to an accounted Folio receipt.
`BroadcastSources` uses the server-side Java receipt catalogue proxy; no purchase
prices, supplier identities or financial totals are read for the attachment.
`PriceList::from_rows()` shares the existing taxonomy tree, safe cell types,
customer display prices and Kyiv/Odesa stock layout with the self-service export.

New campaigns use a single location-stock read via BroadcastStock before building
the first workbook. The same captured quantities (including null and inherited
stock) survive worker restarts and are released when the files are complete or the
campaign is cancelled. Only the timestamp remains. Legacy campaigns retain their
original price keys and attachments. A manager can explicitly authorize automatic
delivery at creation for a full standard price list only. The default is review.
If preparation takes more than 24 hours it requires review. A preparation-only
worker never sends an email.

BroadcastXlsx streams the standard eight-column worksheet, shared strings and
hyperlinks through private temporary files using PHP ZIP and DOM. Only a tiny
style template uses PhpSpreadsheet cells. Its XML parts go directly into the
same ZipArchive to avoid a 16 MiB ZipStream read buffer. Commercial offers
keep their photo renderer. Run php -d memory_limit=32M tests/broadcast-xlsx-offline.php
to check grouping, text identifiers, order entry and package contents.

Check SKU holds for products and stock-owning parents while their batch is
loaded. Calling get_post_meta during the final stock sum caches every product's
metadata again. Keep one location query for the whole campaign and check this
boundary with php -d memory_limit=64M tests/broadcast-stock-offline.php.

During preparation BroadcastFailure records an interrupted stage and any PHP
memory or time limit for the next worker. A retry requires manage_woocommerce,
a matching revision, a failed preparation and only untouched pending recipients.
Under the mailing lock it keeps ready files and their common stock snapshot,
recapturing stock only when no file is ready. It queues preparation with automatic
sending disabled. Every recovered campaign requires review and manual start.

`BroadcastPricing` temporarily scopes the current user/customer/locale and clears
the manager session from price calculation, restoring everything in `finally`.
Group keys include ordered roles, locale, currency, tax settings/address/VAT.
Reviewed role-price/WPC/core filters share a file; unknown price/tax filters add
customer ID to the initial key. Equal effective file signatures can then merge during preparation.
Before delivery the recipient email, eligibility, opt-out and pricing group are
checked again. Product prices/stock are the prepared snapshot, not recalculated
per recipient. Unknown price providers require matching effective file inputs before sharing.

`BroadcastStore` owns private `pcoe-mailing` posts, meta and a MariaDB named lock.
`Broadcasts` owns bounded WP-Cron batches, a global five-attempts/minute quota,
durable sending claims, a manager-authorized start and failed-only retries.
The manual preparation button queues a preparation-only cron event. Full-catalogue groups inherit the campaign product list. Groups with filtered selections reference a shared ordered subset. Legacy inline selections are compacted on the next state write. Finish or cancel active filtered campaigns before downgrading to a worker that cannot read these references.
Request UUID prevents repeated preparation. Recovery is scheduled before work;
a fatal sending interruption becomes unknown, an interrupted workbook becomes
preparation error. No automatic retry of uncertain sends. Pause/cancel only affect
remaining recipients. START/RESUME/RETRY require preparation age <=24 hours.
CPT is non-public/non-REST; files are checksum-verified non-autoloaded private options (one per campaign/group), downloads
require capability and nonce, email copies live outside webroot and are cleaned.
Limits: 2000 recipients, 2000 receipt SKUs, 8 MB attachment, first 100 directory
rows on screen. One byte-identical XLSX is reused per group. No automatic retention
purge yet; deleting a campaign also deletes its file options. Files are stored
separately so reading campaign state never loads every XLSX into memory. Customer opt-out is editable through Woo Account details; order emails
and Telegram are unaffected. Each message uses one recipient and creator Reply-To.

Operator steps, prerequisites, status semantics, deployment and rollback:
[operations runbook](../../../docs/OPERATIONS_RUNBOOK.md#email-рассылки-менеджера-2026-10-05).
[Manager guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#mailings) and published
UK/RU help are updated. Java contract lives in its repository at
`docs/api/FOLIO_RECEIPT_CATALOGUE_API.md`; deploy Java as well for arrival selection.
Production checks and real email delivery remain pending after deployment.

Local verification (mail/HTTP/cron intercepted; disposable fixtures cleaned):

```sh
wp eval-file wp-content/plugins/pc-order-import-export/tests/broadcasts.php --skip-themes
wp eval-file wp-content/plugins/pc-order-import-export/tests/price-list.php --skip-themes
php wp-content/plugins/pc-order-import-export/tests/manager-help.php
```

For UI checks, set `PCOE_BROADCAST_PREVIEW` to a private temporary directory when
running the mailing test, then run `tests/broadcast-ui.spec.cjs` with that variable
and Playwright available. It uses rendered fixtures and mocked receipt responses,
never a production login or a send action. These checks do not establish SMTP
inbox delivery or live Folio query latency.

Full local catalogue preparation was also measured read-only with a disposable
wholesale account: 8421 product rows, 789222-byte XLSX, 22.8 seconds, 370.7 MiB
peak PHP memory (2026-10-05). Plan at least 512 MiB available to this PHP task;
actual production size/limits may differ. Cache reads are batched at 250 products.

## Customer directory: Folio organization type (2026-10-06)

The Customers tab filters by saved `_folio_partner_type` independently of site
price roles. Art salons use Latin `H`; the filter also requires a non-empty saved
`_folio_partner_short_name`. The list remains limited to WordPress customer
accounts. No live Folio request, role change, price update or mapping write occurs.
`customer_folio_type` persists in pagination and clears with Reset filters.
Unknown filter values fall back to all types. Existing directory callers,
including mailing recipient selection, keep their previous behavior.

Operator steps and published help: [manager guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#customers),
`ManagerHelp.php` customers section and UK/RU catalogs. Requires WordPress plugin
deployment; no Java update or database migration. Rollback restores the plugin
files and catalogs; customer data is unchanged. Local verification is covered by
`tests/customer-directory.php` with disposable users and blocked mail/HTTP.

## Manager import of Folio customers (2026-10-06)

Owner: `FolioCustomerImport` / `FolioCustomerImportUi`; Customers → Import customers
from Folio. Shop managers with customer promotion permissions and administrators
can select up to 25 П/Д/К/H organizations per batch. Ordinary customers and other
staff without these permissions cannot import or access job contacts.

Java must first expose authenticated `GET /admin/folio/partners/registration`.
Set Java property `folio.customer-import.token` (environment
`FOLIO_CUSTOMER_IMPORT_TOKEN`) to a random secret of at least 32 characters matching
WordPress Lavka price sync's existing API token. Configure values only through
protected runtime settings; never include them in Git, browser JS or URLs. Missing
configuration disables contact reads. Keep transport private or HTTPS. This task
adds no credentials and performs no production deployment/import/email sending.

The source key is the exact `_PARTNER.N_USER`. Email, phones, billing address and postcode come from confirmed source columns.
By owner request (2026-10-06), both countries default to UA, both cities to
`TOWNB_USER`; shipping address/postcode initially copy billing. All are editable.
`CP_2` is displayed above the role selector as a contact/price reference, not an
automatic price-contract mapping. `PRIMECH` and `INFORM_PAR` seed an editable
multiline internal note (max 20000 characters). `CustomerInternalNotes` owns private
user meta `_pcoe_customer_internal_note`, visible in the manager customer card and
editable through the customer user profile with edit-user permission and nonce.
It is not public biography, REST-registered metadata or email content. Existing
prepared imports retain saved defaults; create a fresh import for new fields.
First/last name and the agreed Woo role are reviewed explicitly. `SKIDKAPRCNT` is informational, not a role-price override.
Addresses are plain text, not Nova Poshta branch IDs. See the Java partners API
contract for exact field mapping and evidence. Existing customer profiles are
never overwritten: matching email OR either Folio key is skipped. Duplicate
emails inside a batch skip both rows. Unknown/elevated roles and missing role
contracts are rejected; source and price mapping are rechecked before creation.

Preview lasts 30 minutes and changes no customer. Private owner-scoped CPT
`pcoe-client-import`, meta `_pcoe_client_import`, records staged contacts and row
outcomes; admin may inspect any job. Reports expire via a single scheduled cleanup
after seven days (actual cleanup requires WP cron); accounts are retained.
`_pcoe_import_job` links created users to the audit batch. No schema migration.
Preview/apply state changes use the shared ecosystem lock. Apply processes one
customer per AJAX request. Browser retries are never automatic after errors;
reload reveals durable progress. `creating` and `sending` markers become review
outcomes, never blind repeat commands. Closing the page pauses remaining rows.
Accounts start as retail, receive verified Folio/address metadata, then the chosen
safe role. Partial results require profile review; rollback of code does not
remove created accounts. Do not delete customers with orders as a rollback.

Invitation checkbox defaults off. When selected, `retrieve_password` runs only
for a newly created, verified profile, after a durable sending marker. Stored
passwords/tokens are never exposed. Mail failure or uncertain send requires manual
mail-log/profile review, without automatic repeat. Operator guide and published
help: `docs/MANAGER_CUSTOMER_GUIDE_UK.md#customer-import` / `ManagerHelp`.
Verification: local `tests/folio-customer-import.php` mocks Folio, blocks external
HTTP/mail and removes fixtures; Java registration tests never connect to Folio.

Manager import instructions reorganized 2026-10-06: `ManagerHelp` now has seven
dedicated `#customer-import*` sections: overview, selection, fields/prices,
preview, creation/invitations, results and recovery. Import controls link directly
to the corresponding explanation; manual registration retains `#register-wholesale`.
Canonical text: `docs/MANAGER_CUSTOMER_GUIDE_UK.md#customer-import`; UK/RU
help catalogs remain synchronized. Published 2026-10-06 from `f1d6170`; production
browser navigation and read-only manager UK/RU rendering passed. No import API
changes, customer creation or emails. Deployment/backup record is in the canonical guide.

Imported account logins (2026-10-06): sanitized lowercase email local part,
truncated to 55 characters, with a numeric suffix for occupied/blocked names.
WordPress username validation and blocked-login filters apply. Existing accounts
are not renamed. The chosen login is persisted with the creating marker and
used for the optional password-setting email; interrupted creation remains review-only.

Registration directory checks (2026-10-06): `FolioCustomerDirectory` calls the
authenticated read-only POST `/admin/folio/partners/registration-emails` once for
the 25-row page. Two batched WordPress reads compare email and both Folio meta
keys separately. Conflicting account matches are shown separately, duplicate meta
links are deduplicated, profile links respect edit-user permissions. Missing or
failed backend checks stay unknown, not unregistered. These are read-only hints;
preview and apply still enforce existing duplicate checks. Deploy Java first;
older Java leaves email hints unavailable while Folio links still work.

### Commercial offers in mailings (2026-10-10)

`CommercialOffer` renders the optional grouped XLSX; `PriceList::catalogue_rows` still
owns product visibility, customer prices and selling-warehouse stock. A mailing
persists `format=price|offer`. Legacy `quantity=one|stock` remains accepted but never pre-fills new offers. Old campaigns default to
standard price lists. Both catalogue and document selections support either format.
Offers reuse visible catalogue category headings/outlines; SKU/barcode/text stay strings,
prices and quantities are numeric. Header row 1 retains the existing import contract.
Short description falls back to full/parent description, with HTML/shortcodes removed.
Unknown stock stays blank; zero stays zero. Quantities never come from Folio documents.

Photos use the assigned Woo thumbnail (variation falls back to parent), with safe
HTTP redirects, 3-second request timeout, 512 KiB input and 4-million-pixel limits.
JPEG/PNG/GIF/WebP are resized to at most 160×100 and embedded. Mailing preparation
now uses `BroadcastPhotos`: at most 40 products / 15 seconds per cron invocation
(one in-flight request may add up to 3 seconds). Each completed thumbnail is a
checksum-protected non-autoloaded option using the existing private file store;
progress is saved per product under the mailing lock. All price groups share these
thumbnails. A failed download gets one retry on a later invocation, then a product
link. GD absence or invalid/oversized source images also produce links. No global
25-second / 3 MiB truncation applies to campaign images. File-backed XLSX drawings
avoid keeping all decoded GD resources in memory. Photo options are deleted after
all groups become ready, on cancellation, or mailing deletion. File assembly retains
the existing interrupted-build error; only thumbnail preparation is resumable.
Manager progress counts processed products (including unavailable photos). Existing
ready attachments are immutable: create a new mailing after the WordPress deploy.
No Java update is needed for this photo change. Offline regression:
`tests/broadcast-photos-offline.php` generates a 350-product workbook, checks images
beyond row 221, restart from persisted progress, retry, sharing and cleanup.
The review reports embedded photo count. No media writes, public price files, additional automatic email are introduced; the existing 8 MiB final
attachment limit and explicit review/start remain. Pricing groups reuse the same
private file; the email attachment is named `commercial-offer-YYYY-MM-DD.xlsx`.

Manager steps: `docs/MANAGER_CUSTOMER_GUIDE_UK.md#mailings`. Customer quantities must
be reviewed before re-import; customer guide and published help source explain this.
Verification: local `tests/broadcasts.php` with intercepted mail/HTTP and disposable
fixtures; browser composer checks and XLSX inspection. Deployment: Java packaging endpoint, then WordPress.

Offer refinement (2026-10-10): headers use burgundy `800000`. Retail price uses the raw Woo regular price (synced retail), with display tax handling; customer price retains its role context. Unit uses `_edin_izmer`, then `pa_edin_izmer`, with parent fallback. Pack size means units per package: protected Java `/admin/folio/product-packaging` reads `SCL_ARTC.EDN_V_UPAK` at catalogue source warehouse 7 in batches of 500. Zero/unknown stays blank, never inferred from volume, dimensions or stock. API failure blocks preparation with an actionable message. Reuses the configured import token. Deploy Java before WordPress; no catalogue sync or migration needed. Stock is column K; yellow order column F is always blank. Existing prepared attachments remain snapshots; prepare a new mailing for the new layout.

Manager shortage warehouse (2026-10-10): `ManagerWorkspace::payload` always sends the configured `DraftFolioWorkflow::default_warehouse_id()` in `folio_account_header.warehouseId`, including accounts/auto, preferred and single-group allocation. Java already uses that header only for the missing-stock document; accounting groups still come from item allocations. Missing configuration blocks preview, mismatched non-accounting response warehouses are rejected, and changed settings invalidate preview through the existing payload fingerprint. Regression: `tests/manager-workspace.php` / `manager-order-flow.php` with mocked HTTP/mail. WordPress-only deployment; existing documents are not moved.

### Effective mailing file deduplication (2026-10-10)

Unknown price/tax providers still isolate initial pricing contexts. During preparation,
`BroadcastPricing::file` hashes customer-scoped catalogue rows, header/locale/currency,
format and offer-specific description, image ID, unit and displayed retail-price inputs.
Equal signatures reuse an already prepared private attachment before photo/packaging
requests or XLSX generation. Different prices/visibility/locale keep separate files.
The worker merges recipients and group counts, retaining `pricing_context` for each
recipient's existing eligibility/price-context check before sending. Older campaigns
without that field keep the original check; old prepared files without a signature
are not retroactively compared or overwritten. Create a new mailing to regroup an
already prepared campaign completely. Preparation checks at most ten groups or twenty
seconds between work units per tick, persists each unit and never sends email.
Verification: broadcasts.php tests equal unknown hooks for both formats, single offer
packaging read, identical delivered bytes and different individual-price isolation.
WordPress-only deployment; explicit start and delivery quotas are unchanged.

Commercial offer hierarchy/footer (2026-10-10): preserve `PriceList::catalogue_rows` group/subgroup order and visibility. Headings use the same burgundy hierarchy as the standard price list. The final localized note offers additional product data, XML/other formats and higher-resolution photo links on request, without claiming those exports already exist. Headings and footer have no SKU, so they cannot become imported order lines; the footer is outside the auto-filter range. Existing snapshots are unchanged; prepare a new mailing after WordPress deployment.

Offer category data columns (2026-10-10): append L=Group and M=Subgroup to every product row. Group is the visible root category; Subgroup contains the remaining hierarchy joined with ` / `, blank for root-only products. Derive the path from the existing heading/depth stream, never split names on punctuation. Reset the path when changing branches; write explicit text cells. Visual category headings remain. Layout signature v3 prevents reuse of older files without these columns.

### Combined account confirmations (2026-10-11)

`ApprovalBundle` accepts 1–20 unique ACCOUNT IDs, sorted into a customer-scoped key.
The manager selects accounted, positive invoices across document pages. Preview and
request reload each selected document through the existing partner-validated Java GET.
No Woo/Folio records are merged or written. Selected Folio totals are summed in kopecks;
linked Woo totals are never added. Duplicate SKU rows remain separate with source
number/date/warehouse. Optional confirmed `pc_folio_invoice_settings()` values (the compatibility projection
of the single verified Woo BACS recipient, not the legacy option) are part of the
reviewed revision; changed/missing settings or changed accounts block stale sends and
confirmation. File totals describe accounts, not unpaid debt.

The combined XLSX has one sheet, no photos, and explicit-text identity/bank fields.
Download is manager-capability + nonce + fresh-revision protected; email reuses the
existing explicit, idempotent mail action. Files stay outside public uploads and are
deleted after use. Existing single-order confirmation behavior remains unchanged.
`tests/approval-bundle.php` covers owner mismatch, stale accounts/settings, duplicates,
combined sums, private XLSX, intercepted email and no order mutation.

Scoped import access (2026-10-14): `manage_woocommerce` plus explicit `pcoe_import_customers` permits Folio customer import for custom manager roles. Existing administrator/shop_manager paths remain valid. Grant per user when requested; this does not grant general create/promote/delete-users capabilities. All import role allowlists and preview/apply checks remain in force.

### Illustrated draft help (2026-10-16)

`DraftHelp` renders read-only native details/summary menus inside the catalogue
toolbar and draft-processing block (including missing-configuration errors).
Every signed-in customer can read it; guests get no menu. The existing wholesale
guide embeds the same renderer without changing its wholesale role gate.
No AJAX, endpoint, new plugin, migration or business-state change is introduced.
The existing catalogue stylesheet covers account/help pages too.

Five topics cover collecting, editing, available goods to cart, whole draft to
Folio/preorder, and unknown outcomes. English msgids have Ukrainian/Russian
translations; the downloadable five-page PDF is explicitly labelled Ukrainian.
Static PDF/images contain only synthetic examples and are intentionally public.
Canon: `docs/WHOLESALE_CUSTOMER_GUIDE_UK.md`, sections 8-9.
The earlier fixed warehouse-7/shortage-only explanation was corrected: warehouse
is configured, and whole-draft markers follow DraftPurpose.

Assets: `assets/draft-guide/`. Rebuild PDF with
`scripts/build-draft-guide.py` (ReportLab, Arial regular/bold via GUIDE_FONT_DIR);
it writes `output/pdf/` and copies the deliverable into the shipped assets.
Inspect all rendered pages after rebuilding. Do not commit runtime cookies,
offline HTML or customer examples.

Local verification workflow: create the disposable fixture using
`PCOE_CATALOG_FIXTURE=/tmp/pcoe-guide-fixture.json` with
`tests/catalog-draft-local.php`; run `tests/draft-help-local.php` with the same
variable and `PCOE_GUIDE_CAPTURE=1` for inert, non-submittable HTML captures.
That path blocks HTTP/mail, modifies only the verified synthetic draft, and
supplies preview data in memory without a database transient or Folio payload.
`tests/draft-help-ui.cjs /tmp/pcoe-guide-fixture.json` uses Playwright/Chrome for
390/1280px keyboard/layout checks and captures. Use CHROME_PATH and
PLAYWRIGHT_MODULE for an external runtime. Finally run the fixture cleanup using
`PCOE_CATALOG_CLEANUP` and the original local test.

Deploy PCOE (including assets/MO files) and the updated existing MU help file/
translations together. No Java deployment or Folio write is needed. Production
has not been changed or verified in this task. Rollback restores these help assets
and render calls; it does not affect drafts, carts or Folio documents.

### Customer subscriptions — first stage (2026-10-17)

`CustomerSubscriptions` owns marketing interests in user meta
`_pcoe_subscriptions_v1`: `version`, `topics` (`price`, `arrival`, `news`,
`promotion`), `scope` (`all` or `selected`), `rules` (`topic`, `brand`, `category`),
`updated_at`. Zero brand/category means unrestricted **within an enabled rule**;
`*` applies to selected topics. AND inside a rule, OR between rules; category
matching includes ancestors of the product's assigned categories. Variations
inherit parent taxonomy. Only publicly allowed catalogue supplier/brand terms and
visible categories are offered. This does not introduce a separate true-manufacturer
mapping; absent Cernit/Darwi terms must be addressed in catalogue ownership, not
inferred from product names here.

Customers manage their interests and news opt-out in account details. Managers
can set a separate customer-level override in Customer subscriptions. A saved
`_pcoe_manager_mailing_excluded` value of `1` suppresses manual and filtered
campaigns, queued deliveries, and waiting-list mail. Saving a subscription or waitlist
preference cannot clear it. Clearing the override preserves those preferences.
The sender and manager serialize delivery and updates with a per-recipient
database lock. Order and account emails use their existing delivery paths.

Broadcast creation classifies the topic (default by kind, explicit override for
promotional invoices). Text-only messages use the declared brand/category;
untagged text does not satisfy restricted interests. Product files are filtered
per profile. Preliminary grouping uses pricing context **and matching product IDs**;
existing content-signature deduplication may then reuse identical files. Original
pricing context remains on recipients, independent of the file group key.
Preferences are fingerprinted and checked immediately before mail transport. A
changed profile is skipped and needs a new preview; old prepared campaigns also
skip customers who subsequently saved a profile. No automatic sends on save.

Checks: `tests/subscriptions-offline.php` uses fictional taxonomy/user fixtures,
no database, HTTP or email; it tests audience intersection, descendants, per-topic
rules, file subsets/grouping, stale preparation, nonce/ownership and zero topics.
The rendered fixture was inspected at desktop and mobile widths; live Woo/theme
save and real catalogue labels remain deployment acceptance checks. Existing
`tests/broadcasts.php` is the disposable full Woo integration regression.

Deploy only the existing PCOE plugin and changed wholesale help/catalogues; no
Java or schema migration is needed. Review recipient counts and file previews,
then explicitly start a mailing. For rollback pause prepared/running campaigns
first: old code does not enforce the new interests. Keep the profile meta and
opt-out flags; do not resume campaigns with the old code.

Removed or newly hidden taxonomy selections remain explicit unavailable options in
the form. Saving requires choosing a valid replacement or disabling that rule;
they must never silently turn into unrestricted brands/categories.


### Saved Nova Poshta destination in manager orders (2026-10-18)

`ManagerOrderDetails::destination` renders `_pnpm_recipient` separately from the Woo shipping address. It reuses the existing ownership-checked split-order source resolver. Labels are escaped and malformed metadata ignored. This is the checkout snapshot, not a current shipment destination; later manager corrections belong to the NP preparation panel. No shipment/API/email mutations. WordPress-only deployment, no data migration. Offline regression: `tests/manager-destination-offline.php`. Operator instructions: `docs/MANAGER_CUSTOMER_GUIDE_UK.md`.

### Independent storefront shell (local preparation, 2026-10-21)

`CatalogDraft::toolbar` also listens to `lavka_storefront_before_main_content`.
The existing GeneratePress, WooCommerce and explicit-shortcode hooks remain;
its render guard still allows only one toolbar per request. Permissions and
draft/cart operations are unchanged. This prepares the local `lavka-storefront`
theme; it does not activate a theme or deploy to production.

### Prepared OpenCart customer XLSX (operator CLI)

`wp pcoe customers-import FILE.xlsx` validates and reports current email conflicts.
`--apply --send` requires owner authorization for account creation and invitations.
`OpenCartCustomerImport::HEADERS` is the exact Customers sheet schema (max 2,000
customers / 5 MiB). Role allowlist and low-privilege capability verification,
source-site allowlist, phone/country exclusion, current email check, shared
customer_import ecosystem lock, and durable per-row claims are mandatory.
Job state: private option `pcoe_oc_import_<sha256>` (no reset links/passwords).
User provenance: `_pcoe_oc_import`, `_pcoe_oc_sources`, `_pcoe_oc_source_ids`,
`_pcoe_oc_addresses`. Existing users are never updated. Unknown interrupted
claims are never replayed. Address/payment role migration does not create Folio
accounts, invoices or payments. Retail only receives existing INET KL fallback;
wholesale personal Folio links need independent mapping. The Ukrainian invitation
copy is owner-requested campaign text, not a recurring newsletter subscription.

Tests: `tests/opencart-customers.php` and `tests/opencart-import-flow.php FILE.xlsx`
(the latter uses in-memory users/mail and the real XLSX reader). Operator runbook:
`docs/MANAGER_CUSTOMER_GUIDE_UK.md`, OpenCart customer transfer section.
WP-CLI may already have a Composer loader: the XLSX read path explicitly loads
only the existing site vendor when the legacy MU loader skipped it. No package
installation or global Composer configuration change is performed.
