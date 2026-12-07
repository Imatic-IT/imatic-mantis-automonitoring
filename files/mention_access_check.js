/**
 * Warn the author of a note, while typing, when an @mentioned user cannot see
 * the issue (or the private note) and therefore will neither be notified nor
 * added as a monitor. Also points out @mentions that match no user (typos) and
 * the users with a limited view whom the mention will make monitors.
 *
 * The mention the caret is in is not judged: "@zac" is neither a typo nor a
 * user without access until it is finished by a separator, by a pick from the
 * completion or by moving the caret away.
 *
 * Works with the plain textarea and with the ToastUI editor of
 * ImaticFormatting, which mirrors its content into #bugnote_text and fires
 * 'input' on it.
 */
(function () {
    'use strict';

    var DEBOUNCE_MS = 500;

    function init() {
        var settingsEl = document.getElementById('imaticAutoMonitoringMentions');
        var textarea = document.getElementById('bugnote_text');
        var row = document.getElementById('imatic-mention-access-row');
        var box = document.getElementById('imatic-mention-access-warning');

        if (!settingsEl || !textarea || !row || !box) {
            return;
        }

        var settings;
        try {
            settings = JSON.parse(settingsEl.getAttribute('data-settings'));
        } catch (e) {
            return;
        }

        // the id on the view and change status pages, then the one on the update page
        var privateCheckbox = document.getElementById('bugnote_add_view_status')
            || document.getElementById('private');
        var timer = null;
        var lastRequest = 0;
        var lastChecked = null;
        var lastPending = null;

        function isPrivate() {
            return !!(privateCheckbox && privateCheckbox.checked);
        }

        /**
         * The mention the caret is in, without the tag: "zac" for "@zac|", ''
         * right after the tag, null when the caret is in no mention (or not in
         * the note at all).
         */
        function pendingMention() {
            var before = null;

            if (document.activeElement === textarea) {
                if (textarea.selectionStart === textarea.selectionEnd) {
                    before = (textarea.value || '').slice(0, textarea.selectionStart);
                }
            } else {
                // the editor of ImaticFormatting sits next to the hidden textarea
                var selection = window.getSelection ? window.getSelection() : null;
                var node = selection && selection.isCollapsed ? selection.anchorNode : null;
                var element = node && node.nodeType === 3 ? node.parentElement : null;
                var surface = element && element.closest ? element.closest('.ProseMirror') : null;

                // the selection stays in the editor after the focus has left it
                if (surface && surface === document.activeElement
                    && textarea.parentNode && textarea.parentNode.contains(surface)) {
                    before = node.textContent.slice(0, selection.anchorOffset);
                }
            }

            if (before === null) {
                return null;
            }

            var match = /(?:^|[^\w@.])@([\w\-.@]*)$/.exec(before);
            return match ? match[1] : null;
        }

        function render(result, wasPrivate) {
            var parts = [];
            var warning = false;

            if (result.no_access && result.no_access.length) {
                var template = wasPrivate ? settings.lang.no_access_private : settings.lang.no_access;
                parts.push(template.replace('%s', '@' + result.no_access.join(', @')));
                warning = true;
            }
            if (result.unknown && result.unknown.length) {
                parts.push(settings.lang.unknown.replace('%s', '@' + result.unknown.join(', @')));
                warning = true;
            }
            if (result.will_monitor && result.will_monitor.length) {
                parts.push(settings.lang.will_monitor.replace('%s', '@' + result.will_monitor.join(', @')));
            }

            if (!parts.length) {
                row.hidden = true;
                box.textContent = '';
                return;
            }

            // news about who gets access is not a warning
            box.className = 'alert no-margin ' + (warning ? 'alert-warning' : 'alert-info');
            box.textContent = '';
            parts.forEach(function (text) {
                var p = document.createElement('div');
                p.textContent = text;
                box.appendChild(p);
            });
            row.hidden = false;
        }

        function check() {
            var text = textarea.value || '';

            if (text.indexOf('@') === -1) {
                // also drops the answer of a request that is still on its way
                lastRequest++;
                lastChecked = null;
                render({}, false);
                return;
            }

            var wasPrivate = isPrivate();
            var pending = pendingMention() || '';

            // the caret moved without changing what there is to check
            var checked = JSON.stringify([text, wasPrivate, pending]);
            if (checked === lastChecked) {
                return;
            }
            lastChecked = checked;

            var requestId = ++lastRequest;

            fetch(settings.check_url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ bug_id: settings.bug_id, text: text, private: wasPrivate, pending: pending })
            })
                .then(function (response) { return response.ok ? response.json() : {}; })
                .then(function (result) {
                    // Ignore responses that arrive out of order.
                    if (requestId === lastRequest) {
                        render(result, wasPrivate);
                    }
                })
                .catch(function () {
                    // the warning is best effort; let the next change try again
                    lastChecked = null;
                });
        }

        function schedule() {
            window.clearTimeout(timer);
            timer = window.setTimeout(check, DEBOUNCE_MS);
        }

        // The note forms have tables of different widths (2 columns, 6 on the
        // update page); span the widest row.
        var table = row.closest ? row.closest('table') : null;
        if (table && row.cells.length) {
            var columns = 0;
            Array.prototype.forEach.call(table.rows, function (tableRow) {
                var width = 0;
                Array.prototype.forEach.call(tableRow.cells, function (cell) { width += cell.colSpan; });
                columns = Math.max(columns, width);
            });
            if (columns > 0) {
                row.cells[0].colSpan = columns;
            }
        }

        textarea.addEventListener('input', schedule);
        textarea.addEventListener('change', schedule);

        // A mention is finished also by leaving it: the caret moves elsewhere
        // or out of the note.
        function caretMoved() {
            var pending = pendingMention();
            if (pending !== lastPending) {
                lastPending = pending;
                schedule();
            }
        }
        document.addEventListener('selectionchange', caretMoved);
        ['keyup', 'click', 'blur'].forEach(function (type) {
            textarea.addEventListener(type, caretMoved);
        });
        document.addEventListener('focusout', function () {
            // after the focus has landed
            window.setTimeout(caretMoved, 0);
        });
        if (privateCheckbox) {
            privateCheckbox.addEventListener('change', schedule);
        }

        // Text restored by the browser or by ImaticPersistentBugnoteText.
        if ((textarea.value || '').indexOf('@') !== -1) {
            schedule();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
