(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var dataNode = document.getElementById('orchestrator-schedule-data');
        var rows = dataNode ? JSON.parse(dataNode.textContent || '[]') : [];
        var index = {};
        rows.forEach(function (row) {
            index[String(row.id)] = row;
        });

        var typeSelect = document.getElementById('orch_schedule_type');

        function updateType(type) {
            var isInterval = type === 'interval';
            var isFixed = type === 'daily_at' || type === 'weekly_at';
            var isWeekly = type === 'weekly_at';
            document.getElementById('orch_row_interval').hidden = !isInterval;
            document.getElementById('orch_row_weekday').hidden = !isWeekly;
            document.getElementById('orch_row_hour').hidden = !isFixed;
            document.getElementById('orch_row_minute').hidden = !isFixed;
        }

        if (typeSelect) {
            typeSelect.addEventListener('change', function () {
                updateType(typeSelect.value);
            });
        }

        document.querySelectorAll('[data-orchestrator-edit]').forEach(function (button) {
            button.addEventListener('click', function () {
                var row = index[String(button.dataset.orchestratorEdit)];
                if (!row) {
                    return;
                }
                document.getElementById('orchModalTitle').textContent = row.job_name;
                document.getElementById('orch_id').value = row.id;
                document.getElementById('orch_enabled').checked = String(row.enabled) === '1';
                typeSelect.value = row.schedule_type || 'interval';
                document.getElementById('orch_interval_seconds').value = row.interval_seconds || 300;
                document.getElementById('orch_run_weekday').value = row.run_weekday || 1;
                document.getElementById('orch_run_hour').value = row.run_hour || 0;
                document.getElementById('orch_run_minute').value = row.run_minute || 0;
                document.getElementById('orch_timezone').value = row.timezone || 'Europe/Rome';
                updateType(typeSelect.value);
                bootstrap.Modal.getOrCreateInstance(document.getElementById('orchModal')).show();
            });
        });
    });
}());
