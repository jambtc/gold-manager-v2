// Flash messages as SweetAlert2 toasts. Data: JSON block #gm-flash-messages (views/layouts/main.php).
(function () {
    var el = document.getElementById('gm-flash-messages');
    if (!el || typeof Swal === 'undefined') return;
    var msgs;
    try { msgs = JSON.parse(el.textContent || '[]'); } catch (e) { return; }
    if (!Array.isArray(msgs)) return;
    msgs.forEach(function (m, i) {
        setTimeout(function () {
            Swal.fire({
                icon: m.icon,
                text: m.text,
                toast: true,
                position: 'top-end',
                showConfirmButton: false,
                timer: 4000,
                timerProgressBar: true,
                background: 'var(--card-bg)',
                color: '#fff',
                customClass: { popup: 'gm-swal-toast' }
            });
        }, i * 300);
    });
})();
