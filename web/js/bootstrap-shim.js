// This app never loads the real Bootstrap JS bundle (web/css only, via
// yii\bootstrap5\BootstrapAsset) — only its CSS. This shim implements just the
// subset of the Bootstrap 5 JS API this codebase actually calls
// (bootstrap.Modal, plus generic data-bs-toggle="tab|dropdown|collapse" and
// data-bs-dismiss="modal" wiring), so existing idiomatic Bootstrap markup and
// `*.bs.*` event listeners work without every page reinventing vanilla JS.
// If a real Bootstrap bundle is ever added, this steps aside automatically.
(function () {
    'use strict';
    if (!window.bootstrap) window.bootstrap = {};

    function dispatch(el, type, cancelable, relatedTarget) {
        var event = new CustomEvent(type, { bubbles: true, cancelable: !!cancelable });
        event.relatedTarget = relatedTarget || null;
        el.dispatchEvent(event);
        return event;
    }

    // position:fixed is normally viewport-relative, but `backdrop-filter` (used all over
    // this app by .gm-card) establishes its own containing block, same as `transform` would —
    // any dropdown menu left inside one of those ancestors would float at the wrong spot. The
    // menu is reparented to <body> while open and moved back to its original spot on close.
    var dropdownHomes = new WeakMap();
    // While open, the menu is no longer the toggle's nextElementSibling: remember the pair so a
    // second click on the same toggle still finds (and closes) its menu.
    var dropdownMenus = new WeakMap();

    // Pages built with yii\bootstrap5\NavBar (admin and guest header) load the real
    // bootstrap.bundle.js *after* this file, replacing window.bootstrap. Its data-api then owns
    // every data-bs-* click: handling them here too would toggle each widget twice (open, then
    // straight back closed). The real bundle is recognised by Dropdown, which this shim never defines.
    function realBootstrapLoaded() {
        return !!(window.bootstrap && window.bootstrap.Dropdown);
    }

    function closeAllDropdowns() {
        if (realBootstrapLoaded()) return;
        document.querySelectorAll('.dropdown-menu.show').forEach(function (m) {
            m.classList.remove('show');
            m.style.position = '';
            m.style.top = '';
            m.style.right = '';
            m.style.left = '';
            m.style.zIndex = '';
            var home = dropdownHomes.get(m);
            if (home) {
                home.parent.insertBefore(m, home.nextSibling);
                dropdownHomes.delete(m);
            }
        });
    }

    if (!window.bootstrap.Modal) {
        var instances = new WeakMap();

        var GmModal = function (el) {
            if (instances.has(el)) return instances.get(el);
            this.el = el;
            instances.set(el, this);
        };
        GmModal.prototype.show = function (relatedTarget) {
            var el = this.el;
            if (el.classList.contains('show')) return;
            dispatch(el, 'show.bs.modal', false, relatedTarget);
            el.style.display = 'block';
            el.classList.add('show');
            el.removeAttribute('aria-hidden');
            el.setAttribute('aria-modal', 'true');
            document.body.classList.add('modal-open');
            var backdrop = document.createElement('div');
            backdrop.className = 'modal-backdrop fade show';
            backdrop.setAttribute('data-gm-backdrop-for', el.id);
            document.body.appendChild(backdrop);
            dispatch(el, 'shown.bs.modal', false, relatedTarget);
        };
        GmModal.prototype.hide = function () {
            var el = this.el;
            if (!el.classList.contains('show')) return;
            var hideEvent = dispatch(el, 'hide.bs.modal', true);
            if (hideEvent.defaultPrevented) return;
            el.style.display = 'none';
            el.classList.remove('show');
            el.setAttribute('aria-hidden', 'true');
            el.removeAttribute('aria-modal');
            document.body.classList.remove('modal-open');
            document.querySelectorAll('[data-gm-backdrop-for="' + el.id + '"]').forEach(function (b) { b.remove(); });
            dispatch(el, 'hidden.bs.modal');
        };
        GmModal.getOrCreateInstance = function (el) { return el ? new GmModal(el) : null; };
        GmModal.getInstance = function (el) { return (el && instances.get(el)) || null; };
        window.bootstrap.Modal = GmModal;
    }

    function activateTab(tabToggle) {
        var tabSel = tabToggle.getAttribute('data-bs-target');
        var pane = tabSel ? document.querySelector(tabSel) : null;
        if (!pane) return;
        var navList = tabToggle.closest('.nav-tabs, .nav');
        var paneContainer = pane.closest('.tab-content');
        if (navList) navList.querySelectorAll('.nav-link').forEach(function (l) { l.classList.remove('active'); });
        if (paneContainer) paneContainer.querySelectorAll('.tab-pane').forEach(function (p) { p.classList.remove('show', 'active'); });
        tabToggle.classList.add('active');
        pane.classList.add('show', 'active');
    }

    if (!window.bootstrap.Tab) {
        var tabInstances = new WeakMap();
        var GmTab = function (el) {
            if (tabInstances.has(el)) return tabInstances.get(el);
            this.el = el;
            tabInstances.set(el, this);
        };
        GmTab.prototype.show = function () { activateTab(this.el); };
        GmTab.getOrCreateInstance = function (el) { return el ? new GmTab(el) : null; };
        GmTab.getInstance = function (el) { return (el && tabInstances.get(el)) || null; };
        window.bootstrap.Tab = GmTab;
    }

    document.addEventListener('click', function (event) {
        if (realBootstrapLoaded()) return;
        var modalToggle = event.target.closest('[data-bs-toggle="modal"]');
        if (modalToggle) {
            var modalSel = modalToggle.getAttribute('data-bs-target');
            var modalTarget = modalSel ? document.querySelector(modalSel) : null;
            if (modalTarget) {
                event.preventDefault();
                window.bootstrap.Modal.getOrCreateInstance(modalTarget).show(modalToggle);
            }
            return;
        }

        var modalDismiss = event.target.closest('[data-bs-dismiss="modal"]');
        if (modalDismiss) {
            var modalEl = modalDismiss.closest('.modal');
            if (modalEl) {
                event.preventDefault();
                window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            }
            return;
        }

        var tabToggle = event.target.closest('[data-bs-toggle="tab"]');
        if (tabToggle) {
            event.preventDefault();
            activateTab(tabToggle);
            return;
        }

        var collapseToggle = event.target.closest('[data-bs-toggle="collapse"]');
        if (collapseToggle) {
            var collapseSel = collapseToggle.getAttribute('data-bs-target');
            var collapseTarget = collapseSel ? document.querySelector(collapseSel) : null;
            if (collapseTarget) {
                var willShow = !collapseTarget.classList.contains('show');
                dispatch(collapseTarget, willShow ? 'show.bs.collapse' : 'hide.bs.collapse');
                collapseTarget.classList.toggle('show');
                dispatch(collapseTarget, willShow ? 'shown.bs.collapse' : 'hidden.bs.collapse');
            }
            return;
        }

        var dropdownToggle = event.target.closest('[data-bs-toggle="dropdown"]');
        if (dropdownToggle) {
            event.preventDefault();
            event.stopPropagation();
            var menu = dropdownMenus.get(dropdownToggle) || dropdownToggle.nextElementSibling;
            if (!menu || !menu.classList.contains('dropdown-menu')) return;
            dropdownMenus.set(dropdownToggle, menu);
            var wasOpen = menu.classList.contains('show');
            closeAllDropdowns();
            if (!wasOpen) {
                var rect = dropdownToggle.getBoundingClientRect();
                if (!dropdownHomes.has(menu)) {
                    dropdownHomes.set(menu, { parent: menu.parentNode, nextSibling: menu.nextSibling });
                    document.body.appendChild(menu);
                }
                menu.style.position = 'fixed';
                menu.style.top = rect.bottom + 'px';
                menu.style.right = (window.innerWidth - rect.right) + 'px';
                menu.style.left = 'auto';
                menu.style.zIndex = '1050';
                menu.classList.add('show');
            }
            return;
        }

        if (!event.target.closest('.dropdown-menu')) closeAllDropdowns();
    });

    document.addEventListener('scroll', closeAllDropdowns, true);
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') closeAllDropdowns();
    });
})();
