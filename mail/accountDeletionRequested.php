<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var string $username */
/** @var string $deletionDate */
/** @var string $cancelUrl */
/** @var string $privacyUrl */

$displayName = $username !== '' ? $username : (string) $user->username;
?>

<p><?= Yii::t('app', 'Hello {name},', ['name' => '<strong>' . Html::encode($displayName) . '</strong>']) ?></p>

<p><?= Html::encode(Yii::t('app', 'We have received your request to delete your Gold Manager account.')) ?></p>

<p>
    <?= Yii::t('app', 'The account will be deleted on {date}, unless you cancel the request.', [
        'date' => '<strong>' . Html::encode($deletionDate) . '</strong>',
    ]) ?>
</p>

<p>
    <a href="<?= Html::encode($cancelUrl) ?>" style="display:inline-block;padding:.6rem 1.4rem;background:#d4a843;color:#000;text-decoration:none;border-radius:6px;font-weight:700">
        <?= Html::encode(Yii::t('app', 'Go to profile')) ?>
    </a>
</p>

<p><?= Html::encode(Yii::t('app', 'You can cancel the request at any time before that date from the "Account deletion" section of your profile.')) ?></p>

<p><?= Yii::t('app', 'For more information, see the {link}.', [
    'link' => '<a href="' . Html::encode($privacyUrl) . '">' . Html::encode(Yii::t('app', 'Privacy Policy')) . '</a>',
]) ?></p>

<p>— Gold Manager</p>
