(function () {
  'use strict';

  if (!('serviceWorker' in navigator)) return;

  var DISMISS_KEY = 'gm-pwa-update-dismissed-version';

  var banner       = document.getElementById('pwa-update-banner');
  var bannerMsg    = document.getElementById('pwa-update-msg');
  var reloadBtn    = document.getElementById('pwa-reload-btn');
  var laterBtn     = document.getElementById('pwa-later-btn');
  var toast        = document.getElementById('pwa-update-toast');
  var toastReloadBtn = document.getElementById('pwa-toast-reload-btn');
  var offlineBanner = document.getElementById('pwa-offline-banner');

  var pendingWorker   = null;
  var pendingVersion  = null;
  var reloading       = false;
  var modalVisible    = false;
  var focusBeforeModal = null;

  function isLiveMatch() {
    return window.location.pathname.indexOf('/fixture/live') !== -1 ||
           window.location.search.indexOf('fixture/live') !== -1;
  }

  /* Issue #85: a key that changes across genuinely different sw.js builds, so the same
     dismissed version does not resurface within this browser session, but a new one does.
     scriptURL never changes in this app (registered as plain '/sw.js'), so the real
     APP_VERSION constant baked into the script is read instead, with scriptURL as a
     fallback if the fetch fails for any reason. */
  function resolvePendingVersion(worker, done) {
    if (typeof fetch !== 'function') { done(worker && worker.scriptURL); return; }
    fetch('/sw.js', { cache: 'no-store' }).then(function (r) { return r.text(); }).then(function (text) {
      var m = /APP_VERSION\s*=\s*['"]([^'"]+)['"]/.exec(text);
      done(m ? m[1] : (worker && worker.scriptURL));
    }).catch(function () {
      done(worker && worker.scriptURL);
    });
  }

  function wasDismissed(versionKey) {
    if (!versionKey) return false;
    try {
      return sessionStorage.getItem(DISMISS_KEY) === versionKey;
    } catch (err) {
      return false;
    }
  }

  function rememberDismissed(versionKey) {
    if (!versionKey) return;
    try {
      sessionStorage.setItem(DISMISS_KEY, versionKey);
    } catch (err) { /* private browsing or storage disabled — the toast is still shown */ }
  }

  function focusableModalElements() {
    return [reloadBtn, laterBtn].filter(function (el) { return el; });
  }

  function onModalKeydown(e) {
    if (e.key === 'Escape' || e.keyCode === 27) {
      e.preventDefault();
      dismissModal();
      return;
    }
    if (e.key !== 'Tab' && e.keyCode !== 9) return;

    var focusable = focusableModalElements();
    if (!focusable.length) return;
    var first = focusable[0];
    var last  = focusable[focusable.length - 1];

    if (e.shiftKey && document.activeElement === first) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault();
      first.focus();
    }
  }

  function openModal() {
    if (!banner || !bannerMsg) return;

    bannerMsg.textContent = banner.dataset.updateMessage;

    if (reloadBtn) {
      reloadBtn.disabled = false;
      reloadBtn.style.opacity = '1';
      reloadBtn.style.cursor  = 'pointer';
    }

    focusBeforeModal = document.activeElement;
    banner.classList.remove('d-none');
    modalVisible = true;
    document.addEventListener('keydown', onModalKeydown, true);
    if (reloadBtn) reloadBtn.focus();
  }

  function closeModal() {
    if (!banner) return;
    banner.classList.add('d-none');
    modalVisible = false;
    document.removeEventListener('keydown', onModalKeydown, true);
    if (focusBeforeModal && typeof focusBeforeModal.focus === 'function') {
      focusBeforeModal.focus();
    }
    focusBeforeModal = null;
  }

  function showToast() {
    if (toast) toast.classList.remove('d-none');
  }

  function dismissModal() {
    closeModal();
    rememberDismissed(pendingVersion);
    showToast();
  }

  function showUpdateModal(worker) {
    pendingWorker = worker;
    if (!banner || !bannerMsg) return;
    if (modalVisible || isLiveMatch()) return;

    resolvePendingVersion(worker, function (versionKey) {
      pendingVersion = versionKey;
      if (wasDismissed(versionKey)) {
        showToast();
        return;
      }
      openModal();
    });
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
  if (toastReloadBtn) {
    toastReloadBtn.addEventListener('click', applyUpdate);
  }
  if (laterBtn) {
    laterBtn.addEventListener('click', dismissModal);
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
