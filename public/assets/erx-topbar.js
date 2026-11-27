/**
 * The pharmacy messages button in OpenEMR's top bar.
 *
 * Rendered by Bootstrap::renderPharmacyMessagesButton() inside main.php's
 * navbar, next to the user menu, with the count of pharmacy requests waiting
 * on the signed-in prescriber as its badge. Like core's message envelope it
 * is only shown while there is something to answer. This script keeps the
 * count current, asking api.php every refreshSeconds, and opens the module's
 * inbox in the module tab when clicked, the way the menu entry does.
 *
 * The count is per user: api.php scopes it to the requests addressed to the
 * signed-in prescriber at the facility they are prescribing at. An account
 * that is not registered as a prescriber gets a refusal, on which the button
 * simply stays hidden.
 *
 * license  https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var cfg = window.logicoyErxTopBar || {};
    var wrap = document.getElementById('logicoy-erx-topbar');
    var button = document.getElementById('logicoy-erx-topbar-btn');
    var badge = document.getElementById('logicoy-erx-topbar-count');
    if (!wrap || !button || !badge || !cfg.apiUrl) {
        return;
    }

    function show(count) {
        count = parseInt(count, 10) || 0;
        badge.textContent = String(count);
        wrap.hidden = count === 0;
    }

    function refresh() {
        var body = new URLSearchParams();
        body.set('action', 'pharmacy-request-count');
        body.set('csrf_token', cfg.csrfToken || '');
        body.set('pid', '');

        // This window's own session, not another OpenEMR window's (see
        // restoreSession() in erx-api.js).
        if (typeof window.restoreSession === 'function') {
            window.restoreSession();
        }

        return fetch(cfg.apiUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (res) {
                return res.ok ? res.json() : null;
            })
            .then(function (data) {
                if (data && typeof data.count !== 'undefined') {
                    show(data.count);
                }
            })
            .catch(function () {
                // Left as it was; the next refresh tries again.
            });
    }

    button.addEventListener('click', function (e) {
        e.preventDefault();
        // The menu opens every module screen in the "mod" tab; the button
        // lands in the same one so the inbox is not opened twice.
        if (typeof window.navigateTab === 'function') {
            window.navigateTab(cfg.inboxUrl, 'mod', function () {
                if (typeof window.activateTabByName === 'function') {
                    window.activateTabByName('mod', true);
                }
            });
        } else {
            window.location.href = cfg.inboxUrl;
        }
    });

    show(cfg.count);

    var seconds = parseInt(cfg.refreshSeconds, 10) || 60;
    window.setInterval(refresh, Math.max(15, seconds) * 1000);
})();
