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
})();
