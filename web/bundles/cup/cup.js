document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-cup-season-select]').forEach((select) => {
        select.addEventListener('change', () => select.form?.submit());
    });
});
