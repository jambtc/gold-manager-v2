(function () {
    // 3D scene data (stadium-3d.js reads these globals): from the page's JSON block, not inline JS.
    var sceneData = document.getElementById('stadium-3d-data');
    if (sceneData) {
        try {
            var scene = JSON.parse(sceneData.textContent || '{}') || {};
            window.GM_STADIUM_LEVEL = typeof scene.level === 'number' ? scene.level : parseInt(scene.level, 10);
            window.GM_STADIUM_AMENITIES = scene.amenities;
            window.GM_STADIUM_INFRASTRUCTURE = scene.infrastructure;
        } catch (e) { /* no scene data: stadium-3d.js shows nothing */ }
    }

    // Repair mode buttons: the chosen mode goes into the form's hidden field (after the confirm modal).
    document.querySelectorAll('[data-repair-mode-input]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.dataset.repairModeInput);
            if (input) input.value = btn.dataset.repairMode || '';
        });
    });

    var root = document.getElementById('stadium-root');
    if (!root) return;

    var CAP         = parseInt(root.dataset.capacity, 10)   || 0;
    var REVENUE_MULTIPLIER = parseFloat(root.dataset.revenueMultiplier) || 1;
    var COMP_PRICE  = parseInt(root.dataset.compPrice, 10)  || 0;
    var FRIEND_PRICE = parseInt(root.dataset.friendlyPrice, 10) || 0;
    var numberFormat = new Intl.NumberFormat(root.dataset.locale || document.documentElement.lang);

    function template(source, values) {
        return Object.keys(values).reduce(function (out, key) {
            return out.replaceAll('{' + key + '}', values[key]);
        }, source || '');
    }

    window.updateComp = function (val) {
        val = parseInt(val, 10) || 5;
        document.getElementById('comp-display').textContent = '€' + val;
        var s70 = Math.round(CAP * 0.70);
        document.getElementById('comp-preview').innerHTML = template(root.dataset.compPreviewTemplate, {
            spectators: '<strong style="color:#fff">' + numberFormat.format(s70) + '</strong>',
            revenue: '<strong style="color:var(--gold)">€' + numberFormat.format(Math.round(s70 * val * REVENUE_MULTIPLIER)) + '</strong>'
        });
    };

    window.updateFriendly = function (val) {
        val = parseInt(val, 10) || 0;
        document.getElementById('friendly-display').textContent = '€' + val;
        var normalRef = Math.max(1, COMP_PRICE);
        var ratio     = normalRef / (normalRef + val);
        var spec      = Math.round(CAP * ratio * 0.85);
        var pct       = Math.round(spec / CAP * 100);
        var rev       = spec * val;
        var effect    = pct >= 60
            ? '<span style="color:var(--accent-green)">' + root.dataset.formBonus + '</span>'
            : pct < 20
                ? '<span style="color:var(--accent-red)">' + root.dataset.emptyStadium + '</span>'
                : '';
        document.getElementById('friendly-preview').innerHTML = template(root.dataset.friendlyPreviewTemplate, {
            spectators: '<strong style="color:#fff">' + numberFormat.format(spec) + '</strong>',
            percent: pct + '%',
            revenue: '<strong style="color:var(--accent-blue)">€' + numberFormat.format(rev) + '</strong>'
        }) + (effect ? ' · ' + effect : '');
    };

    var compSlider = document.getElementById('comp-slider');
    if (compSlider) compSlider.addEventListener('input', function () { window.updateComp(this.value); });
    var friendlySlider = document.getElementById('friendly-slider');
    if (friendlySlider) friendlySlider.addEventListener('input', function () { window.updateFriendly(this.value); });

    updateComp(COMP_PRICE);
    updateFriendly(FRIEND_PRICE);
}());
