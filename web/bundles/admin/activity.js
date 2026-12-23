(function () {
    'use strict';

    const root = document.getElementById('admin-activity');
    if (!root) return;

    const rows = document.getElementById('activity-rows');
    const empty = document.getElementById('activity-empty');
    const count = document.getElementById('activity-count');
    const status = document.getElementById('activity-status');
    const statusLabel = document.getElementById('activity-status-label');
    const lastUpdate = document.getElementById('activity-last-update');
    const pauseButton = document.getElementById('activity-pause');
    const loadOlder = document.getElementById('activity-load-older');
    const filters = {
        category: document.getElementById('activity-category'),
        severity: document.getElementById('activity-severity'),
        team_id: document.getElementById('activity-team'),
        search: document.getElementById('activity-search')
    };
    const categoryLabels = JSON.parse(root.dataset.categoryLabels || '{}');
    const severityLabels = JSON.parse(root.dataset.severityLabels || '{}');

    let cursor = Number(root.dataset.cursor || 0);
    let hasMoreOlder = root.dataset.hasMore === '1';
    let paused = false;
    let busy = false;
    let searchTimer = null;

    function params(extra) {
        const query = new URLSearchParams({
            category: filters.category.value,
            severity: filters.severity.value,
            team_id: filters.team_id.value,
            search: filters.search.value.trim(),
            limit: '100'
        });
        Object.entries(extra || {}).forEach(([key, value]) => {
            if (value !== null && value !== undefined && value !== '') query.set(key, String(value));
        });
        return query;
    }

    function setStatus(mode, label) {
        status.className = 'activity-status is-' + mode;
        statusLabel.textContent = label;
    }

    function cell(className, text) {
        const td = document.createElement('td');
        if (className) td.className = className;
        td.textContent = text || '';
        return td;
    }

    function eventRow(item, highlight) {
        const tr = document.createElement('tr');
        tr.dataset.key = item.key;
        tr.dataset.createdAt = String(item.created_at);
        if (highlight) tr.classList.add('is-new');

        const timeCell = cell('activity-time', new Date(item.created_at * 1000).toLocaleString([], {
            day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit'
        }));

        const typeCell = document.createElement('td');
        const type = document.createElement('span');
        type.className = 'activity-type type-' + item.category;
        type.textContent = item.icon + ' ' + (categoryLabels[item.category] || item.category);
        const severity = document.createElement('span');
        severity.className = 'activity-severity severity-' + item.severity;
        severity.textContent = severityLabels[item.severity] || item.severity;
        typeCell.append(type, severity);

        const copy = document.createElement('td');
        copy.className = 'activity-copy';
        const title = document.createElement('strong');
        title.textContent = item.title;
        copy.appendChild(title);
        if (item.details) {
            const detail = document.createElement('small');
            detail.textContent = item.details;
            copy.appendChild(detail);
        }

        const source = document.createElement('td');
        const code = document.createElement('code');
        code.textContent = item.source;
        source.appendChild(code);

        const linkCell = document.createElement('td');
        linkCell.className = 'activity-link';
        if (item.link_url) {
            const link = document.createElement('a');
            link.href = item.link_url;
            link.title = root.dataset.labelOpen;
            const icon = document.createElement('i');
            icon.className = 'bi bi-arrow-up-right';
            link.appendChild(icon);
            linkCell.appendChild(link);
        }

        tr.append(timeCell, typeCell, copy, cell('', item.team_name || '—'), source, linkCell);
        return tr;
    }

    function knownKeys() {
        return new Set(Array.from(rows.querySelectorAll('tr[data-key]'), row => row.dataset.key));
    }

    function syncMeta() {
        const allRows = rows.querySelectorAll('tr[data-key]');
        count.textContent = String(allRows.length);
        empty.classList.toggle('d-none', allRows.length > 0);
        loadOlder.classList.toggle('d-none', !hasMoreOlder);
        lastUpdate.textContent = new Date().toLocaleTimeString();
    }

    async function request(mode) {
        if (busy || (paused && mode === 'poll')) return;
        busy = true;
        try {
            const extra = {};
            if (mode === 'poll' && cursor > 0) extra.after = cursor;
            if (mode === 'older') {
                const timestamps = Array.from(rows.querySelectorAll('tr[data-created-at]'), row => Number(row.dataset.createdAt));
                if (timestamps.length) extra.before = Math.min(...timestamps);
            }
            const response = await fetch(root.dataset.feedUrl + '?' + params(extra), {
                headers: {'Accept': 'application/json'},
                credentials: 'same-origin'
            });
            if (!response.ok) throw new Error('HTTP ' + response.status);
            const payload = await response.json();
            const items = Array.isArray(payload.items) ? payload.items : [];

            if (mode === 'replace') {
                rows.replaceChildren(...items.map(item => eventRow(item, false)));
                cursor = Number(payload.cursor || 0);
                hasMoreOlder = Boolean(payload.has_more);
            } else {
                const known = knownKeys();
                const fresh = items.filter(item => !known.has(item.key));
                if (mode === 'poll') {
                    fresh.slice().reverse().forEach(item => rows.prepend(eventRow(item, true)));
                    if (fresh.length) cursor = Math.max(cursor, ...fresh.map(item => Number(item.created_at)));
                } else {
                    fresh.forEach(item => rows.appendChild(eventRow(item, false)));
                    hasMoreOlder = Boolean(payload.has_more);
                }
            }

            setStatus(paused ? 'paused' : 'live', paused ? root.dataset.labelPaused : root.dataset.labelLive);
            syncMeta();
        } catch (error) {
            setStatus('error', root.dataset.labelError);
        } finally {
            busy = false;
        }
    }

    Object.values(filters).forEach(control => {
        if (control === filters.search) {
            control.addEventListener('input', () => {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(() => request('replace'), 300);
            });
        } else {
            control.addEventListener('change', () => request('replace'));
        }
    });

    pauseButton.addEventListener('click', () => {
        paused = !paused;
        pauseButton.querySelector('i').className = paused ? 'bi bi-play-fill' : 'bi bi-pause-fill';
        pauseButton.querySelector('span').textContent = paused ? root.dataset.labelResume : root.dataset.labelPause;
        setStatus(paused ? 'paused' : 'live', paused ? root.dataset.labelPaused : root.dataset.labelLive);
        if (!paused) request('poll');
    });
    loadOlder.addEventListener('click', () => request('older'));
    window.setInterval(() => request('poll'), 3000);
})();
