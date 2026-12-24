# Paint Nova Poshta Multishipping

## Cash on delivery for customer shipments by Folio documents (0.21.0)

One customer TTN can collect a reviewed amount for up to 20 accounts or expense
documents at one origin, including branch drop-off with delivery to a street.
The customer profile must allow single-shipment COD. Managers opt in, check
advances and explicitly choose payment control or a separate money transfer.
Each linked payment reduces the cap for its own document. The payment lists
do not establish whether other payments exist. Verify advances separately,
including those on the account underlying an expense. Never add delivery or
fees. The full declared value remains independent of the amount to collect.

The draft keeps the selection and exact amount without consent or a token.
The preview and create calls independently verify the documents and the
sender's payment-control permission. Store transfers stay free of COD.
No schema change. See the [API contract](../../../docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md#folio-cod)
and [release checks](../../../docs/OPERATIONS_RUNBOOK.md#folio-cod).

## Payment on receipt per TTN (0.20.0)

One Woo package can contain several physical shipments. Multi-parcel COD
requires the customer profile's explicit permission and the native Woo gateway.
Defaults stay off. Use the original Woo order and a single recipient branch or
locker. The server allocates discounted goods with tax in kopecks, caps each
origin at the accepted amount and reconciles unpaid Folio invoices. The manager
chooses the return service and confirms each TTN separately. Recheck all shares
before a carrier call. Never collect delivery or a transfer commission as goods.
No database migration, automatic payment, refund or email.

See [operations](../../../docs/OPERATIONS_RUNBOOK.md#parcel-cod) and
[the collection contract](../../../docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md#parcel-cod).


## Parcel preview at checkout (0.19.0)

The classic cart and order review show a single destination and the planned NP
shipments. Before the destination is known, the same complete allocation as
pickup supplies the origins. The estimate uses the existing session quote for
one Woo package. No new API calls, shipment creation or payment changes.

Match rates to shipments by location ID. Include each locker surcharge once.
Reconcile all rates against the total and the sum of the store and customer
shares in cents. An incomplete or inconsistent estimate never means zero.
Show the combined estimate only for separately paid delivery with zero Woo
freight and shipping tax. Woo's payable balance already includes discounts,
taxes and fees. A shipment can contain multiple boxes. Folio documents are
not a source for the shipment count.

Run `php tests/parcel-summary.php` without a database or network. See the
[release checklist](../../../docs/OPERATIONS_RUNBOOK.md#store-parcels)
and the [customer guide](../../../docs/NOVA_POSHTA_WHOLESALE_GUIDE_UK.md).


## Per-shipment drop-off and packed boxes (0.17.0)

The order, Folio invoice and store transfer forms share a sender branch picker.
The authenticated `pnpm_dispatch_points` action requires the shipment role and
a nonce. It searches within the dispatch city. Explicit save and remove actions
update a separate non-autoloaded `pnpm_dispatch_points_<location_id>` option.
The warehouse mapping remains the source of the default. The carrier request
uses the verified choice for that shipment. Courier pickup uses its registered address.

Folio box rows and list paste share the same preparation field. Valid old lists
open as rows. Unrecognised input stays editable as text. Check the
[manager guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#де-здати-посилку)
and the local office, preparation and shipment lifecycle tests before release.

## Shared delivery addresses (0.16.0)

Customers manage their Nova Poshta recipients under My account → Addresses.
The account owner and an authorised PCOE manager share up to 50 entries in
`_pnpm_delivery_addresses` with one optional default. Changes use the authenticated
`pnpm_address_book` action, an owner and mode nonce, a per-owner lock and a revision.
Keep the separate manager destination history private. New classic checkout and
manager drafts can use saved shipping details. Split orders keep the reviewed
destination even if the preferred store changes. Selecting another address for
approval or shipment requires a fresh review. No carrier document is created
by saving a recipient.

Run `php tests/address-book.php` in the project checkout for synthetic ownership,
directory, order and split checks. Run `node tests/address-book-ui.cjs` with
Playwright, Chrome and local WordPress core available for offline browser checks.
See [customer help](../../../docs/WHOLESALE_CUSTOMER_GUIDE_UK.md#np-address-book).

## Customer shipments by Folio documents (0.18.0)

The manager can start from a mapped customer or the courier queue. See the
[operator guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-courier).
Administrator setup explicitly installs schema v3. It retains v1/v2 data and
adds InnoDB table pnpm_courier_account_documents linking active ACCOUNT IDs to
shipment and customer IDs. This reservation is independent of EXPENSE IDs.
Customer shipments use source folio_account and order_id 0. Only complete
documents for one physical location and one linked partner are supported.
Customer dispatches reserve up to 20 ACCOUNT IDs in the account table or
EXPENSE IDs in the existing transfer table, with separate namespaces.
The original source name is retained for history, grouping, labels and repair.
See the [selection contract](../../../docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md).
The customer ID in the shipment snapshot identifies both paths on the customer card.
Registry and courier write controls still apply. Pickup requires a separate request.

AccountDrafts stores up to 100 shared, unfinished preparations in the site option
`pnpm_folio_dispatch_drafts` with autoload disabled. No schema upgrade from v3 is
needed. Treat this option and backups as private customer data. A manager with both
WooCommerce and shipment capabilities can save a draft, reopen it on another
computer or delete it for all managers. Customer shortcuts filter the list.
Changing a customer's Folio mapping hides the old drafts. The form autosaves once
a mapped customer and documents or boxes are present. It also offers manual save.
Each draft has its own ID and revision. Saving does not reserve documents, change
the address book or contact the carrier. Reopen checks current address choices.
Preview and confirmation are required again. Creation checks the revision under
the courier lock before reserving documents. Only a durable created TTN retires its
draft. Verify shipment history on ambiguous results even when a draft remains.

Legacy manager-only dispatch destinations are opt-in private user meta under
_pnpm_folio_destinations_ followed by the SHA-256 of the current partner code.
Only managers with both shipment and Woo management capabilities may manage
them. A mapping change hides the old book. Back up these keys with user data.
Removing an entry does not change any shipment snapshot. Local JSON exports
contain personal data and no tokens. Never commit them.

## Cabinet TTNs and internal store transfers (0.15.1)

In WooCommerce → Nova Poshta courier queue, an administrator installs or upgrades
courier storage to v2 or later. This adds the InnoDB invoice reservation table
`pnpm_courier_transfer_documents`. The existing shipment registry must be
initialized for transfers. Existing courier activation and write gates still
apply. The upgrade keeps earlier pickups and enrollment.

- Refresh eligible, numbered, address-origin business drafts with **Import TTNs
  from Nova Poshta**. A complete read of `getEWTemplateList` reconciles unclaimed
  `np_cabinet` rows. Duplicates, third-party TTNs, branch drop-offs and booked or
  posted documents cannot enter through this import. Registry observations retain
  manager metadata. Preview and confirmation recheck the selected imports.
- **Create a store transfer** uses registered contacts and addresses for the
  business in the recipient role. Choosing distinct stores loads both lists.
  The manual reload preserves valid selections. A stale sender contact shows
  a settings warning alongside the recipient lists. Re-select the verified
  sender in settings before previewing. Select 1–20 complete transfer documents of
  one type from the origin. EXPENSE is the legacy default. Schema v3 also
  supports ACCOUNT. Both require a transfer operation. Switching type clears
  the document selection and preview, retaining the route and boxes. Confirm
  the receiving store using the source and additional information.
  The declared value rounds the sum up to the next whole UAH. Sender pays. A branch
  handover uses `WarehouseDoors`. A courier handover uses `DoorsDoors` and joins
  the queue. No Woo order, COD, payment, stock or Folio mutation is created.
- Store transfers remain internal with role `other`. Account transfers claim
  `pnpm_courier_account_documents` with `customer_id=0`, sharing the unique
  account ID with customer sales. Expenses still have separate reservations.
  A verified expense basis is checked against existing account IDs. If Folio
  cannot establish a match, check shipment history manually. Attach later
  expenses to an existing TTN in the registry.
- Transfer history contains TTN and label PDFs. An uncertain result keeps its
  invoice reservations. If only registry persistence failed, use the local link
  repair action. It cannot issue another TTN.

See the [manager instructions](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-courier)
and [carrier contract](../../../docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md#courier-contract).
Run `tests/office-transfers-local.php` through `tests/shipment-lifecycle-bootstrap.php`
on a disposable local WP with Woo, PNPM and two location terms. The fixture
supplies its own Folio functions and intercepts all HTTP. Set
`PNPM_COURIER_FIXTURE_DIR` to export `transfer.html` for
`node tests/office-transfers-ui.cjs /path/to/transfer.html`.

## Shipment preparation after a Folio split (0.11.7)

Open the original Woo order from either warehouse invoice. A completed Folio
split can leave the original in `pc-draft`. Preparation uses the linked warehouse
invoice lines and groups them by the dispatch locations configured for the Folio
warehouses. Kyiv retail and Kyiv wholesale can share one TTN. An Odesa allocation
gets its own TTN, boxes and declared value. Each group lists its source orders.

The lifecycle fixture covers quantities split across invoices, a changed invoice
after preparation, repeated creation and closing the Kyiv invoices before Odesa
ships. For the manager workflow see the [shipment guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-preparation).

## Sender contact checks in 0.11.5

A failed carrier check displays the reason immediately below the check button.
When the sender contact has disappeared, open sender settings from the message,
refresh the Nova Poshta directory, select the current contact for that warehouse,
verify the phone and save. Return to the order and run the check again. Settings
flag a saved contact missing from the loaded directory. No contact is automatically
replaced, and a failed check leaves consent and creation disabled.

## Shared courier pickup 0.11.3 — 2026-11-13

Per-shipment handover supports branch drop-off or a registered sender address.
`DoorsWarehouse` creation verifies the address/city and sender contact against the
fresh directory. COD and private label printing reuse the existing lifecycle.
An address TTN does not itself send a courier booking request in this workflow.
Nova Poshta must first enable Courier Call **and disable automatic individual
calls** for that sender. The site's administrator records this attestation for
an exact sender/API account; it does not configure the carrier account.

At `WooCommerce → Nova Poshta courier queue` (`pnpm-courier`), select 1–50 created
store-owned TTNs from one exact sender/city/address/contact/phone, choose a Kyiv
date (today through +30 days), load carrier intervals and review planned weight.
A five-minute preview is bound to user, API account and shipment snapshots.
For Folio dispatches and transfers a contact Ref can expire after TTN creation.
When the warehouse mapping changes, the local queue can propose the new Ref
only for the same business, city, pickup address and phone. Preview and booking
verify the saved sender name, current Ref, address and phone against the directory.
A replacement requires a unique phone and absence of every superseded Ref.
The original TTN snapshots and warehouse settings are never rewritten by this flow.
One confirmation creates a call, durably saves its Barcode, then adds TTNs using
verified `CarCallGeneral.saveCourierCall` and `insertDocuments`. Partial results
are not success. No write retries. Calls and membership are saved before HTTP;
unique token/origin-date-interval/member keys and a shared lock prevent duplicates.
Database transactions never span carrier HTTP.

Deployment: update this plugin **and PCOE manager help/catalogs**. An administrator
then explicitly clicks Initialize courier storage in the queue: this installs
InnoDB `pnpm_courier_calls`, `pnpm_courier_members`, `pnpm_courier_events` and sets
`pnpm_courier_schema=1`. Enrollment lives in `pnpm_courier_enrollment` with actor,
time and HMAC account fingerprint. No key in browser or snapshots, no new key.
Both Woo and shipment capabilities apply; setup also requires manage_options.
Existing real-write gates remain required. No production migration/deploy is
performed by development tests.

History shows the latest 30 local operations, their numbers and TTNs. Since
0.15.2 the **seven-day** courier list read sends `methodProperties` as `{}`.
The carrier rejects `[]` for this method. Refresh checks all document pages,
compares reported totals when present and reports missing or extra TTNs.
A failed check keeps the last snapshot and timestamp. Only the selected card
updates, preserving unsaved form inputs elsewhere on the page.
Version 0.15.3 highlights the local Kyiv pickup window from the saved carrier
fields `PreferredDeliveryDate` and `TimeIntervalDescription`. Show the requested
window when the carrier schedule is incomplete or differs. The check timestamp
remains in UTC. Both rendering paths use the same snapshot fields. A missing
old call is not inferred cancelled. Unknown/partial/rejected attempts retain
membership and require reconciliation in the NP account. Editing/cancelling,
adding to an existing call and releasing/recovering unknown claims are not in
this interface. Unknown creation is never matched by similar address text.

Draft preparations remain a separate paged view. Customer-supplied TTNs are excluded.
Address labels are display-only for order-plan fingerprints, while the exact
verified address label and account are frozen into the created TTN snapshot.
Final accepted weight/price is determined by NP. No payment, Folio, notification
or courier-handover event is fabricated by creating the call.

Checks: pure queue fixtures, local preparation/lifecycle regressions and
`tests/courier-pickup-local.php` with all HTTP/mail intercepted cover success,
write/access gates, ownership, stale previews, duplicate confirmation, timeout,
partial/ambiguous results and read reconciliation. Run
`node tests/courier-refresh-ui.cjs <courier-full.html> <jquery.min.js>` with the
generated local fixture and WordPress jQuery to verify desktop and mobile
refresh, including errors. No real TTNs, courier requests or notifications.
[Manager instructions](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-courier).
[Verified API contract](../../../docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md#courier-contract).

## Manager panel refresh 0.11.1 — 2026-11-12

Successful preparation saves return a freshly rendered lifecycle panel, audit and
revision. The browser replaces only those blocks, including after the first save;
other unsaved page fields remain untouched. Saving clears every old create token
before the request; new cards require a fresh carrier preview and explicit consent.
Delegated handlers survive replacement. Manual legal names survive only when the
saved recipient name/phone identity has not changed. Concurrent preparation and
lifecycle commands are blocked while either request is in flight.

The preview exposes its remaining five-minute lifetime. Expiry clears the client
token/consent and asks for a new check, without requiring a page reload. Server
expiry, order/row binding, write gates and durable claims remain authoritative.
Existing full-page refresh after a confirmed create/email remains automatic; an
unknown result still requires reconciliation, never an automatic write retry.
A stale sender contact now has its own pre-claim message instead of the generic
verification error; no automatic contact replacement is performed.

Tests: local preparation/lifecycle fixtures with all HTTP/mail intercepted, plus
`tests/manager-workflow-ui.cjs` on generated `manager-workflow.html` at desktop and
mobile widths. UK/RU contextual help and the manager guide describe the new flow.
Verified: 53 preparation, 213 lifecycle and 56 browser checks; targeted NP help
UK/RU/canonical parity, PHP/JS syntax and documentation validation passed. The
unrelated full manager-help test still fails its existing section-count assertion,
reproduced with the unchanged pre-release help source.
No production deploy or real shipment is part of this release verification.

## Reviewed cash on delivery 0.11.0 — 2026-11-11

Manager preparation now explicitly records whether to collect payment, the amount,
the return service and (for a separate money transfer) its fee payer. Unpaid Woo
`cod` orders suggest the order total; the service has no default. A manager may
also request collection for another unpaid payment method without changing it.
`BackwardDeliveryData` with `CargoType=Money` and `AfterpaymentOnGoodsCost` are
mutually exclusive, verified official contracts; payment control requires the
merchant's active NovaPay agreement, whose availability was not verified here.

Only one warehouse is supported. Positive amounts up to the order total, exact
kopecks, customer policy and paid state are checked on save and before creation.
Changing payment method, total or paid state invalidates the saved instructions.
Old drafts require review and resave; locked attempts require administrator review.
The final carrier payload and reviewed amount remain in the shipment snapshot.
Declared value, delivery estimate and collection are separate; the estimate does
not include transfer commission. Existing private TTN/A4/Zebra printing applies.
No order payment, automatic email or accounting action is generated by collection.

Verified locally: preparation and lifecycle fixtures (HTTP/mail intercepted),
UK/RU catalogs and contextual help. No production deploy or real COD shipment.
Operator workflow: [manager guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-preparation).
Payload evidence: [API contract](../../../docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md).

## Correct tracking summaries 0.10.15 — 2026-11-06

A live read verified all 12 known November cabinet numbers through tracking;
the same sender profile is exposed by the API, while exact getDocumentList lookup
of an omitted number returns no rows. Discovery remains unresolved: see
`docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md`. Automatic pagination alone is not a fix.

Tracking fields differ from document-list fields. Summary now treats tracking
DocumentCost as delivery, AnnouncedPrice as declared value, and accepts the
provider's dd-mm-yyyy DateCreated for display/global sorting. It also recognizes
CounterpartyRecipientDescription and RecipientFullNameEW. Document-list CostOnSite
and Cost retain their existing semantics. The raw preview/detail labels match.
Missing declared value never falls back to the delivery tariff; zero is preserved.
Existing saved raw responses render correctly after deployment without reimport,
backfill, classification edits or association changes. Read-only production
reconciliation confirmed all 12 known numbers were already saved via np_tracking;
the old date parser pushed them to the end of the list. No reimport is needed.
No production writes/deploy.

Validation: 215 isolated registry checks and 20 standalone source/field summary
checks passed, including the verified
tracking response shape, date validation, newest-source fallback and zero/unknown
amounts. Synthetic tracking fixtures now use the documented fields. Manager
instructions: `docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry`.


## Automatic date-range preview 0.10.14 — 2026-11-06

The manager now clicks **Read the entire period** once. `history_range` starts a
private staging cursor; each `history_range_step` reads one monthly carrier page.
A short nonempty page does not terminate the month; only an empty page advances
it. The browser displays progress and supports pause/resume. Keep the tab open.
Only a completed range exposes the single **Confirm and save the entire period**
action. Operator steps: docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry.

Range/page previews use the existing batch table, manager/account binding and
10-minute inactivity expiry, refreshed for every staged page while reading.
Carrier HTTP runs outside SQL transactions. Advances lock/recheck the server
cursor; a lost-response replay returns the same page. The browser never controls
the next date/page. Repeated TTNs within a month stop traversal; repeats across
months count once, while all returned observations remain in the staged pages.
Final confirmation uses the ecosystem lock and one atomic, idempotent transaction:
all pages are observed, staged payloads consumed, and whole-period coverage plus
per-page evidence retained. No partial business import on read/save failure.
Existing links/classification are preserved. Expired/abandoned staging is cleared
by normal cleanup. Capacity: 500 pages, 5000 unique TTNs, 32 MiB total and the
existing 2 MiB per-page limit; overflow stops with no partial import.

This completes traversal of **documents visible to the API**, not discovery of
all incoming/outgoing shipments or reconstruction of every delivery event. The
verified November cabinet/API mismatch described below remains unresolved.
No schema or Java change. Production remains 0.10.13 until plugin deployment;
this task performs no deployment, real import or carrier mutation.

Validation: 215 isolated registry checks and 13 summary checks passed, including
multiple months, 100-row and
short pages, empty months, replay, expiry, failures/rollback, preserved links and
incoming classification. Browser fixture verified pause/resume, a simulated
connection failure, final checkbox gating, one confirmation, and invalidation
after a date edit. All provider HTTP and mail are intercepted.


## Explicit known-TTN batch import 0.10.13 — 2026-11-06

Live read-only diagnosis on deployed 0.10.12 confirmed one November document on
page 1, none on page 2, one with GetFullList=1; InternetDocumentGeneral did not
expand coverage. Two known omitted outgoing/incoming numbers were readable in
one TrackingDocument.getStatusDocuments call. This is incomplete discovery, not
a persistence/pagination fix. Detailed evidence: docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md.

The new manager list input uses that documented tracking contract for up to 100
numbers (2500 bytes), normalizes horizontal spaces and deduplicates numbers.
Every response must match the requested set exactly with a valid non-3 status;
missing/foreign/duplicate/invalid rows reject the entire preview. Input order is
retained, secret-bearing fields stripped, scope is known_ttn_list. Existing
nonce/capabilities, account binding, immutable preview, explicit confirmation,
atomic observe and idempotent apply are reused. It never infers classification
or changes Folio/Woo associations. No full event-history/discovery claim.

Manager steps and failure handling: docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry.
Only plugin deployment is needed; no schema/Java changes or production import
was performed in this task.
Validation: 183 isolated registry checks and 13 summary checks passed. Desktop
and 390px browser fixtures verified invalid-input feedback, preview, confirmation,
invalidation after edits and return to the list. Provider HTTP/mail were mocked.

## Registry sorting, counts and presence comparison 0.10.12 — 2026-11-06

List ordering now uses the displayed carrier/document calendar date descending
before pagination, with unknown dates last and ID descending as a stable tie-break.
No schema/backfill: scans filtered records in keyset chunks of 200, loading only
the latest observation per source, retaining compact summaries for at most the
requested page range + lookahead. Cost grows with registry size; a persisted date
projection/index is a future scaling improvement, not silently added on reads.

A filtered saved-TTN count and read-only `reconcile` compare up to 1000 supplied
TTNs with all saved directions, including unclassified/incoming. Horizontal spaces
are normalized; duplicates ignored; malformed lines reject the whole input.
The result reports exact missing numbers, without carrier calls, previews, cleanup
or writes. It proves presence only for supplied numbers, not full account coverage.

History confirmation names the saved month/page/count, next step and a refresh-list
link; the list below remains a page-load snapshot until refreshed. The coverage
warning now includes both outgoing and incoming. Read-only production UI diagnosis
found an unfinished October import and a November preview narrower than the cabinet;
SSH was unavailable, so no database-level or provider-page-2 diagnosis is claimed.
Normal plugin deployment only, no Java update/migration. Manager guide #np-registry
contains the operator steps and evidence limits.

Validation: 164 isolated registry checks and 13 summary checks passed; provider
HTTP/mail were mocked and fixture tables removed. Browser fixture verified the
comparison counts/missing number and the unfinished-month continuation message.
No production imports, deployment or carrier writes were performed.

## Explicit basis account selection 0.10.11 — 2026-10-26

Basis lookup prefers Folio NUMSCHETPL/SCH_DATE, falling back to OSNOVANIE only
when both header fields are absent. PHP displays reference source/fields and
incomplete/unrecognized/conflicting statuses. A unique active/archive match is a
separate preview card with the account's own ID/number/date/partner/warehouse/source.

Each proposed account has an unchecked checkbox. Final confirmation sends only
source-qualified proposal keys (expense ID + ledger + account ID). The service
validates them against the immutable preview, rejects unknown/duplicate keys and
removes unselected account proposals before atomic link saving. Expense-only
confirmation remains valid. Changing an account choice resets the general agreement,
not the preview. Replay returns the saved result, never applies a changed choice.

Requires plugin + Java deployment; no DB migration, Folio write or archive restore.
Production diagnostic confirmed the old parser rejected Latin `o` in basis text.
Column snapshot and manufacturer manual establish editable header references, not
an immutable parent ID. Verification: 155 isolated registry checks and 19 Java tests
passed; desktop and narrow-column confirmation UI checked with synthetic data.
Operator instructions: docs/MANAGER_CUSTOMER_GUIDE_UK.md.

## Saved-link correction and values refresh 0.10.10 — 2026-10-26

Production read-only verification exposed Java LocalDate JSON arrays in `/values`.
`DocumentValues` now accepts validated `[year, month, day]` and ISO dates; invalid
or mismatching dates still reject detailed values. Refresh refuses unavailable
values before staging a preview, preserving old evidence instead of replacing it
with unknowns. New links may still retain a verified header when details are absent.

The active values table has explicit Update amounts and Correct / remove link
buttons. They open and focus the existing card/forms; neither submits a request.
Refresh has distinct read/save labels. Revocation retains audit and removes only
the association, with a visible reason length requirement; replacement uses the
normal document selection/confirmation. No Folio, NP or Woo mutation was added.

146 local registry checks pass, including production date format, invalid dates
and unavailable refresh preserving evidence. UI checked using synthetic data.
Only WordPress plugin deployment is needed for this fix; no schema migration or
Java change. Production values were read, not saved or backfilled.

## Document values and package facts 0.10.9 — 2026-10-26

`DocumentValues` captures immutable decimal-string UAH evidence in link snapshot
`values`: header document_amount, shipment_amount from all SCL_MOVE.SUM_PREDM,
accounting_amount from all SCL_MOVE.SUM_UCHET, line/missing counts, status/source and
captured_at_utc. The manager-only Java `/{type}/{id}/values` route verifies exact
partner/type/id and excludes return headers. PHP also compares number/date/warehouse
and the header amount. Missing service or mismatch keeps detailed values unknown;
never derive accounting cost from retail value or NP declared/delivery amounts.
No partial sums are labeled complete; explicit zero remains zero. This evidence
is a whole-document snapshot, never a TTN cost allocation or an automatic profit sum.

`refresh_link_preview` re-reads a confirmed active link and stages the normal
revision-checked confirmation; same identity updates without duplicates. Previous
confirmation evidence remains in audit. No silent backfill, live Folio write or
schema change. Client document DTOs/proxies do not expose accounting costs; the
new Java route requires the existing server token and sends Cache-Control: no-store.

`PackageFacts` renders existing durable NP OptionsSeat/Weight/SeatsAmount observations
and own shipment request_snapshot.carrier.OptionsSeat (fallback preparation boxes)
separately. Keep the observation's own timestamp, kg/cm/m³ units and unknown fields.
Never divide total weight into guessed seats, synthesize dimensions or mix observations.
Carrier raw snapshots and creation payloads already persist; no new storage migration
or carrier request is needed. Exact TTN lookup is bounded and only reads store_api rows.

141 isolated registry checks pass, including atomic refresh, money unknown/zero,
wrong partner, source timestamps and final creation payload precedence. Java value
and authorization tests are separate. Production was inspected read-only; deploy
plugin 0.10.9 + Java for costs, then explicitly refresh any older links as needed.
Manager instructions: docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry.

## Multi-document picker 0.10.8 — 2026-10-26

Checkbox warehouse selection (up to 20), operation substring filter and a full
header table replace the single warehouse/document dropdowns. Show number/date,
amount, partner, warehouse, operation, source info and additional info. Preserve
checked documents on subsequent pages; changing filters invalidates choices and
preview. Up to 20 selected headers are re-read against the saved shipment partner
and shown in one preview; one confirmation applies all links atomically with audit
and durable token replay. Internal transfers default to EXPENSE/other, without
ACCOUNT/Woo prerequisites. No implicit financial classification from operation text.

Java customer-documents accepts warehouses CSV + operation, applies both before
TOP/cursor pagination, and exposes sourceInfo. PHP also filters returned rows for
older Java compatibility; full display/server filtering requires Java deployment.
Receipt API remains supplier-unverified and day/warehouse paged, with unavailable
fields shown as unknown; operation filtering is explicitly unavailable for receipts.
No new schema or production data write. 128 isolated registry checks and 14 Java
tests passed; external services mocked. Deploy plugin 0.10.8 and updated Java API.

## Expense-first links 0.10.7 — owner rule 2026-10-26

An EXPENSE can be confirmed without ACCOUNT or Woo. Optional explicitly selected
account links still require same registry/partner/active role. The new read-only
Java `/admin/folio/customer-documents/EXPENSE/{id}/basis-account` resolves the exact
expense basis against active + archive headers, matching partner, number, suffix
and date. PHP checks expense/partner/basis and preserves the returned header/source.
Unique matches appear in preview and, since 0.10.11, save with the expense only
after the separate account checkbox is selected, in one transaction;
rollback and token replay cover the whole bundle. Archived account identities use
`Paint_Ua_ARCHIVE` to avoid collisions with active IDs. Ambiguous, missing, malformed
basis or unavailable lookup never invent a link and never block expense-only save.
An explicit existing account selection bypasses automatic lookup. Manual verification
remains possible with evidence; there is no implicit Woo order lookup from a Woo suffix.

Deploy plugin 0.10.8 (includes 0.10.7 changes) for optional accounts; deploy the Java endpoint for archive
lookup. No schema migration, Folio mutation, archive restore, shipment creation or
notification. Existing list API stays active-only. Local verification: 115 registry
checks and 12 Java tests; no production schema/query or deployment verified here.
See manager guide #np-registry and Java FOLIO_CUSTOMER_DOCUMENTS_API.md.

## Woo preview clarity 0.10.6 — 2026-10-26

Woo linking no longer requires a written explanation. Optional comments are still
bounded/sanitized; explicit manager confirmation, actor/time audit, revision and
order re-read checks remain. Manual Folio evidence requirements are unchanged.

Woo previews now render the order once, then separate saved Woo Folio headers
(`_folio_documents_result`, legacy `_folio_document_*` fallback via Woo CRUD)
from saved TTN classification and active confirmed Folio links. No raw Java payloads,
item/payment data or unsaved browser selections enter this context. Saved order
headers participate in the preview fingerprint; registry revision guards its
confirmed-link context. The context is retained as evidence at confirmation and is
not a live mirror. Older snapshots explicitly say it was not captured.

No automatic Woo→Folio association or business-data migration; no carrier/API
contract changes. Updated UK/RU UI and manager guide. Deploy plugin 0.10.6 and refresh
open forms before previewing; production deployment is separate. Validation: 104
isolated checks, PHP/JS syntax, desktop/narrow browser preview and lookup-error reset.

## WooCommerce registry links 0.10.5 — 2026-10-25

`Registry/WooOrders.php` uses Woo CRUD exclusively for manager-only exact-ID or
creation-period/email lookup (20 orders/page, max 366 days). UI shows order ID,
number, customer, date, status, currency/total. No automatic Folio/name/amount
matching. A manager selects one order, previews and explicitly confirms (a written comment
is optional since 0.10.6). Repeat for multiple orders; the same order may relate to several TTNs.
The existing capability pair and nonce cover lookups, preview and confirmation.

Reuse registry links/audit/batches without a schema change: `WOO_ORDER` /
`woo_order`, identity namespace `WooCommerce + blog ID + shop_order + ID` rather
than `Paint_Ua`. Manual Folio input cannot create this type. Woo links are displayed
separately, do not require a Folio partner and do not freeze Folio classification.
Folio links retain partner checks; expense accounts are optional since 0.10.7. Preview holds a minimal
order snapshot and fingerprint; confirmation re-reads it and rejects changed or
unavailable orders. Registry revisions and durable token replay remain in force.
Revoke retains audit. This does not lock the Woo editing workflow; stored evidence
describes the reviewed order and is not a live mirror of later edits.

No order/meta/status/item/payment write, shipment lifecycle import, notification,
Java/NP call or automatic Folio link. No financial aggregation of parent/child
orders. Distinct confirmation labels now identify Folio links, Woo links and
carrier data. UK/RU translations and the [manager guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry)
are updated. Local tests use in-memory Woo objects plus isolated registry tables;
no actual Woo orders are created. Deploy the 0.10.5 plugin; no migration/Java update.

## Classification handoff fix 0.10.4 — 2026-10-25

In 0.10.3 the partner picker showed a new selection while the link form retained
its server-rendered empty partner. This made a deliberate save prerequisite look
like a missing-field or document-loading failure. 0.10.4 mirrors the selected code,
shows the unsaved state and provides **Save classification and continue** beside
the document picker. Both save buttons share the existing revision-checked classify
command; selection and Load documents never implicitly write classification.

Successful classification returns the accepted metadata/revision and updates all
forms for that record without reloading or clearing warehouse/date/type filters.
Changes invalidate document choices/previews, including late preview responses.
Documents still read the persisted partner server-side. Save failure is displayed
beside the document list and leaves loading blocked; no mutation retries. The
readonly partner display no longer has misleading required-field validation.
81 isolated registry checks passed; browser checks reproduced the initially empty
partner, successful save/load without losing dates and a rejected save. No production
write or deploy. Deploy 0.10.4 PHP and JS together; no schema or Java change.
Manager steps: [registry guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry).

## Folio selectors 0.10.3 — 2026-10-25

The classification form now searches partners by code/name using the same
`/admin/folio/partners` directory as customer editing (two characters, 20 results,
all types including suppliers). Selection shows short code plus full name; typing
without selecting cannot accidentally save the previous code. Save classification
before linking a document. The linking form is visible above carrier refresh.

`Registry/Catalog.php` reuses the existing `lps_java_get` gateway and routes:
`/ref/warehouses` from the mailing workflow; `/admin/folio/customer-documents`
for ACCOUNT/EXPENSE; `/admin/folio/receipt-catalogue` for RECEIPT. No Java change
or migration. Admin capability pair and registry nonce protect all commands;
lookups skip even registry cleanup and never write Folio, NP, links or profiles.
Document reads use the persisted shipment partner and current revision, not a
browser-supplied partner. Customer API pages (50 rows) are filtered by warehouse
after pagination; a page with no matching warehouse is not end-of-list. Receipts
use one page/day per explicit click across the selected range (up to 366 days).
Their API lacks supplier identity: retain explicit supplier evidence, never
present the warehouse list as supplier-filtered. Returns remain manual.

Picking a document fills the existing preview fields; it does not link anything.
Exact header verification, explicit preview/confirm, revision checks and account
before expense remain unchanged. Manual entry remains available. Stale search
responses are ignored; changed filters/selection invalidate the preview. Source
failure has an explicit retry for reads; mutations are never retried automatically.
UK/RU UI and [manager instructions](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry)
are updated. Local registry checks: 80 with external HTTP mocked. Requires the
normal scoped WordPress deployment; no production writes were performed.

## Registry list details 0.10.2 — 2026-10-25

The list now shows recipient/company and contact, recipient city, shipment/document
date, delivery cost, declared value, delivery payer and the saved Folio partner code.
Known direction/purpose appear beneath the TTN. Amounts are in UAH; missing fields
use a dash, while an explicit zero remains zero. Payer is not proof of payment;
the document date is not proof of physical handover. CSV fallback is labelled unverified.

`Registry/Summary.php` projects the latest saved observation per source. Newer NP
observations take precedence; missing fields fall back to the other NP source,
then CSV. UUIDs are not shown as city/person names; CSV destination text is not
guessed to be a city. Folio code is the manager's saved classification, never an
automatic name/phone match. The list performs four bounded read queries, no carrier
requests or writes. Existing imports work immediately without reimport or migration.
The table scrolls horizontally on narrow screens; UK/RU translations and the
[manager guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry) are updated.
Validation: 13 standalone summary checks and 65 isolated registry checks with all
external requests mocked. 0.10.2 requires the normal production deployment.

## Monthly history fix 0.10.1 — 2026-10-25

Production read-only diagnosis confirmed that 0.10.0, schema 1 and an API key are
present. A single 01.06–25.10.2026 request failed with the provider's exact error:
`The difference between DateTimeFrom and DateTimeTo cannot be more than three months.`
The original advice to send that range in one request was incorrect. First-page
reads for June and 1–25 October succeeded (1 and 8 rows respectively); no import
confirmation, TTN, notification or deployment was performed by this diagnosis.

0.10.1 keeps the overall period (up to 366 days) but sends only one calendar-month
window at a time. Pages stay in that window until an explicitly saved empty page;
the next action then advances to the next month at page 1. The first/last months
are clipped to the selected dates, with no gaps or overlap. Only an empty final
window finishes the period. Preview and coverage show overall dates, actual window
and next cursor; confirmation replay cannot skip a month. A 0.10.0 continuation
without the new month cursor requires restarting the period, preserving saved facts.
The carrier boundary refuses requests over 31 inclusive days before HTTP.
Known period/key/busy/rate-limit/network failures have safe actionable messages;
arbitrary provider error text is not exposed. No schema migration is needed.

Until 0.10.1 is deployed, select June, July and subsequent months separately.
After deployment, select the full period and continue reading/saving pages across
months until the next-page button disappears. 0.10.1 was subsequently observed on
production on 25.10.2026; the 0.10.2 list enhancement above awaits deployment.
All 59 original local registry checks passed, covering
partial months, 31-day months, boundary replay, last-window completion, stale
legacy cursors and the observed provider error. Full incoming coverage remains unproven.

## Shipment registry 0.10.0 — 2026-10-25

Stage 1 is implemented locally: WooCommerce → **Nova Poshta registry**, outgoing,
incoming, customer returns, supplier purchases/returns and internal transfers.
Registry TTNs do not require Woo orders. 0.10.0 was subsequently observed on
production on 25.10.2026, followed by the monthly fix 0.10.1.
The supported history start is **2026-06-01**.
Manager steps: [registry guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-registry).

### Ownership, installation and access

`src/Registry/{Schema,Record,Store,Carrier,Folio,Service}.php` owns the read model;
`Admin/RegistryPage.php` and `assets/registry.{js,css}` own the private manager UI.
Both `manage_woocommerce` and `manage_pnpm_shipments` are mandatory for the page
and every AJAX command; nonce is required. No public REST route or customer view.
English msgids have UK/RU PO/MO translations, including inline expandable help.

After an independently authorized deployment and private database backup, an
administrator with `manage_options` initializes the five InnoDB tables using the
page button. Merely loading updated code does **not** migrate production:
`{prefix}pnpm_registry`, `_observations`, `_links`, `_audit`, `_batches`.
Option `pnpm_registry_schema=1` records the installed schema. The existing
`pnpm_shipments` lifecycle and Woo/Folio documents remain unchanged. No new API
secret is needed: reads reuse the server-only NP key and the existing Java proxy.

### Import, data and coverage

- `InternetDocument.getDocumentList`: explicit overall range, maximum 366 days,
  split into calendar-month requests in 0.10.1 (0.10.0 requires manual splitting),
  `GetFullList=0`, sequential `Page`, up to 100 records. Each page is read,
  previewed and explicitly saved. Only then is **Read next page** available.
  Continue through a confirmed empty page of every month, not merely a short page. Adjacent-page
  duplicates stop the import rather than silently claiming completion.
- The period filter is NP's shipment date, with document creation as fallback
  according to the official portal re-read on 25.10.2026. It is not a filter for
  every tracking event. The API does not promise retention back to June.
- A known incoming/outgoing TTN can be read with `TrackingDocument.getStatusDocuments`;
  an optional 380-format sender/recipient phone is used only in that request.
  Wrong/missing TTN, missing status, HTTP/business failure do not change saved facts.
- CSV uses the site's explicit UTF-8 semicolon template, up to 100 rows / 256 KiB:
  `ttn;date;sender;recipient;origin;destination;payer;delivery_cost`.
  It is **not** advertised as a universal NP export parser. Blank cost is null,
  supplied cost is unverified. Old inaccessible TTNs can have a manual reference
  with manager evidence; this is not carrier verification.
- Full safe row responses are retained as source-labelled observations, including
  available payer, addresses, weights, fees, COD and status fields. Keys, tokens,
  passwords, URLs and URL-bearing values are excluded. Unchanged responses are
  deduplicated per source; changes, including a return to an older state, remain.
  Carrier dates remain raw source fields; observed/recorded times are UTC.
  Listing latest 100 observations and 30 import confirmations does not delete older
  database evidence. Unknown values never become zero or proof of payment.
- Current observations are collected on explicit reads, **not** scheduled polling.
  No all-incoming discovery endpoint or full historical event feed was verified.
  Account pages, known-TTN tracking, CSV and manual references are distinct scopes.
  An empty page does not certify complete incoming coverage. Match June onward
  against the business cabinet/export after deployment; record missing periods
  and account roles before calling the backfill complete.

### Confirmed Folio associations

Classification and links are manager-controlled, never inferred from a name,
phone or tracking status. Since 0.10.7, an EXPENSE may stand alone; an ACCOUNT is
optional. A unique account matched from its basis is offered in the same preview. Incoming purchases use
RECEIPT; returns have explicit RETURN references and an optional original TTN.
Multiple document links per TTN are supported; this is not a cost allocation.

API verification reads the existing `/admin/folio/customer-documents/{type}/{id}`
through `pc_folio_documents_java_get`: exact type, internal ID, printed number,
date, partner and non-return state must match for ACCOUNT/EXPENSE. Only header
evidence is retained. The separate 0.10.7 basis lookup offers exact account matches;
the manager confirms the association in the preview. RECEIPT reads the existing
`/admin/folio/receipt-catalogue` by exact date/warehouse/ID. It verifies the accounted,
non-return receipt header; this API does not return the supplier, so manager
evidence is still required (`api_header_manual_party`). The original manual-link path requires no new Java deployment or
MSSQL write is part of this change; unavailable endpoints fail visibly.

Unsupported return documents and offline records use explicitly selected `manual`
verification, printed number/date/partner/warehouse, optional internal ID and a
reason of at least 10 characters. This label must never be promoted to API verified.
Identity uses Paint_Ua + document type + internal ID, or the full manual composite.
Links record actor/time/evidence. Revoking retains audit; revoke related expenses
before their account. Existing active links block a partner/direction change.

### Concurrency, safety, release and rollback

Previews live in private DB staging for 10 minutes, bound to actor and (for NP)
an opaque server-side key fingerprint. Expired staged payloads are erased on the
next registry command; final observations and audit remain. Preview/edit/confirm
are separate. Edits invalidate browser preview; record revisions reject stale
classifications and Folio links. Confirmation, observations and its durable result
commit atomically under row locks and `lavka_ecosystem_lock`. Retrying the same
confirmation returns that result. A storage/audit error rolls back all writes.
Unknown network outcomes are never auto-retried by the UI: reload and inspect;
deliberate confirmation of the same token is idempotent.

Reopening the page loses the browser's continuation token: review saved page
evidence and restart the period; existing TTNs/unchanged observations deduplicate.
Carrier observations never change confirmed links, Woo orders, stock, lifecycle
claims, receipts or customer addresses, and never send email/Telegram or create TTNs.
Fees are not yet included in margin; purchases need a later verified allocation
and exclusion of shipping already included in Folio cost. Automatic linkage on
TTN creation, reusable checkout addresses and scheduled updates are next stages.

Rollback restores the previous plugin files; retain registry tables for recovery,
do not drop/restore over newer manager evidence. Private snapshots contain personal
data and belong in normal protected database backups, not uploads or Git.

Local acceptance: 48 synthetic integration checks with a fake API key, all carrier
and Java HTTP mocked, mail blocked, disposable table prefix removed in `finally`:

```sh
php /usr/local/bin/wp --require=wp-content/plugins/paint-nova-poshta-multishipping/tests/registry-bootstrap.php eval-file wp-content/plugins/paint-nova-poshta-multishipping/tests/registry-local.php
```

Coverage includes repeat confirmations, source deduplication, changed responses,
incoming/returns, account + expense retention, receipt supplier limitation, stale
revisions, actor/account/expiry guards, malformed dates/CSV, carrier failures,
wrong TTNs/partners, rollback on observation/audit failure and private rendering.
This is local acceptance, not proof of real historical API completeness.

## Recipient directory verification 0.9.3 — 2026-10-18

Official `CounterpartyGeneral.save` examples omit contact Phones. 0.9.1/0.9.2
incorrectly required it in that response; their mocks invented it. 0.9.3 persists
minimal recipient/contact Refs before a separate `Counterparty.getCounterpartyContactPersons`
read. Only the exact returned contact Ref can match. First/last names and phone,
plus supplied patronymic, must match; this is not a global phone-owner lookup.
Read up to five documented pages (100 contacts/page); missing/ambiguous contact,
page limit, provider failure or mismatched fields fail closed before document save.
Audit/response store safe issue codes, not received personal data or raw errors.
The manager panel translates the reason; legacy records disclose missing diagnostics.

### Administrator recovery, never a create retry

`ShipmentLifecycle::recoverRecipient(orderId, shipmentId, refs, rowHash, apply=false)`
is CLI-only and requires `manage_options` plus both shipment capabilities. There is
no public/AJAX recovery endpoint. Scope is ONLY `np_recipient_mismatch`, no TTN/Ref,
and a recipient-only claim/audit without any document-phase event or payload refs.
Unknown/creating/rejected outcomes cannot use it. Persisted contact Refs cannot be
replaced. For legacy missing refs, an operator must supply the uniquely reconciled
existing pair from the same account; never call save to discover them.

1. Obtain separate owner authorization; back up the exact row and events privately,
   outside web-root. Verify ecosystem/order locks, current actor capabilities and
   row hash. Read-only reconcile the intended contact against the saved person.
2. Run with `apply=false`: unchanged order fingerprint, current sender/points and
   fresh exact-contact identity must pass. No carrier writes or local state change.
3. With the same hash, run `apply=true`; checks run again under the order lock.
   One atomic transition/audit sets `np_recipient_ready` and stores the verified pair.
   Never reset to `manager_draft`, delete audit, overwrite preparation or change Woo.
4. Reload the manager screen. Names are frozen. Fresh preview and explicit consent
   are still required; the later create command reads the contact again and issues
   only the document save, never a second recipient save. It records a durable
   document-phase event before HTTP. Unknown document outcomes remain non-retryable.

Rollback code using the scoped deployment archive; do not restore shipment rows
after any later carrier action. Older code will lock `np_recipient_ready`, which is
safer than a draft reset. A database rollback needs its own current-state review.
Fixtures use a save response WITHOUT Phones and cover missing/mismatched directory
data, paging, reference persistence, read failures, admin/stale/audit gates, legacy
reconciliation, frozen UI and document-only continuation. All fixture HTTP/mail is
intercepted. Real TTN/PDF/email acceptance is not implied by these tests.
Local acceptance: 195 lifecycle checks, 40 preparation checks, 22 pacing checks,
30 point-directory checks and 41 checkout checks passed. Recovered-state UI uses
read-only names and does not show the draft-only instruction to enter another person.

Production, 2026-10-18: owner-approved plugin-only deploy (code `f50f3ee`, UI
clarification `617f02c`) from a clean server checkout, after scoped dry-run and a
verified private plugin archive. Fresh runtime reports 0.9.3. One exact intended
contact matched by name and phone in the account directory. After a private row/
audit backup, recovery preview passed six read-only requests without changing the
row. Separate authorized apply repeated the checks, recorded one audit event and
set `np_recipient_ready`; settings and sender mappings stayed unchanged. Carrier
writes and mail were blocked in both operator commands. No real TTN was created.
Comparison with the private backup confirmed only status, response snapshot and
updated timestamp changed, with exactly one audit event added. Browser reload
showed the recovered notice and frozen names; live preview succeeded and enabled
the unchecked consent control. Desktop and synthetic 390px layout were inspected;
the synthetic checkbox enabled creation. Production consent/create was not clicked.

## Request pacing 0.9.2 — 2026-10-18

Confirmed production failure: HTTP 200 / success=false / errorCodes 20000401501,
`To many requests` during the second exact point lookup. A valid preview and unchanged
row can still fail this fresh pre-create read. This is not a contact mismatch.
`ApiRequestThrottle` serializes JSON transport per site/API-key with a MySQL named
lock (2-second acquisition limit) and a shared 10-second transient reservation.
Requests start at least 1.1 seconds apart; rate limits impose a 2-second cooldown.
These are conservative application choices, not a documented carrier quota.
An explicit read-method allowlist permits one retry ONLY for this rate error or
HTTP 429. Other errors and unknown methods are single-attempt. All mutations,
including recipient save and document save, remain single-attempt; PDF transport
is unchanged. No new automatic notification or durable create retry exists.

Fresh sender/point validation is retained; the limiter does not reuse stale limits
or weaken the row/plan fingerprint. Busy/rate errors before the claim explicitly
say creation was not started. After a claim, existing unknown/locked recovery
rules remain unchanged. Failure to lock or persist the reservation prevents HTTP.
Only a hash of the site/key and a timestamp are stored, never request/recipient data.
Other installations using the same carrier key are outside this site's limiter.

Tests: standalone `tests/api-rate-limit.php` (HTTP 429 + business code, retry bound,
no save retry, spacing/shared timestamp, lock/persistence failure and release),
plus local intercepted lifecycle tests for pre-claim rejection and rate recovery.
Operator instructions: [manager guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-preparation).
Rollback: restore the prior plugin files from the deployment backup; do not reset
shipment rows, change mappings or enable/disable write gates as part of rollback.

Production acceptance, 2026-10-18: plugin-only deployment of code commit `6f8b6a0`
after a verified private archive outside web-root. Runtime reports 0.9.2. A guarded
read-only preview followed immediately by the same fresh compilation used before
creation completed 11 carrier reads, with minimum measured start spacing 1.099 s
(measurement/rounding tolerance) and zero rate errors. Preview row hash, plan hash
and strict payload comparison all matched. Shipment row, event count, settings
and sender mappings remained unchanged. The browser preview also succeeded and
enabled the unchecked confirmation box; the new inline help was visible. No
recipient/document save, real TTN, PDF printing or email was executed in this check.
This verifies the pre-create path, not end-to-end carrier creation acceptance.

## Manager lifecycle 0.9.1 — production gates enabled 2026-10-18

Production runtime checked on 2026-10-18: active 0.9.1, API key configured, both
write gates enabled by explicit owner approval. Fresh PHP process confirmed
`writesEnabled() === true`; unrelated option values stayed unchanged. Configuration
and options were privately backed up outside web-root. This was a configuration
operation, not a code deploy, real TTN, PDF or email pilot. Local gates remain off.
Reload the order and run a fresh preflight before confirming creation. Operator
instructions and narrow disable/rollback: manager guide `#np-preparation`.

The existing-order PCOE workspace supports saved preparation → carrier preflight →
explicit per-warehouse TTN creation → private PDF (document, A4 or Zebra marking) →
explicit service email to the **order billing email**, not the dropship recipient.
No automatic email on save/create, no stock/payment/profile updates and no automatic
Woo status transitions. Created means prepared, not physically handed over.

Scope: private-person recipient with confirmed Ukrainian first/last names and
optional patronymic, branch drop-off to branch/locker, Cash carrier payment,
reviewed COD for a single origin (0.11.0) or eligible multiple origins (0.20.0).
Courier destinations, origin lockers and NonCash carrier payment fail closed.
`RecipientIdentity` suggests structured order shipping/billing names, then customer
card names, only when the saved recipient name and normalized phone match. Never
split a free-text full name, overwrite a dropship recipient, or update a profile.
The saved recipient phone is visible beside the editable suggested names.
Before document save, separately read contact FirstName/LastName/Phones and any supplied
MiddleName must match. Missing/different fields lock as `np_recipient_mismatch`:
the recipient may exist, but no TTN is requested. No retry/reset UI; 0.9.3 adds the
admin-only reconciliation above. This compares
the specific response, not ownership in a global phone registry.
One TTN per saved physical warehouse; multiple boxes at branches, one at lockers.
Preview refreshes sender ownership/contact/phone and exact point directories, checks
known bounds plus stricter locker limits, computes declared goods value after
discounts with proportional item tax (ceil UAH, minimum 1), and requests a boxed
carrier estimate. Missing bounds are unknown, never unlimited; the manager must
verify them, payer and subsidy. The estimate is not the final carrier invoice.

`ShipmentLifecycle` uses the same PCOE named order lock as preparation. A 5-minute,
manager-bound preview token binds the row and whole-order fingerprint. Both write
gates remain required: `PNPM_ALLOW_REAL_TTN === true` and settings writes_enabled=yes.
Code defaults do not enable them; the production enablement is recorded above.
A committed `np_creating` claim and audit precede
CounterpartyGeneral.save and InternetDocumentGeneral.save. Exact final payload is
stored without the API key before the second write. Validate success plus Ref/TTN;
warnings with a valid success do not trigger another save. `np_created` repeats
return the existing TTN. Unknown transport/result/storage failure and rejected
documents stay locked (`np_creating`, `np_unknown`, `np_rejected`): no automatic
retry or status reset. An administrator must reconcile the carrier account manually;
there is no recovery UI yet. The first attempt freezes preparation, including after
failure; subsequent warehouses require the unchanged plan.

PDF uses a POST nonce, both manager capabilities and exact order/owned shipment,
fixed carrier host/path, no redirects, timeout, 10 MiB cap, PDF MIME/signature and
private no-store response. External customer TTNs never use this print transport.
Secret-bearing carrier URLs never appear in HTML, JSON, emails or our logs.
Email persists a claim before transport under the order lock; all accepted/failed/
unknown outcomes prevent automatic resend. Accepted is **not delivered**. Service
mail is independent of advertising opt-outs. Telegram, new tracking polling,
customer shipment dashboard, cancellation and automatic reconciliation remain open.

Tests: `tests/shipment-lifecycle-local.php`, run using its narrowly scoped
`--require=.../tests/shipment-lifecycle-bootstrap.php` CLI bootstrap. Only that local
fixture process has fake credentials/write flags; every HTTP/mail is intercepted,
synthetic rows cleaned in finally. Preparation and existing checkout tests remain
separate. See the final verification below and the [contract review](../../../docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md).
Help canonical/operator recovery: [manager guide](../../../docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-preparation).
Code, UK/RU UI/help and skill invariants are updated together. No migration/options,
customer notice or deployment was performed. One separately authorized live
recipient-only save on 2026-10-18 accepted empty MiddleName and returned both Refs;
no real TTN was created. Roll back code
only; never remove shipment/audit records to permit another carrier save.

Verified locally on 2026-10-18: 64 lifecycle fixture checks, 40 preparation checks,
30 point-directory checks, 41 delivery checks and TTN normalizer passed. All NP
PHP files and changed JavaScript pass syntax checks; scoped manager-help UK/RU
canonical parity and documentation-impact checks pass. Standalone skill validation
could not run for 0.9.1 because the local Python runtimes lack PyYAML; reference
links were checked by the documentation validator. Browser fixture inspection
(desktop and 390 px iframe) confirmed translated autofilled fields and optional
patronymic; lifecycle checks cover separate confirmation before
creation, invalidation after name edits, three print formats and per-warehouse
email state. This is mocked/local verification, **not carrier or production acceptance**.

## Historical preparation-only stage 0.8.2 (superseded by 0.9.0 above)

The existing-order PCOE workspace now has an order-only recipient/packaging panel,
explicit fresh confirmation import, save and preview. This is **not the complete
create/print/track/notify release**. `Create TTN` is disabled, regardless of write
flags; there is no new carrier mutation route, scheduler or notification hook.

`ManagerPreparation` persists `source=store_api,status=manager_draft` in the existing
shipment tables with the stable order/location idempotency key. The request snapshot
is a typed `manager-preparation-v1` draft, **not an InternetDocument payload**.
All warehouse rows, item allocations and private audit events commit in one InnoDB
transaction, under the same per-order named lock as PCOE. Failure rolls back; stale
revisions reject repeat writes. No profile/address/stock/payment changes. Existing
external or non-draft shipments block preparation, including mixed-source orders.
Child orders must use the original; missing allocations and refunds fail closed.
The manager's profile never determines the customer's COD policy. Multi-origin COD
requires a verified allocation and explicit profile permission (0.20.0). Single-origin collection
requires an explicit amount and return service saved with the order payment basis,
then a fresh carrier preview and separate creation confirmation (0.11.0).

The preview validates local typed fields and mapping completeness, but does not
approve packed-point compatibility, final tariff, sender ownership or subsidy/payer
settlement. These remain mandatory preflight checks before real creation. No draft
is exposed as a created TTN in the customer account; existing external TTN display
is unchanged. Audit records actor/time, reviewed fields and snapshot hashes, not
recipient values in logs. Access requires manage_woocommerce and
manage_pnpm_shipments. No migration, option changes or deployment performed.

**Contract review, 2026-10-18:** the [official developer portal](https://developers.novaposhta.ua/)
is accessible in the user's Chrome tab; the earlier HTTP 403 is no longer an access
blocker. Save, string-recipient, locker, marking, tracking and document-list pages
were read without executing API requests. Verified fields, conflicting official
examples and remaining checks are recorded in the
[shipment contract review](../../../docs/api/NOVA_POSHTA_SHIPMENT_CONTRACT.md).
This does not enable creation or replace implementation tests. Remaining work:
verified payload/compiler and sender/recipient preflight, durable create claim plus
unknown-outcome reconciliation, authenticated PDF proxy, shipment tracking/customer
view and idempotent email/linked-Telegram outbox. Creation means prepared; only
carrier-confirmed physical acceptance means dispatched. Service-channel settings
apply, advertising opt-outs must not. None of these notifications are implemented
by saving a manager draft.

Recipient phone is required for a new Nova Poshta order (including a customer-provided TTN). Classic checkout uses the recipient’s shipping phone when shipping to a different person and the billing phone otherwise. A manager can supply the missing number on an older order in shipment preparation. Preview and save return a field-specific error and a link to the input. After a transport failure, reload the order and check its saved state before retrying.

Local check: `tests/manager-preparation-local.php` via WP CLI, HTTP/mail intercepted,
synthetic order/customer/approval rows deleted in finally. Covers two origins/split
line, multiple boxes, stale revision, atomic rollback, external/locked protections,
capabilities, unchanged profile, COD and fresh/stale confirmation. Workflow and
safe recovery: `docs/MANAGER_CUSTOMER_GUIDE_UK.md#np-preparation`. UK/RU help updated;
publication awaits deployment. Roll back code only; preserve saved drafts/audit.

Verification: 40 local DB checks, 40 desktop/mobile manager fixture checks, 54
shared checkout UI checks, 30 directory checks, 41 delivery checks, TTN normalizer,
20 approval checks and the scoped manager-help UK/RU canonical-parity check passed.
PHP/JS syntax, skill validator and documentation-impact checks passed. Full manager
help test still finds two pre-existing `mailings` canonical-text mismatches,
confirmed unchanged from HEAD; the new `--np-preparation` mode checks this section
without weakening the default full check. No production acceptance claimed.

Окремий WooCommerce-плагін прямої інтеграції з офіційним API Нової пошти для багатоскладських замовлень Paint/Lavka.

## Попередній checkout-етап 0.8.1 (історія)

Версія `0.8.1` залишає в налаштованому checkout НП та безкоштовний самовивіз для одного складу; доставку перевізнику не додає до оплати товарів. Показує поріг покриття базового тарифу з політики ролі клієнта. Збережені клієнтські ТТН, менеджерська обробка та доставка в листах залишаються доступними. Створення реальних ТТН нашим API залишається вимкненим.

Уже реалізовано:

- HPOS-сумісне завантаження плагіна для WooCommerce 11;
- власні таблиці відправлень, товарних рядків, аудиту та приватних документів;
- ключ API лише з `PNPM_NOVA_POSHTA_API_KEY`, без збереження у WordPress та без показу в HTML;
- окрема сторінка Лавка → Лавка: налаштування → Лавка: Нова пошта;
- read-only перевірка офіційного API;
- read-only завантаження бізнес-відправника, адрес і контактних осіб з Нової пошти;
- зіставлення кожної Stock Location із зареєстрованою адресою відправника;
- окремий пошук і вибір точного відділення або поштомата, куди склад самостійно здає посилки;
- діагностика фактичного розподілу товарів за `_slw_data`, включно з поділом кількості одного рядка між складами;
- fallback `_stock_location` лише для старих замовлень без `_slw_data`;
- окрема сутність shipment, таблиця її товарного складу та глобальний захист від дубля номера ТТН;
- нормалізація текстового номера й офіційного tracking-посилання до канонічного 14-значного номера;
- подвійне блокування будь-яких API-операцій запису.
- окремі профілі оплати доставки для роздрібних покупців і партнерів/оптовиків;
- зіставлення Woo-ролей із профілем доставки;
- поріг суми замовлення та окремі правила нижче/вище нього: без компенсації, повна оплата магазином, фіксований бюджет, відсоток від товарів або від доставки;
- окремий платник для основного тарифу, оголошеної вартості, кур'єрського забору, адресної доставки, поштомата, пакування та додаткових складських посилок;
- окремі дозволи COD для однієї та кількох посилок і правило сплати комісії.
- окремий спосіб доставки WooCommerce для класичного checkout;
- пошук населеного пункту, відділення або поштомата через офіційні read-only довідники Нової пошти;
- адресну доставку кур'єром із використанням стандартних адресних полів checkout;
- розрахунок окремої посилки для кожного фактичного складу, включно з поділом кількості одного товару;
- показ покупцю кількості посилок, повної вартості перевізника та внеску магазину;
- застосування роздрібної або партнерської політики оплати доставки й обмеження післяплати;
- збереження у замовленні знімка одержувача, тарифів, розподілу посилок і політики.

## Подвійний запобіжник реальних ТТН

Запис у Нову пошту можливий лише коли одночасно:

1. внутрішня настройка `writes_enabled` дорівнює `yes`;
2. у `wp-config.php` явно визначено `PNPM_ALLOW_REAL_TTN` як `true`;
3. конкретна дія отримала окреме підтвердження оператора.

У версії `0.6.0` немає UI для ввімкнення першого пункту і немає реалізації створення ТТН. Збереження клієнтської ТТН змінює тільки локальний запис.

## Налаштування відправників складів

1. Відкрити Лавка → Лавка: налаштування → Лавка: Нова пошта.
2. Переконатися, що read-only перевірка API успішна.
3. Натиснути «Завантажити відправників з Нової пошти».
4. Для кожної Stock Location вибрати бізнес-відправника, зареєстровану адресу, контактну особу та перевірити телефон.
5. Якщо склад сам здає посилки, знайти за номером або адресою і вибрати точне відділення чи поштомат Нової пошти. Якщо потрібен забір кур'єром, вибрати відповідний тип відправлення; окрема точка передавання тоді не потрібна.
6. Заповнити зрозумілу покупцю назву складу, увімкнути рядок і зберегти налаштування.

Статус рядка має стати «Готово». Для самостійного передавання він неможливий без конкретної точки Нової пошти. Вимкнені склади не використовуються для побудови відправлень. Технічні Ref залишені у згорнутих блоках лише для діагностики.

## Політика оплати доставки

На цій самій сторінці налаштовуються два профілі: роздрібний і партнерський. Ролі `partner`, `opt`, `opt_osn` та `schule` початково віднесені до партнерського профілю; `guest`, `customer`, `subscriber` та `internet_client` — до роздрібного. Призначення можна змінити в адмінці.

Для кожного профілю задається поріг суми товарів після знижок і правило бюджету магазину нижче та вище порога:

- покупець сплачує все;
- магазин сплачує вибрані складові повністю;
- фіксований бюджет у гривнях;
- бюджет як відсоток суми товарів;
- бюджет як відсоток вибраних складових доставки;
- необов'язковий максимальний внесок магазину.

Кожна складова має власного платника: покупець, магазин або спільна оплата в межах бюджету магазину. Це дозволяє, наприклад, залишити базовий тариф покупцю, але оплатити магазином другу посилку, яка виникла через внутрішнє розділення складів; або спрямувати на доставку до 3% суми товарів.

Початкові значення 0.8.0 за погодженими умовами: до 1200 грн включно все сплачує
одержувач; строго понад 1200 грн базовий тариф кожної посилки покриває магазин,
страхування та додаткові послуги — одержувач. Поріг рахують із суми товарів після
знижок у shipping package. COD для однієї посилки дозволено, для кількох складів —
вимкнено за замовчуванням. Збережена політика `pnpm_delivery_policy_v1` має пріоритет над defaults
і автоматично не перезаписується. На deploy обов'язково звірити обидва профілі:
поріг 1200, нижній рівень customer, верхній store без cap, base_transport та
extra_shipments — budget, решта — customer. Збережені індивідуальні правила
потребують окремого погодження, а не автоматичної міграції.

## Класичне оформлення замовлення

Плагін реєструє зональний спосіб доставки `pnpm_nova_poshta` та один раз додає його до наявної зони доставки України. На сторінці WooCommerce -> Налаштування -> Доставка треба переконатися, що спосіб «Доставка Новою поштою» увімкнений у потрібній зоні.

НП доступна до вибору міста. Покупець обирає населений пункт і спосіб отримання:
відділення, поштомат або кур'єр. Тариф показується як орієнтир окремої оплати НП:
Woo shipping cost завжди 0, не додається до оплати товарів. Ознака
`pnpm_payment_collection=carrier` і покриття базового тарифу зберігаються у shipping
item, деталі — `_pnpm_checkout_quote`. При безкоштовному базовому тарифі текст
явно залишає страхування і допослуги за одержувачем. Грошове відшкодування або
створення ТТН цим кодом не виконується; менеджер застосовує збережену політику
під час оформлення перевезення.

З 0.20.1 при підтвердженні ручного вибору відділення чи поштомата в класичному
оформленні виконується окремий запит `Address.getWarehouses` за `CityRef` та
`Ref` без кешу пошуку. Перевіряються назва, тип, робочий стан і дозвіл на вибір.
Якщо дані змінилися, покупець має вибрати пункт повторно. При збої довідника
оформлення зупиняється до повторної перевірки. Вибір у сесії залишається.
Перевірений пункт діє лише в поточному запиті. Перед збереженням він має
збігатися з одержувачем у сесії й розрахунку. Для адресної книги діє її власна
перевірка. Перерахунок ціни не запитує довідник пунктів.

На окремому локальному WooCommerce з HPOS, доменом `.invalid` та ключем
`synthetic-test-key` виконайте `wp eval-file tests/checkout-points-local.php`
з каталогу плагіна. Тест перехоплює HTTP і пошту, створює та видаляє тестові
замовлення. Використовуйте лише одноразову тестову базу.

Вага каталогу Lavka історично часто записана у грамах у полі ваги WooCommerce.
Початковий режим — грами. Якщо хоча б один товар не має ваги, checkout не запитує
тариф за резервною вагою і не показує вигадану суму. Помилка тарифного API також
не блокує окрему оплату перевізнику. Помилки розподілу/налаштування складів і
незаповнена адреса НП залишаються блокуючими. Оцінки на сторінці погодження
документів зберігають свій попередній контракт та попередження про резервну вагу.

`Shipping/CheckoutRates.php` працює лише для українського package з доступним
`pnpm_nova_poshta`. Залишає тільки цей спосіб та власний самовивіз: старі тарифи
можуть мати довільний ID, зокрема `flat_rate`, тому deny-list не достатній.
Окремий варіант клієнтської ТТН у цьому checkout також не показується; збережені
ТТН та менеджерські операції не змінюються. Налаштування зон не видаляються.
Самовивіз додається лише за повного розподілу товарів на одну location;
ID складу зберігається у shipping meta. НП є початковим вибором, явний вибір
клієнта зберігається. Версія/ролі/політика входять у hash кешу shipping package.

Підпис НП показує поріг поточного профілю (retail/partner) строго «понад», якщо
політика справді покриває весь базовий тариф без ліміту. Часткову/лімітовану
компенсацію не рекламує як безкоштовну. Після досягнення порогу підпис повідомляє,
що базовий тариф покриває магазин. Самовивіз називає склад розподілу, а не місто
одержувача; для вибраного самовивозу приховано Woo destination/address calculator.
За адресної доставки показано попередження про дорожчу доставку та можливість
вибрати відділення вище. Без фіксованої суми доплати:
[офіційні тарифи НП](https://novaposhta.ua/shipping-cost/?language=uk).
Версія 0.8.1 інвалідує старі session rates; старий вибір замінюється НП.

Локальна перевірка 18.10.2026: 41 standalone перевірка shipping/policy, 12 перевірок
реальних Woo-класів, 80 браузерних перевірок 390/1280 px на реальних PHP-шаблонах
і перекладах з mocked directory API. Окремо перевірено живий `paint.local`:
guest cart, два методи, перемикання самовивозу, попередження address/branch та
ширину checkout. Тестову корзину очищено, замовлення/оплати/ТТН не створювалися.
Новий код, канон та MU-справка підготовлені локально; production очікує deploy.

Deploy: наявний плагін + MU-справка і переклади, без нових плагінів та схем.
Перевірити на цільовому сайті наявність увімкненого `pnpm_nova_poshta` у зоні,
зіставлення складів та політику. Якщо власний метод не налаштовано, legacy не
вимикається мовчки. Rollback: повернути попередній код і оновити shipping cache;
збережені замовлення не перераховувати. Production цим завданням не змінюється.

Перевірки 0.8.0: `php tests/checkout-delivery.php`, `php tests/point-directory.php`,
local `tests/point-card-fixture.php` + `tests/point-card-ui.cjs` (desktop/mobile).
Тести не створюють реальні замовлення, оплати чи ТТН.
Перевірено локально 16.10.2026: 28 standalone перевірок доставки, 8 перевірок
реальних Woo-класів (`wp eval-file tests/checkout-delivery-local.php`),
30 перевірок довідника та 48 браузерних перевірок при 390/1280 px.
`PNPM_POINT_FIXTURE_DIR` додає до локального тесту HTML реальних Woo-labels для
4,00 / 1200,00 / 1200,01 грн і самовивозу. API у тестах перехоплено; повне
production-оформлення та живий тариф НП не перевірено. Канон оптової довідки
і код «Як замовляти» оновлені, публікація очікує deploy.

Checkout виконує лише read-only виклики `searchSettlements`, `getWarehouses` і `getDocumentPrice`. Він не створює, не змінює і не видаляє ТТН.

## Пошук за номером у замовленні й адресній книзі (0.21.1)

Для одержувача `searchRecipientPage` перетворює `10`, `№ 10` та `#10` на
`№10` перед викликом `searchPage`. На кожній сторінці перевіряє поле `Number`
і ставить точний збіг перед іншими номерами з тим самим початком. Збіг лише
з вагою або номером будинку не потрапить до результатів. Для адреси введіть
також назву вулиці. Пошук за адресою, перегляд без запиту, вибір пункту
відправника, ліміти та повторна перевірка перед оформленням залишаються без змін.

Перевірка без мережі — `php tests/point-directory.php`. Після оновлення в Києві
порівняйте результати для `10` та `№10` і пошук за вулицею з номером будинку.
Для перевірки достатньо відкрити список. Замовлення не надсилайте.

## Пошук і картка точки — 0.7.0, локально 2026-09-26

`WarehouseDirectory::searchPage` виконує один bounded `Address/getWarehouses` запит на сторінку (50 сирих рядків). `nextPage` розраховується до фільтрації branch/postomat, за `info.totalCount` або повною сирою сторінкою, якщо total відсутній. Порожня відфільтрована сторінка не завершує пошук. Кнопка продовження дає доступ до наступних сторінок; порожній query дозволений. Межа page 1–10000 захищає від некоректного вводу. Дублікати Ref усуваються в межах сторінки й у браузері між сторінками. Старий `search()` зберігає контракт першої сторінки для sender settings; цей етап змінює саме клієнтський checkout.

Whitelist картки: `PlaceMaxWeightAllowed` → одна коробка, `TotalMaxWeightAllowed` → усе відправлення, `MaxDeclaredCost` → оголошена вартість; `ReceivingLimitationsOnDimensions` та `SendingLimitationsOnDimensions` не змішуються, порядок Length/Width/Height. Schedule/Reception/Delivery показуються окремо. Нуль, відсутнє, від'ємне або нечислове значення — unknown, не unlimited. Немає універсальних hardcoded 20/30 кг. `Working` і відсутність `DenyToSelect=1` дозволяють вибір; інші/невідомі статуси показуються без збереження вибору. Це довідникова доступність, не перевірка поточних годин.

Кеш сирих сторінок v2 — 15 хвилин, помилки не кешуються. Перезавантаження відновлює картку окремим `pnpm_recipient_point` AJAX із exact Ref та перевіркою CityRef/типу; клієнт не передає власні ліміти. Обидва endpoint перевіряють nonce, ключ залишається на сервері. JS скасовує застарілі відповіді, очищує картку при зміні міста/типу/тексту, показує retry при помилці. Значення API вставляються тільки як текст. Оптова контекстна справка — `#np-point-limits`, лише дозволеним ролям.

Прямі read-only відповіді офіційного API 2026-09-26 підтвердили exact Ref, totalCount, поля маси/габаритів/графіка й MaxDeclaredCost поштомата. Портал developers недоступний через інструмент перевірки; не трактувати довідник як повний перелік юридичних/товарних правил. Джерела: [офіційна інтеграція](https://novaposhta.ua/for-business/cooperation/integration/), [актуальні умови](https://novaposhta.ua/help/). При rate-limit показується помилка й явний повтор, без нескінченних автоматичних запитів.

Перевірка реального пакування/об'ємної ваги/придатності замовлення, авторитетна повторна перевірка точки при submit, зміна тарифу і старого способу `novaposhta` — поза цим етапом. Картка прямо попереджає про це. Дані замовлень, shipping zones і write-флаги не змінюються; міграції немає. Deploy окремо; rollback — попередній код, кеш v2 сам спливає. Production 0.7.0 не розгорнуто.

Тести: `php tests/point-directory.php` (без БД/мережі); `wp eval-file tests/point-card-fixture.php` з `PNPM_POINT_FIXTURE_DIR` у local, потім `PLAYWRIGHT_MODULE=/path/to/playwright node tests/point-card-ui.cjs /path/to/fixture-dir`. Фікстура використовує реальний PHP/JS/CSS, віртуальну оптову роль і mocked API; це не E2E оформлення production-замовлення.

Перевірено: 30 standalone перевірок довідника і 40 браузерних перевірок при 1280/390 px; HTML-значення, застарілі відповіді, помилки/retry, зміна міста/типу, відновлення картки та оптове контекстне посилання. Горизонтального переповнення немає. Регресія: 42 external-TTN перевірки, 21 перевірка листів і normalizer — успішно; HTTP/mail перехоплені, тестові замовлення видалені.

## Наступні етапи

1. Незмінний shipment-plan після створення замовлення на основі фактичного `_slw_data`.
2. QR, штрихкод, PDF та зображення у приватному сховищі; текст/офіційне посилання вже приймаються на checkout.
3. Автоматичний polling та заміна/відкликання поданої ТТН з аудитом; ручна tracking-перевірка та підтвердження вже реалізовані.
4. Змішані замовлення: частина зовнішніх ТТН, частина створених нашим бізнес-акаунтом.
5. Окремо підтверджуване створення ТТН, друк та автоматичні повідомлення про зміну tracking-статусу. Перегляд клієнтських ТТН у кабінеті та звичайних листах замовлення вже реалізовано.
6. Action Scheduler для оновлення статусів та повторів лише read-only операцій.

## Бізнес-правила, які треба погодити

- чи може менеджер змінювати розподіл до першої ТТН;
- коли саме дозволяти кнопку створення реальної ТТН;
- які внутрішні назви складів можна показувати покупцю;
- дедлайн і правила заміни зовнішньої ТТН клієнта;
- хто друкує зовнішню маркировку;
- чи приймаємо реєстр ТТН у першій робочій версії.

## Зовнішня ТТН B2B-клієнта

### Доставка у листах (0.6.1)

`Email/DeliverySummary.php` додає блок після заголовка замовлення перед товарами у стандартних HTML/plain Woo-листах клієнту й менеджеру. Показує збережену назву доставки (також самовивіз/кур'єр), зареєстровані клієнтські ТТН, склади та стан перевірки. Читає локальні дані без API-запитів. План, який не вдалося зареєструвати, показує попередження менеджеру без удавано збережених номерів.

Дочірній Folio-заказ без власної доставки використовує `_folio_parent_order_id` або ранній `_folio_split_from_order_id`, лише після перевірки власника. Успадковані дані позначаються як усі склади початкового замовлення; посилання для клієнта веде до кабінету, для менеджера — до адміністративного замовлення.

Буферизація обмежена `emails/email-order-details.php` та `emails/plain/email-order-details.php` через before/after-template hooks; Woo-шаблони не копіюються. Для стороннього конструктора, який обходить ці шаблони, потрібен окремий адаптер. Вже надіслані листи не змінюються та автоматично не пересилаються. Локальний regression: `tests/email-delivery.php`, HTTP/mail заблоковані, синтетичні замовлення видаляються. Версія 0.6.1 ще не розгорнута в production.

Перевірено локально 2026-09-20: 21 email-перевірка (new order / processing / on-hold, HTML/plain, split, самовивіз, кур'єр, escaping, незбережений план), 32 перевірки external-TTN та normalizer. HTML-лист перевірено у браузері при ширині 390/900 px без горизонтального переповнення. Реальні листи не надсилались.

На checkout оптовик вибирає «Відправка за моєю ТТН Нової пошти». Доступ визначається спільним allow-list `pc_wholesale_customer_roles` (типово partner/opt/opt_osn/schule), а не тільки видимістю поля. Спосіб доступний для України та одного логічного Woo shipping package, який може включати кілька фізичних складів. Для кожного складу потрібен окремий номер; можна вставити повідомлення або офіційне tracking-посилання. Кілька різних номерів в одному полі відхиляються. Клієнт підтверджує розпізнані номери та показаний склад товарів.

Доставка у Woo — 0 грн. Це не безплатна послуга НП: платник і тариф визначені клієнтською ТТН. Наш товар оплачується окремо; Woo COD прибирається на checkout і сторінці повторної оплати. Відправлення має `source=customer_external`, `status=submitted`, без прав API edit/delete. Зовнішній COD не потрапляє в наші платежі/фіскалізацію.

`ExternalTtnCheckout` валідовує актуальний серверний `pc_alloc_plan` і зберігає `_pnpm_external_plan`. `ExternalShipmentStore` на `woocommerce_checkout_order_created` до запуску ФОЛІО записує весь batch в наявні InnoDB `pnpm_shipments/items/events`: per-order lock, транзакція, глобальний unique TTN. Помилка не пропускає оплату/обробку ФОЛІО. Повтор неоплаченого checkout допускає тільки ті самі номери/товари, переприв'язує нові Woo item IDs, не дублює відправлення. Зміна вже поданого набору блокується до втручання менеджера.

Кабінет показує номери та статуси тільки власнику/менеджеру. Після split записи залишаються в оригінальному замовленні: дочірні замовлення явно посилаються на весь список його відправлень. Немає автоматичного дублювання чи перепризначення ТТН дочірнім рахункам.

Кнопка менеджера викликає read-only `TrackingDocument/getStatusDocuments` без телефону клієнта. Зберігається тільки номерний код, публічний текст статусу і час. Підтвердження потребує checklist; статус НП має бути `1` (очікує передачі). Якщо API недоступне, потрібна ручна перевірка і примітка 10–500 символів. Інший доступний статус блокує підтвердження. Поточні кількості та `_slw_data`/`_pc_alloc_plan` звіряються з незмінним складом. Саме підтвердження не означає фактичну передачу НП. Інструкція менеджера: [операційний runbook](../../../docs/OPERATIONS_RUNBOOK.md#клиентские-ттн-новой-почты).

Перевірено локально 2026-09-20: normalizer та інтеграційні тести з блокуванням HTTP/mail. Read-only запит офіційному API з тестовим нульовим номером підтвердив маршрутизацію методу та помилку валідації номера; реальна клієнтська ТТН не запитувалась. Портал developers повернув 403. Production не розгорнуто й не перевірено.

Перед підтвердженням склад перевіряє фізичне місце відправлення, склад товарів, одержувача, платника, COD, оголошену вартість, вагу, габарити, кількість місць і маркировку.

Активація вже наявного плагіна/нова схема не потрібні. `pnpm_settings.external_ttn_enabled=no` приховує прийом нових ТТН, записи й перегляд залишаються. Production activation policy у manifest — `manual`. Відкат: вимкнути прийом і повернути попередній код; існуючі записи не видаляти. Для виправлення помилкової/скасованої ТТН звернутися до менеджера; UI заміни/видалення та автоматичне звільнення номера ще не реалізовані. Не використовувати старий номер у новому замовленні.

Тести (тільки local, синтетичні об'єкти видаляються):

```bash
php wp-content/plugins/paint-nova-poshta-multishipping/tests/manual-ttn-normalizer.php
wp eval-file wp-content/plugins/paint-nova-poshta-multishipping/tests/external-ttn.php
```

## Локальна перевірка

```bash
wp plugin activate paint-nova-poshta-multishipping
wp plugin status paint-nova-poshta-multishipping
```

Після активації відкрити Лавка → Лавка: налаштування → Лавка: Нова пошта. Без API-ключа read-only перевірка повинна показати зрозумілу помилку; створення ТТН відсутнє.

## Checkout recovery: absent external TTN plan

Verified 2026-09-22: `ExternalShipmentStore::submit()` treats missing/empty
`_pnpm_external_plan` as no external shipment and returns before acquiring a
database lock. Do not cast missing Woo meta to an array: `(array) ''` is `['']`,
not an empty array. Non-empty malformed plans are rejected before transaction
work using the existing checkout validation message. Ordinary delivery does not
require a customer TTN. The local `tests/external-ttn.php` suite covers empty
meta, malformed records, the ordinary checkout-created hook, real synthetic
multi-parcel persistence and idempotent retries; HTTP and email are intercepted.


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

Combined confirmation integration (2026-10-11): `DocumentShipmentBuilder` reads
`bundle.documents` as independent saved Folio account snapshots when no Woo order is
supplied. It maps each document warehouse to a sender, gives rows distinct composite
keys, and counts merchandise once. Accounts at the same physical location share the
existing shipment grouping. No live-stock allocation, carrier API contract or waybill
creation changes. Covered by PCOE `tests/approval-delivery.php`.
