// Page configuration passed from PHP views without inline executable script:
// <script type="application/json" data-gm-global="GM_NAME">…</script> becomes
// window.GM_NAME before the page bundles that read it run.
(function () {
    'use strict';
    document.querySelectorAll('script[type="application/json"][data-gm-global]').forEach(function (node) {
        var name = node.getAttribute('data-gm-global') || '';
        if (!/^GM_[A-Z0-9_]+$/.test(name)) return;
        try {
            window[name] = JSON.parse(node.textContent || 'null');
        } catch (e) {
            // Invalid data block: leave the global unset, the page bundle keeps its defaults.
        }
    });
}());
