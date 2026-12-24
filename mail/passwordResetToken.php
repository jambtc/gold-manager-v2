<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var string $resetUrl */
?>

<p><?= Yii::t('app', 'Hello {name},', ['name' => '<strong>' . Html::encode($user->username) . '</strong>']) ?></p>

<p><?= Html::encode(Yii::t('app', 'You asked to reset the password of your Gold Manager account.')) ?></p>

<p>
    <a href="<?= Html::encode($resetUrl) ?>" style="display:inline-block;padding:.6rem 1.4rem;background:#d4a843;color:#000;text-decoration:none;border-radius:6px;font-weight:700">
        <?= Html::encode(Yii::t('app', 'Reset password')) ?>
    </a>
</p>

<p><?= Html::encode(Yii::t('app', 'Or copy this link into your browser:')) ?></p>
<p><code><?= Html::encode($resetUrl) ?></code></p>

<p><?= Html::encode(Yii::t('app', 'The link is valid for 1 hour. If you did not ask for a reset, ignore this email.')) ?></p>

<p>— Gold Manager</p>
