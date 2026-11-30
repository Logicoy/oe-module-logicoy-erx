/*
 * Prescribing screen behaviour.
 *
 * Every call goes through api.php, which enforces the ACL and CSRF token.
 *
 * license  https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var cfg = window.erxConfig || {};
    var controlledRule = cfg.controlled || { allowed: false, mayDraft: false, message: '', idmeUrl: 'idme.php' };
    var $ = function (id) { return document.getElementById(id); };
    var chosenDrug = null;

    var api = window.erxApi;
    var esc = api.esc;
    var call = api.call;

    function alertBox(message, kind, link) {
        var el = $('erx-alert');
        el.className = 'alert alert-' + (kind || 'info');
        el.textContent = message;
        if (link) {
            el.appendChild(document.createTextNode(' '));
            var a = document.createElement('a');
            a.href = link.href;
            a.textContent = link.text;
            el.appendChild(a);
        }
        el.hidden = false;
        if (kind === 'success') {
            setTimeout(function () { el.hidden = true; }, 4000);
        }
    }

    // The result of an action, where the prescriber is looking. The banner at
    // the top is out of sight when the button pressed is further down the
    // page, so results appear in the corner instead. Successes fade; anything
    // that needs reading stays until it is closed.
    function toast(message, kind, link) {
        var box = $('erx-toasts');
        var el = document.createElement('div');
        el.className = 'alert alert-' + (kind || 'info') + ' erx-toast';
        el.setAttribute('role', kind === 'danger' ? 'alert' : 'status');

        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'close';
        close.setAttribute('aria-label', 'Close');
        close.innerHTML = '&times;';
        close.addEventListener('click', function () { el.remove(); });
        el.appendChild(close);

        el.appendChild(document.createTextNode(message));
        if (link) {
            el.appendChild(document.createTextNode(' '));
            var a = document.createElement('a');
            a.href = link.href;
            a.textContent = link.text;
            el.appendChild(a);
        }

        box.appendChild(el);
        while (box.children.length > 3) { box.removeChild(box.firstChild); }
        if (kind === 'success' || kind === 'info') {
            setTimeout(function () { el.remove(); }, kind === 'success' ? 5000 : 10000);
        }
    }

    /* ── controlled substances ───────────────────────────── */

    // The warning badge and the red panel stay whatever the standing; what
    // changes is whether the draft can be saved and what the prescriber is
    // told. api.php makes the real decision when the draft is sent.
    function controlledNotice() {
        if (controlledRule.allowed) {
            return {
                kind: 'info',
                text: 'Controlled substance. ID.me two-factor authentication is active'
                    + (controlledRule.mfaExpiresAt ? ' until ' + localTime(controlledRule.mfaExpiresAt) : '') + '.'
            };
        }
        if (controlledRule.mayDraft) {
            // MFA is asked for when the draft is sent, not now.
            return {
                kind: 'info',
                text: 'Controlled substance. You will be asked for your ID.me code when you send it.'
            };
        }
        if (controlledRule.reason === 'not_epcs') {
            // ID.me cannot fix this one: the prescriber's eRx type is set on
            // their user record, and LogiCoy knows them as NON_EPCS.
            return {
                kind: 'danger',
                text: 'Controlled substance. ' + controlledRule.message
                    + ' An administrator sets the eRx prescribing type to EPCS under Administration, Users,'
                    + ' and the prescriber is then registered with LogiCoy as EPCS.'
            };
        }
        return {
            kind: 'danger',
            text: 'Controlled substance. ' + (controlledRule.message || 'It cannot be prescribed here.'),
            link: { href: controlledRule.idmeUrl, text: 'Open ID.me Verification' }
        };
    }

    function localTime(iso) {
        var d = new Date(iso);
        return isNaN(d.getTime()) ? iso : d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    // Counts the MFA banner down so a prescriber mid-visit can see the
    // session is about to lapse, rather than learning it from a refused send.
    function startMfaCountdown() {
        var banner = $('erx-mfa-banner');
        if (!banner || !banner.dataset.expires) { return; }
        var expires = new Date(banner.dataset.expires).getTime();
        var out = banner.querySelector('.erx-mfa-left');
        var tick = function () {
            var left = Math.max(0, Math.round((expires - Date.now()) / 1000));
            var h = Math.floor(left / 3600), m = Math.floor((left % 3600) / 60);
            out.textContent = left <= 0 ? '0 minutes' : (h ? h + ' h ' : '') + m + ' min';
            if (left <= 0) {
                controlledRule.allowed = false;
                controlledRule.reason = 'mfa_expired';
                controlledRule.message = 'Your ID.me two-factor session has expired. Complete it again before sending.';
                banner.className = 'alert alert-warning py-2';
                banner.textContent = 'Your ID.me two-factor session has expired. ';
                var a = document.createElement('a');
                a.href = controlledRule.idmeUrl;
                a.textContent = 'Complete it again';
                banner.appendChild(a);
                clearInterval(timer);
                updateSaveState();
            }
        };
        tick();
        var timer = setInterval(tick, 30000);
    }

    /* ── drug search ─────────────────────────────────────── */

    var searchTimer = null;

    function onDrugInput() {
        var term = $('drug-search').value.trim();
        clearTimeout(searchTimer);

        renderFavoriteDrugs();
        if (term.length < 3) {
            $('drug-results').hidden = true;
            return;
        }

        // Debounced: every keystroke would otherwise be a backend call.
        searchTimer = setTimeout(function () {
            var box = $('drug-results');
            box.hidden = false;
            box.innerHTML = '<div class="erx-spinner">Searching...</div>';

            call('drug-search', { term: term }).then(function (data) {
                renderDrugs(data.drugs || []);
            }).catch(function (e) {
                box.innerHTML = '<div class="erx-spinner">' + esc(e.message) + '</div>';
            });
        }, 350);
    }

    function renderDrugs(drugs) {
        var box = $('drug-results');
        if (!drugs.length) {
            box.innerHTML = '<div class="erx-spinner">No matches.</div>';
            return;
        }

        box.innerHTML = drugs.map(function (d, i) {
            var meta = [d.strength, d.form, d.manufacturer, 'NDC ' + d.ndcNumber]
                .filter(Boolean).join(' · ');
            // Filled when this drug is already among the favorites.
            var isFavorite = favoriteDrugWithNdc(d.ndcNumber);
            return '<div class="erx-result" tabindex="0" data-i="' + i + '">'
                + (cfg.canSearch
                    ? starButton(isFavorite, isFavorite ? 'In your favorites' : 'Save as favorite')
                    : '')
                + '<div class="name">' + esc(d.displayName || d.drugName)
                + (d.isControlled ? ' <span class="badge badge-danger">C-' + esc(d.scheduleClass) + '</span>' : '')
                + '</div><div class="meta">' + esc(meta) + '</div></div>';
        }).join('');

        bindRows(
            box,
            function (i) { chooseDrug(drugs[i]); },
            // A favorite keeps the directions and quantity as well, so the
            // star chooses the drug and asks for those; it cannot save from
            // the result alone.
            function (i, star) {
                if (star.classList.contains('is-fav')) {
                    toast('This drug is already in your favorites. They are listed here when the search box is empty.',
                        'info');
                    return;
                }
                chooseDrug(drugs[i]);
                requestFavoriteDrug();
            }
        );
    }

    function chooseDrug(drug) {
        chosenDrug = drug;
        $('ndcNumber').value = drug.ndcNumber;
        $('drugName').value = drug.drugName;
        $('isControlled').value = drug.isControlled ? 'true' : 'false';

        $('drug-results').hidden = true;
        $('drug-search').value = '';

        var chosen = $('drug-chosen');
        chosen.hidden = false;
        chosen.className = 'erx-chosen' + (drug.isControlled ? ' erx-controlled' : '');
        chosen.innerHTML = '<button type="button" class="btn btn-sm btn-link clear">Change</button>'
            + '<div><strong>' + esc(drug.displayName || drug.drugName) + '</strong></div>'
            + '<div class="meta small">NDC ' + esc(drug.ndcNumber) + '</div>'
            + (drug.isControlled
                ? '<div class="small mt-1"><strong>Schedule ' + esc(drug.scheduleClass) + '.</strong> '
                  + esc(drug.controlledWarning || 'Controlled substance: EPCS, ID.me verification and two-factor authentication are required to send it.')
                  + '</div>'
                : '')
            + (cfg.canSearch
                ? '<div class="erx-fav-line"><button type="button" class="btn btn-link btn-sm p-0 fav">'
                  + '&#9734; Save as favorite</button></div>'
                : '');

        chosen.querySelector('.clear').addEventListener('click', clearDrug);
        if (chosen.querySelector('.fav')) {
            chosen.querySelector('.fav').addEventListener('click', requestFavoriteDrug);
        }
        renderFavoriteDrugs();
        updateSaveState();
    }

    function clearDrug() {
        chosenDrug = null;
        $('ndcNumber').value = '';
        $('drugName').value = '';
        $('isControlled').value = 'false';
        $('drug-chosen').hidden = true;
        renderFavoriteDrugs();
        updateSaveState();
    }

    /* ── result rows ─────────────────────────────────────── */

    // Rows of a list of results or favorites. A click, Enter or Space on a
    // row picks it; the star inside a row is a button of its own.
    function bindRows(box, onPick, onStar) {
        Array.prototype.forEach.call(box.querySelectorAll('.erx-result'), function (el) {
            var i = parseInt(el.dataset.i, 10);
            el.addEventListener('click', function (e) {
                var star = e.target.closest('.erx-fav-star');
                if (star) {
                    onStar(i, star);
                    return;
                }
                onPick(i);
            });
            el.addEventListener('keydown', function (e) {
                if (e.target === el && (e.key === 'Enter' || e.key === ' ')) {
                    e.preventDefault();
                    onPick(i);
                }
            });
        });
    }

    function starButton(isFavorite, labelOverride) {
        var label = labelOverride || (isFavorite ? 'Remove from favorites' : 'Add to favorites');
        return '<button type="button" class="erx-fav-star' + (isFavorite ? ' is-fav' : '') + '" title="' + label
            + '" aria-label="' + label + '" aria-pressed="' + (isFavorite ? 'true' : 'false') + '">'
            + (isFavorite ? '&#9733;' : '&#9734;') + '</button>';
    }

    /* ── favorite medications ────────────────────────────── */

    // The prescriber's own list, kept by LogiCoy against their registration.
    // It is offered while no drug is chosen and nothing is being searched
    // for; picking one fills the drug and the directions saved with it.
    var favDrugs = [];
    var favDrugsNote = '';
    var favPickSeq = 0;

    function loadFavoriteDrugs() {
        if (!cfg.canSearch) { return; }
        call('favorite-drugs').then(function (data) {
            favDrugs = data.favorites || [];
            var compounds = parseInt(data.compoundsNotShown, 10) || 0;
            var wrap = $('drug-favs');
            favDrugsNote = compounds > 0
                ? wrap.dataset.compound + ': ' + compounds + '. ' + wrap.dataset.compoundWhy
                : '';
        }).catch(function (e) {
            favDrugs = [];
            favDrugsNote = 'Your favorite medications could not be loaded: ' + e.message;
        }).then(renderFavoriteDrugs);
    }

    function renderFavoriteDrugs() {
        var box = $('drug-favs-list');
        var note = $('drug-favs-note');
        var searching = $('drug-search').value.trim() !== '';
        $('drug-favs').hidden = !!chosenDrug || searching || (!favDrugs.length && !favDrugsNote);
        note.hidden = !favDrugsNote;
        note.textContent = favDrugsNote;
        box.hidden = !favDrugs.length;

        box.innerHTML = favDrugs.map(function (f, i) {
            var meta = [
                f.sig,
                f.quantity ? 'Qty ' + f.quantity : '',
                f.daysSupply ? f.daysSupply + ' days' : '',
                f.refills !== '' ? f.refills + ' refills' : ''
            ].filter(Boolean).join(' · ');
            // Without an id the backend has nothing to remove it by.
            return '<div class="erx-result" tabindex="0" data-i="' + i + '">'
                + (f.favoriteId ? starButton(true) : '')
                + '<div class="name">' + esc(f.displayName || f.drugName)
                + (f.isControlled ? ' <span class="badge badge-danger">C-' + esc(f.scheduleClass) + '</span>' : '')
                + (f.isActive === false ? ' <span class="badge badge-secondary">Inactive</span>' : '')
                + '</div><div class="meta">' + esc(meta) + '</div></div>';
        }).join('');

        bindRows(
            box,
            function (i) { useFavoriteDrug(favDrugs[i]); },
            function (i, star) { removeFavoriteDrug(favDrugs[i], star); }
        );
    }

    // Fill the form from a favorite. The drug is looked up again by its NDC,
    // so its schedule and warning are the directory's of today and not
    // whatever was true when the favorite was saved; when the lookup has
    // nothing for it the favorite's own details are used, and api.php and
    // the backend decide on save and on send as they do for any draft.
    function useFavoriteDrug(f) {
        var seq = ++favPickSeq;
        var saved = {
            ndcNumber: f.ndcNumber,
            drugName: f.drugName,
            displayName: f.displayName,
            isControlled: f.isControlled === true,
            scheduleClass: f.scheduleClass,
            controlledWarning: f.controlledWarning
        };
        var use = function (drug) {
            // Something else was chosen while the lookup was out.
            if (seq !== favPickSeq || chosenDrug) { return; }
            $('sig').value = f.sig || '';
            $('quantity').value = f.quantity || '';
            $('daysSupply').value = f.daysSupply || '';
            $('refills').value = f.refills || '0';
            chooseDrug(drug);
        };

        var digits = String(f.ndcNumber || '').replace(/\D/g, '');
        if (digits.length < 9) {
            use(saved);
            return;
        }
        $('drug-favs-list').innerHTML = '<div class="erx-spinner">Loading...</div>';
        call('drug-search', { term: digits }).then(function (data) {
            var match = (data.drugs || []).filter(function (d) {
                return String(d.ndcNumber || '').replace(/\D/g, '') === digits;
            })[0];
            use(match || saved);
        }).catch(function () {
            use(saved);
        });
    }

    function removeFavoriteDrug(f, star) {
        window.erxConfirm({
            title: 'Remove favorite',
            message: 'Remove ' + (f.displayName || f.drugName || 'this medication') + ' from your favorite medications?',
            confirmText: 'Remove',
            danger: true
        }).then(function (ok) {
            if (!ok) { return; }
            star.disabled = true;
            call('favorite-drug-remove', { favoriteId: f.favoriteId }).then(function () {
                toast('Removed from your favorite medications.', 'success');
                loadFavoriteDrugs();
            }).catch(function (e) {
                star.disabled = false;
                toast(e.message, 'danger');
            });
        });
    }

    function favoriteDrugWithNdc(ndcNumber) {
        var digits = String(ndcNumber || '').replace(/\D/g, '');
        return digits !== '' && favDrugs.some(function (f) {
            return String(f.ndcNumber || '').replace(/\D/g, '') === digits;
        });
    }

    // Every "Save as favorite" on the screen comes here: the star on a search
    // result, the link under the chosen drug and the button under the
    // directions. A favorite is the drug with its directions and quantity
    // (LogiCoy requires all three), so when one is missing the prescriber is
    // told which and taken to it, and nothing is saved yet.
    function requestFavoriteDrug() {
        if (!cfg.canSearch) { return; }
        if (!$('ndcNumber').value || !$('drugName').value) {
            toast('Choose a drug first. A favorite keeps the drug with its directions and quantity.', 'info');
            $('drug-search').focus();
            return;
        }
        var needed = $('sig').value.trim() === '' ? $('sig')
            : ($('quantity').value.trim() === '' ? $('quantity') : null);
        if (needed) {
            toast('A favorite keeps the directions and quantity too. Enter them, then press Save as favorite.', 'info');
            needed.focus();
            needed.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }
        saveFavoriteDrug();
    }

    function saveFavoriteDrug() {
        var btn = $('btn-fav-drug');
        btn.disabled = true;
        call('favorite-drug-add', {
            ndcNumber: $('ndcNumber').value,
            drugName: $('drugName').value,
            sig: $('sig').value.trim(),
            quantity: $('quantity').value.trim(),
            daysSupply: $('daysSupply').value.trim(),
            refills: $('refills').value.trim()
        }).then(function () {
            toast(btn.dataset.saved, 'success');
            loadFavoriteDrugs();
        }).catch(function (e) {
            toast(e.message, 'danger');
        }).then(function () {
            btn.disabled = false;
        });
    }

    /* ── pharmacy search ─────────────────────────────────── */

    // The two places a pharmacy is searched for: the form's pharmacy step
    // and the send-time picker. Same fields, different ids.
    function pharmacyFields(prefix) {
        return {
            prefix: prefix,
            name: $(prefix + '-name'),
            city: $(prefix + '-city'),
            state: $(prefix + '-state'),
            zip: $(prefix + '-zip'),
            box: $(prefix + '-results'),
            note: $(prefix + '-chart'),
            favs: $(prefix + '-favs'),
            favsList: $(prefix + '-favs-list')
        };
    }

    var FORM_PHARMACY = 'ph';
    var PICKER_PHARMACY = 'erx-ph-modal';

    function searchPharmacies() {
        searchPharmaciesInto(pharmacyFields(FORM_PHARMACY), choosePharmacy);
    }

    // Shared by the form's pharmacy step and the send-time picker. Resolves
    // with the number of pharmacies found, or -1 when the search failed.
    function searchPharmaciesInto(f, onPick) {
        var box = f.box;
        box.hidden = false;
        box.innerHTML = '<div class="erx-spinner">Searching...</div>';
        shownPharmacies[f.prefix] = null;

        return call('pharmacy-search', {
            name: f.name.value.trim(),
            city: f.city.value.trim(),
            state: f.state.value.trim().toUpperCase(),
            zip: f.zip.value.trim()
        })
            .then(function (data) {
                var list = data.pharmacies || [];
                if (!list.length) {
                    box.innerHTML = '<div class="erx-spinner">No pharmacies found.</div>';
                    return 0;
                }
                shownPharmacies[f.prefix] = { list: list, onPick: onPick };
                renderPharmacyRows(box, list, onPick);
                return list.length;
            })
            .catch(function (e) {
                box.innerHTML = '<div class="erx-spinner">' + esc(e.message) + '</div>';
                return -1;
            });
    }

    // Pharmacies as rows, for search results and for the favorites list.
    // Each carries a star: filled when the pharmacy is a favorite.
    function renderPharmacyRows(box, list, onPick) {
        box.innerHTML = list.map(function (p, i) {
            var meta = [p.address, p.city, p.state, p.postalCode].filter(Boolean).join(', ');
            return '<div class="erx-result" tabindex="0" data-i="' + i + '">'
                + (cfg.canSearch ? starButton(!!favoritePharmacy(p.organizationId)) : '')
                + '<div class="name">' + esc(p.name)
                + (p.isMailOrder ? ' <span class="badge badge-info">Mail order</span>' : '')
                + '</div><div class="meta">' + esc(meta) + '</div></div>';
        }).join('');

        bindRows(
            box,
            function (i) { onPick(list[i]); },
            function (i, star) { toggleFavoritePharmacy(list[i], star); }
        );
    }

    /* ── favorite pharmacies ─────────────────────────────── */

    // The prescriber's own list, kept by LogiCoy. Its entries are directory
    // pharmacies, so one is picked exactly as a search result is.
    var favPharmacies = [];
    // What each search is showing, so its stars follow the favorites.
    var shownPharmacies = {};
    // The pharmacy shown as chosen on the form.
    var formPharmacy = null;

    function favoritePharmacy(organizationId) {
        return favPharmacies.filter(function (p) {
            return String(p.organizationId) === String(organizationId);
        })[0] || null;
    }

    function loadFavoritePharmacies() {
        if (!cfg.canSearch) { return Promise.resolve(); }
        return call('favorite-pharmacies').then(function (data) {
            favPharmacies = data.favorites || [];
        }).catch(function () {
            // The screen works without them: the search is still there.
            favPharmacies = [];
        }).then(renderFavoritePharmacies);
    }

    function renderFavoritePharmacies() {
        [[FORM_PHARMACY, choosePharmacy], [PICKER_PHARMACY, setPickerPharmacy]].forEach(function (place) {
            var f = pharmacyFields(place[0]);
            f.favs.hidden = !favPharmacies.length;
            renderPharmacyRows(f.favsList, favPharmacies, place[1]);

            var shown = shownPharmacies[place[0]];
            if (shown) { renderPharmacyRows(f.box, shown.list, shown.onPick); }
        });
        renderChosenFavorite();
    }

    function toggleFavoritePharmacy(p, button) {
        var favorite = favoritePharmacy(p.organizationId);
        var run = function () {
            button.disabled = true;
            var request = favorite
                ? call('favorite-pharmacy-remove', { favoriteId: favorite.favoriteId })
                : call('favorite-pharmacy-add', { pharmacyOrgId: p.organizationId });
            request.then(function () {
                toast(favorite ? 'Removed from your favorite pharmacies.' : 'Added to your favorite pharmacies.',
                    'success');
                return loadFavoritePharmacies();
            }).catch(function (e) {
                button.disabled = false;
                toast(e.message, 'danger');
            });
        };

        if (!favorite) {
            run();
            return;
        }
        if (!favorite.favoriteId) {
            toast('This favorite cannot be removed from this screen.', 'danger');
            return;
        }
        window.erxConfirm({
            title: 'Remove favorite',
            message: 'Remove ' + (p.name || 'this pharmacy') + ' from your favorite pharmacies?',
            confirmText: 'Remove',
            danger: true
        }).then(function (ok) {
            if (ok) { run(); }
        });
    }

    // Under the pharmacy chosen on the form: keep it as a favorite, or drop it.
    function renderChosenFavorite() {
        var line = $('ph-chosen-fav');
        if (!line || !formPharmacy || !cfg.canSearch) { return; }
        var isFavorite = !!favoritePharmacy(formPharmacy.organizationId);
        line.innerHTML = '<button type="button" class="btn btn-link btn-sm p-0">'
            + (isFavorite ? '&#9733; In your favorites. Remove' : '&#9734; Add to favorites') + '</button>';
        line.querySelector('button').addEventListener('click', function () {
            toggleFavoritePharmacy(formPharmacy, this);
        });
    }

    /* ── the pharmacy on the patient's chart ─────────────── */

    // OpenEMR's pharmacy list and the LogiCoy directory are separate lists,
    // so the pharmacy recorded on the chart is not selected here: it is
    // searched for, and the prescriber picks the matching directory entry.
    var chartPharmacy = cfg.chartPharmacy || null;

    function chartPharmacyNote(f, text) {
        if (!f.note) { return; }
        f.note.hidden = !text;
        f.note.textContent = text || '';
    }

    // Fill a search with the chart's pharmacy and run it. A name the
    // directory spells differently finds nothing, so that search is run
    // once more on the place alone and the note says so.
    function offerChartPharmacy(prefix, onPick) {
        var f = pharmacyFields(prefix);
        if (!chartPharmacy || !f.note) {
            return;
        }
        f.name.value = chartPharmacy.name || '';
        f.city.value = chartPharmacy.city || '';
        f.state.value = chartPharmacy.state || '';
        f.zip.value = chartPharmacy.zip || '';

        var found = f.note.dataset.found + ': ' + (chartPharmacy.label || chartPharmacy.name || '') + '. ';
        chartPharmacyNote(f, found + f.note.dataset.pick);
        if (!cfg.canSearch) {
            return;
        }

        var hasPlace = !!(f.zip.value || f.city.value);
        searchPharmaciesInto(f, onPick).then(function (count) {
            // Only while the fields are still as they were filled: the
            // prescriber may have started a search of their own meanwhile.
            if (count !== 0 || !hasPlace || !f.name.value || f.name.value !== (chartPharmacy.name || '')) {
                return;
            }
            f.name.value = '';
            chartPharmacyNote(f, found + f.note.dataset.nearby);
            searchPharmaciesInto(f, onPick);
        });
    }

    /* ── the chart open in OpenEMR ───────────────────────── */

    // This screen has its own tab, so it can stay open while the chart is
    // switched to another patient. OpenEMR's main window knows which chart is
    // open (app_view_model, main/tabs); when that is no longer this screen's
    // patient a warning is shown. Outside OpenEMR's tabs nothing is known and
    // nothing is shown.
    function openChartPid() {
        try {
            var data = top.app_view_model && top.app_view_model.application_data;
            var patient = data && typeof data.patient === 'function' ? data.patient() : null;
            var pid = patient && typeof patient.pid === 'function' ? patient.pid() : null;
            return pid === null || pid === undefined ? '' : String(pid);
        } catch (e) {
            return '';
        }
    }

    function checkOpenChart() {
        var warning = $('erx-chart-mismatch');
        if (!warning) { return; }
        var open = openChartPid();
        warning.hidden = open === '' || open === String(cfg.pid);
    }

    // The last pharmacy chosen, so it comes back for the next new
    // prescription after a draft has been edited.
    var lastPharmacy = null;

    function choosePharmacy(p) {
        if (!p.organizationId) {
            toast('This pharmacy has no directory ID and cannot receive prescriptions.', 'danger');
            return;
        }
        lastPharmacy = p;
        formPharmacy = p;
        $('pharmacyOrgId').value = p.organizationId;
        $('pharmacyName').value = p.name || '';
        $('ph-results').hidden = true;
        $('ph-search').hidden = true;
        $('ph-keep').hidden = true;

        var chosen = $('ph-chosen');
        chosen.hidden = false;
        chosen.innerHTML = '<button type="button" class="btn btn-sm btn-link clear">Change</button>'
            + '<div><strong>' + esc(p.name) + '</strong>'
            + (p.isMailOrder ? ' <span class="badge badge-info">Mail order</span>' : '') + '</div>'
            + '<div class="meta small">'
            + esc([p.address, p.city, p.state, p.postalCode].filter(Boolean).join(', ')) + '</div>'
            + '<div class="meta small">Stays selected for the next prescription for this patient.</div>'
            + '<div class="erx-fav-line" id="ph-chosen-fav"></div>';
        chosen.querySelector('.clear').addEventListener('click', clearPharmacy);
        renderChosenFavorite();
        markInvalid('pharmacy', false);
        updateSaveState();
    }

    function clearPharmacy() {
        formPharmacy = null;
        $('pharmacyOrgId').value = '';
        $('pharmacyName').value = '';
        $('ph-chosen').hidden = true;
        $('ph-search').hidden = false;
        // While editing, an empty pick means "keep the draft's own pharmacy",
        // or for a held draft, "still none".
        showKeepNote(isEditing());
        $('ph-name').focus();
        updateSaveState();
    }

    function onPharmacyKey(e) {
        // Enter searches rather than submitting the prescription form.
        if (e.key === 'Enter') {
            e.preventDefault();
            searchPharmacies();
        }
    }

    /* ── what is still missing ───────────────────────────── */

    function isEditing() {
        return $('medicationUuid').value !== '';
    }

    // The same rules DraftMapper applies on the server, checked here first
    // so the prescriber sees what is missing next to the field rather than in
    // a list after a round trip. The server still decides.
    function missingFields() {
        var missing = [];
        if (!$('ndcNumber').value || !$('drugName').value) { missing.push(['drug', 'drug', null]); }
        if (!$('sig').value.trim()) { missing.push(['sig', 'directions', $('sig')]); }
        if ($('quantity').value.trim() === '') { missing.push(['quantity', 'quantity', $('quantity')]); }
        if (!(parseInt($('daysSupply').value, 10) > 0)) { missing.push(['daysSupply', 'days supply', $('daysSupply')]); }
        if (parseInt($('refills').value || '0', 10) < 0) { missing.push(['refills', 'refills', $('refills')]); }
        return missing;
    }

    function markInvalid(key, on) {
        var input = { sig: 'sig', quantity: 'quantity', daysSupply: 'daysSupply', refills: 'refills' }[key];
        if (input) {
            $(input).classList.toggle('is-invalid', on);
            return;
        }
        var feedback = document.querySelector('.invalid-feedback[data-for="' + key + '"]');
        if (feedback) { feedback.classList.toggle('d-block', on); }
        var section = key === 'drug' ? $('step-drug') : $('step-pharmacy');
        section.classList.toggle('erx-step-invalid', on);
    }

    function updateMissing() {
        var out = $('rx-missing');
        if (!cfg.canPrescribe) {
            out.textContent = out.dataset.blocked;
            return;
        }
        var missing = missingFields();
        // Clear marks as fields are filled in; new marks appear only on Save.
        ['drug', 'sig', 'quantity', 'daysSupply', 'refills', 'pharmacy'].forEach(function (key) {
            if (!missing.some(function (m) { return m[0] === key; })) { markInvalid(key, false); }
        });
        // No pharmacy picked on a new draft, or on one that never had one: it
        // is saved all the same, and asked for at send.
        var withoutPharmacy = !$('pharmacyOrgId').value && (!isEditing() || editingHeld);
        out.textContent = missing.length
            ? out.dataset.prefix + ': ' + missing.map(function (m) { return m[1]; }).join(', ')
            : (withoutPharmacy ? out.dataset.readyHeld : out.dataset.ready);
        out.classList.toggle('text-success', missing.length === 0);
        out.classList.toggle('text-muted', missing.length > 0);
    }

    /* ── drafts ──────────────────────────────────────────── */

    function setStatus(ok) {
        var badge = $('erx-status');
        badge.textContent = ok ? badge.dataset.ok : badge.dataset.fail;
        badge.className = ok ? 'badge badge-success' : 'badge badge-light border text-muted';
    }

    function loadDrafts() {
        var box = $('drafts');
        if (!cfg.hasCredential) {
            setStatus(false);
            box.innerHTML = '<p class="text-muted mb-0">No credential loaded.</p>';
            return;
        }
        box.innerHTML = '<div class="erx-spinner">Loading...</div>';

        call('draft-list').then(function (data) {
            setStatus(true);
            renderDrafts(data.drafts || []);
        }).catch(function (e) {
            setStatus(false);
            box.innerHTML = '<p class="text-muted mb-0">' + esc(e.message) + '</p>';
        });
    }

    function renderDrafts(drafts) {
        var box = $('drafts');
        // The backend keeps listing a removed draft, as DELETED. It cannot be
        // sent or edited, so it does not belong in a list of drafts to send.
        drafts = drafts.filter(function (d) { return String(d.status).toUpperCase() !== 'DELETED'; });
        if (!drafts.length) {
            box.innerHTML = '<p class="text-muted mb-0">No drafts yet. Saved prescriptions wait here until you send them.</p>';
            currentDrafts = [];
            return;
        }

        var editingUuid = $('medicationUuid').value;
        var page = api.paged(drafts, draftsPage, PAGE_SIZE);
        box.innerHTML = page.items.map(function (d) {
            var meta = [
                'Qty ' + d.quantity, d.daysSupply + ' days', d.refills + ' refills',
                d.substitutionAllowed ? 'Substitution allowed' : 'Dispense as written'
            ].join(' · ');
            return '<div class="erx-draft' + (d.medicationUuid === editingUuid ? ' erx-draft-editing' : '')
                + '" data-uuid="' + esc(d.medicationUuid) + '" data-drug="' + esc(d.drugName)
                + '" data-pharmacy="' + esc(d.pharmacyName || '') + '"' + (d.held ? ' data-held="1"' : '') + '>'
                + '<div class="d-flex justify-content-between"><div class="drug">' + esc(d.drugName) + '</div>'
                + '<div>' + (d.held ? '<span class="badge badge-warning mr-1">No pharmacy yet</span>' : '')
                + '<span class="badge badge-light border">' + esc(d.status) + '</span></div></div>'
                + '<div>' + esc(d.sig) + '</div>'
                + '<div class="meta">' + esc(meta) + (d.pharmacyName ? ' · ' + esc(d.pharmacyName) : '') + '</div>'
                + '<div class="actions">'
                + '<button class="btn btn-sm btn-primary" data-do="rx-send">Send</button>'
                + '<button class="btn btn-sm btn-outline-secondary" data-do="draft-edit">Edit</button>'
                + '<button class="btn btn-sm btn-outline-secondary" data-do="draft-remove">Remove</button>'
                + '</div></div>';
        }).join('') + page.controls;
        currentDrafts = drafts;
    }

    var currentDrafts = [];

    // Cards per page in the drafts and sent lists. They share the side
    // column with the form, so a long history must not push it off screen.
    var PAGE_SIZE = 5;
    var draftsPage = { page: 0 };
    var sentPage = { page: 0 };

    /* ── editing a draft ─────────────────────────────────── */

    // The draft comes back from the backend without its schedule, so the
    // controlled badge is not shown while editing; api.php and the backend
    // still decide on save and on send.
    function editDraft(d) {
        $('medicationUuid').value = d.medicationUuid;
        $('ndcNumber').value = d.ndcNumber || '';
        $('drugName').value = d.drugName || '';
        $('isControlled').value = 'false';
        $('sig').value = d.sig || '';
        $('quantity').value = d.quantity || '';
        $('daysSupply').value = d.daysSupply || '';
        $('refills').value = d.refills || '0';
        if (d.effectiveDate) { $('effectiveDate').value = String(d.effectiveDate).slice(0, 10); }
        $('notesToPharmacist').value = d.notes || '';
        $('substitutionAllowed').checked = d.substitutionAllowed === true;

        chosenDrug = { ndcNumber: d.ndcNumber, drugName: d.drugName, isControlled: false };
        var chosen = $('drug-chosen');
        chosen.hidden = false;
        chosen.className = 'erx-chosen';
        chosen.innerHTML = '<button type="button" class="btn btn-sm btn-link clear">Change</button>'
            + '<div><strong>' + esc(d.drugName) + '</strong></div>'
            + '<div class="meta small">NDC ' + esc(d.ndcNumber) + '</div>';
        chosen.querySelector('.clear').addEventListener('click', clearDrug);
        $('drug-results').hidden = true;
        renderFavoriteDrugs();

        // The draft's pharmacy is not in the listing, so it is not shown;
        // leaving the pick empty keeps it, and choosing one replaces it. A
        // held draft has none: leaving it empty keeps it held.
        editingHeld = d.held === true;
        $('pharmacyOrgId').value = '';
        $('pharmacyName').value = '';
        $('ph-chosen').hidden = true;
        $('ph-search').hidden = false;
        showKeepNote(true);

        setEditMode(true);
        $('erx-alert').hidden = true;
        renderDrafts(currentDrafts);
        updateSaveState();
        $('rx-form').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    // Whether the draft being edited is one held without a pharmacy.
    var editingHeld = false;

    function showKeepNote(on) {
        var note = $('ph-keep');
        note.textContent = editingHeld ? note.dataset.none : note.dataset.keep;
        note.hidden = !on;
    }

    function setEditMode(on) {
        var title = $('rx-form-title');
        title.textContent = on ? title.dataset.labelEdit : title.dataset.labelNew;
        $('btn-save').textContent = on
            ? ($('btn-save').dataset.labelEdit || 'Update draft')
            : ($('btn-save').dataset.labelNew || 'Save draft');
        $('btn-cancel-edit').hidden = !on;
        document.querySelector('.erx-compose').classList.toggle('erx-compose-editing', on);
    }

    function cancelEdit() {
        $('medicationUuid').value = '';
        editingHeld = false;
        $('rx-form').reset();
        clearDrug();
        $('ph-keep').hidden = true;
        if (!$('pharmacyOrgId').value && lastPharmacy) {
            choosePharmacy(lastPharmacy);
        } else if (!$('pharmacyOrgId').value) {
            $('ph-chosen').hidden = true;
            $('ph-search').hidden = false;
        }
        setEditMode(false);
        $('erx-alert').hidden = true;
        ['drug', 'sig', 'quantity', 'daysSupply', 'refills', 'pharmacy'].forEach(function (k) { markInvalid(k, false); });
        renderDrafts(currentDrafts);
        updateSaveState();
    }

    function onDraftAction(e) {
        if (api.pagerClick(e, draftsPage, function () { renderDrafts(currentDrafts); })) { return; }
        var btn = e.target.closest('button[data-do]');
        if (!btn) { return; }

        var card = btn.closest('.erx-draft');
        var uuid = card.dataset.uuid;
        var action = btn.dataset.do;

        if (action === 'draft-edit') {
            var draft = currentDrafts.filter(function (d) { return d.medicationUuid === uuid; })[0];
            if (draft) { editDraft(draft); }
            return;
        }

        // Saved without a pharmacy: the picker asks for one, and its Send
        // button is the confirmation.
        if (action === 'rx-send' && card.dataset.held === '1') {
            openPharmacyPicker(card, function (p) {
                card.dataset.pharmacy = p.name || '';
                runDraftAction(card, action, uuid, { pharmacyOrgId: p.organizationId, pharmacyName: p.name || '' });
            });
            return;
        }

        var prompts = {
            'rx-send': {
                title: 'Send prescription',
                message: 'Send this prescription to ' + pharmacyLabel(card) + '?',
                confirmText: 'Send'
            },
            'draft-remove': {
                title: 'Remove draft',
                message: 'Remove this draft? It has not been transmitted.',
                confirmText: 'Remove draft',
                danger: true
            }
        };
        window.erxConfirm(prompts[action]).then(function (ok) {
            if (ok) { runDraftAction(card, action, uuid); }
        });
    }

    // The pharmacy a draft or sent card was saved with, or a plain fallback
    // for one saved before the module kept the name.
    function pharmacyLabel(card) {
        return card.dataset.pharmacy || 'the pharmacy';
    }

    // extra: the pharmacy picked at send time for a draft held without one.
    function runDraftAction(card, action, uuid, extra) {
        var buttons = function (disabled) {
            Array.prototype.forEach.call(card.querySelectorAll('button'), function (b) { b.disabled = disabled; });
        };
        buttons(true);

        var params = { medicationUuid: uuid, drugName: card.dataset.drug || '' };
        Object.keys(extra || {}).forEach(function (k) { params[k] = extra[k]; });

        call(action, params).then(function (data) {
            // Sent, but not written to the chart: say so rather than
            // reporting plain success and leaving the Prescriptions card
            // to contradict it.
            if (data && data.warning) {
                toast(data.warning, 'warning');
            } else {
                toast(action === 'rx-send' ? 'Prescription sent.' : 'Done.', 'success');
            }
            loadDrafts();
            loadSent();
        }).catch(function (err) {
            buttons(false);
            // A controlled substance refused only for want of MFA: ask for
            // the code here and send again once ID.me accepts it.
            if (action === 'rx-send' && (err.reason === 'mfa_required' || err.reason === 'mfa_expired')) {
                askForMfa(function () { runDraftAction(card, action, uuid, extra); });
                return;
            }
            toast(err.message, 'danger');
            // A held draft may have been created at LogiCoy before the send
            // was refused; the list then shows it as an ordinary draft.
            if (extra) { loadDrafts(); }
        });
    }

    /* ── Send-time pharmacy picker ────────────────────────── */

    var picker = { pharmacy: null, onSend: null };

    function openPharmacyPicker(card, onSend) {
        picker.onSend = onSend;
        $('erx-ph-modal-drug').textContent = card.dataset.drug || '';
        $('erx-ph-modal-results').hidden = true;
        shownPharmacies[PICKER_PHARMACY] = null;
        var f = pharmacyFields(PICKER_PHARMACY);
        f.name.value = '';
        f.city.value = '';
        f.state.value = '';
        f.zip.value = '';
        chartPharmacyNote(f, '');
        // The pharmacy last chosen on this screen is offered first; failing
        // that, the one on the patient's chart is searched for.
        setPickerPharmacy(lastPharmacy);
        $('erx-ph-modal').hidden = false;
        if (!picker.pharmacy) {
            offerChartPharmacy(PICKER_PHARMACY, setPickerPharmacy);
        }
        (picker.pharmacy ? $('erx-ph-modal-send') : $('erx-ph-modal-name')).focus();
    }

    function setPickerPharmacy(p) {
        var send = $('erx-ph-modal-send');
        var chosen = $('erx-ph-modal-chosen');
        if (p && !p.organizationId) {
            toast('This pharmacy has no directory ID and cannot receive prescriptions.', 'danger');
            return;
        }
        picker.pharmacy = p || null;
        $('erx-ph-modal-search').hidden = !!p;
        chosen.hidden = !p;
        send.disabled = !p;
        send.textContent = p ? send.dataset.labelTo + ' ' + (p.name || '') : send.dataset.label;
        if (!p) { return; }

        $('erx-ph-modal-results').hidden = true;
        chosen.innerHTML = '<button type="button" class="btn btn-sm btn-link clear">Change</button>'
            + '<div><strong>' + esc(p.name) + '</strong>'
            + (p.isMailOrder ? ' <span class="badge badge-info">Mail order</span>' : '') + '</div>'
            + '<div class="meta small">'
            + esc([p.address, p.city, p.state, p.postalCode].filter(Boolean).join(', ')) + '</div>';
        chosen.querySelector('.clear').addEventListener('click', function () {
            setPickerPharmacy(null);
            $('erx-ph-modal-name').focus();
        });
        send.focus();
    }

    function closePharmacyPicker() {
        $('erx-ph-modal').hidden = true;
        picker.onSend = null;
    }

    function sendFromPicker() {
        var p = picker.pharmacy;
        var onSend = picker.onSend;
        if (!p || !onSend) { return; }
        lastPharmacy = p;
        closePharmacyPicker();
        onSend(p);
    }

    function searchInPicker() {
        searchPharmaciesInto(pharmacyFields(PICKER_PHARMACY), setPickerPharmacy);
    }

    function onPickerKey(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            searchInPicker();
        }
    }

    /* ── Send-time MFA dialog ─────────────────────────────── */

    var mfaCard = null;

    function askForMfa(onPassed) {
        var modal = $('erx-mfa-modal');
        if (!modal || !window.ErxMfaCard) {
            toast('Complete ID.me two-factor authentication first.', 'danger',
                { href: controlledRule.idmeUrl, text: 'Open ID.me Verification' });
            return;
        }
        var root = modal.querySelector('.erx-mfa');
        root.dataset.facility = cfg.facilityId || root.dataset.facility;

        if (mfaCard) { mfaCard.stopTimers(); }
        mfaCard = new window.ErxMfaCard(root, {
            autoStart: true,
            onPassed: function (mfa) {
                controlledRule.allowed = true;
                controlledRule.reason = '';
                controlledRule.mfaExpiresAt = mfa.expires_at;
                closeMfa();
                toast('ID.me accepted. Sending the prescription...', 'info');
                onPassed();
            }
        });
        modal.hidden = false;
        mfaCard.load();
    }

    function closeMfa() {
        var modal = $('erx-mfa-modal');
        if (mfaCard) { mfaCard.stopTimers(); }
        if (modal) { modal.hidden = true; }
    }

    /* ── sent prescriptions ──────────────────────────────── */

    var SENT_STATUS = {
        sent: ['Sent', 'success'],
        cancel_queued: ['Cancel queued', 'info'],
        cancel_requested: ['Cancel sent — awaiting pharmacy', 'info'],
        cancelled: ['Cancelled', 'secondary'],
        cancel_denied: ['Cancel denied by pharmacy', 'warning'],
        cancel_failed: ['Cancel not delivered', 'danger']
    };

    function loadSent() {
        var box = $('sent');
        if (!cfg.hasCredential) {
            box.innerHTML = '<p class="text-muted mb-0">No credential loaded.</p>';
            return;
        }

        call('rx-sent-list').then(function (data) {
            renderSent(data.prescriptions || []);
        }).catch(function (e) {
            box.innerHTML = '<p class="text-muted mb-0">' + esc(e.message) + '</p>';
        });
    }

    function renderSent(list) {
        var box = $('sent');
        currentSent = list;
        if (!list.length) {
            box.innerHTML = '<p class="text-muted mb-0">Nothing sent from this screen yet.</p>';
            return;
        }

        var page = api.paged(list, sentPage, PAGE_SIZE);
        box.innerHTML = page.items.map(function (r) {
            var s = SENT_STATUS[r.status] || [r.status, 'secondary'];
            var facts = [
                r.sentAt ? 'Sent ' + String(r.sentAt).replace(/:\d\d$/, '') : '',
                r.transmissionStatus ? 'Network: ' + r.transmissionStatus : '',
                r.fillStatus ? 'Pharmacy: ' + r.fillStatus : '',
                fillIndicatorFact(r)
            ].filter(Boolean).join(' · ');

            return '<div class="erx-draft" data-uuid="' + esc(r.medicationUuid)
                + '" data-pharmacy="' + esc(r.pharmacyName || '') + '">'
                + '<div class="d-flex justify-content-between"><div class="drug">'
                + esc(r.drugName || 'Prescription') + '</div>'
                + '<div><span class="badge badge-' + s[1] + '">' + esc(s[0]) + '</span></div></div>'
                + '<div class="meta">' + esc(facts) + '</div>'
                + (r.detail ? '<div class="small text-muted">' + esc(r.detail) + '</div>' : '')
                + (r.fillIndicatorStatus === 'failed' && r.fillIndicatorDetail
                    ? '<div class="small text-muted">Fill reports refused: ' + esc(r.fillIndicatorDetail) + '</div>'
                    : '')
                + (checkedStatus[r.medicationUuid]
                    ? '<div class="erx-checked small" role="status">' + esc(checkedStatus[r.medicationUuid]) + '</div>'
                    : '')
                + '<div class="actions">'
                + '<button class="btn btn-sm btn-outline-secondary" data-do="rx-status">Check status</button>'
                + (r.cancellable
                    ? '<button class="btn btn-sm btn-outline-danger" data-do="rx-cancel">Cancel Rx</button>'
                    : '')
                + (r.fillIndicatorRequestable
                    ? '<button class="btn btn-sm btn-outline-secondary" data-do="rx-fill-indicator">'
                        + (r.fillIndicatorStatus === 'failed' ? 'Request fill reports again' : 'Request fill reports')
                        + '</button>'
                    : '')
                + '</div></div>';
        }).join('') + page.controls;
    }

    var currentSent = [];

    // What the pharmacy was asked to report back about dispensing, and
    // whether that request got through. Nothing until a pharmacy status
    // arrives is expected while it is still queued; a refusal is spelled
    // out on its own line under the card, with the button to ask again.
    function fillIndicatorFact(r) {
        if (!r.fillIndicatorStatus) { return r.fillIndicatorRequestable ? 'Fill reports: not requested' : ''; }
        var what = r.fillIndicatorLabel || ('indicator ' + r.fillIndicator);
        if (r.fillIndicatorStatus === 'set') { return 'Fill reports: ' + what; }
        if (r.fillIndicatorStatus === 'queued') { return 'Fill reports: ' + what + ' (requesting)'; }
        return 'Fill reports: refused';
    }

    function onSentAction(e) {
        if (api.pagerClick(e, sentPage, function () { renderSent(currentSent); })) { return; }
        var btn = e.target.closest('button[data-do]');
        if (!btn) { return; }

        var card = btn.closest('.erx-draft');
        var action = btn.dataset.do;

        if (action !== 'rx-cancel') {
            runSentAction(card, btn, action);
            return;
        }
        window.erxConfirm({
            title: 'Cancel prescription',
            message: 'Send a cancellation request to ' + pharmacyLabel(card) + ' for this prescription?',
            confirmText: 'Send cancellation request',
            cancelText: 'Keep prescription',
            danger: true
        }).then(function (ok) {
            if (ok) { runSentAction(card, btn, action); }
        });
    }

    function runSentAction(card, btn, action) {
        Array.prototype.forEach.call(card.querySelectorAll('button'), function (b) { b.disabled = true; });
        if (action === 'rx-status') { btn.textContent = 'Checking...'; }
        if (action === 'rx-fill-indicator') { btn.textContent = 'Requesting...'; }

        var uuid = card.dataset.uuid;
        call(action, { medicationUuid: uuid }).then(function (data) {
            if (action === 'rx-cancel') {
                toast(data.queued
                    ? 'Cancel request queued. It is sent to the pharmacy in the background.'
                    : 'A cancel request for this prescription is already on its way.', 'success');
            } else if (action === 'rx-fill-indicator') {
                toast(data.queued
                    ? 'Fill report request queued. LogiCoy is asked in the background; refresh in a few minutes.'
                    : 'A fill report request for this prescription is already on its way.', 'success');
            } else {
                // Kept on the card it belongs to, so the answer is next to
                // the button that asked for it and survives the list reload.
                var when = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                var text = 'Status: ' + ([data.status, data.message].filter(Boolean).join(' — ') || 'no change');
                checkedStatus[uuid] = text + ' (checked ' + when + ')';
                toast(text, 'info');
            }
            loadSent();
        }).catch(function (err) {
            toast(err.message, 'danger');
            if (action === 'rx-status') { btn.textContent = 'Check status'; }
            if (action === 'rx-fill-indicator') { btn.textContent = 'Request fill reports'; }
            Array.prototype.forEach.call(card.querySelectorAll('button'), function (b) { b.disabled = false; });
        });
    }

    // medicationUuid => the last "Check status" answer, shown on that card.
    var checkedStatus = {};

    /* ── pharmacy requests ───────────────────────────────── */

    function loadRequests() {
        if (!cfg.hasCredential) {
            return;
        }
        var requests = new window.ErxRequests($('requests'), {
            onLoad: function (list) { $('requests-card').hidden = list.length === 0; }
        });
        requests.load();
    }

    /* ── form ────────────────────────────────────────────── */

    // Saving is refused outright without a credential and a prescriber
    // registration, or for a controlled drug this prescriber may not draft.
    function saveBlocked() {
        return !cfg.canPrescribe || ($('isControlled').value === 'true' && !controlledRule.mayDraft);
    }

    function updateSaveState() {
        var controlled = $('isControlled').value === 'true';
        $('btn-save').disabled = saveBlocked();
        if (controlled) {
            var notice = controlledNotice();
            alertBox(notice.text, notice.kind, notice.link);
        }
        updateMissing();
    }

    function saveDraft(e) {
        e.preventDefault();
        $('erx-alert').hidden = true;

        var missing = missingFields();
        if (missing.length) {
            missing.forEach(function (m) { markInvalid(m[0], true); });
            var first = missing[0];
            var focusEl = first[2] || (first[0] === 'drug' ? $('drug-search') : $('ph-name'));
            if (focusEl && !focusEl.closest('[hidden]')) { focusEl.focus(); }
            (first[0] === 'drug' ? $('step-drug') : first[0] === 'pharmacy' ? $('step-pharmacy') : focusEl)
                .scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }

        var form = $('rx-form');
        var params = {};
        Array.prototype.forEach.call(form.querySelectorAll('input'), function (i) {
            if (!i.name) { return; }
            params[i.name] = i.type === 'checkbox' ? (i.checked ? 'true' : 'false') : i.value;
        });

        var editing = params.medicationUuid !== '';
        $('btn-save').disabled = true;
        call(editing ? 'draft-update' : 'draft-add', params).then(function (data) {
            // Saved with LogiCoy but not written to the chart: say so, rather
            // than reporting plain success and leaving the Prescriptions
            // card to contradict it.
            if (data && data.warning) {
                toast(data.warning, 'warning');
            } else {
                toast(data && data.held
                    ? (editing ? 'Draft updated. It still has no pharmacy.'
                        : 'Draft saved without a pharmacy. Choose one when you send it.')
                    : (editing ? 'Draft updated.' : 'Draft saved.'), 'success');
            }
            cancelEdit();
            loadDrafts();
            updateSaveState();
        }).catch(function (err) {
            // The error stays on screen. updateSaveState() would redraw the
            // controlled-substance notice over it, which hid every failed
            // save of a scheduled drug behind "you will be asked for your
            // ID.me code".
            toast((err.errors || [err.message]).join(' · '), 'danger');
            $('btn-save').disabled = saveBlocked();
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        $('drug-search').addEventListener('input', onDrugInput);
        $('drug-search').addEventListener('keydown', function (e) {
            // Enter would otherwise submit the half-filled form.
            if (e.key === 'Enter') { e.preventDefault(); }
        });
        $('btn-ph-search').addEventListener('click', function (e) { e.preventDefault(); searchPharmacies(); });
        ['name', 'city', 'state', 'zip'].forEach(function (part) {
            $(FORM_PHARMACY + '-' + part).addEventListener('keydown', onPharmacyKey);
            $(PICKER_PHARMACY + '-' + part).addEventListener('keydown', onPickerKey);
        });
        ['sig', 'quantity', 'daysSupply', 'refills'].forEach(function (id) {
            $(id).addEventListener('input', updateMissing);
        });
        $('btn-refresh').addEventListener('click', function (e) { e.preventDefault(); loadDrafts(); });
        $('rx-form').addEventListener('submit', saveDraft);
        $('btn-cancel-edit').addEventListener('click', cancelEdit);
        $('btn-fav-drug').disabled = !cfg.canSearch;
        $('btn-fav-drug').addEventListener('click', requestFavoriteDrug);
        $('drafts').addEventListener('click', onDraftAction);
        if ($('erx-mfa-cancel')) {
            $('erx-mfa-cancel').addEventListener('click', closeMfa);
        }
        $('erx-ph-modal-go').addEventListener('click', searchInPicker);
        $('erx-ph-modal-cancel').addEventListener('click', closePharmacyPicker);
        $('erx-ph-modal-send').addEventListener('click', sendFromPicker);
        $('erx-ph-modal').addEventListener('click', function (e) {
            if (e.target === $('erx-ph-modal')) { closePharmacyPicker(); }
        });
        $('erx-ph-modal').addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); closePharmacyPicker(); }
        });
        $('sent').addEventListener('click', onSentAction);
        $('btn-refresh-sent').addEventListener('click', function (e) { e.preventDefault(); loadSent(); });
        loadDrafts();
        loadSent();
        loadRequests();
        loadFavoriteDrugs();
        loadFavoritePharmacies();
        startMfaCountdown();
        updateMissing();
        if (!$('pharmacyOrgId').value) {
            offerChartPharmacy(FORM_PHARMACY, choosePharmacy);
        }
        checkOpenChart();
        window.addEventListener('focus', checkOpenChart);
        window.setInterval(checkOpenChart, 3000);
    });
})();
