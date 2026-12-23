// SIP-0307 lot 13: shared admin behaviour (side menu on narrow screens, one confirm for destructive actions).
(function () {
    var btn = document.querySelector('.ad-menu-btn');
    function setMenu(open) {
        document.body.classList.toggle('ad-menu-open', open);
        if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    if (btn) {
        btn.addEventListener('click', function () {
            setMenu(!document.body.classList.contains('ad-menu-open'));
        });
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') setMenu(false);
    });
    document.addEventListener('click', function (e) {
        if (!document.body.classList.contains('ad-menu-open')) return;
        if (e.target.closest('.ad-side') || e.target.closest('.ad-menu-btn')) return;
        setMenu(false);
    });

    // Forms with data-track-changes highlight the values changed since the page loaded.
    document.querySelectorAll('form[data-track-changes] input').forEach(function (input) {
        var initial = input.value;
        input.addEventListener('input', function () {
            input.classList.toggle('ad-changed', input.value !== initial);
        });
    });

    // Long server actions: a form with data-busy-label disables its submit button while the request runs.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.hasAttribute || !form.hasAttribute('data-busy-label')) return;
        var submit = form.querySelector('button[type="submit"]');
        if (!submit) return;
        submit.disabled = true;
        submit.textContent = form.getAttribute('data-busy-label');
    });

    // Destructive actions: a submit button with data-gm-confirm asks through window.gmConfirm()
    // (never the browser dialog), then submits its own form keeping the button's name/value.
    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('[data-gm-confirm]');
        if (!trigger || trigger.disabled) return;
        var form = trigger.form || trigger.closest('form');
        if (!form) return;
        e.preventDefault();
        if (typeof window.gmConfirm !== 'function') return;
        window.gmConfirm(trigger.getAttribute('data-gm-confirm')).then(function (ok) {
            if (!ok) return;
            var op = trigger.getAttribute('data-op');
            var opField = op !== null ? form.querySelector('input[name="op"]') : null;
            if (opField) opField.value = op;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(trigger.type === 'submit' ? trigger : undefined);
            } else {
                form.submit();
            }
        });
    });
})();
