(function () {
    var root = document.getElementById('tg-root');
    if (!root) return;

    var csrf      = { param: root.dataset.csrfParam, token: root.dataset.csrfToken };
    var tokenHash = '';
    var i18n = JSON.parse(root.dataset.i18n || '{}');

    function t(key, params) {
        return Object.keys(params || {}).reduce(function (out, name) {
            return out.replaceAll('{' + name + '}', String(params[name]));
        }, String(i18n[key] || ''));
    }

    function post(url, extra, cb) {
        var body = csrf.param + '=' + encodeURIComponent(csrf.token);
        Object.keys(extra || {}).forEach(function (k) {
            body += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(extra[k]);
        });
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body,
            credentials: 'same-origin',
        })
            .then(function (r) { return r.json(); })
            .then(cb)
            .catch(function (e) { setStatus('❌ ' + t('networkError', { error: e.message }), 'var(--accent-red)'); });
    }

    function setStatus(msg, color) {
        var el = document.getElementById('tg-status');
        el.innerHTML = '<span style="color:' + (color || 'var(--text-secondary)') + '">' + msg + '</span>';
    }

    document.getElementById('tg-token-show').addEventListener('click', function () {
        var inp = document.getElementById('tg-token');
        inp.type = inp.type === 'password' ? 'text' : 'password';
        this.textContent = inp.type === 'password' ? t('show') : t('hide');
    });

    document.getElementById('tg-btn-verify').addEventListener('click', function () {
        var token = document.getElementById('tg-token').value.trim();
        if (!token) { setStatus(t('enterToken')); return; }
        setStatus(t('verifying'));
        post(root.dataset.verifyUrl, { token: token }, function (r) {
            setStatus(
                r.ok ? '✅ ' + t('botVerified', { username: r.username || '' }) : '❌ ' + (r.error || t('error')),
                r.ok ? 'var(--accent-green)' : 'var(--accent-red)'
            );
        });
    });

    document.getElementById('tg-btn-link-start').addEventListener('click', function () {
        var token = document.getElementById('tg-token').value.trim();
        if (!token) { setStatus(t('verifyFirst')); return; }
        setStatus(t('generatingLink'));
        post(root.dataset.linkStartUrl, { token: token }, function (r) {
            if (!r.ok) { setStatus('❌ ' + (r.error || t('error')), 'var(--accent-red)'); return; }
            tokenHash = r.token_hash || '';
            var wrap = document.getElementById('tg-link-wrap');
            var inp  = document.getElementById('tg-deep-link');
            var open = document.getElementById('tg-deep-link-open');
            inp.value = r.deep_link || '';
            open.href = r.deep_link || '#';
            wrap.style.display = '';
            setStatus('🔗 ' + t('openStartConfirm'), 'var(--gold)');
        });
    });

    document.getElementById('tg-btn-confirm').addEventListener('click', function () {
        if (!tokenHash) { setStatus(t('generateFirst')); return; }
        var token = document.getElementById('tg-token').value.trim();
        setStatus(t('findingChatId'));
        post(root.dataset.linkConfirmUrl, { token: token, token_hash: tokenHash }, function (r) {
            if (r.found) {
                document.getElementById('tg-chat-id').value = r.chat_id || '';
                setStatus('✅ ' + t('chatFound', { chatId: r.chat_id || '' }), 'var(--accent-green)');
            } else {
                setStatus('⏳ ' + t('chatNotFound'), 'var(--gold)');
            }
        });
    });

    document.getElementById('tg-btn-test').addEventListener('click', function () {
        setStatus(t('sendingTest'));
        post(root.dataset.testUrl, {}, function (r) {
            setStatus(
                r.ok ? '✅ ' + t('testSent') : '❌ ' + t('sendFailed', { error: r.error || '' }),
                r.ok ? 'var(--accent-green)' : 'var(--accent-red)'
            );
        });
    });

    var revokeBtn = document.getElementById('tg-btn-revoke');
    if (revokeBtn) {
        revokeBtn.addEventListener('click', function () {
            var run = function () {
                post(root.dataset.revokeUrl, {}, function (r) { if (r.ok) location.reload(); });
            };
            // Without the game modal nothing happens: never fall back to the browser dialog.
            if (typeof window.gmConfirm !== 'function') return;
            window.gmConfirm(t('revokeConfirm')).then(function (ok) { if (ok) run(); });
        });
    }

    var toggleChk = document.getElementById('tg-toggle');
    if (toggleChk) {
        toggleChk.addEventListener('change', function () {
            post(root.dataset.toggleUrl, {}, function (r) {
                var lbl = toggleChk.nextElementSibling;
                if (lbl) lbl.textContent = r.enabled ? t('active') : t('disabled');
            });
        });
    }

    var prefsUrl = root.dataset.notifyPrefsUrl;
    if (prefsUrl) {
        document.querySelectorAll('.tg-pill-switch input[data-cat]').forEach(function (chk) {
            chk.addEventListener('change', function () {
                var cat = chk.dataset.cat;
                post(prefsUrl, { category: cat }, function (r) { if (!r.ok) chk.checked = !chk.checked; });
            });
        });
    }
}());
