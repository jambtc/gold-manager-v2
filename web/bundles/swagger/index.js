// Swagger UI init. Spec URL: data-spec-url on #swagger-ui (views/swagger/index.php).
window.addEventListener('load', function () {
    var el = document.getElementById('swagger-ui');
    if (!el || !el.dataset.specUrl || typeof SwaggerUIBundle === 'undefined') return;
    SwaggerUIBundle({
        url: el.dataset.specUrl,
        dom_id: '#swagger-ui',
        presets: [SwaggerUIBundle.presets.apis],
        layout: 'BaseLayout'
    });
});
