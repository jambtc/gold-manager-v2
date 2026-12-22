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
