(function () {
    'use strict';
    const root = document.querySelector('[data-matchday-config]');
    if (!root) return;
    const config = JSON.parse(root.dataset.matchdayConfig);
    const rows = new Map(Array.from(root.querySelectorAll('[data-fixture-id]'), row => [Number(row.dataset.fixtureId), row]));
    root.querySelectorAll('tr[data-row-href]').forEach(row => { row.onclick = () => { window.location.href = row.dataset.rowHref; }; });
    root.querySelector('select[data-season-url]')?.addEventListener('change', event => {
        window.location.href = event.target.dataset.seasonUrl + '?season=' + event.target.value;
    });
    const previous = new Map();
    const labels = config.labels;
    let version = 0, timer = null, pending = null, generation = 0, failures = 0, baseline = false, stopped = false, serverOffset = 0;

    function node(tag, className, text) {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = text;
        return element;
    }
    function anchor(text, url, className, icon, title) {
        const link = node('a', className, text);
        const parsed = new URL(url, location.href);
        if (parsed.origin !== location.origin || !parsed.pathname.startsWith('/fixture/')) return link;
        link.href = parsed.href;
        if (title) link.title = title;
        if (icon) link.prepend(node('i', 'bi ' + icon, ''));
        link.addEventListener('click', event => event.stopPropagation());
        return link;
    }
    function pulse(element, name) {
        element.classList.remove(name);
        void element.offsetWidth;
        element.classList.add(name);
    }
    function apply(snapshot, animate) {
        if (!Number.isSafeInteger(snapshot.version) || snapshot.version <= version || !Array.isArray(snapshot.fixtures)) return false;
        if (snapshot.fixtures.some(match => !match || !Number.isInteger(match.id) || ![0, 1, 2].includes(match.status) ||
            !Number.isInteger(match.home_score) || match.home_score < 0 || !Number.isInteger(match.away_score) || match.away_score < 0 ||
            !Number.isInteger(match.match_date) || typeof match.clock !== 'string' || typeof match.penalties !== 'string' ||
            typeof match.url !== 'string' || typeof match.replay_url !== 'string' || typeof match.open_live !== 'boolean')) return false;
        version = snapshot.version;
        if (Number.isInteger(snapshot.server_time)) serverOffset = snapshot.server_time * 1000 - Date.now();
        const announcements = [];
        for (const match of snapshot.fixtures) {
            const row = rows.get(match.id);
            if (!row || ![0, 1, 2].includes(match.status)) continue;
            const old = previous.get(match.id);
            const changed = old && old.status !== 0 && match.status !== 0 &&
                (old.home_score !== match.home_score || old.away_score !== match.away_score);
            const result = row.querySelector('.matchday-result');
            let score = result.querySelector('.matchday-score');
            if (!score) {
                result.replaceChildren(node('span', 'matchday-score', ''), node('span', 'matchday-penalties', ''));
                score = result.querySelector('.matchday-score');
            }
            score.textContent = match.status === 0 ? 'vs' : match.home_score + '\u2013' + match.away_score;
            let penalties = result.querySelector('.matchday-penalties');
            if (!penalties) {
                penalties = node('span', 'matchday-penalties', '');
                result.append(penalties);
            }
            penalties.textContent = match.penalties;
            const status = row.querySelector('.matchday-status');
            status.replaceChildren(node('span', match.status === 1 ? 'badge bg-danger' : match.status === 2 ? 'badge bg-secondary' : 'text-muted-gm',
                match.status === 1 ? labels.live : match.status === 2 ? labels.finished : labels.scheduled),
                node('span', 'matchday-clock', match.clock));
            if (!old || old.status !== match.status || old.open_live !== match.open_live) {
                const actions = row.querySelector('.matchday-actions');
                if (match.status === 2) {
                    const group = node('div', 'd-flex gap-1 justify-content-end', '');
                    group.append(anchor(labels.report, match.url, 'btn btn-outline-secondary btn-sm'),
                        anchor('', match.replay_url, 'btn btn-outline-gold btn-sm', 'bi-play-circle', labels.replay));
                    actions.replaceChildren(group);
                } else {
                    actions.replaceChildren(anchor(match.open_live ? labels.live : labels.details, match.url,
                        match.open_live ? 'btn btn-danger btn-sm' : 'btn btn-outline-secondary btn-sm', match.open_live ? 'bi-broadcast' : null));
                }
                row.onclick = () => {
                    const parsed = new URL(match.url, location.href);
                    if (parsed.origin === location.origin && parsed.pathname.startsWith('/fixture/')) location.href = parsed.href;
                };
            }
            if (animate && changed) {
                if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                    pulse(score, 'score-changed');
                    pulse(row, 'goal-changed');
                }
                announcements.push(row.dataset.homeName + ' ' + score.textContent + ' ' + row.dataset.awayName);
            }
            previous.set(match.id, match);
        }
        if (announcements.length) root.querySelector('.matchday-announcement').textContent = announcements.join('. ');
        return true;
    }
    function delay() {
        const matches = Array.from(previous.values());
        if (!matches.length || matches.every(match => match.status === 2)) return null;
        const near = matches.some(match => match.status === 1 || (match.status === 0 && match.match_date * 1000 <= Date.now() + serverOffset + 900000));
        return Math.min(60000, (near ? 5000 : 30000) * Math.pow(2, failures)) + Math.random() * 500;
    }
    function schedule() {
        clearTimeout(timer);
        const wait = delay();
        if (!stopped && !document.hidden && wait !== null) timer = setTimeout(poll, wait);
    }
    async function poll() {
        if (pending || stopped || document.hidden) return;
        const ownGeneration = generation;
        const controller = new AbortController();
        pending = controller;
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(config.url, { credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if ([401, 403].includes(response.status)) { stopped = true; return; }
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw new Error('Invalid scoreboard response');
            const snapshot = await response.json();
            if (ownGeneration !== generation) return;
            if (!apply(snapshot, !baseline)) throw new Error('Stale scoreboard response');
            baseline = false;
            failures = 0;
        } catch (_) {
            if (ownGeneration === generation) { failures = Math.min(4, failures + 1); baseline = true; }
        } finally {
            clearTimeout(timeout);
            if (pending === controller) pending = null;
            if (ownGeneration === generation) schedule();
            else if (!document.hidden && !stopped) poll();
        }
    }
    root.addEventListener('animationend', event => {
        if (event.animationName === 'matchday-score-pulse') event.target.classList.remove('score-changed');
        if (event.animationName === 'matchday-row-pulse') event.target.closest('tr')?.classList.remove('goal-changed');
    });
    document.addEventListener('visibilitychange', () => {
        generation++;
        baseline = true;
        clearTimeout(timer);
        if (document.hidden) pending?.abort();
        else poll();
    });
    window.addEventListener('pagehide', () => { stopped = true; generation++; clearTimeout(timer); pending?.abort(); });
    window.addEventListener('pageshow', event => {
        if (event.persisted) { stopped = false; baseline = true; poll(); }
    });
    apply(config.snapshot, false);
    schedule();
}());
