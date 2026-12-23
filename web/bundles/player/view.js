(function () {
  'use strict';

  var locale = document.documentElement.lang || 'en';

  function intData(el, key, fallback) {
    var value = parseInt(el.dataset[key] || '', 10);
    return Number.isFinite(value) ? value : fallback;
  }

  function showModal(el) {
    if (!el) return;
    if (window.bootstrap && window.bootstrap.Modal) {
      window.bootstrap.Modal.getOrCreateInstance(el).show();
      return;
    }
    el.style.display = 'block';
    el.classList.add('show');
    el.removeAttribute('aria-hidden');
    el.setAttribute('aria-modal', 'true');
    document.body.classList.add('modal-open');
  }

  function hideModal(el) {
    if (!el) return;
    if (window.bootstrap && window.bootstrap.Modal) {
      window.bootstrap.Modal.getOrCreateInstance(el).hide();
      return;
    }
    el.style.display = 'none';
    el.classList.remove('show');
    el.setAttribute('aria-hidden', 'true');
    el.removeAttribute('aria-modal');
    document.body.classList.remove('modal-open');
  }

  function money(value) {
    return Number(value || 0).toLocaleString(locale);
  }

  document.addEventListener('click', function (event) {
    var renewButton = event.target.closest('.js-player-renew');
    if (renewButton) {
      event.preventDefault();
      var message = renewButton.dataset.confirm || '';
      var formId = renewButton.dataset.formId || '';
      var submit = function () {
        var form = document.getElementById(formId);
        if (form) form.submit();
      };
      if (window.gmConfirm) {
        window.gmConfirm(message).then(function (ok) {
          if (ok) submit();
        });
      } else if (window.confirm(message)) {
        submit();
      }
      return;
    }

    var sellButton = event.target.closest('.js-player-sell');
    if (sellButton) {
      event.preventDefault();
      var sellModal = document.getElementById('sellModal');
      if (!sellModal) return;
      var sellValue = intData(sellButton, 'marketValue', 0);
      document.getElementById('sellModalPlayerId').value = sellButton.dataset.playerId || '';
      document.getElementById('sellModalName').textContent = (sellButton.dataset.playerName || '') + ' - ' + (sellModal.dataset.estimatedValueLabel || '') + ' €' + money(sellValue);
      document.getElementById('sellModalFee').value = sellValue;
      showModal(sellModal);
      return;
    }

    var loanButton = event.target.closest('.js-player-loan');
    if (loanButton) {
      event.preventDefault();
      var loanModal = document.getElementById('loanModal');
      if (!loanModal) return;
      var marketValue = intData(loanButton, 'marketValue', 0);
      var feePercent = intData(loanModal, 'feePercent', 25);
      var suggested = Math.round(marketValue * feePercent / 100 / 1000) * 1000;
      document.getElementById('loanModalPlayerId').value = loanButton.dataset.playerId || '';
      document.getElementById('loanModalName').textContent = (loanButton.dataset.playerName || '') + ' - ' + (loanModal.dataset.estimatedValueLabel || '') + ' €' + money(marketValue);
      document.getElementById('loanModalFee').value = suggested;
      document.getElementById('loanModalHint').textContent = (loanModal.dataset.suggestedLoanFeeLabel || '') + ': €' + money(suggested) + ' (' + feePercent + '%)';
      var seasonsEl = document.getElementById('loanModalSeasons');
      if (seasonsEl) seasonsEl.value = '1';
      showModal(loanModal);
      return;
    }

    var offerButton = event.target.closest('.js-player-offer');
    if (offerButton) {
      event.preventDefault();
      var offerModal = document.getElementById('offerModal');
      if (!offerModal) return;
      var salaryValue = intData(offerButton, 'marketValue', 0);
      var suggestedSalary = Math.round(salaryValue / 100) * 100;
      var minAccepted = Math.floor(salaryValue * 0.85);
      document.getElementById('offerModalPlayerId').value = offerButton.dataset.playerId || '';
      document.getElementById('offerModalName').textContent = (offerButton.dataset.playerName || '') + ' - ' + (offerModal.dataset.estimatedValueLabel || '') + ' €' + money(salaryValue);
      document.getElementById('offerModalSalary').value = suggestedSalary;
      document.getElementById('offerModalHint').textContent = (offerModal.dataset.minimumAcceptedLabel || '') + ': €' + money(minAccepted);
      showModal(offerModal);
      return;
    }

    var dismissButton = event.target.closest('[data-gm-dismiss-modal]');
    if (dismissButton) {
      event.preventDefault();
      hideModal(document.getElementById(dismissButton.dataset.gmDismissModal || ''));
      return;
    }
    // The promote modal (data-bs-toggle="modal"/data-bs-dismiss="modal") and the seasonal
    // forecast collapse are handled globally by web/js/bootstrap-shim.js.
  });

  document.addEventListener('click', function (event) {
    var confirmButton = event.target.closest('#sellModalConfirm, #loanModalConfirm, #offerModalConfirm');
    if (!confirmButton) return;
    var formId = confirmButton.id === 'sellModalConfirm' ? 'sellModalForm'
               : confirmButton.id === 'loanModalConfirm' ? 'loanModalForm' : 'offerModalForm';
    var form = document.getElementById(formId);
    if (form) form.submit();
  });
}());
