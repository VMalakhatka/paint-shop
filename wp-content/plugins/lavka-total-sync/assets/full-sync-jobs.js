(function ($) {
    'use strict';
    var panel = document.getElementById('lts-full-job');
    if (!panel) return;
    var timer;
    var pending = false, denied = false, away = false, failures = 0;
    function render(job) {
        if (!job || !job.jobId) return;
        panel.hidden = false;
        panel.dataset.status = job.status;
        panel.querySelectorAll('[data-job-field]').forEach(function (el) {
            var value = job[el.dataset.jobField];
            el.textContent = value === undefined || value === null ? '' : String(value);
        });
        var warning = panel.querySelector('.lts-job-connection');
        warning.hidden = !job.poll_error;
        warning.textContent = job.poll_error ? LTS_FULL_JOB.unavailable : '';
        panel.querySelector('.lts-job-diagnostics').textContent = JSON.stringify(job, null, 2);
    }
    function poll() {
        if (pending || denied || away || document.hidden) return;
        pending = true;
        $.ajax({url: LTS_ADMIN.ajaxUrl, method: 'POST', timeout: 10000,
            data: {action: 'lts_full_job_status', nonce: LTS_ADMIN.nonce}})
            .done(function (response) {
                failures = 0;
                if (response && response.success) render(response.data.job);
            }).fail(function (xhr) {
                failures = Math.min(4, failures + 1);
                denied = [400, 401, 403].includes(xhr.status);
                var warning = panel.querySelector('.lts-job-connection');
                warning.hidden = false;
                warning.textContent = LTS_FULL_JOB.unavailable;
            }).always(function () {
                pending = false;
                if (!denied && !away && !document.hidden) timer = setTimeout(poll, Math.min(60000, 5000 * (2 ** failures)));
            });
    }
    $(document).on('lts:job', function (event, job) {
        render(job);
        // A successful explicit launch is evidence that the session is usable again.
        if (denied && job && job.jobId) { denied = false; failures = 0; poll(); }
    });
    document.addEventListener('visibilitychange', function () {
        clearTimeout(timer);
        if (!document.hidden) poll();
    });
    window.addEventListener('pagehide', function () { away = true; clearTimeout(timer); });
    window.addEventListener('pageshow', function () { if (away) { away = false; poll(); } });
    render(LTS_FULL_JOB.job);
    poll();
})(jQuery);
