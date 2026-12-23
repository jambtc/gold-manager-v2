// SIP-0305/SIP-0307: toggle dei gruppi con sottomenu nella barra a icone.
(function () {
  var groups = document.querySelectorAll('[data-group]');
  function closeAll() { groups.forEach(function (g) { g.classList.remove('expanded'); }); }
  groups.forEach(function (group) {
    var toggle = group.querySelector('.gm-icon-btn');
    var closeBtn = group.querySelector('[data-close]');
    toggle.addEventListener('click', function (e) {
      e.preventDefault();
      var willOpen = !group.classList.contains('expanded');
      closeAll();
      if (willOpen) group.classList.add('expanded');
    });
    if (closeBtn) closeBtn.addEventListener('click', function (e) {
      e.preventDefault(); e.stopPropagation();
      group.classList.remove('expanded');
    });
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeAll(); });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('[data-group]')) closeAll();
  });
})();

// SIP-0312: stato della bottom nav mobile (inattivo/categorie/gruppo).
// Indipendente dal toggle desktop qui sopra: nessun selettore in comune.
(function () {
  var nav = document.getElementById('gmBottomNav');
  if (!nav) return;
  var main = document.getElementById('gbnMain');
  var mainIcon = document.getElementById('gbnMainIcon');
  var mainLabel = document.getElementById('gbnMainLabel');
  var catButtons = nav.querySelectorAll('[data-mobile-group]');
  var childPanels = nav.querySelectorAll('[data-mobile-children]');

  function showChildren(key) {
    childPanels.forEach(function (panel) {
      panel.classList.toggle('gbn-active', panel.getAttribute('data-mobile-children') === key);
    });
  }

  function setState(state) {
    nav.classList.remove('is-idle', 'is-open', 'is-group');
    nav.classList.add('is-' + state);
    if (state === 'idle') {
      mainIcon.className = 'bi bi-grid-1x2-fill';
      mainLabel.textContent = main.dataset.labelIdle;
      main.setAttribute('aria-label', main.dataset.labelIdle);
    } else if (state === 'open') {
      mainIcon.className = 'bi bi-x-lg';
      mainLabel.textContent = main.dataset.labelOpen;
      main.setAttribute('aria-label', main.dataset.labelOpen);
    } else if (state === 'group') {
      mainIcon.className = 'bi bi-chevron-left';
      mainLabel.textContent = main.dataset.labelBack;
      main.setAttribute('aria-label', main.dataset.labelBack);
    }
  }

  main.addEventListener('click', function () {
    if (nav.classList.contains('is-idle')) setState('open');
    else if (nav.classList.contains('is-open')) setState('idle');
    else if (nav.classList.contains('is-group')) setState('open');
  });

  catButtons.forEach(function (btn) {
    btn.addEventListener('click', function () {
      showChildren(btn.getAttribute('data-mobile-group'));
      setState('group');
    });
  });
})();
