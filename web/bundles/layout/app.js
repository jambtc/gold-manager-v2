(function () {
    var body = document.body;
    var i18n = body ? body.dataset : {};

    function format(text, params) {
        return Object.keys(params || {}).reduce(function (out, key) {
            return out.replaceAll('{' + key + '}', String(params[key]));
        }, String(text || ''));
    }

    function lockExpiredOrder(el) {
        if (!el) return;
        var lockNode = el.closest('[data-expire-lock="order"]');
        if (!lockNode || lockNode.dataset.orderLocked === '1') return;
        lockNode.dataset.orderLocked = '1';
        lockNode.querySelectorAll('input, button, select, textarea').forEach(function (ctrl) {
            ctrl.disabled = true;
            if (ctrl.classList && ctrl.classList.contains('btn-gold')) {
                ctrl.classList.remove('btn-gold');
                ctrl.classList.add('btn-outline-secondary');
            }
        });
    }

    window.gmConfirm = function (message) {
        if (typeof Swal === 'undefined') {
            return Promise.resolve(false);
        }
        return Swal.fire({
            text: message || i18n.i18nConfirmOperation,
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: i18n.i18nConfirm,
            cancelButtonText: i18n.i18nCancel,
            background: 'var(--card-bg)',
            color: '#fff',
            buttonsStyling: false,
            customClass: {
                confirmButton: 'btn btn-gold btn-sm px-4 me-2',
                cancelButton:  'btn btn-outline-secondary btn-sm px-4'
            }
        }).then(function (result) { return result.isConfirmed; });
    };

    if (window.yii && typeof window.yii.confirm === 'function') {
        window.yii.confirm = function (message, ok, cancel) {
            window.gmConfirm(message).then(function (confirmed) {
                if (confirmed) { if (typeof ok === 'function') ok(); }
                else           { if (typeof cancel === 'function') cancel(); }
            });
            return false;
        };
    }

    // Conferma con la modale del gioco: data-gm-confirm="messaggio" su un pulsante
    // di form o su un link (anche con data-method). In fase di cattura, prima di
    // yii.js; se l'utente conferma, il clic viene ripetuto e prosegue normalmente.
    document.addEventListener('click', function (e) {
        var el = e.target && e.target.closest ? e.target.closest('[data-gm-confirm]') : null;
        if (!el || el.disabled || el.dataset.gmConfirmed === '1') return;
        e.preventDefault();
        e.stopImmediatePropagation();
        window.gmConfirm(el.dataset.gmConfirm).then(function (ok) {
            if (!ok) return;
            el.dataset.gmConfirmed = '1';
            try { el.click(); } finally { delete el.dataset.gmConfirmed; }
        });
    }, true);

    // Filtri a tendina senza JS nelle view: data-gm-nav-url (URL con gli altri
    // parametri) + data-gm-nav-param (parametro da impostare al valore scelto);
    // data-gm-autosubmit invia il form del select.
    document.addEventListener('change', function (e) {
        var el = e.target;
        if (!el || el.tagName !== 'SELECT') return;
        if (el.dataset.gmNavUrl !== undefined) {
            var url = new URL(el.dataset.gmNavUrl, window.location.href);
            url.searchParams.set(el.dataset.gmNavParam || 'value', el.value);
            window.location.href = url.toString();
        } else if (el.dataset.gmAutosubmit !== undefined && el.form) {
            el.form.submit();
        }
    });

    function updateCountdowns() {
        document.querySelectorAll('.auction-countdown[data-expires]').forEach(function (el) {
            var exp  = parseInt(el.dataset.expires, 10) * 1000;
            var diff = exp - Date.now();
            if (diff <= 0) {
                el.textContent = i18n.i18nExpired;
                el.style.color = 'var(--accent-red)';
                lockExpiredOrder(el);
                return;
            }
            var h = Math.floor(diff / 3600000);
            var m = Math.floor((diff % 3600000) / 60000);
            el.textContent = format(i18n.i18nExpiresIn, { time: (h > 0 ? h + 'h ' : '') + m + 'm' });
            if (diff < 900000)       el.style.color = 'var(--accent-red)';
            else if (diff < 3600000) el.style.color = 'var(--gold)';
            else                     el.style.color = '';
        });
    }
    updateCountdowns();
    setInterval(updateCountdowns, 30000);

    // SIP-0161: lightweight authenticated heartbeat (throttled server-side).
    function sendHeartbeat() {
        if (!window.yii || typeof window.yii.getCsrfToken !== 'function') return;
        fetch('/user/heartbeat', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': window.yii.getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).catch(function () {});
    }

    if (document.body.dataset.authenticated === '1') {
        sendHeartbeat();
        setInterval(sendHeartbeat, 5 * 60 * 1000);
    }

    // Scroll hint for wide tables (issue #36): mark which edges still hide columns so the
    // CSS can fade them. A ResizeObserver also catches tables inside tabs shown later.
    // The marks go on a wrapper that does not scroll, which draws the fade over the edge
    // (no mask-image on the table: issue #137).
    function edgeWrap(el) {
        var parent = el.parentElement;
        if (parent && parent.classList.contains('gm-scroll-edge')) { return parent; }
        var wrap = document.createElement('div');
        wrap.className = 'gm-scroll-edge';
        el.parentNode.insertBefore(wrap, el);
        wrap.appendChild(el);
        return wrap;
    }
    function updateScrollHint(el) {
        var max = el.scrollWidth - el.clientWidth;
        var wrap = edgeWrap(el);
        wrap.classList.toggle('gm-more-right', max > 2 && el.scrollLeft < max - 2);
        wrap.classList.toggle('gm-more-left', max > 2 && el.scrollLeft > 2);
    }
    document.querySelectorAll('.table-responsive').forEach(function (el) {
        updateScrollHint(el);
        el.addEventListener('scroll', function () { updateScrollHint(el); }, { passive: true });
        if (typeof ResizeObserver !== 'undefined') {
            new ResizeObserver(function () { updateScrollHint(el); }).observe(el);
        }
    });
})();
