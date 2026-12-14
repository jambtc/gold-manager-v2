<?php

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var string $username */
/** @var string $deletionDate */
/** @var string $cancelUrl */
/** @var string $privacyUrl */

$displayName = $username !== '' ? $username : (string) $user->username;
?>

<p>Ciao <strong><?= \yii\helpers\Html::encode($displayName) ?></strong>,</p>

<p>Abbiamo ricevuto la tua richiesta di eliminazione dell'account Gold Manager.</p>

<p>
    L'account sarà eliminato il <strong><?= \yii\helpers\Html::encode($deletionDate) ?></strong>,
    salvo annullamento da parte tua.
</p>

<p>
    <a href="<?= \yii\helpers\Html::encode($cancelUrl) ?>" style="display:inline-block;padding:.6rem 1.4rem;background:#d4a843;color:#000;text-decoration:none;border-radius:6px;font-weight:700">
        Vai al profilo
    </a>
</p>

<p>Puoi annullare la richiesta in qualsiasi momento prima di tale data dalla sezione "Eliminazione account" del tuo profilo.</p>

<p>Per maggiori informazioni, consulta la <a href="<?= \yii\helpers\Html::encode($privacyUrl) ?>">Privacy Policy</a>.</p>

<p>— Gold Manager</p>
