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
