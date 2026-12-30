/* Only loaded with Media Cloud's own admin timer, never on checkout or the storefront. */
(function ($) {
    'use strict';
    if (typeof mcloudHeartbeat !== 'function' || typeof mcloudHeartbeatTimeout === 'undefined') return;
    var paused = false, signedOut = false;
    function pause() {
        paused = true;
        clearTimeout(mcloudHeartbeatTimeout);
    }
    $(document).on('heartbeat-tick.lcaMedia', function (_, data) {
        if (!data) return;
        if (data['wp-auth-check'] === false) {
            signedOut = true;
            pause();
        } else if (data['wp-auth-check'] === true && signedOut) {
            signedOut = false;
            paused = false;
            clearTimeout(mcloudHeartbeatTimeout);
            mcloudHeartbeat();
        }
    });
    $(document).on('ajaxError.lcaMedia', function (_, xhr, settings) {
        if (!settings || settings.type !== 'POST' || settings.url !== window.ajaxurl ||
            settings.data !== 'action=mcloud_task_heartbeat') return;
        if ((xhr.status === 400 && xhr.responseText === '0') ||
            (xhr.status === 403 && xhr.responseText === '-1')) pause();
    });
    // Media Cloud also arms the timer on peer-tab storage events. Run after its listener.
    window.addEventListener('storage', function (event) {
        if (paused && event.key === 'mcloudpulseTime') {
            setTimeout(function () { if (paused) clearTimeout(mcloudHeartbeatTimeout); }, 0);
        }
    });
})(jQuery);
