<?php
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/analytics-one-off.php';
require_once __DIR__ . '/analytics-conditions.php';

// The current and monthly tables are replaced together when a generation is published.
function lps_investment_read(string $sql, array $args = []): array {
    global $wpdb;
    $rows = $wpdb->get_results(lps_product_analytics_prepare($sql, $args), ARRAY_A);
    if ($wpdb->last_error !== '') {
        throw new RuntimeException(__('Could not read the monthly inventory snapshots.', 'lavka-price-sync'));
    }
    return $rows ?: [];
}

function lps_investment_warehouse_options(): array {
    $tables = lps_product_analytics_tables();
    $names = [];
    foreach (lps_investment_read("SELECT warehouse_id,warehouse_name FROM {$tables['generation']}
        WHERE source_database='Paint_Ua' AND status='ACTIVE' ORDER BY id") as $row) {
        $id = (int)$row['warehouse_id'];
        $names[$id] = trim((string)$row['warehouse_name']) ?: '#' . $id;
    }
    // The scenario directory also lists warehouses awaiting their first publication.
    $directory = lps_accounting_prices_warehouse_directory();
    foreach ($directory['items'] as $entry) $names[$entry['id']] = $entry['name'];
    ksort($names, SORT_NUMERIC);
    return $names;
}

function lps_investment_branch_filter(array $rules, array $levels, array &$args): string {
    $sql = '';
    foreach (['INCLUDE','EXCLUDE'] as $mode) {
        $alternatives = [];
        foreach ($rules as $rule) {
            if ($rule['mode'] !== $mode) continue;
            $terms = [];
            foreach ($rule['path'] as $index => $name) {
                $terms[] = $levels[$index] . '=%s';
                $args[] = $name;
            }
            $alternatives[] = '(' . implode(' AND ', $terms) . ')';
        }
        if ($alternatives) {
            $sql .= ($mode === 'EXCLUDE' ? ' AND NOT (' : ' AND (') . implode(' OR ', $alternatives) . ')';
        }
    }
    return $sql;
}

/** Match scenario codes as stored in Folio, independently of local display names. */
function lps_investment_scenario_selection(array $selection, array $columns, array &$args): string {
    if (empty($selection['values']) || $selection['mode'] === 'ANY') return '';
    lps_analytics_check_filter_limit($selection['values']);
    $placeholders = implode(',', array_fill(0, count($selection['values']), '%s'));
    $parts = [];
    foreach ($columns as $column) {
        $parts[] = "$column IN ($placeholders)";
        array_push($args, ...$selection['values']);
    }
    return ($selection['mode'] === 'EXCLUDE' ? ' AND NOT (' : ' AND (') . implode(' OR ', $parts) . ')';
}

function lps_investment_scenario_groups(array $filters, array &$args): string {
    $codes = [];
    for ($i = 1; $i <= 6; $i++) $codes[] = "COALESCE(c.group_level_{$i}_code,'')";
    $sql = lps_investment_scenario_selection($filters['groups'] ?? [], $codes, $args);
    foreach ($codes as $index => $column) {
        $sql .= lps_investment_scenario_selection($filters['groupLevel' . ($index + 1)] ?? [], [$column], $args);
    }
    return $sql . lps_investment_branch_filter($filters['groupBranches'] ?? [], $codes, $args);
}

/** Custom group selection replaces only the saved catalogue conditions for this run. */
function lps_investment_catalogue_scope(array $filters, string $scope): array {
    $saved = array_intersect_key($filters, array_flip(['groups','groupLevel1','groupLevel2','groupLevel3','groupLevel4','groupLevel5','groupLevel6','groupBranches']));
    if (!in_array($scope, ['scenario', 'custom'], true)) {
        throw new InvalidArgumentException(__('Invalid catalogue selection.', 'lavka-price-sync'));
    }
    return [$saved, $scope === 'custom' ? [] : $saved];
}

function lps_investment_scenario_labels(array $groups): array {
    $rows = [];
    foreach ($groups as $key => $rule) {
        if ($key === 'groupBranches') {
            foreach ($rule as $branch) $rows[] = [$branch['mode'], implode(' › ', $branch['path'])];
        } else {
            $label = $key === 'groups' ? __('Group or subgroup', 'lavka-price-sync') :
                sprintf(__('Group level %d', 'lavka-price-sync'), (int)substr($key, -1));
            foreach ($rule['values'] as $value) $rows[] = [$rule['mode'], $label . ' · ' . $value];
        }
    }
    return $rows;
}

function lps_investment_data(string $from, string $to, string $supplier, array $warehouse_ids, array $rules, array $scenario_groups = [], array $scenario_suppliers = [], string $one_off = 'INCLUDE'): array {
    global $wpdb;
    $t = lps_product_analytics_tables();
    // Pin both the catalogue dimensions and the economic facts for all warehouses.
    if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false ||
        $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY') === false) {
        throw new RuntimeException(__('Could not read the monthly inventory snapshots.', 'lavka-price-sync'));
    }
    try {
        $gens = $warehouse_ids ? lps_investment_read("SELECT id, warehouse_id, horizon_months, as_of_date, monthly_metric_rows, analytics_schema_version
            FROM {$t['generation']} WHERE source_database='Paint_Ua' AND warehouse_id IN (" . implode(',', array_fill(0, count($warehouse_ids), '%d')) . ")
            AND status='ACTIVE' AND completed_at IS NOT NULL AND analytics_schema_version >= 2 ORDER BY id DESC", $warehouse_ids) : [];
        $coverage = $ids = $group_ids = $suppliers = $branches = $amounts = [];
        foreach ($gens as $g) {
            $id = (int)$g['id'];
            $wh = (int)$g['warehouse_id'];
            if (isset($ids[$wh])) continue;
            $ids[$wh] = $id;
            if ((int)$g['analytics_schema_version'] >= 3) $group_ids[] = $id;
            elseif ($rules || $scenario_groups) continue;
            $asof = $g['as_of_date'];
            if (!$asof && $g['monthly_metric_rows'] > 0) {
                // Older publications did not record as_of_date. Use only observed month bounds.
                $bounds = lps_investment_read("SELECT MIN(month_start) AS first_month, MAX(month_start) AS last_month
                    FROM {$t['monthly']} WHERE generation_id=%d", [$id])[0];
                if ($bounds['first_month']) $coverage[$wh] = [$bounds['first_month'], $bounds['last_month']];
            } elseif ($asof && (int)$g['horizon_months'] > 0) {
                $month = new DateTimeImmutable(substr($asof, 0, 7) . '-01');
                $first = $month->modify('-' . ((int)$g['horizon_months'] - 1) . ' months');
                // A snapshot taken on the last day may still precede later sales that day.
                $coverage[$wh] = [$first->format('Y-m-d'), $month->format('Y-m-d')];
            }
        }
        if ($ids) {
            $scope = "c.source_database='Paint_Ua' AND c.generation_id IN (" . implode(',', $ids) . ')';
            $suppliers = array_column(lps_investment_read("SELECT DISTINCT c.current_supplier FROM {$t['current']} c
                WHERE $scope AND c.supplier_state='CURRENT' AND c.current_supplier<>'' ORDER BY c.current_supplier"), 'current_supplier');
            $catalogue_scope = $scope;
            $args = [];
            if ($supplier !== '') {
                $scope .= " AND c.supplier_state='CURRENT' AND c.current_supplier=%s";
                $args[] = $supplier;
            } else {
                $scope .= lps_investment_scenario_selection($scenario_suppliers, ["COALESCE(c.current_supplier,'')"], $args);
            }
            $levels = [];
            for ($n = 1; $n <= 6; $n++) {
                $levels[] = "COALESCE(NULLIF(TRIM(c.group_level_{$n}_name),''),TRIM(c.group_level_{$n}_code),'')";
            }
            $paths = $group_ids ? lps_investment_read('SELECT DISTINCT ' . implode(',', $levels) .
                " FROM {$t['current']} c WHERE $catalogue_scope AND c.generation_id IN (" . implode(',', $group_ids) . ')') : [];
            foreach ($paths as $row) {
                $path = array_values($row);
                while ($path && end($path) === '') array_pop($path);
                if ($path) $branches[] = $path;
            }
            $scope .= lps_investment_scenario_groups($scenario_groups, $args);
            $scope .= lps_investment_branch_filter($rules, $levels, $args);
            $revenue = $one_off === 'INCLUDE' ? 'sales_revenue' : 'regular_sales_revenue';
            $profit = $one_off === 'INCLUDE' ? 'gross_profit' : 'regular_gross_profit';
            $rows = lps_investment_read("SELECT m.month_start, m.warehouse_id,
                SUM(m.closing_inventory_value) AS closing, SUM(m.average_inventory_value) AS invested,
                SUM(m.$revenue) AS turnover, SUM(m.$profit) AS profit
                FROM {$t['current']} c JOIN {$t['monthly']} m
                ON m.source_database=c.source_database AND m.warehouse_id=c.warehouse_id
                AND m.sku=c.sku AND m.generation_id=c.generation_id
                WHERE $scope AND m.month_start BETWEEN %s AND %s GROUP BY m.month_start,m.warehouse_id",
                array_merge($args, [$from . '-01', $to . '-01']));
            foreach ($rows as $r) {
                $amounts[$r['month_start']][(int)$r['warehouse_id']] = array_map('floatval',
                    array_intersect_key($r, array_flip(['closing','invested','turnover','profit'])));
            }
        }
        if ($wpdb->query('COMMIT') === false) {
            throw new RuntimeException(__('Could not read the monthly inventory snapshots.', 'lavka-price-sync'));
        }
        return compact('coverage','suppliers','branches','amounts');
    } catch (Throwable $e) {
        $wpdb->query('ROLLBACK');
        throw $e;
    }
}

function lps_investment_grid(string $from, string $to, array $data, array $warehouse_ids): array {
    $grid = [];
    $zero = ['closing' => 0.0, 'invested' => 0.0, 'turnover' => 0.0, 'profit' => 0.0];
    $month = new DateTimeImmutable($from . '-01');
    while ($month->format('Y-m') <= $to) {
        $day = $month->format('Y-m-d');
        $row = [];
        $network = $zero;
        foreach ($warehouse_ids as $wh) {
            $bounds = $data['coverage'][$wh] ?? null;
            $covered = $bounds && $day >= $bounds[0] && $day < $bounds[1];
            $row[$wh] = $covered ? ($data['amounts'][$day][$wh] ?? $zero) : null;
            if ($row[$wh] === null) {
                $network = null;
            } elseif ($network !== null) {
                foreach ($zero as $key => $_) $network[$key] += $row[$wh][$key];
            }
        }
        $row['network'] = $network;
        $grid[$month->format('Y-m')] = $row;
        $month = $month->modify('+1 month');
    }
    $summary = [];
    foreach (array_merge($warehouse_ids, ['network']) as $wh) {
        $series = array_column($grid, $wh);
        $summary[$wh] = end($series);
        if (in_array(null, $series, true)) {
            // Closing is a point-in-time balance, even if an earlier month was missing.
            $summary[$wh] = ['closing' => $summary[$wh]['closing'] ?? null, 'invested' => null, 'turnover' => null, 'profit' => null];
        } else {
            foreach (['invested','turnover','profit'] as $metric) {
                $sum = array_sum(array_column($series, $metric));
                $summary[$wh][$metric] = $metric === 'invested' ? $sum / count($series) : $sum;
            }
        }
    }
    return [$grid, $summary];
}

function lps_render_monthly_investment(): void {
    $last = (new DateTimeImmutable('first day of this month', wp_timezone()))->modify('-1 month');
    $request = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;
    $get = static function (string $key, string $default) use ($request): string {
        return isset($request[$key]) && is_string($request[$key]) ? wp_unslash($request[$key]) : $default;
    };
    $from = $get('from', $last->format('Y') . '-01');
    $to = $get('to', $last->format('Y-m'));
    $supplier = $get('supplier', 'Kreul');
    $metrics = ['closing' => __('Closing stock at cost', 'lavka-price-sync'), 'invested' => __('Average investment', 'lavka-price-sync'),
        'turnover' => __('Turnover', 'lavka-price-sync'), 'profit' => __('Gross profit', 'lavka-price-sync')];
    ?>
    <div class="wrap"><h1><?php esc_html_e('Monthly inventory investment', 'lavka-price-sync'); ?></h1>
    <a href="<?php echo esc_url(admin_url('admin.php?page=' . LPS_PRODUCT_ANALYTICS_PAGE)); ?>"><?php esc_html_e('Product analytics', 'lavka-price-sync'); ?></a>
    <?php
    try {
        $scenario_id = $get('scenarioId', '');
        $scenarios = array_filter(lps_analytics_scenarios_list(), static function ($item) {
            return ($item['profile']['schemaVersion'] ?? 0) >= 4 &&
                ($item['profile']['context']['sourceDatabase'] ?? '') === 'Paint_Ua';
        });
        $scenarios = array_column($scenarios, null, 'id');
        $scenario = $scenarios[$scenario_id] ?? null;
        ?>
        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="margin:1em 0">
        <input type="hidden" name="page" value="<?php echo esc_attr(LPS_PRODUCT_ANALYTICS_PAGE); ?>"><input type="hidden" name="view" value="monthly-investment">
        <input type="hidden" name="from" value="<?php echo esc_attr($from); ?>"><input type="hidden" name="to" value="<?php echo esc_attr($to); ?>">
        <label><?php esc_html_e('Analytics scenario', 'lavka-price-sync'); ?> <select name="scenarioId">
        <option value=""><?php esc_html_e('Use temporary filters without a scenario', 'lavka-price-sync'); ?></option>
        <?php foreach ($scenarios as $entry): ?><option value="<?php echo esc_attr($entry['id']); ?>" <?php selected($entry['id'], $scenario_id); ?>><?php echo esc_html($entry['name'] . ' · v' . $entry['version']); ?></option><?php endforeach; ?>
        </select></label> <button class="button"><?php esc_html_e('Apply scenario', 'lavka-price-sync'); ?></button>
        <a href="<?php echo esc_url(admin_url('admin.php?page=' . LPS_ANALYTICS_SCENARIOS_PAGE)); ?>"><?php esc_html_e('Manage scenarios', 'lavka-price-sync'); ?></a></form>
        <?php
        if ($scenario_id !== '' && !$scenario) throw new InvalidArgumentException(__('This analytics scenario is unavailable.', 'lavka-price-sync'));
        $one_off = lps_investment_one_off_mode($scenario['profile'] ?? [], $get('oneOffSales', ''));
        $filters = $scenario['profile']['productFilters'] ?? [];
        $catalogue_scope = $scenario ? $get('catalogueScope', 'scenario') : 'scenario';
        [$saved_groups, $scenario_groups] = lps_investment_catalogue_scope($filters, $catalogue_scope);
        $saved_labels = lps_investment_scenario_labels($saved_groups);
        $group_labels = $scenario_groups ? $saved_labels : [];
        $scenario_name = $scenario ? $scenario['name'] . ' · v' . $scenario['version'] : '';
        $saved_suppliers = $filters['currentSuppliers'] ?? [];
        $supplier_choice = $get('supplierChoice', 'scenario');
        $use_saved_suppliers = $scenario && $supplier_choice === 'scenario';
        $supplier_label = empty($saved_suppliers['values']) ? __('All suppliers', 'lavka-price-sync') :
            (($saved_suppliers['mode'] === 'EXCLUDE' ? __('Excluded condition', 'lavka-price-sync') . ' · ' : '') . implode(', ', $saved_suppliers['values']));
        if ($scenario) {
            $supplier = str_starts_with($supplier_choice, 'one:') ? substr($supplier_choice, 4) : '';
        }
        $pattern = '/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D';
        if (!preg_match($pattern, $from) || !preg_match($pattern, $to) || $to < $from || $to > $last->format('Y-m') ||
            (new DateTimeImmutable($from . '-01'))->diff(new DateTimeImmutable($to . '-01'))->y >= 10) {
            throw new RuntimeException(__('Select a valid group and a period of up to ten years of completed months.', 'lavka-price-sync'));
        }
        $options = lps_investment_warehouse_options();
        // Keep the scope of pre-selector bookmarks; new reports include Transport and Receiving.
        $legacy = !isset($request['scope']) && !isset($request['warehouses']) &&
            (isset($request['from']) || isset($request['to']) || isset($request['branch']));
        $default_ids = [7,1,5];
        if (!$legacy) {
            foreach ($options as $id => $label) {
                if (in_array(mb_strtolower(trim($label)), ['транспорт','приёмка','приемка','приймання'], true)) $default_ids[] = $id;
            }
        }
        if ($scenario) $default_ids = $scenario['profile']['context']['warehouseIds'];
        $selection = $request['warehouses'] ?? (isset($request['scope']) ? [] : $default_ids);
        if (!is_array($selection)) throw new InvalidArgumentException(__('Select one or more available Folio warehouses.', 'lavka-price-sync'));
        $warehouses = [];
        foreach ($selection as $id) {
            if (!is_scalar($id) || !ctype_digit((string)$id) || (int)$id < 1 || (int)$id > 2147483647) {
                throw new InvalidArgumentException(__('One or more selected Folio warehouses are not available.', 'lavka-price-sync'));
            }
            $id = (int)$id;
            $options[$id] ??= '#' . $id;
            $warehouses[$id] = $options[$id];
        }
        $warehouse_ids = array_keys($warehouses);
        if (isset($request['branches'])) {
            $rules = lps_analytics_group_branches(json_decode($get('branches', ''), true));
        } else {
            $old_path = json_decode($get('branch', '[]'), true);
            $rules = lps_analytics_group_branches($old_path === [] ? [] : [['mode' => 'INCLUDE', 'path' => $old_path]]);
        }
        $data = lps_investment_data($from, $to, $supplier, $warehouse_ids, $rules, $scenario_groups, $use_saved_suppliers ? $saved_suppliers : [], $one_off);
        if ($supplier !== '' && !in_array($supplier, $data['suppliers'], true)) $data['suppliers'][] = $supplier;
        ?>
        <form id="lps-investment-form" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="margin:1em 0">
        <input type="hidden" name="page" value="<?php echo esc_attr(LPS_PRODUCT_ANALYTICS_PAGE); ?>"><input type="hidden" name="view" value="monthly-investment">
        <?php if ($scenario): ?>
        <input type="hidden" name="scenarioId" value="<?php echo esc_attr($scenario_id); ?>">
        <p><?php esc_html_e('The scenario sets warehouses, supplier, groups and one-off sales. Other movement filters are unavailable in monthly totals. Changes here apply to this run.', 'lavka-price-sync'); ?></p>
        <input type="hidden" name="catalogueScope" value="<?php echo esc_attr($catalogue_scope); ?>">
        <?php endif; ?>
        <label><?php esc_html_e('From month', 'lavka-price-sync'); ?> <input type="month" name="from" required value="<?php echo esc_attr($from); ?>"></label>
        <label><?php esc_html_e('Through month', 'lavka-price-sync'); ?> <input type="month" name="to" required max="<?php echo esc_attr($last->format('Y-m')); ?>" value="<?php echo esc_attr($to); ?>"></label>
        <label><?php esc_html_e('Supplier', 'lavka-price-sync'); ?> <select name="<?php echo $scenario ? 'supplierChoice' : 'supplier'; ?>">
        <?php if ($scenario): ?><option value="scenario" <?php selected($use_saved_suppliers); ?>><?php echo esc_html(__('Analytics scenario', 'lavka-price-sync') . ' · ' . $supplier_label); ?></option><?php endif; ?>
        <option value="<?php echo $scenario ? 'all' : ''; ?>" <?php selected(!$use_saved_suppliers && $supplier === ''); ?>><?php esc_html_e('All suppliers', 'lavka-price-sync'); ?></option>
        <?php foreach ($data['suppliers'] as $value): ?><option <?php selected($supplier, $value); ?> value="<?php echo esc_attr($scenario ? 'one:' . $value : $value); ?>"><?php echo esc_html($value); ?></option><?php endforeach; ?>
        </select></label>
        <?php lps_one_off_control('lps-investment-one-off', false, $one_off); ?>
        <fieldset style="margin:1em 0"><legend><strong><?php esc_html_e('Folio warehouses', 'lavka-price-sync'); ?></strong></legend>
        <input type="hidden" name="scope" value="1">
        <?php foreach ($options as $id => $label): ?>
        <label style="display:inline-block;margin:.35em 1em .35em 0"><input type="checkbox" name="warehouses[]" value="<?php echo esc_attr($id); ?>"
            <?php checked(isset($warehouses[$id])); ?>><?php echo esc_html($label . ' (#' . $id . ')'); ?></label>
        <?php endforeach; ?></fieldset>
        <?php if ($scenario): ?>
        <div id="lps-investment-saved-groups" <?php if ($catalogue_scope === 'custom') echo 'hidden'; ?>>
        <?php if ($saved_labels): ?>
        <details><summary><?php echo esc_html(sprintf(__('Active scenario group filters (%d)', 'lavka-price-sync'), count($saved_labels))); ?></summary>
        <ul><?php foreach ($saved_labels as [$mode, $caption]): ?>
        <li><strong><?php echo esc_html($mode === 'EXCLUDE' ? __('Excluded condition', 'lavka-price-sync') : __('Included condition', 'lavka-price-sync')); ?></strong> <?php echo esc_html($caption); ?></li>
        <?php endforeach; ?></ul>
        </details>
        <?php endif; ?>
        </div>
        <div id="lps-investment-custom-groups" <?php if ($catalogue_scope !== 'custom') echo 'hidden'; ?>>
            <p><strong><?php esc_html_e('Scenario group filters are off for this report.', 'lavka-price-sync'); ?></strong>
            <button type="button" class="button" id="lps-investment-restore"><?php esc_html_e('Restore scenario groups', 'lavka-price-sync'); ?></button></p>
        </div>
        <?php endif; ?>
        <div id="lps-investment-tree" data-paths="<?php echo esc_attr(wp_json_encode($data['branches'], JSON_UNESCAPED_UNICODE)); ?>"></div>
        <input type="hidden" name="branches" value="<?php echo esc_attr(wp_json_encode($rules, JSON_UNESCAPED_UNICODE)); ?>">
        <button class="button button-primary"><?php esc_html_e('Show report', 'lavka-price-sync'); ?></button>
        <span id="lps-investment-changed" role="status" hidden><?php esc_html_e('Filters changed. Show the report again before exporting.', 'lavka-price-sync'); ?></span></form>
        <?php if (!$warehouse_ids) {
            echo '<p>' . esc_html__('Select one or more available Folio warehouses.', 'lavka-price-sync') . '</p></div>';
            return;
        }
        $warehouses['network'] = __('Selected warehouses total', 'lavka-price-sync');
        ?>
        <div id="lps-investment-result">
        <p><strong><?php echo esc_html(lps_one_off_modes()[$one_off]); ?> (*РАЗОВАЯ).</strong>
        <?php esc_html_e('UAH. Turnover and gross profit before returns. Supplier and group follow the published catalogue. A dash indicates missing coverage.', 'lavka-price-sync'); ?></p>
        <p><?php esc_html_e('Period totals use the last closing balance, the mean of monthly average investments, and the sum of turnover and gross profit. Monthly average investment is the mean of opening and closing stock at cost.', 'lavka-price-sync'); ?></p>
        <?php [$grid, $summary] = lps_investment_grid($from, $to, $data, $warehouse_ids); ?>
        <?php lps_investment_export_button(['supplier' => $use_saved_suppliers ? $supplier_label : $supplier] +
            compact('from', 'to', 'one_off', 'scenario_name', 'catalogue_scope', 'group_labels', 'rules', 'warehouses', 'metrics', 'grid', 'summary')); ?>
        <div style="overflow-x:auto"><table class="widefat striped" style="width:max-content;min-width:100%"><thead>
        <tr><th rowspan="2"><?php esc_html_e('Month', 'lavka-price-sync'); ?></th>
        <?php foreach ($metrics as $label): ?><th scope="colgroup" colspan="<?php echo count($warehouses); ?>" style="text-align:center"><?php echo esc_html($label); ?></th><?php endforeach; ?></tr>
        <tr><?php foreach ($metrics as $_) foreach ($warehouses as $label): ?><th scope="col"><?php echo esc_html($label); ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach ($grid + ['period' => $summary] as $month => $row): ?>
        <tr<?php if ($month === 'period') echo ' style="font-weight:bold"'; ?>><th scope="row"><?php echo esc_html($month === 'period' ? __('Selected period', 'lavka-price-sync') : $month); ?></th>
        <?php foreach ($metrics as $key => $_) foreach ($warehouses as $wh => $_label): $value = $row[$wh][$key] ?? null; ?>
        <td style="text-align:right;white-space:nowrap"><?php echo $value === null ? '—' : esc_html(number_format_i18n($value, 2)); ?></td>
        <?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></div>
        <?php
    } catch (RuntimeException | InvalidArgumentException $e) {
        echo '<p class="notice notice-error">' . esc_html($e->getMessage()) . '</p>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=' . LPS_PRODUCT_ANALYTICS_PAGE . '&view=monthly-investment')) . '">' .
            esc_html__('Reset filters', 'lavka-price-sync') . '</a>';
    }
    echo '</div>';
}
