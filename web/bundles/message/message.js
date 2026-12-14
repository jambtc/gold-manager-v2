(function () {
    var thread = document.getElementById('gm-message-thread');
    if (thread) {
        thread.scrollTop = thread.scrollHeight;
    }

    var reportForm = document.getElementById('gm-report-form');
    var reportIdField = document.getElementById('gm-report-id');
    var confirmMessage = thread ? thread.dataset.confirmMessage : '';

    document.querySelectorAll('.gm-report-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var id = btn.dataset.messageId;
            window.gmConfirm(confirmMessage).then(function (ok) {
                if (ok) {
                    reportIdField.value = id;
                    reportForm.submit();
                }
            });
        });
    });
})();
