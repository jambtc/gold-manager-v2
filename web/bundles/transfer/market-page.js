/* Transfer market page (views/transfer/market.php): tab filter, auction countdowns and bid modal. */
(function () {
    function init() {
        // The active tab is carried in the filter form, so a new search keeps the tab open.
        var filterTab = document.getElementById('filter-tab');
        document.querySelectorAll('[data-tab-id]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (filterTab) filterTab.value = btn.dataset.tabId || '';
            });
        });

        function fmtRemaining(sec) {
            sec = Math.max(0, sec | 0);
            var d = Math.floor(sec / 86400);
            var h = Math.floor((sec % 86400) / 3600);
            var m = Math.floor((sec % 3600) / 60);
            var s = sec % 60;
            if (d > 0) return d + 'g ' + h + 'h ' + m + 'm ' + s + 's';
            if (h > 0) return h + 'h ' + m + 'm ' + s + 's';
            if (m > 0) return m + 'm ' + s + 's';
            return s + 's';
        }

        function tickCountdowns() {
            var now = Math.floor(Date.now() / 1000);
            document.querySelectorAll('.auction-countdown[data-expires]').forEach(function (el) {
                var exp = parseInt(el.getAttribute('data-expires') || '0', 10);
                var pref = el.getAttribute('data-prefix') || '';
                if (!exp || isNaN(exp)) { el.textContent = '--'; return; }
                var rem = exp - now;
                if (rem <= 0) {
                    el.textContent = 'scaduta';
                    el.classList.remove('text-warning');
                    el.classList.add('text-danger');
                    return;
                }
                el.textContent = pref + fmtRemaining(rem);
            });
        }
        tickCountdowns();
        setInterval(tickCountdowns, 1000);

        var bidModalEl = document.getElementById('bidModal');
        if (bidModalEl) {
            var bidModal = new bootstrap.Modal(bidModalEl);
            var minBid = 1;
            document.querySelectorAll('.js-bid-open').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var ask        = parseInt(btn.dataset.ask || '0', 10);
                    var currentBid = parseInt(btn.dataset.currentBid || '0', 10);
                    var suggestedBid = parseInt(btn.dataset.suggestedBid || '0', 10);
                    var fmt        = function (n) { return '€' + n.toLocaleString('it-IT'); };

                    document.getElementById('bidModalLabel').textContent = btn.dataset.player || '—';
                    document.getElementById('bidModalType').textContent  = btn.dataset.type   || '';
                    document.getElementById('bidModalAsk').textContent   = fmt(ask);
                    document.getElementById('bidModalForm').action       = btn.dataset.action || '';
                    document.getElementById('bidModalAmount').value      = suggestedBid > 0
                        ? suggestedBid
                        : (currentBid > 0 ? currentBid : ask);
                    document.getElementById('bidModalAmount').min        = suggestedBid > 0 ? suggestedBid : 1;
                    document.getElementById('bidModalAmount').classList.remove('is-invalid');
                    minBid = parseInt(btn.dataset.minBid || '1', 10);
                    document.getElementById('bidModalMinimum').textContent = fmt(minBid);

                    var wrap = document.getElementById('bidModalCurrentBidWrap');
                    if (currentBid > 0) {
                        wrap.style.display = '';
                        document.getElementById('bidModalCurrentBid').textContent = fmt(currentBid);
                    } else {
                        wrap.style.display = 'none';
                    }

                    bidModal.show();
                    setTimeout(function () { document.getElementById('bidModalAmount').focus(); }, 300);
                });
            });

            document.getElementById('bidModalConfirm').addEventListener('click', function () {
                var amount = parseInt(document.getElementById('bidModalAmount').value, 10);
                if (!amount || amount < minBid) {
                    document.getElementById('bidModalAmount').classList.add('is-invalid');
                    return;
                }
                document.getElementById('bidModalFee').value = amount;
                document.getElementById('bidModalForm').submit();
            });
        }
    }

    // Same timing as the former inline registerJs (jQuery ready): after the layout scripts.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
