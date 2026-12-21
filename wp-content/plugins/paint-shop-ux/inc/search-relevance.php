<?php
defined('ABSPATH') || exit;

// Relevanssi compiles a separate argument array for each WP_Query. Keep the
// policy there, including for admin-ajax and searches run inside other queries.
add_filter('relevanssi_search_params', static function ($args, $query) {
    $catalog = !is_admin() && $query->is_main_query() && $query->get('_psu_catalog_query');
    if ((!$catalog && !$query->get('_psu_suggest')) || trim((string) ($args['q'] ?? '')) === '') {
        return $args;
    }

    // An OR default expands synonyms before this filter. Requiring those extra
    // words as well would exclude products that match the original search.
    if (($args['operator'] ?? '') === 'OR') {
        $args['q'] = $args['q_no_synonyms'] ?? $args['q'];
    }
    $args['operator'] = 'AND';
    $query->set('operator', 'AND');
    $args['_psu_require_all'] = true;
    return $args;
}, 99, 2);

// Only on a miss, tell relevanssi_or_fallback (priority 10) the OR retry is
// already handled. This is the fallback envelope, not the running search.
// Restore it for later listeners. Never toggle a site option or remove a hook.
add_filter('relevanssi_fallback', static function ($params) {
    if (!empty($params['args']['_psu_require_all']) && $params['args']['operator'] === 'AND') {
        $params['_psu_skip_retry'] = true;
        $params['args']['operator'] = 'OR';
    }
    return $params;
}, 9);
add_filter('relevanssi_fallback', static function ($params) {
    if (!empty($params['_psu_skip_retry'])) {
        $params['args']['operator'] = 'AND';
        unset($params['_psu_skip_retry']);
    }
    return $params;
}, 11);
