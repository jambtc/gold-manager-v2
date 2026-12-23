// Team creation wait page (views/site/pending.php). Data: data-* on #gm-pending.
(function () {
    const box = document.getElementById('gm-pending');
    if (!box) return;
    const statusUrl  = box.dataset.statusUrl;
    const homeUrl    = box.dataset.homeUrl;
    const readyText  = box.dataset.readyText || '';
    const bar        = document.getElementById('progress-bar');
    const statusText = document.getElementById('status-text');
    const errorBox   = document.getElementById('error-box');

    let messages = [];
    try { messages = JSON.parse(box.dataset.messages || '[]'); } catch (e) { messages = []; }
    let msgIdx   = 0;
    let progress = 10;

    const msgTimer = setInterval(() => {
        if (msgIdx < messages.length) {
            statusText.textContent = messages[msgIdx++];
            progress = Math.min(90, progress + 12);
            bar.style.width = progress + '%';
        }
    }, 1200);

    function poll() {
        fetch(statusUrl, { credentials: 'same-origin' })
            .then(r => r.json())
            .then(data => {
                if (data.ready) {
                    clearInterval(msgTimer);
                    bar.style.width = '100%';
                    statusText.textContent = readyText;
                    setTimeout(() => { window.location.href = homeUrl; }, 600);
                } else if (data.status === 'error') {
                    clearInterval(msgTimer);
                    statusText.textContent = '';
                    errorBox.style.display = 'block';
                } else {
                    setTimeout(poll, 2000);
                }
            })
            .catch(() => setTimeout(poll, 3000));
    }

    setTimeout(poll, 2000);
})();
