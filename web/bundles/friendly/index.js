(function () {
    'use strict';

    // data-bs-toggle="tab" è gestito globalmente da web/js/bootstrap-shim.js.

    // Country / tier filters: reload the page with the chosen value, keeping the other one.
    document.addEventListener('change', function (event) {
        var select = event.target.closest ? event.target.closest('.js-friendly-filter') : null;
        var box = document.getElementById('friendly-filters');
        if (!select || !box) return;
        var country = select.dataset.filter === 'country' ? select.value : box.dataset.country;
        var tier = select.dataset.filter === 'tier' ? select.value : box.dataset.tier;
        window.location.href = box.dataset.baseUrl + '?country=' + encodeURIComponent(country) + '&tier=' + encodeURIComponent(tier);
    });
    document.addEventListener('click', function (event) {
        var button = event.target.closest('.js-friendly-challenge');
        if (!button) return;

        var form = button.closest('form');
        var root = document.getElementById('friendly-page');
        if (!form || !root) return;

        event.preventDefault();
        if (!window.Swal) {
            form.submit();
            return;
        }

        window.Swal.fire({
            title: root.dataset.modeTitle,
            text: button.dataset.opponent,
            input: 'radio',
            inputOptions: {
                0: root.dataset.modeRegular,
                1: root.dataset.modeDecisive
            },
            inputValue: '0',
            showCancelButton: true,
            confirmButtonText: root.dataset.sendLabel,
            cancelButtonText: root.dataset.cancel,
            confirmButtonColor: '#f59e0b',
            background: '#172033',
            color: '#f8fafc',
            customClass: {
                popup: 'gm-friendly-format-modal'
            },
            inputValidator: function (value) {
                return value === '0' || value === '1' ? undefined : root.dataset.modeRequired;
            }
        }).then(function (result) {
            if (!result.isConfirmed) return;
            var input = form.querySelector('[name="play_to_penalties"]');
            if (input) input.value = result.value;
            form.submit();
        });
    });
}());
