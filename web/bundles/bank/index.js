/* Club bank page (views/bank/index.php): collateral selector, amortization calculator, #offers deep link. */
(function () {
    function esc(value) {
        return String(value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function init() {
        var configEl = document.getElementById('bank-config');
        var config = {};
        try { config = JSON.parse(configEl ? configEl.textContent : '{}') || {}; } catch (e) { config = {}; }
        const bankI18n = config.i18n || {};
        const bankLocale = bankI18n.locale || document.documentElement.lang || 'en';
        const assets = Array.isArray(config.assets) ? config.assets : [];
        const planUrl = config.planUrl || '';

        // Asset selector
        document.getElementById('asset-sel')?.addEventListener('change', function () {
            const val = this.value;
            const parts = val.split(':');
            document.getElementById('hidden-asset-type').value = '';
            document.getElementById('hidden-asset-id').value   = '';
            document.getElementById('collateral-info').textContent = bankI18n.selectAsset;
            if (parts.length === 2) {
                const [type, id] = parts;
                const a = assets.find(x => x.type === type && String(x.id) === id);
                if (a) {
                    document.getElementById('hidden-asset-type').value = a.type;
                    document.getElementById('hidden-asset-id').value   = a.id;
                    document.getElementById('collateral-info').innerHTML =
                        '<b>' + esc(a.label) + '</b> — ' + esc(bankI18n.market) + ': €' + a.market_value.toLocaleString(bankLocale) +
                        ' | ' + esc(bankI18n.bankValue) + ': €' + a.bank_value.toLocaleString(bankLocale);
                }
            }
        });

        // Amortization calculator
        document.getElementById('calc-btn')?.addEventListener('click', function () {
            const amount = parseInt(document.getElementById('calc-amount').value);
            const rate   = parseFloat(document.getElementById('calc-rate').value) / 100;
            const weeks  = parseInt(document.getElementById('calc-weeks').value);
            if (!amount || !rate || !weeks) return;
            fetch(planUrl + '?amount=' + amount + '&rate=' + rate + '&weeks=' + weeks)
                .then(r => r.json())
                .then(data => {
                    if (data.error) { document.getElementById('calc-result').innerHTML = '<p class="text-danger">' + esc(data.error) + '</p>'; return; }
                    let html = '<p class="text-gold">' + esc(bankI18n.weeklyPayment) + ': <b>€' + data.weekly_payment.toLocaleString(bankLocale) + '</b></p>';
                    html += '<div class="table-responsive" style="max-height:320px;overflow-y:auto"><table class="table table-dark table-sm small"><thead><tr><th>#</th><th>' + esc(bankI18n.payment) + '</th><th>' + esc(bankI18n.interest) + '</th><th>' + esc(bankI18n.principal) + '</th><th>' + esc(bankI18n.remaining) + '</th></tr></thead><tbody>';
                    for (const r of data.rows) {
                        html += '<tr><td>' + esc(r.n) + '</td><td>€' + r.payment.toLocaleString(bankLocale) + '</td><td>€' + r.interest.toLocaleString(bankLocale) + '</td><td>€' + r.principal.toLocaleString(bankLocale) + '</td><td>€' + r.remaining.toLocaleString(bankLocale) + '</td></tr>';
                    }
                    html += '</tbody></table></div>';
                    document.getElementById('calc-result').innerHTML = html;
                });
        });

        // Auto-open offers tab if redirected with #offers anchor
        if (window.location.hash === '#offers') {
            const tab = document.getElementById('offersTab');
            if (tab) bootstrap.Tab.getOrCreateInstance(tab).show();
        }
    }

    // Same timing as the former inline registerJs (jQuery ready): after the layout scripts.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
