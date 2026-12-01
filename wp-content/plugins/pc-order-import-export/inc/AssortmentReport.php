<?php
namespace PaintCore\PCOE;

defined('ABSPATH') || exit;

/** Compare net shipments using published facts and the complementary Folio warehouse query. */
final class AssortmentReport {
    public static function context(int $user): array {
        if (get_current_user_id() !== $user && !current_user_can('manage_woocommerce')) {
            throw new \RuntimeException(__('This report is unavailable for this account.', 'pc-order-import-export'));
        }
        $account = get_userdata($user);
        if (!$account || user_can($user, 'manage_woocommerce') || !function_exists('pc_wholesale_customer_can_access')
            || !pc_wholesale_customer_can_access($account)) {
            throw new \RuntimeException(__('Select a wholesale customer.', 'pc-order-import-export'));
        }
        $partners = array_intersect((array)$account->roles, pc_wholesale_customer_roles());
        $org = trim((string)get_user_meta($user, '_folio_partner_short_name', true));
        if ($org === '' || mb_strtoupper($org) === 'ИНЕТ КЛ' || count($partners) !== 1) {
            throw new \RuntimeException(__('The report requires a personal Folio customer link and one wholesale price role.', 'pc-order-import-export'));
        }
        return ['org'=>$org, 'role'=>reset($partners)];
    }

    private static function generations(): array {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT warehouse_id, MAX(id) AS active_id FROM folio_product_snapshot_generation
            WHERE source_database='Paint_Ua' AND status='ACTIVE' AND completed_at IS NOT NULL GROUP BY warehouse_id ORDER BY warehouse_id", ARRAY_A);
        if (!$rows || $wpdb->last_error) self::unavailable();
        return array_map('intval',array_column($rows,'active_id','warehouse_id'));
    }

    /** Unpublished warehouses can still ship. Net their active Folio documents together with the site facts. */
    private static function supplement(array $published, string $from, string $end): string {
        if (!function_exists('lps_java_post')) self::unavailable();
        $request = ['sourceDatabase'=>'Paint_Ua','from'=>$from,'through'=>$end,'publishedWarehouses'=>$published];
        $response = lps_java_post('/admin/folio/assortment/supplement',$request,['timeout'=>40,'redirection'=>0]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) self::unavailable();
        $body = json_decode(wp_remote_retrieve_body($response),true);
        // Jackson can echo LocalDate as [year, month, day] or ISO text.
        foreach (['from', 'through'] as $key) {
            $expectedParts = array_map('intval', explode('-', $request[$key]));
            if (($body[$key] ?? null) === $expectedParts) {
                $body[$key] = $request[$key];
            }
        }
        foreach ($request as $key=>$value) if (($body[$key] ?? null) !== $value) self::unavailable();
        if (($body['turnoverVersion'] ?? null) !== 1) self::unavailable();
        if (!is_array($body['rows'] ?? null) || !array_is_list($body['rows']) || count($body['rows']) > 50000) self::unavailable();
        foreach ($body['rows'] as $row) {
            if (!is_string($row['sku'] ?? null) || $row['sku'] === '' || mb_strlen($row['sku']) > 64
                || !is_string($row['org'] ?? null) || mb_strlen($row['org']) > 32
                || !is_string($row['salesAmount'] ?? null) || !preg_match('/^-?[0-9]{1,16}(?:\.[0-9]{1,4})?$/D',$row['salesAmount'])
                || !is_string($row['units'] ?? null) || !preg_match('/^-?[0-9]{1,16}(?:\.[0-9]{1,4})?$/D',$row['units'])) self::unavailable();
        }
        return wp_json_encode($body['rows']);
    }

    private static function unavailable(): void {
        throw new \RuntimeException(__('The sales history is incomplete or temporarily unavailable. Please try again later.', 'pc-order-import-export'));
    }

    public static function build(int $user, string $scope, int $days): array {
        global $wpdb;
        $customer = self::context($user);
        if (!in_array($scope, ['group','network'], true) || !in_array($days, [30,90,180,365], true)) {
            throw new \RuntimeException(__('Invalid report parameters.', 'pc-order-import-export'));
        }
        $ids = self::generations();
        $idList = implode(',', $ids);
        $coverage = $wpdb->get_results("SELECT as_of_date,horizon_months,analytics_schema_version FROM folio_product_snapshot_generation WHERE id IN ($idList)", ARRAY_A);
        if (!$coverage || count($coverage) !== count($ids) || $wpdb->last_error) self::unavailable();
        $end = current_datetime()->modify('yesterday')->format('Y-m-d');
        foreach ($coverage as $row) {
            if (empty($row['as_of_date']) || $row['analytics_schema_version'] < 3) self::unavailable();
            $end = min($end, $row['as_of_date']);
        }
        $from = (new \DateTimeImmutable($end))->modify('-'.($days-1).' days')->format('Y-m-d');
        foreach ($coverage as $row) {
            $first = (new \DateTimeImmutable($row['as_of_date']))->modify('first day of this month')->modify('-'.((int)$row['horizon_months']-1).' months');
            if ($first->format('Y-m-d') > $from) self::unavailable();
        }

        // A Folio organisation may have several site logins. Membership is a set, never a join multiplier.
        $groupFilter = '';
        $extra = self::supplement(array_keys($ids),$from,$end);
        $params = [$customer['org'], $from, $end, $extra];
        if ($scope === 'group') {
            $groupFilter = "WHERE moves.org=%s OR moves.org IN (
                SELECT CONVERT(link.meta_value USING utf8mb4) COLLATE utf8mb4_unicode_ci
                  FROM {$wpdb->usermeta} link JOIN {$wpdb->usermeta} caps ON caps.user_id=link.user_id
                 WHERE link.meta_key='_folio_partner_short_name' AND link.meta_value<>'' AND link.meta_value<>'ИНЕТ КЛ'
                   AND caps.meta_key=%s AND caps.meta_value LIKE %s)";
            array_push($params,$customer['org'],$wpdb->get_blog_prefix().'capabilities','%'.$wpdb->esc_like('"'.$customer['role'].'";b:1;').'%');
        }
        $sql = "WITH customer_sales AS (
            SELECT moves.sku,moves.org,CASE WHEN moves.org=%s THEN 1 ELSE 0 END AS own_purchase,
                   SUM(moves.units) AS net_units,SUM(moves.amount) AS net_amount
              FROM (
                SELECT f.sku,COALESCE(f.counterparty_short_name,'') AS org,
                       CASE WHEN f.movement_class='SALE' THEN f.quantity ELSE -f.quantity END AS units,
                       CASE WHEN f.movement_class='SALE' THEN f.sale_amount ELSE -f.sale_amount END AS amount
                  FROM folio_product_movement_fact f WHERE f.generation_id IN ($idList) AND f.source_database='Paint_Ua'
                   AND f.accounted=1 AND f.document_date BETWEEN %s AND %s
                   AND ((f.movement_class='SALE' AND f.document_type='Р') OR (f.movement_class='CUSTOMER_RETURN' AND f.document_type='П'))
                UNION ALL
                SELECT CONVERT(j.sku USING utf8mb4) COLLATE utf8mb4_unicode_ci,
                       CONVERT(j.org USING utf8mb4) COLLATE utf8mb4_unicode_ci,j.units,j.amount
                  FROM JSON_TABLE(%s,'$[*]' COLUMNS (sku VARCHAR(64) PATH '$.sku',org VARCHAR(32) PATH '$.org',units DECIMAL(20,4) PATH '$.units',amount DECIMAL(20,4) PATH '$.salesAmount')) j
              ) moves $groupFilter GROUP BY moves.sku,moves.org
        ), sku_sales AS (
            SELECT sku, SUM(net_units) AS units, SUM(net_amount) AS amount,
                   SUM(CASE WHEN net_units>0 AND own_purchase=0 THEN 1 ELSE 0 END) AS buyers,
                   MAX(CASE WHEN net_units>0 AND own_purchase=1 THEN 1 ELSE 0 END) AS already_bought
              FROM customer_sales GROUP BY sku
        ), turnover AS (
            SELECT sku,buyers,already_bought,units,amount,
                   SUM(units) OVER () AS total_units, SUM(amount) OVER () AS total_amount
              FROM sku_sales
        )
        SELECT sku,units,amount,total_units,total_amount FROM turnover
         WHERE buyers>0 AND already_bought=0 ORDER BY buyers DESC,sku";
        $previous = $wpdb->suppress_errors(true);
        try { $rows = $wpdb->get_results($wpdb->prepare($sql,$params)); }
        finally { $wpdb->suppress_errors($previous); }
        if ($wpdb->last_error || self::generations() !== $ids) self::unavailable();
        $shares = [];
        foreach ($rows as $row) {
            $shares[mb_strtolower($row->sku)] = [
                'quantity' => $row->total_units > 0 ? (float)$row->units / (float)$row->total_units : null,
                'amount' => $row->total_amount > 0 ? (float)$row->amount / (float)$row->total_amount : null,
            ];
        }
        return ['from'=>$from, 'end'=>$end, 'scope'=>$scope, 'days'=>$days, 'skus'=>array_column($rows,'sku'), 'shares'=>$shares];
    }
}
