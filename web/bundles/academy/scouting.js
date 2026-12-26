(function () {
    'use strict';

    function formatRemaining(seconds) {
        if (seconds <= 0) return null;
        var days = Math.floor(seconds / 86400);
        var hours = Math.floor((seconds % 86400) / 3600);
        var minutes = Math.floor((seconds % 3600) / 60);
        var secs = seconds % 60;
        var clock = [hours, minutes, secs].map(function (value) { return String(value).padStart(2, '0'); }).join(':');
        return days > 0 ? days + 'd ' + clock : clock;
    }

    function updateCountdowns() {
        var now = Math.floor(Date.now() / 1000);
        document.querySelectorAll('.academy-countdown').forEach(function (node) {
            var remaining = parseInt(node.dataset.expiresAt || '0', 10) - now;
            node.textContent = formatRemaining(remaining) || node.dataset.expiredLabel || 'Expired';
            node.classList.toggle('text-danger', remaining <= 0);
            // SIP-0307 lotto 3: urgency tint for the expiry column (< 3 days red, < 5 days orange).
            node.classList.toggle('is-urgent', remaining > 0 && remaining < 3 * 86400);
            node.classList.toggle('is-soon', remaining >= 3 * 86400 && remaining < 5 * 86400);
        });
    }

    // Issue #77: the mission cost depends on the budget dropdown the manager picks,
    // so the "Send scout" button's disabled state has to react live, not just at load.
    function updateScoutBudgetState() {
        var select = document.querySelector('.js-scout-budget');
        var form = select && select.closest('form');
        var button = form && form.querySelector('.js-scout-submit');
        var reason = document.getElementById('academy-scout-budget-reason');
        if (!select || !form || !button || !reason) return;
        var cost = parseInt(select.value, 10) || 0;
        var budget = parseInt(form.dataset.academyBudget || '0', 10);
        var tooLow = cost > budget;
        button.disabled = tooLow;
        reason.hidden = !tooLow;
        if (tooLow) {
            var template = reason.dataset.template || '';
            reason.textContent = template.replace('{amount}', cost.toLocaleString(document.documentElement.lang || 'it-IT'));
        }
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.js-academy-fund');
        if (!button) return;
        var form = button.closest('form');
        var input = form && form.querySelector('input[name="amount"]');
        var amount = parseInt(input ? input.value : '0', 10);
        if (!form || !amount || amount < 1) {
            if (window.Swal) {
                window.Swal.fire({icon: 'error', toast: true, position: 'top-end', showConfirmButton: false, timer: 3500, background: 'var(--card-bg)', color: '#fff', text: form ? form.dataset.invalidAmount : ''});
            }
            return;
        }
        var message = form.dataset.fundConfirmPrefix + ' €' + amount.toLocaleString(document.documentElement.lang || 'it-IT') + ' ' + form.dataset.fundConfirmSuffix;
        if (typeof window.gmConfirm === 'function') {
            window.gmConfirm(message).then(function (confirmed) { if (confirmed) form.submit(); });
        }
    });

    var scoutBudgetSelect = document.querySelector('.js-scout-budget');
    if (scoutBudgetSelect) {
        scoutBudgetSelect.addEventListener('change', updateScoutBudgetState);
        updateScoutBudgetState();
    }

    updateCountdowns();
    window.setInterval(updateCountdowns, 1000);
}());
