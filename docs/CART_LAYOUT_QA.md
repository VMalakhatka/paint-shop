# Cart Layout Regression

Checked locally: 2026-10-07. Production not deployed by this task.

## Large wholesale cart and analytics preferences

Checked offline 2026-12-17. Run `php scripts/tests/wholesale-cart.php` and
`node scripts/test-wholesale-cart.cjs` with PHP, Playwright, Chrome, WP_JQUERY
and WP_WOO_CART. The PHP fixture runs the real allocation, row metadata and cart
update callbacks with an in-memory wholesale role and Woo adapters. The browser
uses those responses and the store scripts. No customer account, real prices,
database, shipping quote, payment or order submission is involved.

- 120 products across three warehouses. Verify the default and selected-first
  plans for 720 units, including 30 products unavailable at the first warehouse.
- Hold the first reply. Change rows 1, 60, 119 and 120, then select checkout once.
  Expect four serialized updates, 120 rows, 721 units, one checkout transition.
- At 320, 390, 768 and 1280 px test the center and both sides of checkout at
  four scroll positions before and after the totals fragment changes. The
  support checkbox starts clear. No analytics request occurs without consent.
- Confirm the same layout after deployment with the active theme and a permitted
  wholesale account. The synthetic timing is not a production benchmark.

### Single warehouse

Run `php scripts/tests/wholesale-cart.php --check-single` or the default suite.
On 2026-12-17 the original cap disagreed with the stock plan for 30 of 120
synthetic rows. The regression now expects zero mismatches after two passes.
The 30 empty locations retain their last confirmed quantities and empty plans.
A missing selection preserves all rows and blocks checkout. Positive stock
still uses the existing quantity adjustment. Check native edits, stale AJAX
edits, invalid quantities, quick-order deltas, the checkout error and removal
of the first and last blocked rows. Retail keeps its pinned location.

The browser suite uses the real warehouse switcher and Woo cart.js with
in-memory HTML responses. At all four widths it checks a stock change during
an edit with checkout queued, focus on the first warning and warehouse,
one form POST per switch, disabled fields omitted, and removal via ×.
Set `CART_HELP_SCREENSHOT` to an output PNG path to capture the Ukrainian
illustration from synthetic rows at 768 px. The active theme, headers and
logged-in session still need a post-deploy check.

## Warehouse support events

Run the wholesale cart browser suite with `tests/issues.php` and
`tests/issues.cjs` in the analytics plugin. Verify no warehouse request with
ordinary analytics consent or the original support choice. With the new opt-in
check one warning for 30 blocked rows, confirmed warehouse switches and mode
changes, no-op/failed saves, confirmed removal, checkout availability,
withdrawal and isolation from Google. The offline PHP suite verifies the same
account in multiple tabs, retention, access, filtering and order correlation.

## Quantity adjustments and checkout handoff

Checked offline on 2026-12-16. Run `node scripts/test-cart-recovery.cjs` and
`node scripts/test-cart-allocation-update.cjs` with Playwright, Chrome, WP_JQUERY
and WP_WOO_CART pointing to the project Woo cart.js. Both cover 390 and 1280 px.

- Enter 25 with 20 available. Confirm that the line explains both quantities,
  the input and subtotal reflect the accepted amount and a second capped edit
  does not send an unnecessary cart update.
- Select checkout while one or more updates are pending. The cart opens the same
  checkout link once after the queue drains with confirmed quantities. This
  navigation never submits checkout. Verify with a delayed reply and a replaced
  totals fragment.
- A stock adjustment, notice, error, another edit or leaving the page cancels
  the pending navigation. Confirm the manual retry preserves edits without
  unexpectedly opening checkout. A renewed token can resume the original intent.
- Check the optional [support log](CUSTOMER_ANALYTICS.md) independently. Cart
  behavior must be identical without analytics. The help image is an offline
  example. Verify real allocation and translations after deployment.

## Evidence And Scope

The customer video shows a desktop browser: narrow price columns initially,
then very tall blank-looking rows and horizontal scrolling. The exact customer
cart/session was not accessed, so its complete failure is not yet reproduced.

Smush's `.lazyload, .lazyloading` rule overrides image width with an intrinsic
placeholder width using `!important` (`class-lazy-load-controller.php`). In the
local 20-row fixture with a 3000px placeholder, the old layout grows a row to
571px and its thumbnail to 545px. With the fix the row is 117px and the image
stays 60px. This proves a layout conflict, not every possible cause of the
customer's white-screen symptom.

## Owner And Behavior

`paint-shop-ux/inc/cart-layout.php` loads `assets/cart-layout.css` only on the
cart and uses GeneratePress's sidebar filter to give the cart full width.
The stylesheet fixes image geometry during and after lazy loading, bounds table
columns and wraps full product names. At 768px and below, each row becomes an
unframed grid with name/photo, removal and labelled price/quantity/subtotal.
No vendor code, Java, stock allocation, prices or customer data are changed.
No new plugin or activation is required. Rollback is the scoped Git revert.

## Verification

- `php wp-content/plugins/paint-shop-ux/tests/cart-layout.php`: scope/cache hooks.
- Open `wp-content/plugins/paint-shop-ux/tests/cart-layout-fixture.html` on the
  local site. Toggle the fix to compare large placeholders. Finish lazy loading
  to confirm stable geometry. This is synthetic test data, not a customer cart.
- Fixture: 20 rows, long unbroken SKU, oversized placeholders, desktop and
  320/390px widths. Fixed photos remain 60px before/after loading; no horizontal
  overflow at those mobile widths.
- Real local guest cart: two products, desktop 1366px and mobile 390px. Quantity
  1 to 2 updated subtotal correctly; removing the second item updated the total;
  reloading retained quantity 2 and one item. No checkout/order was submitted.
- The mobile screenshot in the wholesale guide uses this local guest fixture;
  it contains no customer account information. The warehouse-split example is
  retained separately because allocation behavior has not changed.

## Production Follow-Up

Deploy the existing `paint-shop-ux` plugin and the changed wholesale-help MU
files/assets/translations using the normal approved deployment. Check the actual
affected account in the customer's browser after reloading assets. If blank rows
persist, capture the affected row's computed sizes and browser errors; do not
clear the customer's cart or assume the account/order data is lost.

## Allocation Metadata Refresh (2026-10-11)

The classic-cart fast update in `pc-cart-guard.php` previously returned only
subtotal/totals; the existing `dl.variation` retained the old allocation quantity.
The response now includes `item_data_html`, rendered from the refreshed cart item
after quantity validation and totals calculation. Rendering uses Woo's standard
`wc_get_formatted_cart_item_data()` under a temporary `woocommerce_is_cart`
filter, removed in `finally`: the allocation hook otherwise skips admin-AJAX.
The browser replaces only the direct `dl.variation` under `.product-name`.
Product links, stock panels and quantity controls remain intact; variation
attributes are regenerated with the allocation row. Empty metadata removes the
old block, and a legacy response without this field leaves the block untouched.

Checks: `wp eval-file wp-content/plugins/paint-core/tests/retail-cart-locations.php
--skip-themes` on paint.local uses in-memory stock/cart fixtures and checks retail
quantity changes, split wholesale allocation, variation metadata and context
cleanup. `node scripts/test-cart-allocation-update.cjs` uses Playwright, the actual
inline JS and mocked AJAX at 390/1280px; checks 1->3->1, server-capped quantity,
no duplicate metadata and empty-block removal. Set `CHROME_PATH` to an installed
Chrome executable if Playwright's bundled browser is unavailable. No real orders,
payments or inventory movements are created. Checkout deductions were not tested.

Deploy the changed `pc-cart-guard.php` MU file and wholesale-help PHP/UK/RU
translations. No new plugin, Java change or DB migration. Production not modified
in this task. After deployment, test changing quantities in an authorized cart
without checkout. Rollback restores the prior MU file, which also restores the
stale-display defect. The customer guide and published-help source were updated;
production help publication awaits deployment.

<a id="cart-recovery"></a>
## Cart recovery (2026-12-15)

The classic cart retries a rejected line update once after renewing its token.
A newer edit replaces the rejected quantity. A second rejection, a network
failure, an invalid reply or a timeout pauses further changes and keeps the
entries on the page. A customer can check the field, select **Recalculate cart**
and verify totals before checkout. A missing or changed line requires a fresh
page. Edits are held in the current document only. Neither a full form POST nor
a checkout submission is an automatic recovery action.

Run `php scripts/tests/cart-nonce.php`, `node scripts/test-cart-allocation-update.cjs`
and `node scripts/test-cart-recovery.cjs` locally. Set `WP_JQUERY` and
`WP_WOO_CART` to the local WordPress jQuery and WooCommerce frontend cart.js
if the worktree omits third-party assets. The browser test uses simulated
responses at 390 and 1280 px. Check its output for Woo cart.js coverage.

Ship the cart guard, wholesale help and both sets of translations together.
No plugin activation or migration is needed. Open a new cart page after release.
Check one edit, rapid changes, the cart total, allocation and the help link
`#koshyk` with an authorized wholesale role. Compare failed line updates with
refresh outcomes before concluding that a shopper lost an order. To roll back,
restore the previous MU files and translations together. The former full-form
fallback will return.

### Production guest check · 2026-12-15

The release log completed at 21:50:45 CET. The deployed cart guard, wholesale
help and four compiled translations matched Git revision `a5d9f98a`. In separate
guest Chrome contexts at 390 and 1440 px, editing one line updated the subtotal
and total. Invalidating the browser token produced one 403, one successful
renewal and one successful retry. An intercepted connection failure left the
quantity editable. Manual recalculation succeeded and the quantity persisted on
reload. No full form submission, JavaScript error or horizontal overflow occurred.
Both guest baskets were emptied. No customer session, order or payment was used.
This check covers the cart only. The new catalogue recovery rules were tested
separately in an isolated WordPress instance.
