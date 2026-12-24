<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var string $username */
/** @var string $deletionDate */
/** @var string $loginUrl */
/** @var string $privacyUrl */

$displayName = $username !== '' ? $username : (string) $user->username;
?>

<p><?= Yii::t('app', 'Hello {name},', ['name' => '<strong>' . Html::encode($displayName) . '</strong>']) ?></p>

<p><?= Html::encode(Yii::t('app', 'Your Gold Manager account has been inactive for a long time.')) ?></p>

<p>
    <?= Yii::t('app', 'If you do not log in by {date}, the account will be deleted automatically.', [
        'date' => '<strong>' . Html::encode($deletionDate) . '</strong>',
    ]) ?>
</p>

<p>
    <a href="<?= Html::encode($loginUrl) ?>" style="display:inline-block;padding:.6rem 1.4rem;background:#d4a843;color:#000;text-decoration:none;border-radius:6px;font-weight:700">
        <?= Html::encode(Yii::t('app', 'Log in now')) ?>
    </a>
</p>

<p><?= Html::encode(Yii::t('app', 'Just log in to cancel the deletion: your club and your data will stay safe.')) ?></p>

<p><?= Yii::t('app', 'For more information on data retention, see the {link}.', [
    'link' => '<a href="' . Html::encode($privacyUrl) . '">' . Html::encode(Yii::t('app', 'Privacy Policy')) . '</a>',
]) ?></p>

<p>— Gold Manager</p>
