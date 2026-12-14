<?php

/** @var yii\web\View $this */
/** @var app\models\User $user */
/** @var string $resetUrl */
?>

<p>Ciao <strong><?= \yii\helpers\Html::encode($user->username) ?></strong>,</p>

<p>Hai richiesto il reset della password per il tuo account Gold Manager.</p>

<p>
    <a href="<?= \yii\helpers\Html::encode($resetUrl) ?>" style="display:inline-block;padding:.6rem 1.4rem;background:#d4a843;color:#000;text-decoration:none;border-radius:6px;font-weight:700">
        Reimposta password
    </a>
</p>

<p>Oppure copia questo link nel browser:</p>
<p><code><?= \yii\helpers\Html::encode($resetUrl) ?></code></p>

<p>Il link è valido per <strong>1 ora</strong>. Se non hai richiesto il reset, ignora questa email.</p>

<p>— Gold Manager</p>
