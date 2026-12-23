(function () {
    'use strict';

    // data-bs-toggle="tab" è gestito globalmente da web/js/bootstrap-shim.js.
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
            confirmButtonText: root.dataset.confirm,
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
