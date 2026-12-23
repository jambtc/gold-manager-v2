<?php

/** @var yii\web\View $this */
/** @var string $specUrl */

use app\assets\SwaggerAsset;
use yii\helpers\Html;

$this->title = 'Swagger UI';
SwaggerAsset::register($this);
?>
<?= Html::beginForm(['/swagger/generate'], 'post') ?>
    <?= Html::submitButton(Html::encode(Yii::t('app', 'Generate API specification'))) ?>
<?= Html::endForm() ?>
<div id="swagger-ui" data-spec-url="<?= Html::encode($specUrl) ?>"></div>
