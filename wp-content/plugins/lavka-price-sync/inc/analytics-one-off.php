<?php
if (!defined('ABSPATH')) exit;

/** No explicit mode means keep the existing movement selections. */
function lps_one_off_calculation(array $input): array {
    $mode = $input['oneOffSales'] ?? null;
    return in_array($mode, ['INCLUDE', 'EXCLUDE'], true) ? ['oneOffSales' => $mode] : [];
}

function lps_one_off_modes(): array {
    return [
        'INCLUDE' => __('Include one-off sales', 'lavka-price-sync'),
        'EXCLUDE' => __('Exclude one-off sales', 'lavka-price-sync'),
    ];
}

function lps_one_off_control(string $id, bool $automatic = true, string $mode = ''): void {
    $options = lps_one_off_modes();
    if ($automatic) $options = ['AUTO' => __('Follow operation and demand filters', 'lavka-price-sync')] + $options;
    ?>
    <label><span><?php echo esc_html__('One-off sales (*РАЗОВАЯ)', 'lavka-price-sync'); ?></span>
        <select id="<?php echo esc_attr($id); ?>" name="oneOffSales">
        <?php foreach ($options as $key => $label): ?>
            <option value="<?php echo esc_attr($key); ?>"<?php if ($key === $mode) echo ' selected'; ?>><?php echo esc_html($label); ?></option>
        <?php endforeach; ?>
        </select>
    </label>
    <?php
}

/** Monthly snapshot facts have only two sales buckets, no individual documents. */
function lps_investment_one_off_mode(array $profile, string $override): string {
    if (in_array($override, ['INCLUDE', 'EXCLUDE'], true)) return $override;
    $saved = lps_one_off_calculation($profile['calculation'] ?? []);
    if ($saved) return $saved['oneOffSales'];
    foreach (['operationKinds' => '*РАЗОВАЯ', 'demandModes' => 'ONE_OFF_ORDER'] as $key => $value) {
        $filter = $profile['movementFilters'][$key] ?? [];
        $listed = in_array($value, $filter['values'] ?? [], true);
        if ((($filter['mode'] ?? '') === 'INCLUDE' && !$listed)
            || (($filter['mode'] ?? '') === 'EXCLUDE' && $listed)) return 'EXCLUDE';
    }
    return 'INCLUDE';
}
