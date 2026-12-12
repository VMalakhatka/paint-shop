<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/analytics-one-off.php';
require_once __DIR__ . '/analytics-period.php';
require_once __DIR__ . '/purchase-assembly.php';
require_once __DIR__ . '/purchase-current-stock.php';
require_once __DIR__ . '/purchase-export.php';

const LPS_PURCHASE_PAGE = 'lps-purchase-planning';
const LPS_PURCHASE_NONCE = 'lps_purchase_planning';
const LPS_PURCHASE_MAX_SKUS = 10000;

function lps_purchase_i18n(): array {
    return [
        'draftSaved' => __('Draft saved. Confirmed edits are saved automatically.', 'lavka-price-sync'),
        'draftOpened' => __('Saved draft opened. Stock and forecast are from the original calculation date.', 'lavka-price-sync'),
        'draftHelp' => __('Completed calculations are saved as separate drafts. Use Apply for each edited product before leaving. A new calculation creates a new draft.', 'lavka-price-sync'),
        'allWarehouses' => __('All analysed warehouses', 'lavka-price-sync'),
        'allWarehousesPhysical' => __('Physical stock across all analysed warehouses', 'lavka-price-sync'),
        'periodExpense' => __('Outgoing quantity in selected period', 'lavka-price-sync'),
        'excessStock' => __('Surplus stock', 'lavka-price-sync'),
        'forecastBalance' => __('Surplus / shortage at forecast end, before new order', 'lavka-price-sync'),
        'stockMonths' => __('Stock coverage, months', 'lavka-price-sync'),
        'stockReportHelp' => __('Stock-only warehouses contribute stock but no sales. Stock coverage uses the selected sales and a 30-day month. 9999 means stock with no sales. A dash means missing data. Child needs are shown separately.', 'lavka-price-sync'),
        'assemblyHelp' => __('Select one supplier. Children and grandchildren are found automatically, including products outside the supplier filter. Their shortages consume components. The report includes their statistics and assembly links, with zero supplier order for every child. Review the quantity to manufacture.', 'lavka-price-sync'),
        'ownTarget' => __('Own sales forecast with minimum stock', 'lavka-price-sync'),
        'componentDemand' => __('Component demand from children', 'lavka-price-sync'),
        'childCoverageShortfall' => __('Uncovered child demand, component units', 'lavka-price-sync'),
        'childCoverageWarning' => __('The selected order leaves child demand uncovered after reserving the own forecast and planned replenishments. Increase the quantity or review the plan.', 'lavka-price-sync'),
        'assemblyDemandHelp' => __('Assembly consumption is excluded from demand and lost-sales estimates, even when selected in the scenario. Actual outgoing quantities still follow the selected operations. Child shortages are calculated from recipes.', 'lavka-price-sync'),
        'manufacturingNeed' => __('Quantity to manufacture', 'lavka-price-sync'),
        'assemblyRole' => __('Assembly role', 'lavka-price-sync'),
        'parents' => __('Parent products', 'lavka-price-sync'),
        'children' => __('Child products', 'lavka-price-sync'),
        'childProduct' => __('Child product', 'lavka-price-sync'),
        'parentProduct' => __('Parent product', 'lavka-price-sync'),
        'childContributions' => __('Child shortage breakdown', 'lavka-price-sync'),
        'components' => __('Components per unit', 'lavka-price-sync'),
        'assemblyOnly' => __('Manufactured product: calculation only, excluded from supplier order', 'lavka-price-sync'),
        'supplierOrder' => __('Purchasing product of the selected supplier', 'lavka-price-sync'),
        'assemblyPending' => __('Checking recipes and dependent products', 'lavka-price-sync'),
        'factor' => __('Component units per child', 'lavka-price-sync'),
        'listedReceipts' => __('SKUs with other receipts:', 'lavka-price-sync'),
        'supplierPrices' => __('Supplier price list information', 'lavka-price-sync'),
        'supplierPriceLabels' => function_exists('lps_sp_labels') ? lps_sp_labels() : [],
        'title' => __('Supplier order preview', 'lavka-price-sync'),
        'receivingWarehouse' => __('Receiving warehouse', 'lavka-price-sync'),
        'minimumWarehouse' => __('Minimum-stock source warehouse', 'lavka-price-sync'),
        'minimumReserve' => __('Minimum stock added to forecast', 'lavka-price-sync'),
        'minimumSourceHelp' => __('Only the selected warehouse contributes minimum stock above the forecast. Other group warehouses still contribute stock and demand according to their usage settings. Existing scenarios use the receiving warehouse by default.', 'lavka-price-sync'),
        'leadTimeDays' => __('Lead time, days', 'lavka-price-sync'),
        'targetDays' => __('Stock after arrival, days', 'lavka-price-sync'),
        'coldCoverage' => __('Use cold-sensitive stock coverage', 'lavka-price-sync'),
        'coldStatuses' => ['FREEZES' => __('Freezes', 'lavka-price-sync'), 'NON_FREEZING' => __('Does not freeze', 'lavka-price-sync'), 'UNKNOWN' => __('Cold sensitivity unknown', 'lavka-price-sync')],
        'safetyDays' => __('Safety stock, days', 'lavka-price-sync'),
        'loading' => __('Building purchase preview...', 'lavka-price-sync'),
        'loaded' => __('SKU loaded', 'lavka-price-sync'),
        'complete' => __('Preview complete. No orders or transfers were created.', 'lavka-price-sync'),
        'incomplete' => __('Preview incomplete. Export is unavailable. Start a new calculation.', 'lavka-price-sync'),
        'error' => __('Purchase preview could not be calculated.', 'lavka-price-sync'),
        'review' => __('Review required', 'lavka-price-sync'),
        'ready' => __('Preview ready', 'lavka-price-sync'),
        'group' => __('Combined warehouse', 'lavka-price-sync'),
        'sku' => __('SKU', 'lavka-price-sync'), 'product' => __('Product', 'lavka-price-sync'),
        'available' => __('Available quantity', 'lavka-price-sync'),
        'physical' => __('Physical quantity', 'lavka-price-sync'),
        'planningAvailable' => __('Stock for purchase planning', 'lavka-price-sync'),
        'internalReserved' => __('Reserved for internal transfers', 'lavka-price-sync'),
        'customerPreorders' => __('Remaining customer preorders', 'lavka-price-sync'),
        'preorderAdditionalDemand' => __('Additional preorder demand', 'lavka-price-sync'),
        'expectedFreeAfterPreorders' => __('Expected free stock after customer preorders', 'lavka-price-sync'),
        'preorderUncoveredAfterReceipts' => __('Customer preorders not covered by current stock and expected receipts', 'lavka-price-sync'),
        'preorderLines' => __('Customer preorder source lines (JSON)', 'lavka-price-sync'),
        'internalTransferAccounts' => __('Internal transfer accounts', 'lavka-price-sync'),
        'internalTransferHelp' => __('Internal transfer reserves are added back at the account warehouse, regardless of recipient. Customer reserves stay deducted. Do not add these accounts again as incoming stock.', 'lavka-price-sync'),
        'sales' => __('Sales for the forecast, units', 'lavka-price-sync'),
        'oneOffModes' => lps_one_off_modes(),
        'availableDays' => __('Days with stock in group', 'lavka-price-sync'),
        'stockoutDays' => __('Days without stock in group', 'lavka-price-sync'),
        'availabilityStatus' => __('Group stock history', 'lavka-price-sync'),
        'availabilityStatuses' => ['MEASURED' => __('Measured', 'lavka-price-sync'), 'HISTORY_NOT_READY' => __('Stockout history is insufficient', 'lavka-price-sync')],
        'availabilityHelp' => __('Days without stock are counted when no eligible warehouse in the group has physical stock at the end of the day. Stock-only warehouses are excluded. A dash means history is unavailable, not zero days.', 'lavka-price-sync'),
        'returns' => __('Returns', 'lavka-price-sync'),
        'coverage' => __('Stock coverage, days', 'lavka-price-sync'),
        'target' => __('Target stock', 'lavka-price-sync'),
        'need' => __('Need before expected receipts', 'lavka-price-sync'),
        'transfer' => __('Suggested transfers between groups', 'lavka-price-sync'),
        'purchase' => __('Suggested purchase quantity', 'lavka-price-sync'),
        'quantity' => __('Manager quantity', 'lavka-price-sync'),
        'final' => __('Preview quantity after review', 'lavka-price-sync'),
        'reason' => __('Reason for adjustment', 'lavka-price-sync'),
        'details' => __('Supply inputs and review', 'lavka-price-sync'),
        'inTransit' => __('Confirmed transit allocated to this group', 'lavka-price-sync'),
        'openOrders' => __('Other confirmed incoming orders, excluding transit and internal transfers', 'lavka-price-sync'),
        'supplyFromGroupCode' => __('Replenish from group', 'lavka-price-sync'),
        'directSupplier' => __('Order from supplier', 'lavka-price-sync'),
        'requiredTransfer' => __('Required transfer override, units', 'lavka-price-sync'),
        'plannedTransferIn' => __('Planned replenishment in', 'lavka-price-sync'),
        'plannedTransferOut' => __('Planned replenishment out', 'lavka-price-sync'),
        'routeHelp' => __('Calculate the destination first. Its planned replenishment is deducted from the source group before the supplier order. This plan can include goods still to be purchased; it is not a Folio transfer.', 'lavka-price-sync'),
        'packRounding' => __('Pack rounding', 'lavka-price-sync'),
        'packModes' => ['NONE' => __('Ignore packs', 'lavka-price-sync'), 'UP' => __('Round packs up', 'lavka-price-sync'), 'DOWN' => __('Round packs down', 'lavka-price-sync')],
        'estimatedLostSales' => __('Estimated lost sales before cap', 'lavka-price-sync'),
        'appliedLostSales' => __('Lost sales added after cap', 'lavka-price-sync'),
        'adjustedSales' => __('Sales used for forecast', 'lavka-price-sync'),
        'maxDemandMultiplier' => __('Maximum demand multiplier', 'lavka-price-sync'),
        'demandStatus' => __('Stockout correction', 'lavka-price-sync'),
        'demandStatuses' => ['ACTUAL_SALES_ONLY' => __('Stockout correction was not calculated; the forecast uses actual sales only.', 'lavka-price-sync'), 'DISABLED' => __('Disabled', 'lavka-price-sync'), 'CAP_ZERO' => __('No uplift allowed by cap', 'lavka-price-sync'), 'APPLIED' => __('Applied', 'lavka-price-sync'), 'HISTORY_NOT_READY' => __('Stockout history is insufficient', 'lavka-price-sync')],
        'respectPack' => __('Respect pack quantity', 'lavka-price-sync'),
        'respectMaximumStock' => __('Respect MAX in purchase planning', 'lavka-price-sync'),
        'maximumStockHelp' => __('When disabled, this group keeps its full forecast for the supplier order, including future replenishments from the source warehouse. Folio MAX values and actual transfer limits are not changed.', 'lavka-price-sync'),
        'packHelp' => __('First round to whole units, with halves down (6.5 → 6; 6.5001 → 7), then apply the selected pack mode. Supplier minimum order still applies. Pack discounts are not calculated.', 'lavka-price-sync'),
        'pack' => __('Supplier pack quantity', 'lavka-price-sync'),
        'moq' => __('Supplier minimum order quantity', 'lavka-price-sync'),
        'transitPool' => __('Transport warehouse stock available to network planning', 'lavka-price-sync'),
        'supplierTransit' => __('Stock in transit from supplier', 'lavka-price-sync'),
        'networkConsistency' => __('Combined network snapshot', 'lavka-price-sync'),
        'currentStockCapture' => __('Current stock read from Folio', 'lavka-price-sync'),
        'notes' => [
            'FREEZING_PURCHASE_EXCLUDED' => __('Freezing product excluded from the supplier order.', 'lavka-price-sync'),
            'STOCKOUT_CORRECTION_NOT_CALCULATED' => __('Stockout correction was not calculated; the forecast uses actual sales only.', 'lavka-price-sync'),
            'GROUP_REPLENISHMENT_DISABLED_BY_MINIMUM' => __('Group replenishment is disabled because its selected minimum-stock source has MIN=0.', 'lavka-price-sync'),
        ],
        'networkRecommendation' => __('Backend recommendation', 'lavka-price-sync'),
        'transitWarehouses' => __('Transport warehouses', 'lavka-price-sync'),
        'transitStatus' => __('Transit data status', 'lavka-price-sync'),
        'receiptsReviewed' => __('I checked receipt dates and destinations, and excluded transit and internal transfer accounts from other incoming orders.', 'lavka-price-sync'),
        'transitLabels' => (function_exists('lps_product_analytics_i18n') ? lps_product_analytics_i18n()['transitLabels'] : []) + [
            'CURRENT_NETWORK_STOCK_CAPTURED' => __('Current network stock captured', 'lavka-price-sync'),
            'CAPTURED' => __('Current stock captured', 'lavka-price-sync'),
            'TRANSIT_DISABLED' => __('Disabled', 'lavka-price-sync'),
            'TRANSIT_SOURCE_MISMATCH' => __('Review required', 'lavka-price-sync'),
        ],
        'apply' => __('Recalculate this product and its parents', 'lavka-price-sync'),
        'previous' => __('Previous', 'lavka-price-sync'), 'next' => __('Next', 'lavka-price-sync'),
        'filters' => __('Result filters', 'lavka-price-sync'),
        'hideMinimumZero' => __('Hide products with minimum stock 0', 'lavka-price-sync'),
        'hideNoSales' => __('Hide products without sales in the selected period', 'lavka-price-sync'),
        'productGroup' => __('Product group', 'lavka-price-sync'),
        'productSubgroup' => __('Product subgroup', 'lavka-price-sync'),
        'orderFilter' => __('To order', 'lavka-price-sync'),
        'allProducts' => __('All products', 'lavka-price-sync'),
        'preliminaryNeed' => __('Has preliminary need', 'lavka-price-sync'),
        'readyRecommendation' => __('Has ready purchase recommendation', 'lavka-price-sync'),
        'resetFilters' => __('Reset filters', 'lavka-price-sync'),
        /* translators: %1$s: displayed product count; %2$s: total product count. */
        'filterCount' => __('Shown: %1$s of %2$s products', 'lavka-price-sync'),
        'noFilterResults' => __('No products match the selected filters.', 'lavka-price-sync'),
        'filterHelp' => __('Filters change only the on-screen view. Preliminary need is calculated before expected receipts; a ready recommendation appears only after all supply checks.', 'lavka-price-sync'),
        'minimumStock' => __('Minimum stock', 'lavka-price-sync'),
        'issues' => [
            'COLD_CLASSIFICATION_REQUIRED' => __('Cold sensitivity is missing or differs between warehouses. Check BALL2 before ordering.', 'lavka-price-sync'),
            'ASSEMBLY_ROLE_REQUIRED' => __('The Folio assembly role is missing or differs between warehouses. Check BALL4.', 'lavka-price-sync'),
            'ASSEMBLY_RECIPE_REQUIRED' => __('This is a child product, but its recipe is missing. Check the Folio assembly tables.', 'lavka-price-sync'),
            'ASSEMBLY_INVALID_RECIPE' => __('The recipe contains an empty SKU, a non-positive coefficient or a self-reference. Correct it in Folio.', 'lavka-price-sync'),
            'ASSEMBLY_DUPLICATE_COMPONENT' => __('The recipe repeats a component or has ambiguous simple parents. Check the source rows in Folio.', 'lavka-price-sync'),
            'ASSEMBLY_CYCLE' => __('The assembly chain contains a cycle. This product or one of its children requires recipe correction.', 'lavka-price-sync'),
            'ASSEMBLY_CHILD_DATA_REQUIRED' => __('Child analytics are missing for the selected warehouses. Refresh the snapshots and start a new preview.', 'lavka-price-sync'),
            'ASSEMBLY_DEPENDENCY_REQUIRED' => __('Review the child shortage breakdown and complete the child supply inputs. Its unknown shortage is not treated as zero.', 'lavka-price-sync'),
            'INTERNAL_TRANSFER_DATA_REQUIRED' => __('Rebuild warehouse snapshots with the updated Java backend to capture internal reservations.', 'lavka-price-sync'),
            'CUSTOMER_PREORDER_DATA_REQUIRED' => __('Current customer preorder data is required before ordering.', 'lavka-price-sync'),
            'INTERNAL_TRANSFER_RESERVE_MISMATCH' => __('Internal reservations exceed the reserved stock. Check the source snapshot before ordering.', 'lavka-price-sync'),
            'PLANNED_REPLENISHMENT_UNCOVERED' => __('The source stock and selected purchase do not cover the planned replenishment. Review rounding or the manual quantities.', 'lavka-price-sync'),
            'REPLENISHMENT_DEPENDENCY_REQUIRED' => __('Review the destination and source inputs before calculating the linked replenishment and supplier order.', 'lavka-price-sync'),
            'TRANSFER_OVERRIDE_INVALID' => __('Enter a whole transfer quantity and a reason for the adjustment.', 'lavka-price-sync'),
            'ROUTED_PURCHASE_NOT_ALLOWED' => __('This group is replenished internally. Adjust its required transfer instead of a supplier purchase.', 'lavka-price-sync'),
            'STOCKOUT_HISTORY_REQUIRED' => __('Stockout correction requires measured group history and an updated Java estimate. Disable the correction to calculate from actual sales only.', 'lavka-price-sync'),
            'INCOMPLETE_WAREHOUSE_DATA' => __('Warehouse metrics or stock policy are incomplete. Missing data is not zero stock.', 'lavka-price-sync'),
            'DESTINATION_POLICY_BLOCKED' => __('The receiving warehouse stock policy does not allow this purchase.', 'lavka-price-sync'),
            'NETWORK_POLICY_NOT_CONFIRMED' => __('Network purchase permission is missing or blocked.', 'lavka-price-sync'),
            'PROFIT_REVIEW_REQUIRED' => __('Profit is negative or unknown. A purchase recommendation requires review.', 'lavka-price-sync'),
            'SUPPLIER_MINIMUM_AMBIGUOUS' => __('Supplier offers have different minimum quantities. Enter the minimum for the selected offer.', 'lavka-price-sync'),
            'SUPPLY_INPUTS_REQUIRED' => __('Confirm transit, other incoming orders, supplier pack and minimum order quantity. Enter zero only when confirmed.', 'lavka-price-sync'),
            'TRANSIT_OVERALLOCATED' => __('The same transit stock was allocated more than once: group allocations exceed the confirmed total.', 'lavka-price-sync'),
            'TRANSIT_SOURCE_MISMATCH' => __('Java returned a different transport warehouse set. Update the backend for the transport warehouses selected in Lavka settings.', 'lavka-price-sync'),
            'TRANSIT_NOT_CONFIRMED' => __('Transit stock or its supplier origin is not confirmed. Manual input cannot replace missing source data.', 'lavka-price-sync'),
            'NETWORK_TRANSIT_NOT_READY' => __('Transport warehouse stock is visible, but the combined network snapshot is not confirmed. The purchase recommendation is blocked.', 'lavka-price-sync'),
            'TRANSIT_CONTRACT_OUTDATED' => __('The Java transit calculation must be updated to version 3.', 'lavka-price-sync'),
            'TRANSIT_DESTINATION_OVERLAP' => __('A transport warehouse is also a purchase destination group member. Remove the overlap to avoid counting stock twice.', 'lavka-price-sync'),
            'RECEIPTS_REVIEW_REQUIRED' => __('Confirm that transit and other incoming orders do not contain the same quantities, and check arrival dates and destinations.', 'lavka-price-sync'),
            'DESTINATION_MAXIMUM_EXCEEDED' => __('The resulting receipt exceeds the receiving warehouse stock limit.', 'lavka-price-sync'),
            'MINIMUM_SOURCE_NOT_READY' => __('The minimum-stock source is unavailable or does not allow ordering. Check its warehouse policy.', 'lavka-price-sync'),
            'PACK_OR_MOQ_VIOLATION' => __('The quantity does not respect the supplier pack or minimum order.', 'lavka-price-sync'),
            'MANAGER_REASON_REQUIRED' => __('Enter a reason for the manager adjustment.', 'lavka-price-sync'),
            'SUPPLIER_NOT_CONFIRMED' => __('A single current supplier must be confirmed for this SKU.', 'lavka-price-sync'),
        ],
    ];
}

function lps_purchase_scenario_fields(): void {
    ?>
    <details class="lps-as-section" open>
        <summary><h2><?php echo esc_html__('Purchase planning', 'lavka-price-sync'); ?></h2></summary>
        <div class="lps-as-purchase-body">
            <p><label><input type="checkbox" id="lps-as-purchase-enabled"> <?php echo esc_html__('Enable supplier order preview', 'lavka-price-sync'); ?></label></p>
            <p><label><input type="checkbox" id="lps-as-purchase-one-off"> <?php echo esc_html__('Include one-off sales (*РАЗОВАЯ) in the order forecast', 'lavka-price-sync'); ?></label></p>
            <p class="description"><?php echo esc_html__('This setting is independent of reports and takes priority over operation and demand filters for one-off sales. You can change it before calculating an order.', 'lavka-price-sync'); ?></p>
            <p><label><input type="checkbox" id="lps-as-purchase-cold"> <?php echo esc_html__('Use cold-sensitive stock coverage', 'lavka-price-sync'); ?></label></p>
            <p><label><input type="checkbox" id="lps-as-purchase-exclude-freezing"> <?php echo esc_html__('Order only non-freezing products', 'lavka-price-sync'); ?></label></p>
            <p><label><?php echo esc_html__('Stock for freezing products, days', 'lavka-price-sync'); ?> <input type="number" id="lps-as-purchase-freezing-days" min="1" max="730" value="210"></label>
            <label><?php echo esc_html__('Stock for non-freezing products, days', 'lavka-price-sync'); ?> <input type="number" id="lps-as-purchase-nonfreezing-days" min="1" max="730" value="150"></label></p>
            <p class="description"><?php echo esc_html__('When enabled, these periods replace group stock days for each product, including children. Lead time and safety days still apply. Unknown cold sensitivity requires review.', 'lavka-price-sync'); ?></p>
            <p><label><input type="checkbox" id="lps-as-purchase-transfers"> <?php echo esc_html__('Suggest transfers from surplus destination groups first', 'lavka-price-sync'); ?></label></p>
            <p><label><?php echo esc_html__('Pack rounding', 'lavka-price-sync'); ?>
                <select id="lps-as-purchase-pack"><?php foreach (lps_purchase_i18n()['packModes'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected($value, 'UP'); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
            </label></p>
            <p><label><input type="checkbox" id="lps-as-purchase-stockout"> <?php echo esc_html__('Estimate lost sales during stockouts', 'lavka-price-sync'); ?></label></p>
            <p><label><?php echo esc_html__('Maximum demand multiplier', 'lavka-price-sync'); ?> <input type="number" id="lps-as-purchase-demand-cap" min="1" max="100" step="0.01" value="1.1"></label></p>
            <p class="description"><?php echo esc_html__('At 1.1, estimated lost sales add at most 10% of actual sales: 100 + 120 becomes 110; 100 + 5 becomes 105. Requires measured availability history.', 'lavka-price-sync'); ?></p>
            <p class="description"><?php echo esc_html__('First round to whole units, with halves down (6.5 → 6; 6.5001 → 7), then apply the selected pack mode. Supplier minimum order still applies. Pack discounts are not calculated.', 'lavka-price-sync'); ?></p>
            <p><label><input type="checkbox" id="lps-as-purchase-no-incoming"> <?php echo esc_html__('No other incoming orders besides current Transport and Receiving stock', 'lavka-price-sync'); ?></label></p>
            <p><label><input type="checkbox" id="lps-as-purchase-no-moq"> <?php echo esc_html__('No supplier minimum order quantity separate from pack size', 'lavka-price-sync'); ?></label></p>
            <p><label><input type="checkbox" id="lps-as-purchase-receipts-on-time"> <?php echo esc_html__('Current Transport and Receiving stock will arrive within the lead time', 'lavka-price-sync'); ?></label></p>
            <p class="description"><?php echo esc_html__('These confirmations apply only to this scenario. Current stock is read together from Folio after loading sales history. Transit is allocated once to the single procurement group; item edits take precedence.', 'lavka-price-sync'); ?></p>
            <p><label><input type="checkbox" id="lps-as-purchase-history-fallback"> <?php echo esc_html__('Use actual sales when stockout history is unavailable, with a warning', 'lavka-price-sync'); ?></label></p>
            <div id="lps-as-purchase-groups"></div>
            <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=' . LPS_PURCHASE_PAGE)); ?>"><?php echo esc_html__('Open supplier order preview', 'lavka-price-sync'); ?></a>
        </div>
    </details>
    <?php
}

function lps_purchase_session_key(string $token): string {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) throw new InvalidArgumentException(__('The preview has expired. Start a new calculation.', 'lavka-price-sync'));
    return 'lps_purchase_' . get_current_user_id() . '_' . $token;
}

function lps_purchase_session(string $token): array {
    $state = function_exists('lps_purchase_draft_load') ? lps_purchase_draft_load($token) : null;
    $state = $state ?? get_transient(lps_purchase_session_key($token));
    if (!is_array($state)) throw new InvalidArgumentException(__('The preview has expired. Start a new calculation.', 'lavka-price-sync'));
    if (($state['previewVersion'] ?? 0) !== 12) throw new InvalidArgumentException(__('Start a new preview to apply the current rounding and demand settings.', 'lavka-price-sync'));
    // Completed drafts own an immutable scenario, recipe and warehouse snapshot.
    if (!empty($state['draftRevision'])) return $state;
    if (($state['transitContractVersion'] ?? 0) !== 3 || ($state['transitWarehouseIds'] ?? null) !== lps_purchase_transit_warehouses()) {
        throw new InvalidArgumentException(__('Transport warehouse settings changed. Start a new preview.', 'lavka-price-sync'));
    }
    $row = lps_analytics_scenario_row((int)$state['scenario']['id']);
    if (!$row || (int)$row['version'] !== (int)$state['scenario']['version'] || $row['status'] !== 'active'
        || $state['groupsRevision'] !== lavka_get_global_warehouse_groups_revision()) {
        throw new InvalidArgumentException(__('The scenario or warehouse groups changed. Start a new preview.', 'lavka-price-sync'));
    }
    return $state;
}

function lps_purchase_receipt_answers(array $answers, array $groups): array {
    $transit = $answers['transit'] ?? null;
    $other = $answers['other'] ?? null;
    $lists = $answers['lines'] ?? [];
    if (!in_array($transit, ['INCLUDE', 'EXCLUDE'], true) || !in_array($other, ['NONE', 'LIST'], true)
        || !is_array($lists) || ($other === 'NONE' && $lists)) {
        throw new InvalidArgumentException(__('Answer both delivery questions before starting the calculation.', 'lavka-price-sync'));
    }
    $receipts = [];
    $codes = array_column($groups, 'code');
    foreach ($lists as $code => $text) {
        if (!in_array($code, $codes, true) || !is_string($text)) throw new InvalidArgumentException(__('Invalid receiving group.', 'lavka-price-sync'));
        foreach (preg_split('/\R/u', trim($text)) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (!preg_match('/^(.+?)\s+([0-9]+(?:[.,][0-9]+)?)$/uD', $line, $match)
                || ($quantity = lps_purchase_number(str_replace(',', '.', $match[2]), 0.000001)) === null) {
                throw new InvalidArgumentException(sprintf(__('Enter an SKU and a positive quantity on each line. Check: %s', 'lavka-price-sync'), $line));
            }
            $sku = lps_assembly_key($match[1]);
            if (isset($receipts[$sku][$code])) throw new InvalidArgumentException(sprintf(__('Duplicate incoming quantity for SKU %s in the same group.', 'lavka-price-sync'), $sku));
            $receipts[$sku][$code] = $quantity;
        }
    }
    if ($other === 'LIST' && !$receipts) throw new InvalidArgumentException(__('List the other confirmed receipts or select None.', 'lavka-price-sync'));
    return ['transit' => $transit, 'other' => $other, 'quantities' => $receipts];
}

function lps_purchase_start(int $id, int $version, ?array $answers = null): array {
    $row = lps_analytics_scenario_row($id);
    if (!$row) throw new InvalidArgumentException(__('The selected analytics scenario was not found or is not available to you.', 'lavka-price-sync'));
    $scenario = lps_analytics_scenario_decode_row($row);
    if ($scenario['version'] !== $version || $scenario['status'] !== 'active' || $scenario['schemaVersion'] !== 4) {
        throw new InvalidArgumentException(__('The scenario changed or is not active. Reload the page.', 'lavka-price-sync'));
    }
    $profile = $scenario['profile'];
    // Pin the order choice independently of the reporting choice, including for all children and draft edits.
    $one_off = $answers['oneOffSales'] ?? (!empty($profile['purchasePlanning']['includeOneOffSales']) ? 'INCLUDE' : 'EXCLUDE');
    if (!in_array($one_off, ['INCLUDE', 'EXCLUDE'], true)) {
        throw new InvalidArgumentException(__('Choose whether to include one-off sales.', 'lavka-price-sync'));
    }
    $profile['calculation']['oneOffSales'] = $one_off;
    $profile['purchasePlanning']['includeOneOffSales'] = $one_off === 'INCLUDE';
    $created_at = wp_date('Y-m-d H:i:s');
    $profile['period'] = lps_analytics_period_resolve($profile['period'], substr($created_at, 0, 10));
    $suppliers = $profile['productFilters']['currentSuppliers'] ?? [];
    if (($suppliers['mode'] ?? '') !== 'INCLUDE' || count($suppliers['values'] ?? []) !== 1) {
        throw new InvalidArgumentException(__('Select exactly one supplier for the purchase preview.', 'lavka-price-sync'));
    }
    if (empty($profile['calculation']['includeReturns'])) throw new InvalidArgumentException(__('Enable returns in the analytics scenario before building a purchase preview.', 'lavka-price-sync'));
    $groups = lps_purchase_resolve_groups($profile, function_exists('lavka_get_global_warehouse_groups') ? lavka_get_global_warehouse_groups() : []);
    $receipt_answers = $answers === null ? null : lps_purchase_receipt_answers($answers, $groups);
    $transit_ids = lps_purchase_transit_warehouses();
    if (array_intersect($profile['context']['warehouseIds'], $transit_ids)) {
        throw new InvalidArgumentException(lps_purchase_i18n()['issues']['TRANSIT_DESTINATION_OVERLAP']);
    }
    foreach ($groups as $group) {
        if (array_intersect($group['warehouseIds'], $transit_ids)) {
            throw new InvalidArgumentException(lps_purchase_i18n()['issues']['TRANSIT_DESTINATION_OVERLAP']);
        }
    }
    // Report group history even when its demand correction is disabled.
    $profile['calculation']['availability']['enabled'] = true;
    $days = lps_purchase_period_days($profile['period']);
    $query = lps_product_analytics_v4_sanitize_query([
        'sourceDatabase' => $profile['context']['sourceDatabase'], 'warehouseIds' => $profile['context']['warehouseIds'],
        'period' => $profile['period'], 'productFilters' => $profile['productFilters'], 'movementFilters' => $profile['movementFilters'],
        'calculation' => $profile['calculation'], 'sort' => [['field' => 'sku', 'direction' => 'ASC']], 'page' => ['size' => 100],
    ]);
    // Warm the contract check in its own request. A preview page then performs
    // one analytics query instead of a capability probe plus a long query.
    $capabilities = lps_product_analytics_v4_probe_capabilities($query);
    if (is_wp_error($capabilities)) throw new RuntimeException($capabilities->get_error_message());
    $token = bin2hex(random_bytes(16));
    $state = ['previewVersion' => 12, 'orderSupplier' => $suppliers['values'][0], 'phase' => 'roots', 'rootSkus' => [], 'pendingChildren' => [], 'phaseCount' => 0,
        'scenario' => ['id' => $scenario['id'], 'uuid' => $scenario['uuid'], 'name' => $scenario['name'], 'version' => $scenario['version']],
        'supplierPriceVersions' => function_exists('lps_sp_active_versions') ? lps_sp_active_versions($profile['context']['sourceDatabase']) : [],
        'query' => $query, 'groups' => $groups, 'groupsRevision' => lavka_get_global_warehouse_groups_revision(),
        'transitWarehouseIds' => $transit_ids, 'transitGenerationId' => null, 'transitContractVersion' => 3,
        'periodDays' => $days, 'allowTransfers' => $profile['purchasePlanning']['allowTransfers'],
        'supplyConfirmation' => ['noOtherIncomingOrders' => !empty($profile['purchasePlanning']['noOtherIncomingOrders']),
            'noSupplierMinimumOrder' => !empty($profile['purchasePlanning']['noSupplierMinimumOrder']),
            'currentReceiptsWithinLeadTime' => !empty($profile['purchasePlanning']['currentReceiptsWithinLeadTime'])],
        'coldCoverage' => ['enabled' => !empty($profile['purchasePlanning']['coldCoverageEnabled']),
            'excludeFreezing' => !empty($profile['purchasePlanning']['excludeFreezing']),
            'freezingTargetDays' => $profile['purchasePlanning']['freezingTargetDays'] ?? 210,
            'nonFreezingTargetDays' => $profile['purchasePlanning']['nonFreezingTargetDays'] ?? 150],
        'rows' => [], 'edits' => [], 'page' => 0, 'cursor' => null, 'seenCursors' => [], 'complete' => false,
        'context' => null, 'createdAt' => $created_at];
    if ($receipt_answers !== null) {
        $state['receiptAnswers'] = $receipt_answers;
        $state['supplyConfirmation']['noOtherIncomingOrders'] = $receipt_answers['other'] === 'NONE';
        $state['supplyConfirmation']['currentReceiptsWithinLeadTime'] = $receipt_answers['transit'] === 'INCLUDE';
    }
    set_transient(lps_purchase_session_key($token), $state, 2 * HOUR_IN_SECONDS);
    return ['receiptAnswers' => $receipt_answers, 'token' => $token, 'scenario' => $state['scenario'], 'groups' => $groups, 'query' => $query, 'groupsRevision' => $state['groupsRevision'],
        'transitWarehouseIds' => $transit_ids];
}

function lps_purchase_page(string $token, int $page): array {
    $state = lps_purchase_session($token);
    if ($state['complete'] || $state['page'] !== $page) throw new InvalidArgumentException(__('The preview page changed. Start a new calculation.', 'lavka-price-sync'));
    $query = $state['query'];
    if ($state['phase'] === 'children') {
        // Children keep the period and warehouse scope, but none of the parent's product filters.
        $query['productFilters'] = ['skus' => ['mode' => 'INCLUDE', 'values' => $state['pendingChildren'][0]]];
        unset($query['calculation']['availability']['filter']);
    }
    $query['page']['cursor'] = $state['cursor'];
    $body = lps_product_analytics_v4_request_java(LPS_PRODUCT_ANALYTICS_QUERY_PATH, $query);
    if (is_wp_error($body) && $state['phase'] === 'children' && !$state['cursor']) {
        $missing = lps_purchase_missing_child_skus($body, $state['pendingChildren'][0]);
        if ($missing) {
            $remaining = array_values(array_diff($state['pendingChildren'][0], $missing));
            $state['missingChildren'] = array_values(array_unique(array_merge($state['missingChildren'] ?? [], $missing)));
            if ($remaining) {
                $query['productFilters']['skus']['values'] = $remaining;
                $body = lps_product_analytics_v4_request_java(LPS_PRODUCT_ANALYTICS_QUERY_PATH, $query);
            } else $body = lps_purchase_empty_child_response($state);
            if (!is_wp_error($body)) $body['warnings'][] = ['code' => 'ASSEMBLY_CHILD_DATA_REQUIRED', 'skus' => $missing];
        }
    }
    if (is_wp_error($body)) throw new RuntimeException($body->get_error_message());
    if (!isset($body['rows'], $body['context'], $body['totals']['productCount']) || !is_array($body['rows']) || !empty($body['errors'])) {
        throw new RuntimeException(__('The analytics response is incomplete. No purchase preview was accepted.', 'lavka-price-sync'));
    }
    $context = $body['context'];
    $ids = array_map('intval', array_column((array)($context['warehouses'] ?? []), 'id'));
    $expected_ids = $query['warehouseIds'];
    sort($ids); sort($expected_ids);
    $generations = array_column((array)($context['warehouses'] ?? []), 'generationId');
    if (($context['analyticsSchemaVersion'] ?? 0) < 7) {
        throw new RuntimeException(__('Rebuild warehouse snapshots with the updated Java backend to capture internal reservations.', 'lavka-price-sync'));
    }
    if ($ids !== $expected_ids
        || count($generations) !== count($expected_ids) || count(array_filter($generations, static fn($id) => (int)$id > 0)) !== count($expected_ids)
        || ($context['periodFrom'] ?? '') !== $query['period']['from'] || ($context['periodTo'] ?? '') !== $query['period']['to']) {
        throw new RuntimeException(__('The analytics response is incomplete. No purchase preview was accepted.', 'lavka-price-sync'));
    }
    if ($state['context'] !== null && wp_json_encode($state['context']) !== wp_json_encode($body['context'])) {
        throw new RuntimeException(__('Snapshot generations changed while loading. Start a new preview.', 'lavka-price-sync'));
    }
    $state['context'] = $body['context'];
    if ((int)$body['totals']['productCount'] > LPS_PURCHASE_MAX_SKUS) throw new RuntimeException(__('The preview exceeds 10000 SKU. Narrow the scenario filters.', 'lavka-price-sync'));
    $results = [];
    foreach ($body['rows'] as $row) {
        $sku = (string)($row['sku'] ?? '');
        $canonical = lps_assembly_key($sku);
        if ($sku === '' || isset($state['seenSkus'][$canonical])) throw new RuntimeException(__('The analytics response contains missing or repeated SKU.', 'lavka-price-sync'));
        if ($state['phase'] === 'children' && !in_array($canonical, array_map('lps_assembly_key', $state['pendingChildren'][0]), true))
            throw new RuntimeException(__('The analytics response contains missing or repeated SKU.', 'lavka-price-sync'));
        $state['seenSkus'][$canonical] = true;
        $state['phaseCount']++;
        if ($state['phase'] === 'roots') $state['rootSkus'][] = $sku;
        $generation_by_warehouse = array_column($context['warehouses'], 'generationId', 'id');
        foreach (($row['internalTransferReservations']['accounts'] ?? []) as $account) {
            if ((int)($generation_by_warehouse[$account['sourceWarehouseId']] ?? 0) !== (int)($account['generationId'] ?? -1)) {
                throw new RuntimeException(__('Snapshot generations changed while loading. Start a new preview.', 'lavka-price-sync'));
            }
        }
        $row['supplierPrices'] = function_exists('lps_sp_product') ? lps_sp_product($sku, (array)($row['dimensions']['currentSuppliers'] ?? []), $state['supplierPriceVersions'] ?? []) : [];
        $state['rows'][$sku] = $row;
        $result = lps_purchase_calculate($row, $state['groups'], $state['periodDays'], $state['allowTransfers'], [], $state['transitWarehouseIds']);
        if ($state['transitWarehouseIds'] && $result['transitPool'] !== null) {
            $generation = array_column($result['transitSources'], 'generationId', 'warehouseId');
            ksort($generation, SORT_NUMERIC);
            if ($state['transitGenerationId'] !== null && $state['transitGenerationId'] !== $generation) {
                throw new RuntimeException(__('Snapshot generations changed while loading. Start a new preview.', 'lavka-price-sync'));
            }
            $state['transitGenerationId'] = $generation;
        }
        // The assembly graph supplies BALL2 when loading finishes.
        if (empty($state['receiptAnswers']) && empty($state['coldCoverage']['excludeFreezing'])) $results[] = $result;
    }
    $next = (string)($body['nextCursor'] ?? '');
    if ($next !== '' && (isset($state['seenCursors'][$next]) || !$body['rows'])) throw new RuntimeException(__('The analytics service returned a repeated page cursor.', 'lavka-price-sync'));
    if (count($state['rows']) > LPS_PURCHASE_MAX_SKUS) throw new RuntimeException(__('The preview exceeds 10000 SKU. Narrow the scenario filters.', 'lavka-price-sync'));
    $state['seenCursors'][$next] = true;
    $state['cursor'] = $next;
    if ($next === '') {
        if ($state['phaseCount'] !== (int)$body['totals']['productCount']) throw new RuntimeException(__('The analytics response is incomplete. No purchase preview was accepted.', 'lavka-price-sync'));
        if ($state['phase'] === 'roots') {
            $state['assemblyGraph'] = lps_purchase_assembly_graph($state);
            $missing = [];
            foreach ($state['assemblyGraph']['nodes'] as $node) if (!isset($state['seenSkus'][lps_assembly_key($node['sku'])])) $missing[] = $node['sku'];
            $state['pendingChildren'] = array_chunk($missing, 100);
            $state['phase'] = 'children';
        } else array_shift($state['pendingChildren']);
        $state['seenCursors'] = []; $state['phaseCount'] = 0;
        $state['complete'] = !$state['pendingChildren'];
    }
    if ($state['complete']) {
        $outside = array_diff_key($state['receiptAnswers']['quantities'] ?? [], $state['seenSkus'] ?? []);
        if ($outside) throw new InvalidArgumentException(sprintf(__('Incoming SKUs missing from this scenario: %s', 'lavka-price-sync'), implode(', ', array_keys($outside))));
        $state = lps_purchase_capture_current_stock($state);
        $results = lps_purchase_calculate_network($state);
    }
    $state['page']++;
    $draft_revision = $state['complete'] && function_exists('lps_purchase_draft_save')
        ? lps_purchase_draft_save($token, $state, $results, 0) : 0;
    set_transient(lps_purchase_session_key($token), $state, 2 * HOUR_IN_SECONDS);
    return ['draftRevision' => $draft_revision, 'items' => $results, 'replaceItems' => $state['complete'], 'loaded' => count($state['rows']), 'total' => isset($state['assemblyGraph']) ? count($state['assemblyGraph']['nodes']) : (int)$body['totals']['productCount'],
        'page' => $state['page'], 'complete' => $state['complete'], 'warnings' => $body['warnings'] ?? [], 'context' => $state['context'], 'currentStockCapture' => $state['currentStockCapture'] ?? null];
}

function lps_purchase_adjust(string $token, string $sku, array $input, ?int $revision = null): array {
    $state = lps_purchase_session($token);
    if (!$state['complete'] || !isset($state['rows'][$sku])) throw new InvalidArgumentException(__('Complete the preview before adjusting quantities.', 'lavka-price-sync'));
    if (!empty($state['draftRevision']) && $revision !== $state['draftRevision'])
        throw new InvalidArgumentException(__('This draft changed in another tab. Reopen it before saving.', 'lavka-price-sync'));
    $edits = [];
    foreach ($state['groups'] as $group) {
        $source = is_array($input[$group['code']] ?? null) ? $input[$group['code']] : [];
        foreach (['inTransit', 'openOrders', 'pack', 'moq', 'quantity', 'requiredTransfer'] as $field) {
            $value = $source[$field] ?? null;
            $number = lps_purchase_number($value, $field === 'pack' ? 0.000001 : 0);
            if ($value !== null && $value !== '' && $number === null) throw new InvalidArgumentException(__('Enter valid non-negative quantities and a positive pack quantity.', 'lavka-price-sync'));
            $edits[$group['code']][$field] = $number;
        }
        $edits[$group['code']]['packRounding'] = lps_purchase_pack_mode($source, lps_purchase_pack_mode($group));
        $edits[$group['code']]['reason'] = sanitize_text_field((string)($source['reason'] ?? ''));
        $edits[$group['code']]['receiptsReviewed'] = ($source['receiptsReviewed'] ?? false) === true;
    }
    $state['edits'][$sku] = $edits;
    $results = lps_purchase_calculate_network($state);
    $draft_revision = function_exists('lps_purchase_draft_save')
        ? lps_purchase_draft_save($token, $state, $results, $state['draftRevision'] ?? 0) : 0;
    set_transient(lps_purchase_session_key($token), $state, 2 * HOUR_IN_SECONDS);
    return ['items' => $results, 'draftRevision' => $draft_revision];
}

add_action('wp_ajax_lps_purchase_planning', static function (): void {
    if (!current_user_can(LPS_CAP)) wp_send_json_error(['message' => __('Access denied.', 'lavka-price-sync')], 403);
    check_ajax_referer(LPS_PURCHASE_NONCE);
    $input = json_decode((string)wp_unslash($_POST['payload'] ?? '{}'), true);
    if (!is_array($input)) wp_send_json_error(['message' => __('Invalid request.', 'lavka-price-sync')], 400);
    try {
        switch (sanitize_key(wp_unslash($_POST['operation'] ?? ''))) {
            case 'drafts': $result = ['items'=>lps_purchase_drafts_list()]; break;
            case 'open': $result = lps_purchase_draft_open((string)($input['token'] ?? '')); break;
            case 'start': $result = lps_purchase_start(absint($input['scenarioId'] ?? 0), absint($input['version'] ?? 0), (array)($input['receiptAnswers'] ?? [])); break;
            case 'page': $result = lps_purchase_page((string)($input['token'] ?? ''), absint($input['page'] ?? 0)); break;
            case 'adjust': $result = lps_purchase_adjust((string)($input['token'] ?? ''), (string)($input['sku'] ?? ''), (array)($input['groups'] ?? []), isset($input['revision']) ? absint($input['revision']) : null); break;
            default: throw new InvalidArgumentException(__('Invalid request.', 'lavka-price-sync'));
        }
        wp_send_json_success($result);
    } catch (InvalidArgumentException $error) {
        wp_send_json_error(['message' => $error->getMessage()], 409);
    } catch (RuntimeException $error) {
        wp_send_json_error(['message' => $error->getMessage()], 502);
    }
});

add_action('admin_menu', static function (): void {
    add_submenu_page(function_exists('paint_core_lavka_admin_parent_slug') ? paint_core_lavka_admin_parent_slug() : 'lps-main',
        __('Supplier order preview', 'lavka-price-sync'), __('Supplier order preview', 'lavka-price-sync'), LPS_CAP, LPS_PURCHASE_PAGE, 'lps_purchase_render');
}, 20);

add_action('admin_enqueue_scripts', static function (): void {
    if (sanitize_key(wp_unslash($_GET['page'] ?? '')) !== LPS_PURCHASE_PAGE) return;
    $base = dirname(__DIR__);
    wp_enqueue_style('lps-purchase-planning', plugins_url('assets/purchase-planning.css', $base . '/lavka-price-sync.php'), [], filemtime($base . '/assets/purchase-planning.css'));
    wp_enqueue_script('lps-purchase-planning', plugins_url('assets/purchase-planning.js', $base . '/lavka-price-sync.php'), [], filemtime($base . '/assets/purchase-planning.js'), true);
    wp_localize_script('lps-purchase-planning', 'LPS_PURCHASE', ['ajaxUrl' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce(LPS_PURCHASE_NONCE),
        'exportUrl' => admin_url('admin-post.php'), 'locale' => str_replace('_', '-', determine_locale()), 'i18n' => lps_purchase_i18n()]);
});

function lps_purchase_render(): void {
    if (!current_user_can(LPS_CAP)) return;
    ?>
    <div class="wrap lps-purchase" id="lps-purchase">
        <h1><?php echo esc_html__('Supplier order preview', 'lavka-price-sync'); ?></h1>
        <p class="notice notice-info inline"><?php echo esc_html(lps_purchase_i18n()['assemblyHelp']); ?></p>
        <p class="description"><?php echo esc_html(lps_purchase_i18n()['stockReportHelp']); ?></p>
        <p class="description"><?php echo esc_html(lps_purchase_i18n()['assemblyDemandHelp']); ?></p>
        <p class="notice notice-info inline"><?php echo esc_html__('Choose whether to count one-off sales in this forecast. The scenario limits the adjustment for days out of stock. Returns are shown separately. This preview creates no documents, orders or reservations.', 'lavka-price-sync'); ?></p>
        <p><?php echo esc_html(lps_purchase_i18n()['draftHelp']); ?></p>
        <div class="lps-purchase-toolbar">
            <label><?php echo esc_html__('Saved order drafts', 'lavka-price-sync'); ?>
                <select id="lps-purchase-drafts"><option value="">—</option>
                <?php if (function_exists('lps_purchase_drafts_list')) foreach (lps_purchase_drafts_list() as $draft): ?>
                    <option value="<?php echo esc_attr($draft['token']); ?>"><?php echo esc_html($draft['title'] . ' · ' . $draft['created_at'] . ' UTC'); ?></option>
                <?php endforeach; ?>
                </select>
            </label>
            <button class="button" type="button" id="lps-purchase-open"><?php echo esc_html__('Open draft', 'lavka-price-sync'); ?></button>
        </div>
        <?php $group_names = function_exists('lavka_get_global_warehouse_groups') ? array_column(lavka_get_global_warehouse_groups(), 'name', 'code') : []; ?>
        <form id="lps-purchase-form" class="lps-purchase-toolbar">
            <label><?php echo esc_html__('Analytics scenario', 'lavka-price-sync'); ?> <select id="lps-purchase-scenario" required><option value="">—</option>
                <?php foreach (lps_analytics_scenarios_list() as $scenario): if (empty($scenario['profile']['purchasePlanning']['enabled']) || $scenario['status'] !== 'active') continue; ?>
                    <?php
                    $plan = $scenario['profile']['purchasePlanning'];
                    $destinations = [];
                    foreach ($plan['groups'] ?? [] as $g) $destinations[$g['code']] = $group_names[$g['code']] ?? $g['code'];
                    $period = lps_analytics_period_resolve($scenario['profile']['period'] ?? []);
                    $horizons = [];
                    if (!empty($plan['coldCoverageEnabled'])) {
                        $horizons[] = sprintf(__('Non-freezing stock: %s days', 'lavka-price-sync'), $plan['nonFreezingTargetDays']);
                        if (empty($plan['excludeFreezing'])) $horizons[] = sprintf(__('Freezing stock: %s days', 'lavka-price-sync'), $plan['freezingTargetDays']);
                    } else {
                        foreach ($plan['groups'] ?? [] as $g) $horizons[] = sprintf(__('%1$s: %2$s stock days', 'lavka-price-sync'), $destinations[$g['code']], $g['targetDays']);
                    }
                    if (!empty($plan['excludeFreezing'])) $horizons[] = __('Order only non-freezing products', 'lavka-price-sync');
                    ?>
                    <option data-one-off="<?php echo !empty($plan['includeOneOffSales']) ? 'INCLUDE' : 'EXCLUDE'; ?>" data-groups="<?php echo esc_attr(json_encode($destinations)); ?>" data-scope="<?php echo esc_attr(implode(' — ', $period) . ' · ' . implode(' · ', $horizons)); ?>" value="<?php echo esc_attr($scenario['id']); ?>" data-version="<?php echo esc_attr($scenario['version']); ?>"><?php echo esc_html($scenario['name'] . ' · v' . $scenario['version']); ?></option>
                <?php endforeach; ?>
            </select></label>
            <fieldset id="lps-purchase-deliveries" hidden>
                <legend><?php echo esc_html__('Deliveries for this calculation', 'lavka-price-sync'); ?></legend>
                <p id="lps-purchase-scope"></p>
                <?php lps_one_off_control('lps-purchase-one-off', false, 'EXCLUDE'); ?>
                <div class="lps-purchase-inputs">
                    <label><span><?php echo esc_html__('Will stock on Transport and Receiving arrive in time?', 'lavka-price-sync'); ?></span>
                        <select id="lps-purchase-transit" required><option value="">—</option>
                            <option value="INCLUDE"><?php echo esc_html__('Yes, count it as incoming stock', 'lavka-price-sync'); ?></option>
                            <option value="EXCLUDE"><?php echo esc_html__('No, exclude it from this order calculation', 'lavka-price-sync'); ?></option>
                        </select></label>
                    <label><span><?php echo esc_html__('Are there other confirmed receipts due in time?', 'lavka-price-sync'); ?></span>
                        <select id="lps-purchase-other" required><option value="">—</option>
                            <option value="NONE"><?php echo esc_html__('No other receipts', 'lavka-price-sync'); ?></option>
                            <option value="LIST"><?php echo esc_html__('Yes, enter quantities by receiving group', 'lavka-price-sync'); ?></option>
                        </select></label>
                </div>
                <div id="lps-purchase-list" hidden>
                    <p><?php echo esc_html__('Enter one SKU and quantity per line. Include only additional receipts outside Transport, Receiving and internal transfers.', 'lavka-price-sync'); ?></p>
                    <div class="lps-purchase-inputs" id="lps-purchase-lines"></div>
                </div>
            </fieldset>
            <button class="button button-primary" type="submit" id="lps-purchase-start"><?php echo esc_html__('Calculate preview', 'lavka-price-sync'); ?></button>
            <button class="button" type="button" id="lps-purchase-cancel" disabled><?php echo esc_html__('Cancel', 'lavka-price-sync'); ?></button>
            <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=' . LPS_ANALYTICS_SCENARIOS_PAGE)); ?>"><?php echo esc_html__('Manage scenarios', 'lavka-price-sync'); ?></a>
            <span class="spinner" id="lps-purchase-spinner"></span>
        </form>
        <div id="lps-purchase-message" role="status" aria-live="polite"></div>
        <div id="lps-purchase-context"></div>
        <fieldset class="lps-purchase-filters" id="lps-purchase-filters" disabled>
            <legend><?php echo esc_html__('Result filters', 'lavka-price-sync'); ?></legend>
            <label><input type="checkbox" id="lps-purchase-hide-minimum-zero"> <?php echo esc_html__('Hide products with minimum stock 0', 'lavka-price-sync'); ?></label>
            <label><input type="checkbox" id="lps-purchase-hide-no-sales"> <?php echo esc_html__('Hide products without sales in the selected period', 'lavka-price-sync'); ?></label>
            <label><span><?php echo esc_html__('Product group', 'lavka-price-sync'); ?></span><select id="lps-purchase-product-group"><option value=""><?php echo esc_html__('All products', 'lavka-price-sync'); ?></option></select></label>
            <label><span><?php echo esc_html__('Product subgroup', 'lavka-price-sync'); ?></span><select id="lps-purchase-product-subgroup"><option value=""><?php echo esc_html__('All products', 'lavka-price-sync'); ?></option></select></label>
            <label><span><?php echo esc_html__('To order', 'lavka-price-sync'); ?></span><select id="lps-purchase-order-filter">
                <option value="all"><?php echo esc_html__('All products', 'lavka-price-sync'); ?></option>
                <option value="need"><?php echo esc_html__('Has preliminary need', 'lavka-price-sync'); ?></option>
                <option value="ready"><?php echo esc_html__('Has ready purchase recommendation', 'lavka-price-sync'); ?></option>
            </select></label>
            <button class="button" type="button" id="lps-purchase-reset-filters"><?php echo esc_html__('Reset filters', 'lavka-price-sync'); ?></button>
            <strong id="lps-purchase-filter-count"></strong>
            <p class="description"><?php echo esc_html__('Filters change only the on-screen view. Preliminary need is calculated before expected receipts; a ready recommendation appears only after all supply checks.', 'lavka-price-sync'); ?></p>
        </fieldset>
        <details><summary><?php echo esc_html__('Report parameters', 'lavka-price-sync'); ?></summary><pre id="lps-purchase-parameters"></pre></details>
        <details id="lps-purchase-warnings" hidden><summary><?php echo esc_html__('Source warnings', 'lavka-price-sync'); ?></summary><pre></pre></details>
        <div class="lps-purchase-toolbar">
            <button class="button" type="button" data-export="csv" disabled><?php echo esc_html__('Export CSV', 'lavka-price-sync'); ?></button>
            <button class="button" type="button" data-export="xlsx" disabled><?php echo esc_html__('Export XLSX', 'lavka-price-sync'); ?></button>
            <button class="button" id="lps-purchase-prev" disabled type="button"><?php echo esc_html__('Previous', 'lavka-price-sync'); ?></button>
            <span id="lps-purchase-page"></span>
            <button class="button" id="lps-purchase-next" disabled type="button"><?php echo esc_html__('Next', 'lavka-price-sync'); ?></button>
        </div>
        <p class="description"><?php echo esc_html__('The export has one row per SKU, including children with zero supplier order. Parent and child lists show the assembly links. XLSX also includes warehouse group detail and individual warehouse stock.', 'lavka-price-sync'); ?></p>
        <p class="description"><?php echo esc_html__('Surplus / shortage: available stock plus confirmed receipts allocated to this group, minus forecast, minimum reserve, child demand and additional preorders. Before new purchases and proposed inter-group transfers; negative means shortage. Blank means incomplete data.', 'lavka-price-sync'); ?></p>
        <div id="lps-purchase-results"></div>
    </div>
    <?php
}

add_action('admin_post_lps_purchase_export', static function (): void {
    if (!current_user_can(LPS_CAP)) wp_die(esc_html__('Access denied.', 'lavka-price-sync'));
    check_admin_referer(LPS_PURCHASE_NONCE);
    try {
        $state = lps_purchase_session((string)wp_unslash($_POST['token'] ?? ''));
        if (!$state['complete']) throw new InvalidArgumentException(__('Complete the preview before exporting.', 'lavka-price-sync'));
        if (!empty($state['draftRevision']) && absint($_POST['revision'] ?? 0) !== $state['draftRevision'])
            throw new InvalidArgumentException(__('This draft changed in another tab. Reopen it before saving.', 'lavka-price-sync'));
        $fresh_graph = !empty($state['draftRevision']) ? $state['assemblyGraph'] : lps_purchase_assembly_graph($state);
        if ($fresh_graph['revision'] !== $state['assemblyGraph']['revision']) throw new InvalidArgumentException(__('Assembly recipes changed. Start a new preview before exporting.', 'lavka-price-sync'));
        $t = lps_purchase_i18n();
        $results = $state['draftResults'] ?? lps_purchase_calculate_network($state);
        $summary = lps_purchase_export_summary($state, $results);
        $keys = ['sku', 'product', 'group', 'assemblyRole', 'parents', 'children', 'manufacturingNeed', 'receivingWarehouse', 'minimumWarehouse', 'minimumReserve', 'physical', 'available', 'internalReserved', 'planningAvailable', 'internalTransferAccounts', 'sales', 'availableDays', 'stockoutDays', 'availabilityStatus', 'estimatedLostSales', 'appliedLostSales', 'adjustedSales', 'maxDemandMultiplier', 'demandStatus', 'returns', 'coverage', 'ownTarget', 'customerPreorders', 'preorderAdditionalDemand', 'expectedFreeAfterPreorders', 'preorderUncoveredAfterReceipts', 'preorderLines', 'componentDemand', 'childContributions', 'target', 'need', 'transfer', 'supplyFromGroupCode', 'plannedTransferIn', 'plannedTransferOut', 'inTransit', 'openOrders', 'pack', 'packRounding', 'moq', 'purchase', 'quantity', 'final', 'reason'];
        $columns = array_map(static fn($key) => ['key' => $key, 'label' => $t[$key]], $keys);
        $stock_columns = [];
        foreach (['allWarehousesPhysical','periodExpense','forecastBalance','excessStock','stockMonths'] as $key) $stock_columns[] = ['key' => $key, 'label' => $t[$key]];
        foreach (['periodExpense','componentDemand','excessStock','stockMonths'] as $key) $stock_columns[] = ['key' => 'all_' . $key, 'label' => $t['allWarehouses'] . ': ' . $t[$key]];
        array_splice($columns, 3, 0, $stock_columns);
        $columns[] = ['key' => 'childCoverageShortfall', 'label' => $t['childCoverageShortfall']];
        $columns[] = ['key' => 'childCoverageWarning', 'label' => __('Child demand coverage warning', 'lavka-price-sync')];
        $columns[] = ['key' => 'supplierPrices', 'label' => $t['supplierPrices']];
        $columns[] = ['key' => 'status', 'label' => __('Status', 'lavka-price-sync')];
        $columns[] = ['key' => 'coldStatus', 'label' => $t['coldCoverage']];
        $columns[] = ['key' => 'planningNotes', 'label' => __('Calculation notes', 'lavka-price-sync')];
        $columns[] = ['key' => 'currentStockCapturedAt', 'label' => $t['currentStockCapture']];
        $columns[] = ['key' => 'transitWarehouses', 'label' => $t['transitWarehouses']];
        $columns[] = ['key' => 'transitStatus', 'label' => $t['transitStatus']];
        $columns[] = ['key' => 'transitPool', 'label' => $t['transitPool']];
        $columns[] = ['key' => 'receiptsReviewed', 'label' => $t['receiptsReviewed']];
        $columns[] = ['key' => 'transitSource', 'label' => __('Transit source snapshot (JSON)', 'lavka-price-sync')];
        foreach (['supplier' => __('Current supplier', 'lavka-price-sync'), 'scenario' => __('Analytics scenario', 'lavka-price-sync'),
            'period' => __('Report period', 'lavka-price-sync'), 'leadTimeDays' => $t['leadTimeDays'], 'targetDays' => $t['targetDays'],
            'safetyDays' => $t['safetyDays'], 'groupsRevision' => __('Warehouse group revision', 'lavka-price-sync')] as $key => $label) {
            $columns[] = ['key' => $key, 'label' => $label];
        }
        $rows = [];
        $relations = lps_purchase_report_relations($state);
        foreach ($results as $calculated) {
            if (!lps_purchase_report_includes($calculated)) continue;
            $is_child = lps_purchase_report_is_child($calculated);
            $sku = $calculated['sku']; $raw = $state['rows'][$sku] ?? [];
            $links = $relations[lps_assembly_key($sku)] ?? [];
            foreach ($calculated['groups'] as $group) {
                $stock_report = $calculated['stockReport']['groups'][$group['groupCode']];
                $record = ['sku' => (string)$sku, 'product' => $calculated['productName'], 'group' => $group['groupName'],
                    'assemblyRole' => $is_child ? $t['childProduct'] : (!empty($links['children']) ? $t['parentProduct'] : $t['supplierOrder']),
                    'parents' => $links['parents'] ?? '', 'children' => $links['children'] ?? '',
                    'manufacturingNeed' => $group['manufacturingNeed'],
                    'coldStatus' => $t['coldStatuses'][$calculated['coldCoverage']['status']] ?? $t['coldStatuses']['UNKNOWN'],
                    'receivingWarehouse' => $group['receivingWarehouseId'], 'available' => $group['available'], 'sales' => $stock_report['regularSales'],
                    'internalReserved' => $group['internalReserved'], 'customerPreorders' => $group['customerPreorders'],
                    'preorderAdditionalDemand' => $group['preorderAdditionalDemand'],
                    'expectedFreeAfterPreorders' => $group['expectedFreeAfterPreorders'], 'preorderUncoveredAfterReceipts' => $group['preorderUncoveredAfterReceipts'],
                    'preorderLines' => wp_json_encode($group['preorderLines'], JSON_UNESCAPED_UNICODE),
                    'physical' => $stock_report['physical'], 'ownTarget' => $group['ownTarget'], 'componentDemand' => $group['componentDemand'],
                    'allWarehousesPhysical' => $calculated['stockReport']['total']['physical'],
                    'forecastBalance' => lps_purchase_forecast_balance($stock_report, $group),
                    'periodExpense' => $stock_report['periodExpense'], 'excessStock' => $stock_report['excessStock'], 'stockMonths' => $stock_report['stockMonths'],
                    'childCoverageShortfall' => $group['childCoverageShortfall'],
                    'childCoverageWarning' => ($group['childCoverageShortfall'] ?? 0) > 0 ? $t['childCoverageWarning'] : '',
                    'childContributions' => wp_json_encode($group['childContributions'], JSON_UNESCAPED_UNICODE),
                    'planningAvailable' => $group['planningAvailable'],
                    'internalTransferAccounts' => wp_json_encode($calculated['internalTransferAccounts'], JSON_UNESCAPED_UNICODE),
                    'minimumWarehouse' => $group['minimumWarehouseName'] . ' (#' . $group['minimumWarehouseId'] . ')', 'minimumReserve' => $group['minimumReserve'],
                    'returns' => $group['returns'], 'coverage' => $group['coverageDays'], 'target' => $group['target'], 'need' => $group['needBeforeReceipts'],
                    'transfer' => wp_json_encode($group['transfers'], JSON_UNESCAPED_UNICODE),
                    'supplierPrices' => wp_json_encode($raw['supplierPrices'] ?? [], JSON_UNESCAPED_UNICODE),
                    'supplyFromGroupCode' => $group['supplyFromGroupCode'], 'plannedTransferIn' => $group['plannedTransferIn'], 'plannedTransferOut' => $group['plannedTransferOut'],
                    'packRounding' => $t['packModes'][$group['packRounding']],
                    'estimatedLostSales' => $group['demand']['estimatedLostSales'], 'appliedLostSales' => $group['demand']['appliedLostSales'],
                    'availableDays' => $group['availability']['availableDays'], 'stockoutDays' => $group['availability']['stockoutDays'],
                    'availabilityStatus' => $t['availabilityStatuses'][$group['availability']['status']],
                    'adjustedSales' => $group['demand']['adjustedSales'], 'maxDemandMultiplier' => $group['demand']['maxDemandMultiplier'],
                    'demandStatus' => $t['demandStatuses'][$group['demand']['status']],
                    'purchase' => $is_child ? 0.0 : $group['recommendedQuantity'], 'quantity' => $group['managerQuantity'], 'final' => $is_child ? 0.0 : $group['finalQuantity'], 'reason' => $group['managerReason'],
                    'status' => $group['status'] . ($group['issues'] ? ': ' . implode(', ', $group['issues']) : '')];
                $record += $group['inputs'];
                foreach (['periodExpense','componentDemand','excessStock','stockMonths'] as $key) $record['all_' . $key] = $calculated['stockReport']['total'][$key];
                $settings = array_values(array_filter($state['groups'], static fn($settings) => $settings['code'] === $group['groupCode']))[0];
                $record += ['supplier' => implode(', ', $calculated['supplier']), 'scenario' => $state['scenario']['name'] . ' v' . $state['scenario']['version'],
                    'period' => $state['query']['period']['from'] . ' - ' . $state['query']['period']['to'],
                    'leadTimeDays' => $settings['leadTimeDays'], 'targetDays' => !empty($calculated['coldCoverage']['enabled']) ? $calculated['coldCoverage']['targetDays'] : $settings['targetDays'], 'safetyDays' => $settings['safetyDays'],
                    'planningNotes' => implode('; ', array_map(static fn($code) => $t['notes'][$code] ?? $code, $group['notes'] ?? [])),
                    'currentStockCapturedAt' => $state['currentStockCapture']['capturedAt'] ?? '',
                    'groupsRevision' => $state['groupsRevision'], 'transitWarehouses' => implode(', ', $state['transitWarehouseIds']),
                    'transitStatus' => $calculated['transitStatus'], 'transitPool' => $calculated['transitPool'], 'receiptsReviewed' => $group['receiptsReviewed'] ? 'YES' : 'NO',
                    'transitSource' => wp_json_encode($raw['inTransitStock'] ?? null, JSON_UNESCAPED_UNICODE)];
                foreach ($record as &$value) if (is_string($value) && preg_match('/^[\s]*[=+@\-]/u', $value)) $value = "'" . $value;
                unset($value);
                $rows[] = $record;
            }
        }
        $metadata = lps_product_analytics_export_metadata($state['query'], []);
        $metadata['scenario'] = $state['scenario']['name'] . ' v' . $state['scenario']['version'];
        if (preg_match('/^[\s]*[=+@\-]/u', $metadata['scenario'])) $metadata['scenario'] = "'" . $metadata['scenario'];
        $metadata['oneOffSales'] = lps_one_off_modes()[$state['query']['calculation']['oneOffSales'] ?? 'EXCLUDE'];
        $metadata['warehouseGroupsRevision'] = $state['groupsRevision'];
        $metadata['currentStockCapture'] = wp_json_encode($state['currentStockCapture'] ?? null);
        $confirmation = $state['supplyConfirmation'] ?? [];
        if (isset($state['receiptAnswers'])) {
            $confirmation['transit'] = $state['receiptAnswers']['transit'];
            $confirmation['otherReceipts'] = $state['receiptAnswers']['other'];
            $confirmation['listedSkus'] = count($state['receiptAnswers']['quantities']);
        }
        $metadata['supplyConfirmation'] = wp_json_encode($confirmation);
        $metadata['assemblyRecipeRevision'] = $state['assemblyGraph']['revision'];
        $metadata['transitWarehouseIds'] = wp_json_encode($state['transitWarehouseIds']);
        $metadata['transitGenerationId'] = $state['transitGenerationId'];
        $metadata['warehouseGroups'] = wp_json_encode($state['groups'], JSON_UNESCAPED_UNICODE);
        $metadata['generationId'] = wp_json_encode($state['context'], JSON_UNESCAPED_UNICODE);
        $filename = 'purchase-preview-' . gmdate('Ymd-His');
        usort($rows, static fn($a, $b) => strcmp($a['sku'], $b['sku']));
        if (($_POST['format'] ?? '') === 'xlsx') lps_product_analytics_export_xlsx($summary['columns'], $summary['rows'], $metadata, $filename . '.xlsx',
            [['title' => __('Warehouse group detail', 'lavka-price-sync'), 'columns' => $columns, 'rows' => $rows]], __('Supplier order summary', 'lavka-price-sync'));
        lps_product_analytics_export_csv($summary['columns'], $summary['rows'], $filename . '.csv');
    } catch (InvalidArgumentException | RuntimeException $error) { wp_die(esc_html($error->getMessage())); }
});
