<?php

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var string $username */

$displayName = $username !== '' ? $username : (string) $user->username;
?>

<p>Ciao <strong><?= \yii\helpers\Html::encode($displayName) ?></strong>,</p>

<p>La tua richiesta di eliminazione dell'account Gold Manager è stata annullata.</p>

<p>Il tuo account e il tuo club restano attivi, nessuna ulteriore azione è richiesta.</p>

<p>— Gold Manager</p>
