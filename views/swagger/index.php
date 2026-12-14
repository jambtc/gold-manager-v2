<?php

/** @var yii\web\View $this */
/** @var string $specUrl */

use yii\helpers\Html;
use yii\helpers\Json;

$this->title = 'Swagger UI';
?>
<?= Html::beginForm(['/swagger/generate'], 'post') ?>
    <?= Html::submitButton(Html::encode(Yii::t('app', 'Generate API specification'))) ?>
<?= Html::endForm() ?>
<div id="swagger-ui"></div>

<link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css" />
<script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"></script>
<script>
window.onload = function () {
    SwaggerUIBundle({
        url: <?= Json::htmlEncode($specUrl) ?>,
        dom_id: '#swagger-ui',
        presets: [SwaggerUIBundle.presets.apis],
        layout: 'BaseLayout'
    });
};
</script>

