(function () {
  'use strict';

  var locale = document.documentElement.lang || 'en';

  function intData(el, key, fallback) {
    var value = parseInt(el.dataset[key] || '', 10);
    return Number.isFinite(value) ? value : fallback;
  }

  function money(value) {
    return Number(value || 0).toLocaleString(locale);
  }

  function updateLoanExpiry() {
    var input = document.getElementById('loan-days');
    var output = document.getElementById('loan-expires');
    var modal = document.getElementById('loan-modal');
    if (!input || !output || !modal) return;
    var days = parseInt(input.value || '30', 10);
    var date = new Date(Date.now() + days * 86400000);
    output.textContent = (modal.dataset.expiresLabel || '') + ': ' + date.toLocaleDateString(locale, {
      day: '2-digit',
      month: '2-digit',
      year: 'numeric'
    });
  }

  function showPanel(id) {
    var panel = document.getElementById(id);
    if (panel) panel.style.display = 'flex';
  }

  function hidePanel(id) {
    var panel = document.getElementById(id);
    if (panel) panel.style.display = 'none';
  }

  // Il menù azioni (icona a 3 puntini) usa data-bs-toggle="dropdown": gestito
  // globalmente da web/js/bootstrap-shim.js (Bootstrap vero non è incluso
  // nelle pagine manager, solo il suo CSS).

  document.addEventListener('click', function (event) {
    var sellButton = event.target.closest('.js-team-sell');
    if (sellButton) {
      event.preventDefault();
      var modal = document.getElementById('sell-modal');
      if (!modal) return;
      var marketValue = intData(sellButton, 'marketValue', 0);
      document.getElementById('sell-player-id').value = sellButton.dataset.playerId || '';
      document.getElementById('sell-player-name').textContent = (sellButton.dataset.playerName || '') + ' - ' + (modal.dataset.estimatedValueLabel || '') + ' €' + money(marketValue);
      document.getElementById('sell-price').value = marketValue;
      showPanel('sell-modal');
      return;
    }

    var loanButton = event.target.closest('.js-team-loan');
    if (loanButton) {
      event.preventDefault();
      var loanModal = document.getElementById('loan-modal');
      if (!loanModal) return;
      var value = intData(loanButton, 'marketValue', 0);
      var feePercent = intData(loanModal, 'feePercent', 25);
      var suggested = Math.round(value * feePercent / 100 / 1000) * 1000;
      document.getElementById('loan-player-id').value = loanButton.dataset.playerId || '';
      document.getElementById('loan-player-name').textContent = (loanButton.dataset.playerName || '') + ' - ' + (loanModal.dataset.estimatedValueLabel || '') + ' €' + money(value);
      document.getElementById('loan-price').value = suggested;
      document.getElementById('loan-loan-hint').textContent = (loanModal.dataset.suggestedLoanFeeLabel || '') + ': €' + money(suggested)
        + ' (' + feePercent + '% - ' + (loanModal.dataset.rangeLabel || '') + ' 5-50%)';
      updateLoanExpiry();
      showPanel('loan-modal');
      return;
    }

    var closeButton = event.target.closest('[data-gm-close-panel]');
    if (closeButton) {
      event.preventDefault();
      hidePanel(closeButton.dataset.gmClosePanel || '');
    }
  });

  document.addEventListener('DOMContentLoaded', function () {
    var daysInput = document.getElementById('loan-days');
    if (daysInput) daysInput.addEventListener('input', updateLoanExpiry);
  });
}());
