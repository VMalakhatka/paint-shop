(function ($) {
    'use strict';
    function watchReview(form, labels) {
        let nextFocus = null, pending = null, failure = null;
        const $body = $(document.body);
        // Woo carries current_target through the debounce solely to focus the new
        // shipping radio. Keep keyboard focus, but never scroll back from payment.
        $body.on('update_checkout.psuComfort', function (_, args) {
            const target = args?.current_target;
            nextFocus = null;
            if (!target?.id?.includes('shipping_method') || !form.contains(target)) return;
            nextFocus = document.activeElement === target ? target.id : null;
            args.current_target = null;
        });
        $body.on('updated_checkout.psuComfort', function (_, data) {
            if (!pending?.focus || !data || (data.has_errors ?? data.result === 'failure')) return;
            const input = document.getElementById(pending.focus);
            if (input && form.contains(input) && document.activeElement === document.body) {
                input.focus({preventScroll: true});
            }
        });

        function busy(button) {
            if (!button) return () => {};
            const content = [...button.childNodes];
            const previous = ['aria-disabled', 'aria-busy'].map(key => [key, button.getAttribute(key)]);
            const minWidth = button.style.minWidth;
            if (button.offsetWidth) button.style.minWidth = button.offsetWidth + 'px';
            const message = document.createTextNode(labels.updating);
            button.replaceChildren(message);
            button.setAttribute('aria-disabled', 'true');
            button.setAttribute('aria-busy', 'true');
            return () => {
                // Payment fragments and gateway labels may already have changed.
                if (!button.isConnected) return;
                if (button.firstChild === message) button.replaceChildren(...content);
                button.style.minWidth = minWidth;
                previous.forEach(([key, value]) => {
                    if (value === null) button.removeAttribute(key);
                    else button.setAttribute(key, value);
                });
            };
        }
        function showRetry() {
            const payment = form.querySelector('.woocommerce-checkout-payment');
            if (!payment || failure) return;
            failure = document.createElement('div');
            failure.className = 'psu-review-error';
            failure.setAttribute('role', 'alert');
            failure.textContent = labels.failed;
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.textContent = labels.retry;
            retry.addEventListener('click', () => $body.trigger('update_checkout'));
            failure.append(retry);
            payment.after(failure);
        }
        $(document).on('ajaxSend.psuComfort', function (_, xhr, settings) {
            if (!/[?&]wc-ajax=update_order_review(?:&|$)/.test(settings.url)) return;
            pending?.restore();
            failure?.remove();
            failure = null;
            // Fragment replacement can move Chrome's scroll anchor independently of focus.
            document.documentElement.classList.add('psu-review-pending');
            pending = {xhr, focus: nextFocus, restore: busy(form.querySelector('#place_order'))};
            nextFocus = null;
        }).on('ajaxError.psuComfort', function (_, xhr, settings, reason) {
            if (pending?.xhr === xhr && reason !== 'abort' && xhr.statusText !== 'abort') showRetry();
        }).on('ajaxComplete.psuComfort', function (_, xhr) {
            if (pending?.xhr !== xhr) return;
            pending.restore();
            pending = null;
            requestAnimationFrame(() => requestAnimationFrame(() => {
                if (!pending) document.documentElement.classList.remove('psu-review-pending');
            }));
        });

        // Woo's overlay receives pointer clicks instead of the button. Hit-test
        // only while updating. No coordinates or form data leave this handler.
        window.addEventListener('click', function (event) {
            if ((!pending && !failure) || event.button !== 0 || !form.contains(event.target)) return;
            const button = form.querySelector('#place_order');
            if (!button) return;
            if (!button.contains(event.target)) {
                if (!event.target.closest('.woocommerce-checkout-payment .blockOverlay')) return;
                const rect = button.getBoundingClientRect();
                if (!rect.width || !rect.height || event.clientX < rect.left || event.clientX > rect.right ||
                    event.clientY < rect.top || event.clientY > rect.bottom) return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            if (pending && event.isTrusted) $body.trigger('psu_review_blocked');
        }, true);
        // Catch Enter before the document-level order-in-progress notice.
        window.addEventListener('submit', function (event) {
            if (event.target !== form || (!pending && !failure)) return;
            event.preventDefault();
            event.stopImmediatePropagation();
        }, true);
        $(form).on('checkout_place_order.psuReview', function (event) {
            if (!pending && !failure) return;
            event.stopImmediatePropagation();
            return false;
        });
    }

    $(function () {
        const checkout = document.querySelector('form.checkout');
        if (checkout && window.psuCheckoutReview) watchReview(checkout, window.psuCheckoutReview);
        const selector = ['billing', 'shipping'].flatMap(section =>
            ['address_1', 'address_2', 'city', 'state', 'postcode'].map(field => '#' + section + '_' + field + '_field')
        ).join(',');
        const saved = new WeakMap();
        let active = false;
        function restore() {
            document.querySelectorAll(selector).forEach(row => {
                const state = saved.get(row);
                row.classList.remove('psu-pickup-address');
                if (!state) return;
                row.classList.toggle('validate-required', state.required);
                state.inputs.forEach(({input, required, aria}) => {
                    input.required = required;
                    if (aria === null) input.removeAttribute('aria-required');
                    else input.setAttribute('aria-required', aria);
                });
                saved.delete(row);
            });
        }
        function sync() {
            const hint = document.querySelector('.woocommerce-checkout-review-order-table .psu-pickup-hint');
            const pickupRates = JSON.parse(hint?.dataset.pickupRates || '[]');
            const pointRates = JSON.parse(hint?.dataset.pointRates || '[]');
            const choices = Array.from(document.querySelectorAll('form.checkout input[name^="shipping_method"]:checked, form.checkout input[type="hidden"][name^="shipping_method"], form.checkout select[name^="shipping_method"]'));
            const pickup = choices.length > 0 && choices.every(input => pickupRates.includes(input.value));
            const type = document.getElementById('pnpm_delivery_type')?.value;
            const savedCourier = type === 'address' && !!document.querySelector('#pnpm-checkout-fields [name="pnpm_book_id"]')?.value;
            const point = (['branch', 'parcel_locker'].includes(type) || savedCourier) && choices.length > 0
                && choices.every(input => pointRates.includes(input.value));
            if (hint) hint.hidden = !pickup;
            if (!pickup && !point) { restore(); active = false; return; }
            document.querySelectorAll(selector).forEach(row => {
                if (!saved.has(row)) saved.set(row, {
                    required: row.classList.contains('validate-required'),
                    inputs: Array.from(row.querySelectorAll('input, select')).map(input => ({input, required:input.required, aria:input.getAttribute('aria-required')}))
                });
                row.classList.add('psu-pickup-address');
                row.classList.remove('validate-required', 'woocommerce-invalid', 'woocommerce-invalid-required-field');
                row.querySelectorAll('input, select').forEach(input => { input.required = false; input.setAttribute('aria-required', 'false'); });
            });
            active = true;
        }
        $(document.body).on('updated_checkout.psuComfort change.psuComfort', sync);
        // Woo updates locale requirements synchronously. Drop snapshots so a new
        // country/region input is restored with that country's rules, not old ones.
        $(document.body).on('country_to_state_changing.psuComfort', function (event, country, wrapper) {
            if (active && wrapper) wrapper.find(selector).each(function () {
                const row = this;
                saved.delete(row);
                const required = row.classList.contains('validate-required');
                row.querySelectorAll('input, select').forEach(input => {
                    input.required = required;
                    input.setAttribute('aria-required', String(required));
                });
            });
            setTimeout(sync, 0);
        });
        // Use the classic checkout hook so keyboard and button submissions follow the same path.
        $('form.checkout').on('checkout_place_order.psuComfort', function (event) {
            const terms = this.querySelector('#terms');
            const error = this.querySelector('#psu-terms-error');
            if (!terms || !error || terms.checked || terms.disabled || !terms.getClientRects().length) return;
            $(document.body).trigger('psu_terms_blocked');
            error.hidden = false;
            terms.setAttribute('aria-invalid', 'true');
            const ids = new Set((terms.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean));
            ids.add(error.id);
            terms.setAttribute('aria-describedby', Array.from(ids).join(' '));
            terms.focus({preventScroll: true});
            terms.scrollIntoView({block: 'center', behavior: 'instant'});
            event.stopImmediatePropagation();
            return false;
        });
        $(document.body).on('change.psuComfort', 'form.checkout #terms', function () {
            const error = document.getElementById('psu-terms-error');
            if (!this.checked || !error || error.hidden) return;
            error.hidden = true;
            this.removeAttribute('aria-invalid');
            const ids = (this.getAttribute('aria-describedby') || '').split(/\s+/).filter(id => id && id !== error.id);
            if (ids.length) this.setAttribute('aria-describedby', ids.join(' '));
            else this.removeAttribute('aria-describedby');
        });
        sync();
    });
})(jQuery);
