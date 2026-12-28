define(['mage/translate'], function ($t) {
    'use strict';

    const pollInterval = 5000;
    const pollWindow = 10 * 60 * 1000;
    const discoveryWindow = 30000;
    const requestTimeout = 12000;
    const operations = {
        publish: $t('Publication final check'),
        approve: $t('Approval final check')
    };
    const labels = {
        queued: $t('Queued for background verification. You can leave this page and return to check the result.'),
        running: $t('Verifying the reviewed catalog contexts. You can leave this page and return to check the result.'),
        cancelled: $t('The final check was cancelled. Review changes again to submit a new request.'),
        stale: $t('The campaign or review results changed during verification. Refresh the campaign and run Review changes again.'),
        denied: $t('The request is no longer authorized. Check your permissions and the campaign’s approval requirements.'),
        expired: $t('The final check expired. Run Review changes again. If the check keeps expiring, ask your administrator to check Magento cron.'),
        failed: $t('The final check could not finish. Run Review changes again. If the problem continues, ask your administrator to check Magento cron.')
    };

    function active(job) {
        return job?.status === 'queued' || job?.status === 'running';
    }

    function valid(job) {
        return job && /^[a-f0-9]{32}$/.test(job.job)
            && Object.prototype.hasOwnProperty.call(operations, job.operation)
            && Number.isInteger(job.version) && job.version > 0
            && (Object.prototype.hasOwnProperty.call(labels, job.status)
                || (job.status === 'complete' && Number.isInteger(job.result_version) && job.result_version > job.version));
    }

    async function post(url, data) {
        const request = new AbortController();
        const timer = window.setTimeout(() => request.abort(), requestTimeout);

        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json'},
                body: data,
                signal: request.signal
            });
            const payload = await response.json();

            if (!response.ok || payload?.error) {
                const error = new Error(typeof payload?.error === 'string' ? payload.error : '');

                error.rejected = response.status === 422 && Boolean(error.message);
                throw error;
            }
            return payload;
        } finally {
            window.clearTimeout(timer);
        }
    }

    return function (panel, form, options) {
        const find = name => panel.querySelector('[data-kk-finalization-' + name + ']');
        const buttons = Array.from(form.querySelectorAll('[data-kk-needs-review]'));
        const title = find('title');
        const status = find('status');
        const progress = find('progress');
        const meter = progress.querySelector('progress');
        const count = find('count');
        const cancel = find('cancel');
        const check = find('check');
        const refresh = find('refresh');
        const pageVersion = Number(form.elements.namedItem('version').value);
        let job;
        let ready = false;
        let busy = false;
        let uncertainUntil = 0;
        let pollUntil = Date.now() + pollWindow;
        let timer;
        let cancelRequested = false;

        function outdated() {
            return job?.status === 'complete' && job.result_version > pageVersion;
        }

        function sync() {
            buttons.forEach(button => {
                button.disabled = !ready || busy || Boolean(uncertainUntil) || active(job) || outdated() || !options.ticket();
            });
        }

        function render(message, {warning = false, manual = false, reload = false} = {}) {
            if (status.textContent !== message) {
                status.textContent = message;
            }
            panel.hidden = !message;
            panel.dataset.state = warning ? 'warning' : '';
            progress.hidden = !active(job);
            cancel.hidden = !active(job);
            cancel.disabled = busy;
            check.hidden = !manual;
            refresh.hidden = !reload && !outdated();
            sync();
        }

        function accept(next) {
            job = next;
            ready = true;
            if (!job) {
                render('');
                return;
            }
            title.textContent = operations[job.operation];
            if (active(job)) {
                const workload = Number(job.workload);
                const scanned = Number(job.scanned);

                if (workload > 0) {
                    meter.value = Math.min(scanned, workload) / workload * 100;
                } else {
                    meter.removeAttribute('value');
                }
                count.textContent = workload > 0
                    ? $t('%1 of %2 contexts verified. %3 of about %4 catalog products checked.')
                        .replace('%1', Number(job.checked).toLocaleString()).replace('%2', Number(job.contexts).toLocaleString())
                        .replace('%3', scanned.toLocaleString()).replace('%4', workload.toLocaleString())
                    : $t('%1 of %2 contexts verified.')
                        .replace('%1', Number(job.checked).toLocaleString()).replace('%2', Number(job.contexts).toLocaleString());
            }
            if (job.status === 'complete') {
                const message = job.operation === 'approve'
                    ? $t('Draft version %1 was approved.')
                    : $t('Draft version %1 was published. The campaign schedule controls when it can appear.');

                render(message.replace('%1', job.version.toLocaleString())
                    + (outdated() ? ' ' + $t('Refresh the campaign to see the updated revision and actions.') : ''));
                return;
            }
            render(labels[job.status], {warning: !active(job) && job.status !== 'cancelled', reload: job.status === 'stale'});
        }

        function schedule() {
            if (Date.now() < uncertainUntil || (active(job) && Date.now() < pollUntil)) {
                timer = window.setTimeout(() => inspect(), pollInterval);
            } else if (active(job)) {
                render($t('Automatic status checks stopped. Use Check status to see the latest result.'), {manual: true});
            }
        }

        async function inspect(action = 'status', forceLatest = false) {
            if (busy) {
                if (action === 'cancel') {
                    cancelRequested = true;
                }
                return;
            }
            window.clearTimeout(timer);
            const previousJob = job;
            const method = forceLatest || uncertainUntil || !active(job) ? 'latest' : action;
            const data = new FormData();

            data.set('form_key', form.elements.namedItem('form_key').value);
            data.set('id', form.elements.namedItem('id').value);
            data.set('finalization_action', method);
            if (method !== 'latest') {
                data.set('job', job.job);
            }
            busy = true;
            if (method === 'cancel') {
                render($t('Cancelling the final check…'));
                status.focus();
            } else {
                sync();
            }

            try {
                const next = await post(panel.dataset.url, data);
                const empty = method === 'latest' && Array.isArray(next) && next.length === 0;

                if (!empty && (!valid(next) || (method !== 'latest' && next.job !== previousJob?.job))) {
                    throw new Error();
                }
                busy = false;
                if (uncertainUntil && (empty || next.job === previousJob?.job)) {
                    if (Date.now() < uncertainUntil) {
                        schedule();
                        return;
                    }
                    uncertainUntil = 0;
                    ready = true;
                    options.reviewAgain();
                    render($t('No new final check appeared. Run Review changes again before retrying.'), {warning: true, manual: true});
                    return;
                }
                if (uncertainUntil) {
                    uncertainUntil = 0;
                    options.reviewAgain();
                }
                if (previousJob && !empty && next.job === previousJob.job && active(previousJob) && !active(next)) {
                    options.reviewAgain();
                }
                accept(empty ? null : next);
                schedule();
            } catch (error) {
                busy = false;
                const message = error.rejected && error.message
                    ? error.message : $t('The final check status is unavailable. Check again or refresh the campaign.');

                render(message, {warning: true, manual: true, reload: true});
                if (Date.now() < uncertainUntil) {
                    schedule();
                }
            } finally {
                if (cancelRequested) {
                    cancelRequested = false;
                    if (active(job)) {
                        inspect('cancel');
                    }
                }
            }
        }

        async function start(submitter) {
            if (submitter.disabled || busy || active(job) || uncertainUntil || !options.ticket()) {
                return;
            }
            window.clearTimeout(timer);
            const data = new FormData(form);

            data.set('operation', submitter.value);
            data.set('review_token', options.ticket());
            data.set('finalization_response', 'json');
            busy = true;
            title.textContent = operations[submitter.value];
            render($t('Requesting background verification…'));
            status.focus();

            try {
                const next = await post(form.action, data);

                if (!valid(next) || next.operation !== submitter.value || next.version !== pageVersion) {
                    throw new Error();
                }
                busy = false;
                pollUntil = Date.now() + pollWindow;
                options.reviewAgain();
                accept(next);
                schedule();
            } catch (error) {
                busy = false;
                if (error.rejected) {
                    options.reviewAgain();
                    render(error.message, {warning: true, reload: true});
                    return;
                }
                uncertainUntil = Date.now() + discoveryWindow;
                pollUntil = Date.now() + pollWindow;
                render($t('The request response was interrupted. Checking whether it was queued…'));
                inspect();
            }
        }

        cancel.addEventListener('click', () => inspect('cancel'));
        check.addEventListener('click', () => {
            pollUntil = Date.now() + pollWindow;
            inspect('status', !uncertainUntil);
        });
        refresh.addEventListener('click', options.refresh);
        window.addEventListener('pageshow', event => {
            if (event.persisted) {
                pollUntil = Date.now() + pollWindow;
                inspect('status', true);
            }
        });
        sync();
        inspect();

        return {start, sync};
    };
});
