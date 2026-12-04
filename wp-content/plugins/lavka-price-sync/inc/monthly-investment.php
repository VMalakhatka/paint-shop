<?php
if (!defined('ABSPATH')) exit;

// The current and monthly tables are replaced together when a generation is published.
function lps_investment_read(string $sql, array $args = []): array {
    global $wpdb;
    $rows = $wpdb->get_results(lps_product_analytics_prepare($sql, $args), ARRAY_A);
    if ($wpdb->last_error !== '') {
        throw new RuntimeException(__('Could not read the monthly inventory snapshots.', 'lavka-price-sync'));
    }
    return $rows ?: [];
}

function lps_investment_data(string $from, string $to, string $supplier, array $path): array {
    global $wpdb;
    $t = lps_product_analytics_tables();
    // Pin both the catalogue dimensions and the economic facts for all warehouses.
    if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false ||
        $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY') === false) {
        throw new RuntimeException(__('Could not read the monthly inventory snapshots.', 'lavka-price-sync'));
    }
    try {
        $gens = lps_investment_read("SELECT id, warehouse_id, horizon_months, as_of_date, monthly_metric_rows, analytics_schema_version
            FROM {$t['generation']} WHERE source_database='Paint_Ua' AND warehouse_id IN (7,1,5)
            AND status='ACTIVE' AND completed_at IS NOT NULL AND analytics_schema_version >= 2 ORDER BY id DESC");
        $coverage = $ids = $group_ids = $suppliers = $branches = $amounts = [];
        foreach ($gens as $g) {
            $id = (int)$g['id'];
            $wh = (int)$g['warehouse_id'];
            if (isset($ids[$wh])) continue;
            $ids[$wh] = $id;
            if ((int)$g['analytics_schema_version'] >= 3) $group_ids[] = $id;
            elseif ($path) continue;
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
            $args = [];
            if ($supplier !== '') {
                $scope .= " AND c.supplier_state='CURRENT' AND c.current_supplier=%s";
                $args[] = $supplier;
            }
            $levels = [];
            for ($n = 1; $n <= 6; $n++) {
                $levels[] = "COALESCE(NULLIF(TRIM(c.group_level_{$n}_name),''),TRIM(c.group_level_{$n}_code),'')";
            }
            $paths = $group_ids ? lps_investment_read('SELECT DISTINCT ' . implode(',', $levels) .
                " FROM {$t['current']} c WHERE $scope AND c.generation_id IN (" . implode(',', $group_ids) . ')', $args) : [];
            foreach ($paths as $row) {
                $prefix = [];
                foreach ($row as $name) {
                    if ($name === '') break;
                    $prefix[] = $name;
                    $branches[wp_json_encode($prefix)] = implode(' › ', $prefix);
                }
            }
            asort($branches, SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($path as $index => $name) {
                $scope .= " AND {$levels[$index]}=%s";
                $args[] = $name;
            }
            $rows = lps_investment_read("SELECT m.month_start, m.warehouse_id,
                SUM(m.closing_inventory_value) AS closing, SUM(m.average_inventory_value) AS invested,
                SUM(m.regular_sales_revenue) AS turnover, SUM(m.regular_gross_profit) AS profit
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

function lps_investment_grid(string $from, string $to, array $data): array {
    $grid = [];
    $zero = ['closing' => 0.0, 'invested' => 0.0, 'turnover' => 0.0, 'profit' => 0.0];
    $month = new DateTimeImmutable($from . '-01');
    while ($month->format('Y-m') <= $to) {
        $day = $month->format('Y-m-d');
        $row = [];
        $network = $zero;
        foreach ([7,1,5] as $wh) {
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
    foreach ([7,1,5,'network'] as $wh) {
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
    $get = static function (string $key, string $default): string {
        return isset($_GET[$key]) && is_string($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : $default;
    };
    $from = $get('from', $last->format('Y') . '-01');
    $to = $get('to', $last->format('Y-m'));
    $supplier = $get('supplier', 'Kreul');
    // Keep literal characters in catalogue labels, including percent signs.
    $raw = isset($_GET['branch']) && is_string($_GET['branch']) ? wp_unslash($_GET['branch']) : '[]';
    $path = json_decode($raw, true);
    $valid_path = is_array($path) && array_values($path) === $path && count($path) <= 6;
    if ($valid_path) foreach ($path as $node) {
        if (!is_string($node) || $node === '' || strlen($node) > 512) $valid_path = false;
    }
    $warehouses = [7 => __('Kyiv wholesale', 'lavka-price-sync'), 1 => __('Kyiv', 'lavka-price-sync'),
        5 => __('Odesa', 'lavka-price-sync'), 'network' => __('Network total', 'lavka-price-sync')];
    $metrics = ['closing' => __('Closing stock at cost', 'lavka-price-sync'), 'invested' => __('Average investment', 'lavka-price-sync'),
        'turnover' => __('Turnover', 'lavka-price-sync'), 'profit' => __('Gross profit', 'lavka-price-sync')];
    ?>
    <div class="wrap"><h1><?php esc_html_e('Monthly inventory investment', 'lavka-price-sync'); ?></h1>
    <a href="<?php echo esc_url(admin_url('admin.php?page=' . LPS_PRODUCT_ANALYTICS_PAGE)); ?>"><?php esc_html_e('Product analytics', 'lavka-price-sync'); ?></a>
    <?php
    try {
        $pattern = '/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D';
        if (!preg_match($pattern, $from) || !preg_match($pattern, $to) || $to < $from || $to > $last->format('Y-m') ||
            (new DateTimeImmutable($from . '-01'))->diff(new DateTimeImmutable($to . '-01'))->y >= 10 || !$valid_path) {
            throw new RuntimeException(__('Select a valid group and a period of up to ten years of completed months.', 'lavka-price-sync'));
        }
        $data = lps_investment_data($from, $to, $supplier, $path);
        if ($supplier !== '' && !in_array($supplier, $data['suppliers'], true)) $data['suppliers'][] = $supplier;
        ?>
        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="margin:1em 0">
        <input type="hidden" name="page" value="<?php echo esc_attr(LPS_PRODUCT_ANALYTICS_PAGE); ?>"><input type="hidden" name="view" value="monthly-investment">
        <label><?php esc_html_e('From month', 'lavka-price-sync'); ?> <input type="month" name="from" required value="<?php echo esc_attr($from); ?>"></label>
        <label><?php esc_html_e('Through month', 'lavka-price-sync'); ?> <input type="month" name="to" required max="<?php echo esc_attr($last->format('Y-m')); ?>" value="<?php echo esc_attr($to); ?>"></label>
        <label><?php esc_html_e('Supplier', 'lavka-price-sync'); ?> <select name="supplier" onchange="this.form.elements.branch.value='[]';this.form.requestSubmit()">
        <option value=""><?php esc_html_e('All suppliers', 'lavka-price-sync'); ?></option>
        <?php foreach ($data['suppliers'] as $value): ?><option <?php selected($supplier, $value); ?> value="<?php echo esc_attr($value); ?>"><?php echo esc_html($value); ?></option><?php endforeach; ?>
        </select></label>
        <label><?php esc_html_e('Group or subgroup', 'lavka-price-sync'); ?> <select name="branch" style="max-width:36em">
        <option value="[]"><?php esc_html_e('All groups', 'lavka-price-sync'); ?></option>
        <?php if ($path && !isset($data['branches'][wp_json_encode($path)])) $data['branches'][wp_json_encode($path)] = implode(' › ', $path); ?>
        <?php foreach ($data['branches'] as $value => $label): ?><option value="<?php echo esc_attr($value); ?>" <?php selected(wp_json_encode($path), $value); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?>
        </select></label> <button class="button button-primary"><?php esc_html_e('Show report', 'lavka-price-sync'); ?></button></form>
        <p><?php esc_html_e('UAH. Regular sales and gross profit before returns, excluding one-off sales. Supplier and group follow the published catalogue. A dash indicates missing coverage.', 'lavka-price-sync'); ?></p>
        <p><?php esc_html_e('Period totals use the last closing balance, the mean of monthly average investments, and the sum of turnover and gross profit. Monthly average investment is the mean of opening and closing stock at cost.', 'lavka-price-sync'); ?></p>
        <?php [$grid, $summary] = lps_investment_grid($from, $to, $data); ?>
        <div style="overflow-x:auto"><table class="widefat striped" style="width:max-content;min-width:100%"><thead>
        <tr><th rowspan="2"><?php esc_html_e('Month', 'lavka-price-sync'); ?></th>
        <?php foreach ($metrics as $label): ?><th scope="colgroup" colspan="4" style="text-align:center"><?php echo esc_html($label); ?></th><?php endforeach; ?></tr>
        <tr><?php foreach ($metrics as $_) foreach ($warehouses as $label): ?><th scope="col"><?php echo esc_html($label); ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach ($grid + ['period' => $summary] as $month => $row): ?>
        <tr<?php if ($month === 'period') echo ' style="font-weight:bold"'; ?>><th scope="row"><?php echo esc_html($month === 'period' ? __('Selected period', 'lavka-price-sync') : $month); ?></th>
        <?php foreach ($metrics as $key => $_) foreach ($warehouses as $wh => $_label): $value = $row[$wh][$key] ?? null; ?>
        <td style="text-align:right;white-space:nowrap"><?php echo $value === null ? '—' : esc_html(number_format_i18n($value, 2)); ?></td>
        <?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
        <?php
    } catch (RuntimeException $e) {
        echo '<p class="notice notice-error">' . esc_html($e->getMessage()) . '</p>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=' . LPS_PRODUCT_ANALYTICS_PAGE . '&view=monthly-investment')) . '">' .
            esc_html__('Reset filters', 'lavka-price-sync') . '</a>';
    }
    echo '</div>';
}
