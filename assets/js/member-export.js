(function () {
    'use strict';

    var REQUEST_TIMEOUT = 45000;
    var MAX_ATTEMPTS = 3;

    function ready(callback) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback);
        } else {
            callback();
        }
    }

    ready(function () {
        var config = window.EstatikSyncProExport;
        var form = document.getElementById('es-mls-import-form');
        var resource = form && form.querySelector('input[name="resource"]');
        var viewButton = form && form.querySelector('button[type="submit"]');

        if (!config || !config.ajaxUrl || !config.nonce || !config.profileId ||
            !form || !resource || resource.value !== 'Member' || !viewButton ||
            document.getElementById('esp-member-export')) {
            return;
        }

        var strings = config.strings || {};
        var activeRun = null;
        var downloadUrl = null;

        function text(key, fallback, values) {
            var value = typeof strings[key] === 'string' ? strings[key] : fallback;
            return value.replace(/\{([a-z_]+)\}/g, function (match, name) {
                return values && Object.prototype.hasOwnProperty.call(values, name) ?
                    String(values[name]) : match;
            });
        }

        function makeElement(tag, className, content) {
            var element = document.createElement(tag);
            element.className = className;
            if (typeof content === 'string') {
                element.textContent = content;
            }
            return element;
        }

        var buttonText = text('button', 'Export All Agents CSV');
        var buttonColumn = makeElement('div', 'es-col-auto esp-member-export-action');
        var exportButton = makeElement('button', 'es-btn es-btn--secondary es-btn--large', buttonText);
        exportButton.type = 'button';
        exportButton.id = 'esp-member-export-button';
        exportButton.setAttribute('aria-describedby', 'esp-member-export-scope');
        buttonColumn.appendChild(exportButton);

        var nativeColumn = viewButton.closest('.es-col-auto');
        if (nativeColumn && form.contains(nativeColumn)) {
            nativeColumn.insertAdjacentElement('afterend', buttonColumn);
        } else {
            viewButton.insertAdjacentElement('afterend', buttonColumn);
        }

        var panel = makeElement('div', 'esp-member-export');
        panel.id = 'esp-member-export';
        var scope = makeElement('p', 'esp-member-export-scope', text('scope',
            'Exports all agents from this connection. Preview filters are ignored. Columns: name, email, membercity.'));
        scope.id = 'esp-member-export-scope';
        panel.appendChild(scope);

        var status = makeElement('p', 'esp-member-export-status');
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');
        status.setAttribute('aria-atomic', 'true');
        panel.appendChild(status);

        var errorMessage = makeElement('p', 'esp-member-export-error');
        errorMessage.setAttribute('role', 'alert');
        errorMessage.hidden = true;
        panel.appendChild(errorMessage);

        var controls = makeElement('div', 'esp-member-export-controls');
        var cancelButton = makeElement('button', 'es-btn es-btn--secondary es-btn--small',
            text('cancel', 'Cancel export'));
        cancelButton.type = 'button';
        cancelButton.hidden = true;
        controls.appendChild(cancelButton);

        var downloadLink = makeElement('a', 'es-btn es-btn--secondary es-btn--small esp-member-export-download',
            text('download', 'Download CSV'));
        downloadLink.hidden = true;
        controls.appendChild(downloadLink);
        panel.appendChild(controls);
        form.appendChild(panel);

        function releaseDownload() {
            downloadLink.hidden = true;
            downloadLink.removeAttribute('href');
            downloadLink.removeAttribute('download');
            if (downloadUrl) {
                URL.revokeObjectURL(downloadUrl);
                downloadUrl = null;
            }
        }

        function exportError(message, retryable, retryAfter) {
            var error = new Error(message);
            error.retryable = !!retryable;
            error.retryAfter = retryAfter;
            return error;
        }

        function cancelledError() {
            var error = new Error('Export cancelled');
            error.cancelled = true;
            return error;
        }

        function assertRunning(run) {
            if (run.cancelled || activeRun !== run) {
                throw cancelledError();
            }
        }

        function progressText(rows, total) {
            var values = { rows: rows.toLocaleString(), total: total === null ? '' : total.toLocaleString() };
            return total !== null ?
                text('progressTotal', '{rows} of {total} agents read', values) :
                text('progress', '{rows} agents read', values);
        }

        function retryDelay(value, attempt) {
            var seconds = Number(value);
            if (value === null || value === undefined || value === '' || !Number.isFinite(seconds) || seconds < 0) {
                seconds = Math.pow(2, attempt - 1);
            }
            return Math.min(seconds, 60) * 1000;
        }

        function waitForRetry(run, milliseconds) {
            return new Promise(function (resolve, reject) {
                assertRunning(run);
                var timer = window.setTimeout(function () {
                    run.cancelWait = null;
                    resolve();
                }, milliseconds);
                run.cancelWait = function () {
                    window.clearTimeout(timer);
                    run.cancelWait = null;
                    reject(cancelledError());
                };
            });
        }

        async function fetchPage(run, cursor) {
            for (var attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
                assertRunning(run);
                var controller = new AbortController();
                var timedOut = false;
                var timer = window.setTimeout(function () {
                    timedOut = true;
                    controller.abort();
                }, REQUEST_TIMEOUT);
                run.controller = controller;
                var failure;

                try {
                    // Deliberately exclude both native forms, preview filters and selected rows.
                    var body = new URLSearchParams({
                        action: 'estatik_syncpro_export_members_page',
                        nonce: String(config.nonce),
                        profile_id: String(config.profileId),
                        cursor: cursor
                    });
                    var response = await window.fetch(config.ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: body.toString(),
                        signal: controller.signal
                    });
                    var payload = null;
                    try {
                        payload = await response.json();
                    } catch (parseError) {
                        if (run.cancelled || timedOut || parseError.name === 'AbortError') {
                            throw parseError;
                        }
                    }
                    assertRunning(run);

                    if (!response.ok || !payload || payload.success !== true) {
                        var details = payload && payload.data && typeof payload.data === 'object' ? payload.data : {};
                        var message = typeof details.message === 'string' && details.message ? details.message :
                            text('error', 'The export could not finish. Please try again.');
                        var retryable = typeof details.retryable === 'boolean' ? details.retryable :
                            response.status >= 500 || response.status === 429;
                        var retryAfter = details.retry_after !== undefined ? details.retry_after : response.headers.get('Retry-After');
                        throw exportError(message, retryable, retryAfter);
                    }

                    return payload.data;
                } catch (error) {
                    if (run.cancelled || error.cancelled || activeRun !== run) {
                        throw cancelledError();
                    }
                    if (timedOut) {
                        failure = exportError(text('timeout', 'The request timed out. Please try again.'), true);
                    } else if (Object.prototype.hasOwnProperty.call(error, 'retryable')) {
                        failure = error;
                    } else {
                        failure = exportError(text('networkError', 'The connection was interrupted. Please try again.'), true);
                    }
                } finally {
                    window.clearTimeout(timer);
                    if (run.controller === controller) {
                        run.controller = null;
                    }
                }

                if (!failure.retryable || attempt === MAX_ATTEMPTS) {
                    throw failure;
                }
                status.textContent = (run.rows ? progressText(run.rows, run.total) + '. ' : '') +
                    text('retrying', 'Retrying request ({attempt}/3)…', { attempt: attempt + 1 });
                await waitForRetry(run, retryDelay(failure.retryAfter, attempt));
            }
        }

        function validatePage(page, run, cursor) {
            var valid = page && typeof page.csv === 'string' && typeof page.cursor === 'string' &&
                typeof page.done === 'boolean' && typeof page.page_id === 'string' && page.page_id !== '' &&
                Number.isSafeInteger(page.rows) && page.rows >= run.rows &&
                Number.isSafeInteger(page.page) && page.page === run.page + 1 &&
                (page.total === null || (Number.isSafeInteger(page.total) && page.total >= 0));

            if (!valid || (page.done && page.cursor !== '') ||
                (!page.done && (!page.cursor || page.cursor === cursor || run.cursors.has(page.cursor)))) {
                throw exportError(text('invalidResponse', 'The export returned an unexpected response. Please try again.'), false);
            }
            // Check before appending CSV so a repeated page can never create a partial or duplicate download.
            if (run.pages.has(page.page_id)) {
                throw exportError(text('repeatedPage', 'The export returned a repeated page. Please try again.'), false);
            }
        }

        async function startExport(event) {
            event.preventDefault();
            if (activeRun) {
                return;
            }
            releaseDownload();
            errorMessage.textContent = '';
            errorMessage.hidden = true;
            status.textContent = text('preparing', 'Preparing agent export…');
            exportButton.textContent = buttonText;
            exportButton.disabled = true;
            cancelButton.disabled = false;
            cancelButton.hidden = false;
            panel.dataset.state = 'running';

            var run = {
                cancelled: false,
                controller: null,
                cancelWait: null,
                chunks: [],
                pages: new Set(),
                cursors: new Set(),
                page: 0,
                rows: 0,
                total: null
            };
            activeRun = run;

            try {
                var cursor = '';
                while (true) {
                    var page = await fetchPage(run, cursor);
                    assertRunning(run);
                    validatePage(page, run, cursor);
                    run.pages.add(page.page_id);
                    run.chunks.push(page.csv);
                    run.page = page.page;
                    run.rows = page.rows;
                    run.total = page.total;
                    status.textContent = progressText(run.rows, run.total);

                    if (page.done) {
                        break;
                    }
                    run.cursors.add(page.cursor);
                    cursor = page.cursor;
                }

                assertRunning(run);
                var blob = new Blob(run.chunks, { type: 'text/csv;charset=utf-8' });
                downloadUrl = URL.createObjectURL(blob);
                downloadLink.href = downloadUrl;
                downloadLink.download = String(config.filename || 'agents.csv');
                downloadLink.hidden = false;
                panel.dataset.state = 'complete';
                status.textContent = text('complete', '{rows} agents exported. Your CSV is ready.', {
                    rows: run.rows.toLocaleString()
                });
                // Keep the link available if this browser does not allow an automatic download.
                try {
                    downloadLink.click();
                } catch (downloadError) {
                    // The visible download link remains usable.
                }
            } catch (error) {
                releaseDownload();
                if (run.cancelled || error.cancelled) {
                    panel.dataset.state = 'cancelled';
                    status.textContent = text('cancelled', 'Export cancelled.');
                } else {
                    panel.dataset.state = 'error';
                    status.textContent = '';
                    errorMessage.textContent = error.message || text('error', 'The export could not finish. Please try again.');
                    errorMessage.hidden = false;
                    exportButton.textContent = text('retry', 'Retry export');
                }
            } finally {
                // Agent data remains only in the completed Blob; failures and cancellation discard every chunk.
                run.chunks.length = 0;
                run.pages.clear();
                run.cursors.clear();
                if (activeRun === run) {
                    activeRun = null;
                    exportButton.disabled = false;
                    cancelButton.hidden = true;
                }
            }
        }

        function cancelExport() {
            if (!activeRun) {
                return;
            }
            activeRun.cancelled = true;
            activeRun.chunks.length = 0;
            if (activeRun.controller) {
                activeRun.controller.abort();
            }
            if (activeRun.cancelWait) {
                activeRun.cancelWait();
            }
            cancelButton.disabled = true;
        }

        exportButton.addEventListener('click', startExport);
        cancelButton.addEventListener('click', function (event) {
            event.preventDefault();
            cancelExport();
        });
        window.addEventListener('pagehide', function () {
            cancelExport();
            releaseDownload();
        });
    });
}());
