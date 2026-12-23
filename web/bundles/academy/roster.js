// Il menu 3 puntini (data-bs-toggle="dropdown") e il modale di promozione
// (data-bs-toggle="modal") sono gestiti globalmente da web/js/bootstrap-shim.js
// (Bootstrap vero non e' incluso nelle pagine manager, solo il suo CSS). Qui
// resta solo la logica specifica: popolare il modale quando si apre.
document.getElementById('promoteModal')?.addEventListener('show.bs.modal', function (e) {
    const btn = e.relatedTarget;
    document.getElementById('pm-name').textContent = btn.dataset.name;
    document.getElementById('pm-pos').textContent = btn.dataset.pos;
    document.getElementById('pm-ovr').textContent = btn.dataset.ovr;
    document.getElementById('pm-salary').textContent = parseInt(btn.dataset.salary, 10).toLocaleString('it-IT');
    document.getElementById('pm-fee').textContent = parseInt(btn.dataset.fee, 10).toLocaleString('it-IT');
    document.getElementById('pm-confirm-btn').dataset.formId = btn.dataset.formId;
    document.getElementById('pm-low-ovr-warning')?.classList.toggle('d-none', btn.dataset.lowOvr !== '1');
});

document.getElementById('pm-confirm-btn')?.addEventListener('click', function () {
    const frmId = this.dataset.formId;
    if (frmId) document.getElementById(frmId)?.submit();
});
