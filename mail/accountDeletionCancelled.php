<?php

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var string $username */

$displayName = $username !== '' ? $username : (string) $user->username;
?>

<p><?= Yii::t('app', 'Hello {name},', ['name' => '<strong>' . Html::encode($displayName) . '</strong>']) ?></p>

<p><?= Html::encode(Yii::t('app', 'Your request to delete your Gold Manager account has been cancelled.')) ?></p>

<p><?= Html::encode(Yii::t('app', 'Your account and your club stay active; no further action is needed.')) ?></p>

<p>— Gold Manager</p>
