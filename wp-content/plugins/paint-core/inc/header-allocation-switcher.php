<?php
// inc/header-allocation-switcher.php
defined('ABSPATH') || exit;

/**
 * Переключатель стратегии списания (в шапке рядом с логотипом)
 * + хранение и применение «плана списания» для позиций корзины.
 *
 * Режимы:
 *  - auto: стандартное распределение
 *  - manual: приоритет выбранного склада, далее primary и убывание
 *  - single: списывать только с выбранного склада, без добора
 */

add_action('wp_enqueue_scripts', function (): void {
    $relative_path = 'assets/css/header-allocation-switcher.css';
    $absolute_path = PAINT_CORE_PATH . $relative_path;
    wp_enqueue_style(
        'paint-core-header-allocation-switcher',
        PAINT_CORE_URL . $relative_path,
        [],
        file_exists($absolute_path) ? (string) filemtime($absolute_path) : null
    );
});

/* ============================ Helpers ============================ */

function pc_alloc_allows_multiple_locations(): bool {
    return function_exists('pc_wholesale_customer_can_access')
        && pc_wholesale_customer_can_access();
}

/** Enforce storefront policy even for old cookies and direct AJAX requests. */
function pc_normalize_alloc_pref(array $pref): array {
    $mode = in_array(($pref['mode'] ?? ''), ['auto', 'manual', 'single'], true)
        ? $pref['mode'] : 'auto';
    $term_id = max(0, (int) ($pref['term_id'] ?? 0));
    if (!pc_alloc_allows_multiple_locations()) {
        $mode = 'single';
        $terms = get_terms(['taxonomy' => 'location', 'hide_empty' => false]);
        $ids = is_wp_error($terms) ? [] : array_map(static function ($term) {
            return (int) $term->term_id;
        }, $terms);
        if (!in_array($term_id, $ids, true)) {
            $term_id = $ids[0] ?? 0;
        }
    }
    return ['mode' => $mode, 'term_id' => $term_id];
}

/** Прочитать предпочтение пользователя */
function pc_get_alloc_pref(): array {
    $pref = [];
    if (function_exists('WC') && WC() && WC()->session) {
        $pref = (array) WC()->session->get('pc_alloc_pref', []);
    }
    if (empty($pref) && !empty($_COOKIE['pc_alloc_pref'])) {
        $try = json_decode(stripslashes($_COOKIE['pc_alloc_pref']), true);
        if (is_array($try)) $pref = $try;
    }
    return pc_normalize_alloc_pref($pref);
}

/** Сохранить предпочтение пользователя */
function pc_set_alloc_pref(array $pref): void {
    $val = pc_normalize_alloc_pref($pref);

    if (function_exists('WC') && WC() && WC()->session) {
        WC()->session->set('pc_alloc_pref', $val);
    }
    setcookie('pc_alloc_pref', wp_json_encode($val), time() + 30 * DAY_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN ?: '');
}

/** Preserve unknown location names and keep the term ID as the only allocation key. */
function pc_retail_store_label(WP_Term $term): string {
    $slug = strtolower((string) $term->slug);
    $name = trim($term->name);
    if (in_array($slug, ['kyiv', 'kyiv1', 'kiev', 'kiev1'], true)
        || preg_match('/^(?:Київ|Киев|Kyiv|Kiev)(?:\s+ОПТ)?$/iu', $name)) return __('Kyiv', 'paint-core');
    if (in_array($slug, ['odesa', 'odessa'], true)
        || preg_match('/^(?:Одеса|Одесса|Odesa|Odessa)$/iu', $name)) return __('Odesa', 'paint-core');
    return $name;
}

/** Read the live Woo cart on selection, including items added after this page opened. */
function pc_retail_cart_has_other_store(int $target): bool {
    foreach (WC()->cart->get_cart() as $item) {
        if ((int) ($item['quantity'] ?? 0) <= 0) continue;
        if (!empty($item['pc_retail_location_review'])) {
            // An old split line still needs manual review. Do not assign it to the current store.
            foreach ((array) ($item['pc_alloc_plan'] ?? []) as $id=>$qty) {
                if ((int) $qty > 0 && (int) $id > 0 && (int) $id !== $target) return true;
            }
        } elseif (pc_retail_cart_location($item) !== $target) {
            return true;
        }
    }
    return false;
}

/* ============================ AJAX: set pref ============================ */

add_action('wp_ajax_pc_set_alloc_pref', 'pc_ajax_set_alloc_pref');
add_action('wp_ajax_nopriv_pc_set_alloc_pref', 'pc_ajax_set_alloc_pref');
function pc_ajax_set_alloc_pref() {
    check_ajax_referer('pc_alloc_nonce', 'nonce');
    $mode   = isset($_POST['mode']) ? sanitize_text_field(wp_unslash($_POST['mode'])) : 'auto';
    $termId = isset($_POST['term_id']) ? (int) $_POST['term_id'] : 0;
    $before = pc_get_alloc_pref();
    if (!pc_alloc_allows_multiple_locations()) {
        if (isset($_POST['wholesale_switch'])) return wp_send_json_error($before, 409);
        $target = pc_normalize_alloc_pref(['term_id' => $termId]);
        if (!$termId || $target['term_id'] !== $termId || !function_exists('WC') || !WC() || !WC()->cart || !WC()->session) {
            return wp_send_json_error($before, 409);
        }
        // Confirm only the switch shown in this tab. An intervening change cancels the request.
        if (isset($_POST['confirm_from'])) {
            if ($_POST['confirm_from'] !== (string) $before['term_id']) return wp_send_json_error($before, 409);
        } elseif ($before['term_id'] !== $termId && pc_retail_cart_has_other_store($termId)) {
            return wp_send_json_success($before + ['confirmation_required' => true]);
        }
    } elseif (isset($_POST['retail_switch'])) {
        // A tab opened before logging in must not overwrite the wholesale allocation mode.
        return wp_send_json_error([], 409);
    }
    pc_set_alloc_pref(['mode' => $mode, 'term_id' => $termId]);
    $saved = pc_get_alloc_pref();
    // Distinguish a confirmed switch from choosing automatic distribution or a no-op.
    $saved['warehouse_changed'] = $before['mode'] !== 'auto' && $saved['mode'] !== 'auto'
        && $before['term_id'] > 0 && $saved['term_id'] > 0 && $before['term_id'] !== $saved['term_id'];
    $saved['mode_changed'] = $before['mode'] !== $saved['mode'];
    wp_send_json_success($saved);
}

/* ============================ ЕДИНАЯ ТОЧКА РАСЧЁТА ============================ */

/**
 * ЕДИНАЯ точка расчёта плана списания под текущие предпочтения пользователя.
 * Возвращает массив вида [term_id => qty, ...]
 */
function pc_build_alloc_plan(\WC_Product $product, int $need, ?array $preference = null): array {
    $need = max(0, (int)$need);
    if ($need === 0) return [];
    if ( ! function_exists('slu_collect_location_stocks_for_product')) return [];

    $pref = $preference ?? (function_exists('pc_get_alloc_pref') ? pc_get_alloc_pref() : ['mode'=>'auto','term_id'=>0]);
    $mode = $pref['mode'] ?? 'auto';
    $sel  = (int)($pref['term_id'] ?? 0);

    // Собираем все остатки по локациям: [term_id => ['qty'=>...], ...]
    $all = (array) slu_collect_location_stocks_for_product($product);

    // Режим: single — только выбранный склад, без добора
    if ($mode === 'single') {
        if ($sel && isset($all[$sel])) {
            $take = min($need, max(0, (int)($all[$sel]['qty'] ?? 0)));
            return $take > 0 ? [ $sel => $take ] : [];
        }
        return [];
    }

    // Составим порядок локаций
    $ordered = [];

    // manual: первым — выбранный склад (если есть)
    if ($mode === 'manual' && $sel && isset($all[$sel])) {
        $ordered[$sel] = $all[$sel];
        unset($all[$sel]);
    }

    // Остальные склады используют единый глобальный порядок для всех товаров.
    if (function_exists('slu_order_location_stocks_by_global_priority')) {
        $all = slu_order_location_stocks_by_global_priority($all);
    } else {
        ksort($all, SORT_NUMERIC);
    }
    $ordered += $all;

    // Жадно набираем до need
    $res=[]; $left=$need;
    foreach ($ordered as $tid => $row) {
        if ($left<=0) break;
        $q = min($left, max(0,(int)($row['qty'] ?? 0)));
        if ($q>0){ $res[(int)$tid] = $q; $left -= $q; }
    }
    return $res;
}

/**
 * Публичный калькулятор плана для товара: даём шанс внешним фильтрам,
 * затем — наш единый расчётчик.
 */
function pc_calc_plan_for(\WC_Product $product, int $qty): array {
    $qty = max(0, (int)$qty);
    if ($qty === 0) return [];

    $pref = function_exists('pc_get_alloc_pref') ? pc_get_alloc_pref() : ['mode' => 'auto', 'term_id' => 0];
    $cache_key = implode(':', [
        (int) $product->get_id(),
        $qty,
        (string) ($pref['mode'] ?? 'auto'),
        (int) ($pref['term_id'] ?? 0),
    ]);
    static $request_cache = [];
    if (array_key_exists($cache_key, $request_cache)) {
        return $request_cache[$cache_key];
    }

    if (!pc_alloc_allows_multiple_locations()) {
        return $request_cache[$cache_key] = pc_build_alloc_plan($product, $qty, $pref);
    }

    // 1) внешний фильтр (кто-то может переопределить всё целиком)
    $from_filter = (array) apply_filters('slu_allocation_plan', [], $product, $qty, 'frontend-preview');
    if (!empty($from_filter)) {
        $request_cache[$cache_key] = $from_filter;
        return $from_filter;
    }

    // 2) централизованный расчёт
    $request_cache[$cache_key] = pc_build_alloc_plan($product, $qty, $pref);
    return $request_cache[$cache_key];
}

/* ============================ Retail cart locations ============================ */

/** Retail cart identity includes the store chosen when adding the item. */
function pc_retail_cart_location(array $item): int {
    if (pc_alloc_allows_multiple_locations()) return 0;
    if (isset($item['pc_retail_location_id'])) return (int) $item['pc_retail_location_id'];
    $plan = array_filter((array) ($item['pc_alloc_plan'] ?? []));
    if (count($plan) === 1) return (int) array_key_first($plan);
    return (int) pc_get_alloc_pref()['term_id'];
}

function pc_cart_item_alloc_plan(array $item, ?int $quantity = null): array {
    $product = $item['data'] ?? null;
    if (!$product instanceof WC_Product) return [];
    $qty = $quantity ?? (int) ($item['quantity'] ?? 0);
    if (!pc_alloc_allows_multiple_locations()) {
        if (!empty($item['pc_retail_location_review'])) return [];
        return pc_build_alloc_plan($product, $qty, [
            'mode' => 'single', 'term_id' => pc_retail_cart_location($item),
        ]);
    }
    return pc_calc_plan_for($product, $qty);
}

/** Capacity for this store, excluding other lines reserving the same SKU there. */
function pc_retail_available_qty(WC_Product $product, int $location, string $exclude_key = ''): int {
    $available = array_sum(pc_build_alloc_plan($product, PHP_INT_MAX, ['mode' => 'single', 'term_id' => $location]));
    if (function_exists('WC') && WC() && WC()->cart) {
        foreach (WC()->cart->get_cart() as $key => $item) {
            if ((string) $key === $exclude_key) continue;
            $id = (int) (($item['variation_id'] ?? 0) ?: ($item['product_id'] ?? 0));
            if ($id === (int) $product->get_id() && pc_retail_cart_location($item) === $location) {
                $available -= (int) ($item['quantity'] ?? 0);
            }
        }
    }
    return max(0, (int) $available);
}

add_filter('woocommerce_add_cart_item_data', function (array $data): array {
    // Never accept a warehouse supplied in cart-item data by the browser.
    unset($data['pc_retail_location_id'], $data['pc_retail_location_review']);
    if (!pc_alloc_allows_multiple_locations()) {
        $data['pc_retail_location_id'] = (int) pc_get_alloc_pref()['term_id'];
    }
    return $data;
}, 100);

add_filter('woocommerce_get_cart_item_from_session', function (array $item): array {
    if (pc_alloc_allows_multiple_locations()) {
        unset($item['pc_retail_location_id'], $item['pc_retail_location_review']);
    } elseif (!isset($item['pc_retail_location_id'])) {
        if (count(array_filter((array) ($item['pc_alloc_plan'] ?? []))) > 1) {
            // Old automatically split lines require an explicit choice, not reassignment.
            $item['pc_retail_location_review'] = true;
        } else {
            $item['pc_retail_location_id'] = pc_retail_cart_location($item);
        }
    }
    return $item;
}, 5);

add_action('woocommerce_check_cart_items', function (): void {
    if (pc_alloc_allows_multiple_locations() || !WC()->cart) return;
    foreach (WC()->cart->get_cart() as $key => $item) {
        $product = $item['data'] ?? null;
        if (!$product instanceof WC_Product) continue;
        if (!empty($item['pc_retail_location_review'])) {
            wc_add_notice(__('Choose a store and add the items from the old automatic distribution again before checkout.', 'paint-core'), 'error');
            break;
        }
        if ((int) $item['quantity'] > pc_retail_available_qty($product, pc_retail_cart_location($item), (string) $key)) {
            wc_add_notice(__('Some items are no longer available in the chosen store. Please review your cart.', 'paint-core'), 'error');
            break;
        }
    }
});

/* ============================ UI в шапке ============================ */

function pc_render_alloc_control() {
    static $printed = false;
    if ($printed) return;
    $printed = true;

    $terms = get_terms(['taxonomy' => 'location', 'hide_empty' => false]);
    if (is_wp_error($terms) || empty($terms)) return;

    $pref    = pc_get_alloc_pref();
    $mode    = $pref['mode'];
    $curId   = (int) $pref['term_id'];
    $firstId = (int) ($terms[0]->term_id ?? 0);

    if ($mode !== 'auto' && $curId <= 0) {
        $curId = $firstId;
    }

    $nonce  = wp_create_nonce('pc_alloc_nonce');
    $ajax_u = admin_url('admin-ajax.php');
    $multiple = pc_alloc_allows_multiple_locations();
    ?>
    <div class="pc-alloc" role="group" aria-label="<?php echo $multiple ? esc_attr__('Allocation', 'paint-core') : esc_attr__('Store', 'paint-core'); ?>">
      <?php if ($multiple): ?>
      <p class="pc-alloc-warning"><?php echo esc_html__('Automatic distribution may split your order between Kyiv and Odesa into separate shipments. Choose one warehouse if you need a single shipment.', 'paint-core'); ?></p>
      <?php endif; ?>
      <small><?php echo $multiple ? esc_html__('Allocation:', 'paint-core') : esc_html__('Store:', 'paint-core'); ?></small>

      <?php if ($multiple): ?>
      <select id="pc-slu-mode" class="pc-alloc-mode" aria-label="<?php echo esc_attr__( 'Allocation mode', 'paint-core' ); ?>">
        <option value="auto"   <?php selected($mode, 'auto');   ?>><?php echo esc_html__( 'Auto', 'paint-core' ); ?></option>
        <option value="manual" <?php selected($mode, 'manual'); ?>><?php echo esc_html__( 'Preferred location first', 'paint-core' ); ?></option>
        <option value="single" <?php selected($mode, 'single'); ?>><?php echo esc_html__( 'Only selected location', 'paint-core' ); ?></option>
      </select>
      <?php else: ?>
      <input type="hidden" id="pc-slu-mode" value="single">
      <?php endif; ?>

      <select id="pc-slu-location" class="pc-alloc-term" aria-label="<?php echo $multiple ? esc_attr__('Location', 'paint-core') : esc_attr__('Store', 'paint-core'); ?>"
              <?php disabled(!$multiple || $mode === 'auto'); ?>>
        <?php foreach ($terms as $t): ?>
          <option value="<?php echo (int) $t->term_id; ?>" <?php selected($curId, (int) $t->term_id); ?>>
            <?php echo esc_html($multiple ? $t->name : pc_retail_store_label($t)); ?>
          </option>
        <?php endforeach; ?>
      </select>
      <span class="pc-store-error" role="alert" hidden><?php echo $multiple
          ? esc_html__('The allocation change could not be confirmed. Refresh the page and try again.', 'paint-core')
          : esc_html__('The store change could not be confirmed. Refresh the page and try again.', 'paint-core'); ?></span>
      <?php if (!$multiple): ?>
      <dialog id="pc-store-dialog" aria-labelledby="pc-store-title" aria-describedby="pc-store-route pc-store-note pc-store-cod">
        <h2 id="pc-store-title"><?php echo esc_html__('Change store?', 'paint-core'); ?></h2>
        <p id="pc-store-route"></p>
        <p id="pc-store-note"><?php echo esc_html__('Items in your cart stay with their original stores. Adding items from another city means separate parcels. Delivery is priced per parcel and arrival dates may differ.', 'paint-core'); ?></p>
        <p id="pc-store-cod"><?php echo esc_html__('If cash on delivery is available, you can pay for each parcel separately on receipt.', 'paint-core'); ?></p>
        <div>
          <button type="button" value="stay" autofocus><?php echo esc_html__('Stay', 'paint-core'); ?></button>
          <button type="button" value="switch"><?php echo esc_html__('Switch', 'paint-core'); ?></button>
        </div>
      </dialog>
      <?php endif; ?>
    </div>

    <script>
    (function($){
        var nonce = <?php echo wp_json_encode($nonce); ?>;
        var ajaxu = <?php echo wp_json_encode($ajax_u); ?>;

        if (!<?php echo wp_json_encode($multiple); ?>) {
            var select = document.getElementById('pc-slu-location');
            var dialog = document.getElementById('pc-store-dialog');
            var error = select.parentNode.querySelector('.pc-store-error');
            var saved = select.value;

            function nameOf(id) {
                var option = Array.from(select.options).find(function (entry) { return entry.value === id; });
                return option ? option.text : '';
            }

            function restore(failed) {
                select.value = saved;
                select.disabled = false;
                error.hidden = !failed;
                select.focus({preventScroll:true});
            }

            function ask(target) {
                var route = nameOf(saved) + ' → ' + nameOf(target);
                dialog.querySelector('#pc-store-route').textContent = route;
                if (typeof dialog.showModal !== 'function') {
                    var lines = Array.from(dialog.querySelectorAll('h2,p')).map(function (node) { return node.textContent; });
                    if (window.confirm(lines.join('\n\n'))) request(target, true);
                    else restore(false);
                    return;
                }
                // Outside the header's layout and its legacy hidden mount. Escape defaults to staying.
                document.body.appendChild(dialog);
                dialog.returnValue = 'stay';
                dialog.onclose = function () {
                    if (dialog.returnValue === 'switch') request(target, true);
                    else restore(false);
                };
                dialog.showModal();
            }

            function request(target, confirmed) {
                var data = {action:'pc_set_alloc_pref', nonce:nonce, mode:'single', term_id:target, retail_switch:1};
                if (confirmed) data.confirm_from = saved;
                $.ajax({url:ajaxu, type:'POST', data:data, dataType:'json', timeout:15000})
                    .done(function (reply) {
                        var state = reply && reply.success === true && reply.data;
                        if (!state || state.mode !== 'single' || !nameOf(String(state.term_id))) return restore(true);
                        saved = String(state.term_id);
                        select.value = saved;
                        if (state.confirmation_required) {
                            if (confirmed || saved === target) return restore(true);
                            return ask(target);
                        }
                        if (saved !== target) return restore(true);
                        // Store changes affect future additions. Never resubmit cart or checkout forms.
                        if (!$('body').is('.woocommerce-cart,.woocommerce-checkout')) window.location.reload();
                        else restore(false);
                    })
                    .fail(function (xhr) {
                        var state = xhr.responseJSON && xhr.responseJSON.data;
                        if (state && nameOf(String(state.term_id))) saved = String(state.term_id);
                        restore(true);
                    });
            }

            dialog.querySelectorAll('button').forEach(function (button) {
                button.onclick = function () { if (dialog.open) dialog.close(button.value); };
            });
            select.disabled = false;
            select.onchange = function () {
                if (select.disabled) return;
                var target = select.value;
                select.value = saved;
                select.disabled = true;
                error.hidden = true;
                request(target, false);
            };
            return;
        }

        // Wholesale retains its allocation controls. Never recalculate after a failed save.
        var lastMode = $('#pc-slu-mode').val();
        var lastTerm = $('#pc-slu-location').val();

        function savePref(mode, term_id){
            var $controls = $('#pc-slu-mode,#pc-slu-location');
            var $error = $controls.closest('.pc-alloc').find('.pc-store-error');
            var term = $('#pc-slu-location').val();
            $controls.prop('disabled', true);
            $error.prop('hidden', true);

            function failed(){
                $('#pc-slu-mode').val(lastMode).prop('disabled', false);
                $('#pc-slu-location').val(lastTerm).prop('disabled', lastMode === 'auto');
                $error.prop('hidden', false);
            }
            $.ajax({url:ajaxu, type:'POST', dataType:'json', timeout:15000,
                data:{action:'pc_set_alloc_pref', nonce:nonce, mode:mode, term_id:term_id, wholesale_switch:1}
            }).done(function (reply) {
                if (!reply || !reply.success || !reply.data || reply.data.confirmation_required) return failed();
                lastMode = mode;
                lastTerm = term;
                $('#pc-slu-mode').prop('disabled', false);
                $('#pc-slu-location').prop('disabled', mode === 'auto');
                strongCartRefresh();
            }).fail(failed);
        }

        // Сильный пересчёт корзины/чекаута
        function strongCartRefresh(){
            var $b     = $('body');
            var isCart = $b.hasClass('woocommerce-cart');
            var isCO   = $b.hasClass('woocommerce-checkout');

            var recalc = $.post(ajaxu, {action:'pc_recalc_alloc_plans'});

            recalc.always(function(){
                if (isCart || isCO) {
                    $(document.body).trigger('wc_fragment_refresh');
                    if (isCO) $b.trigger('update_checkout');

                    if (isCart) {
                        var $form     = $('form.woocommerce-cart-form');
                        var hasItems  = $form.find('.cart_item').length > 0; // есть строки корзины?
                        if (!hasItems) return; // корзина пустая — ничего не отправляем, чтобы не терять кнопки (импорт и т.п.)

                        var $btn = $form.find('button[name="update_cart"]');
                        if ($btn.length) {
                            $btn.prop('disabled', false).trigger('click');
                        } else if ($form.length) {
                            if (!$form.find('input[name="update_cart"]').length){
                            $('<input type="hidden" name="update_cart" value="1">').appendTo($form);
                            }
                            $form.trigger('submit');
                        }
                    }
                } else {
                    window.location.reload();
                }
            });
        }

        function ensureTermForMode(mode){
            var $term = $('#pc-slu-location');
            if (mode === 'auto') {
                $term.prop('disabled', true);
                return 0;
            }
            $term.prop('disabled', false);
            var val = parseInt($term.val(), 10) || 0;
            if (!val) {
                var first = parseInt($term.find('option:first').val(), 10) || 0;
                if (first){ $term.val(first).trigger('change'); return first; }
            }
            return val;
        }

        // первичная синхронизация блокировки селекта склада
        $(function(){
            ensureTermForMode($('#pc-slu-mode').val() || 'auto');
        });

        // Смена режима
        $(document).on('change', '#pc-slu-mode', function(){
            var mode = this.value;
            var tid  = ensureTermForMode(mode);
            savePref(mode, tid);
        });

        // Смена склада
        $(document).on('change', '#pc-slu-location', function(){
            var mode = $('#pc-slu-mode').val() || 'auto';
            var tid  = parseInt(this.value, 10) || 0;

            if (mode === 'auto') {
                mode = 'manual';
                $('#pc-slu-mode').val('manual');
            }
            savePref(mode, tid);
        });

        // При ajax-перерисовках ещё раз блокируем/разблокируем селект
        $(document.body).on('wc_fragments_refreshed updated_wc_div cart-items-rendered', function(){
            ensureTermForMode($('#pc-slu-mode').val() || 'auto');
        });
    })(jQuery);
    </script>
    <?php
}

/**
 * Не лезем в разметку темы: рендерим контрол в футере и переносим в .site-branding
 */
add_action('wp_footer', function () {
    // The storefront header can render the same control directly. Keep the
    // legacy placement for rollback and for themes without that header.
    if (apply_filters('pc_alloc_header_rendered', false)) return;
    echo '<div id="pc-alloc-mount" style="display:none">';
    pc_render_alloc_control();
    echo '</div>';
    ?>
    <script>
    (function($){
      $(function(){
        var $branding = $('.site-branding'); // контейнер с "paint"
        var $ctrl     = $('#pc-alloc-mount .pc-alloc');
        if ($branding.length && $ctrl.length) {
          $ctrl.appendTo($branding).show();
        }
      });
    })(jQuery);
    </script>
    <?php
}, 99);

/* ============================ Пересчёт и хранение «плана» для корзины ============================ */

/** Пересчитать план для одной позиции корзины. */
function pc_recalc_alloc_plan_for_cart_item(string $cart_item_key): void {
    if (!function_exists('WC') || !WC() || !WC()->cart) return;

    $item = WC()->cart->get_cart_item($cart_item_key);
    $prod = $item['data'] ?? null;
    $qty  = (int) ($item['quantity'] ?? 0);

    if ($prod instanceof \WC_Product && $qty > 0) {
        if (!pc_alloc_allows_multiple_locations() && !empty($item['pc_retail_location_review'])) return;
        WC()->cart->cart_contents[$cart_item_key]['pc_alloc_plan'] = pc_cart_item_alloc_plan($item);
    }
}

/** Пересчитать планы для всех позиций корзины один раз за запрос. */
function pc_recalc_alloc_plans_for_cart(): void {
    if (!function_exists('WC') || !WC() || !WC()->cart) return;
    static $running = false;
    if ($running) return;

    $running = true;
    foreach (WC()->cart->get_cart() as $key => $item) {
        pc_recalc_alloc_plan_for_cart_item((string) $key);
    }
    WC()->cart->set_session();
    $running = false;
}
add_action('woocommerce_cart_loaded_from_session', 'pc_recalc_alloc_plans_for_cart', 30);
add_action('woocommerce_add_to_cart', function ($cart_item_key): void {
    pc_recalc_alloc_plan_for_cart_item((string) $cart_item_key);
}, 20, 1);
add_action('woocommerce_after_cart_item_quantity_update', function ($cart_item_key): void {
    pc_recalc_alloc_plan_for_cart_item((string) $cart_item_key);
}, 20, 1);

// AJAX: пересчитать планы (дергаем из JS при смене селектов)
add_action('wp_ajax_pc_recalc_alloc_plans',      function(){ pc_recalc_alloc_plans_for_cart(); wp_send_json_success(); });
add_action('wp_ajax_nopriv_pc_recalc_alloc_plans', function(){ pc_recalc_alloc_plans_for_cart(); wp_send_json_success(); });

// При создании заказа переносим план в мету строки
add_action('woocommerce_checkout_create_order_line_item', function($item, $cart_item_key, $values){
    if (!empty($values['pc_alloc_plan']) && is_array($values['pc_alloc_plan'])) {
        $plan = [];
        foreach ($values['pc_alloc_plan'] as $tid => $q) {
            $tid = (int)$tid; $q = (int)$q;
            if ($tid > 0 && $q > 0) $plan[$tid] = $q;
        }
        if ($plan) {
            $item->add_meta_data('_pc_alloc_plan', $plan, true); // <-- оставляем
        }
    }
}, 10, 3);

/* ============================ Делегирующий фильтр ============================ */
/**
 * Если внешний фильтр уже что-то дал — уважаем; иначе — наш централизованный расчёт.
 */
add_filter('slu_allocation_plan', function($plan, $product, $need, $strategy){
    try {
        if ( ! ($product instanceof \WC_Product))  return is_array($plan) ? $plan : [];
        $need = max(0, (int)$need);
        if ($need === 0) return [];

        if (!pc_alloc_allows_multiple_locations()) return pc_build_alloc_plan($product, $need);
        if (is_array($plan) && !empty($plan)) return $plan;

        return pc_build_alloc_plan($product, $need);
    } catch (\Throwable $e) {
        if (function_exists('error_log')) error_log('[alloc_plan] '.$e->getMessage());
        return is_array($plan) ? $plan : [];
    }
}, 10, 4);
