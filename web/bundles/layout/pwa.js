(function () {
  'use strict';

  if (!('serviceWorker' in navigator)) return;

  var banner      = document.getElementById('pwa-update-banner');
  var bannerMsg   = document.getElementById('pwa-update-msg');
  var reloadBtn   = document.getElementById('pwa-reload-btn');
  var offlineBanner = document.getElementById('pwa-offline-banner');

  var pendingWorker = null;
  var reloading     = false;
  var modalVisible  = false;

  function isLiveMatch() {
    return window.location.pathname.indexOf('/fixture/live') !== -1 ||
           window.location.search.indexOf('fixture/live') !== -1;
  }

  function showUpdateModal(worker) {
    pendingWorker = worker;
    if (!banner || !bannerMsg) return;
    if (modalVisible || isLiveMatch()) return;

    bannerMsg.textContent = banner.dataset.updateMessage;

    if (reloadBtn) {
      reloadBtn.disabled = false;
      reloadBtn.style.opacity = '1';
      reloadBtn.style.cursor  = 'pointer';
    }

    banner.classList.remove('d-none');
    modalVisible = true;
  }

  function applyUpdate() {
    if (!pendingWorker || reloading || isLiveMatch()) return;
    reloading = true;
    if (pendingWorker.state === 'activated') {
      /* SW already took over (e.g. DevTools "Update on reload" forced skipWaiting) —
         controllerchange will never fire again, so reload directly. */
      window.location.reload();
      return;
    }
    pendingWorker.postMessage({ action: 'skipWaiting' });
    /* Safety net: if controllerchange doesn't fire within 3s, reload anyway */
    setTimeout(function () { if (reloading) window.location.reload(); }, 3000);
  }

  if (reloadBtn) {
    reloadBtn.addEventListener('click', applyUpdate);
  }

  /* Reload exactly once after controller changes (new SW took over) */
  navigator.serviceWorker.addEventListener('controllerchange', function () {
    if (reloading) window.location.reload();
  });

  /* Register and watch for updates */
  navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' }).then(function (reg) {

    if (reg.waiting) {
      showUpdateModal(reg.waiting);
    }

    reg.addEventListener('updatefound', function () {
      var newWorker = reg.installing;
      if (!newWorker) return;
      newWorker.addEventListener('statechange', function () {
        if (newWorker.state === 'installed' && navigator.serviceWorker.controller) {
          showUpdateModal(newWorker);
        }
      });
    });

  }).catch(function () { /* SW registration failed — silent */ });

  /* Online / offline indicator */
  function setOnline(isOnline) {
    if (!offlineBanner) return;
    offlineBanner.classList.toggle('d-none', isOnline);
  }

  window.addEventListener('online',  function () { setOnline(true); });
  window.addEventListener('offline', function () { setOnline(false); });
  setOnline(navigator.onLine);

}());
