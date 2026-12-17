<?php

/** @var yii\web\View $this */
/** @var array $countries */
/** @var array $integrity */
/** @var array<int,array<string,mixed>> $leagueCards */
/** @var array<string,array{label:string,has_teams:bool}> $pending */
/** @var array<int,array{type:string,n:string}> $typeCounts */

use yii\helpers\Html;

$this->title = 'Competitions';

$typeLabels = [
    'league'   => Yii::t('app', 'Leagues'),
    'cup'      => Yii::t('app', 'Cups'),
    'youth'    => Yii::t('app', 'Youth'),
    'friendly' => Yii::t('app', 'Friendlies'),
    'playoff'  => Yii::t('app', 'Playoffs'),
];
?>

<div class="py-4">

    <div class="d-flex align-items-center justify-content-between mb-4">
        <h1 class="h3 fw-black mb-0">
            <i class="bi bi-trophy text-gold me-2"></i><?= Yii::t('app', 'Leagues') ?>
        </h1>
        <?= Html::a('<i class="bi bi-arrow-left"></i> Admin', ['/admin/index'], ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]) ?>
    </div>

    <?php if ($integrity['issues'] || $integrity['missing']): ?>
        <div class="alert alert-warning">
            <?= Html::a(Html::encode(Yii::t('app', 'Leagues to review: {n}. Unassigned clubs: {m}.', [
                'n' => count($integrity['issues']), 'm' => count($integrity['missing']),
            ])), ['/admin/standing-health'], ['class' => 'alert-link']) ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($typeCounts)): ?>
    <!-- Dettaglio competizioni per tipo (admin_test esclusa: competizione di servizio). -->
    <div class="d-flex flex-wrap gap-2 mb-4">
        <?php foreach ($typeCounts as $tc): ?>
            <span class="badge" style="background:rgba(255,255,255,.06);border:1px solid var(--border);color:var(--text-secondary);font-size:.72rem">
                <?= Html::encode($typeLabels[$tc['type']] ?? ucfirst((string) $tc['type'])) ?>:
                <span class="fw-bold text-white"><?= (int) $tc['n'] ?></span>
            </span>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (Yii::$app->session->hasFlash('success')): ?>
        <div class="alert alert-success"><?= Yii::$app->session->getFlash('success') ?></div>
    <?php endif; ?>
    <?php if (Yii::$app->session->hasFlash('error')): ?>
        <div class="alert alert-danger"><?= Yii::$app->session->getFlash('error') ?></div>
    <?php endif; ?>

    <!--
        Lo stato del mondo, tutto insieme. Nasce da un difetto rimasto invisibile per due mesi:
        IT seminata con 29 giornate invece di 30, ogni squadra una partita in meno e casa/fuori
        14/15. Guardando un campionato per volta non si vedeva nulla — la classifica sembrava
        normale. Qui salta all'occhio.
    -->
    <div class="row g-3 mb-4">
        <?php foreach ($leagueCards as $c):
            $pct = $c['rounds'] > 0 ? (int) round($c['rounds_played'] / $c['rounds'] * 100) : 0;
            ?>
        <div class="col-12 col-md-6 col-xl-4">
            <div class="gm-card h-100 p-3" style="border:1px solid var(--border)">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <span class="fw-bold text-white" style="font-size:.9rem">
                        <?= Html::encode($c['country']) ?> · <?= Html::encode($c['name']) ?>
                    </span>
                    <?php if (isset($integrity['issues'][$c['id']])): ?>
                        <?= Html::a(Html::encode(Yii::t('app', 'League integrity alert')), ['/admin/standing-health'], ['class' => 'text-warning']) ?>
                    <?php endif; ?>
                    <?php if (!$c['structural_ok']): ?>
                        <span class="badge" style="background:rgba(239,68,68,.15);color:#fca5a5;border:1px solid rgba(239,68,68,.4);font-size:.6rem"
                              title="<?= Html::encode(Yii::t('app', 'A double round-robin owes {ef} fixtures: this league has {f}. Some teams play fewer matches than others.', [
                                  'ef' => $c['expected'], 'f' => $c['fixtures'],
                              ])) ?>">
                            <i class="bi bi-exclamation-triangle-fill"></i> <?= Yii::t('app', 'Malformed') ?>
                        </span>
                    <?php elseif (!$c['calendar_ok']): ?>
                        <span class="badge" style="background:rgba(245,158,11,.14);color:var(--gold);border:1px solid rgba(245,158,11,.35);font-size:.6rem"
                              title="<?= Html::encode(Yii::t('app', 'All fixtures are there, but they fall on {r} dates instead of {er}: a matchday is split across two days.', [
                                  'r' => $c['rounds'], 'er' => $c['expected_rounds'],
                              ])) ?>">
                            <?= Yii::t('app', 'Split matchday') ?>
                        </span>
                    <?php elseif (!$c['started']): ?>
                        <span class="badge" style="background:rgba(148,163,184,.15);color:#cbd5e1;border:1px solid rgba(148,163,184,.35);font-size:.6rem">
                            <?= Yii::t('app', 'Not started') ?>
                        </span>
                    <?php elseif ($c['live'] > 0): ?>
                        <span class="badge" style="background:rgba(34,197,94,.15);color:#86efac;border:1px solid rgba(34,197,94,.4);font-size:.6rem">
                            ● <?= Yii::t('app', 'Live') ?>
                        </span>
                    <?php endif; ?>
                </div>

                <div class="d-flex align-items-center justify-content-between text-muted-gm mb-1" style="font-size:.72rem">
                    <span><?= Yii::t('app', 'Matchday') ?> <span class="fw-bold text-gold"><?= $c['rounds_played'] ?></span> / <?= $c['rounds'] ?></span>
                    <span><?= $c['teams'] ?> <?= Yii::t('app', 'teams') ?> · <?= Yii::t('app', 'Season') ?> <?= $c['season'] ?></span>
                </div>

                <div style="height:5px;background:rgba(255,255,255,.07);border-radius:3px;overflow:hidden">
                    <div style="height:100%;width:<?= $pct ?>%;background:<?= $c['structural_ok'] ? 'var(--gold)' : '#ef4444' ?>"></div>
                </div>

                <div class="d-flex justify-content-between text-muted-gm mt-2" style="font-size:.7rem">
                    <span><?= Yii::t('app', 'Played') ?>: <span class="text-white"><?= $c['played'] ?></span> · <?= Yii::t('app', 'To play') ?>: <span class="text-white"><?= $c['scheduled'] ?></span></span>
                    <span><?= $c['fixtures'] ?>/<?= $c['expected'] ?></span>
                </div>

                <?php if ($c['next_date']): ?>
                <div class="text-muted-gm mt-1" style="font-size:.68rem">
                    <i class="bi bi-calendar-event me-1"></i>
                    <?= Yii::t('app', 'Next') ?>: <?= Yii::$app->formatter->asDatetime($c['next_date'], 'php:D d/m H:i') ?>
                    <?php if ($c['last_date']): ?>
                        · <?= Yii::t('app', 'Ends') ?>: <?= Yii::$app->formatter->asDate($c['last_date'], 'php:d/m/Y') ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="mt-3">
                    <?= Html::a(
                        '<i class="bi bi-list-ol me-1"></i>' . Yii::t('app', 'View standings'),
                        ['/standing/index', 'competitionId' => $c['id']],
                        ['class' => 'btn btn-outline-gold btn-sm w-100', 'encode' => false]
                    ) ?>
                </div>

                <?php if ($c['scheduled'] > 0 && $c['live'] === 0): ?>
                <!-- SIP-0251: avanzamento rapido dev/test — gioca le prossime giornate di questa lega. -->
                    <?= Html::beginForm(['/admin/play-matchday'], 'post', ['class' => 'input-group input-group-sm mt-2']) ?>
                    <?= Html::hiddenInput('competition_id', $c['id']) ?>
                    <?= Html::dropDownList('mode', 'simulate', [
                        'simulate' => Yii::t('app', 'Simulate'),
                        'zero'     => Yii::t('app', '0-0'),
                    ], ['class' => 'form-select', 'style' => 'max-width:8rem']) ?>
                    <?= Html::input('number', 'count', 1, [
                        'class' => 'form-control', 'min' => 1, 'max' => 60,
                        'style' => 'max-width:4.5rem', 'title' => Yii::t('app', 'Matchdays'),
                    ]) ?>
                    <?= Html::submitButton(
                        '<i class="bi bi-play-fill"></i> ' . Yii::t('app', 'Play'),
                        ['class' => 'btn btn-gold', 'encode' => false]
                    ) ?>
                    <?= Html::endForm() ?>
                <?php endif; ?>

                <?php if (!$c['structural_ok'] && !$c['started']): ?>
                    <?= Html::beginForm(['/admin/repair-league-calendar'], 'post', ['class' => 'mt-2']) ?>
                    <?= Html::hiddenInput('competition_id', $c['id']) ?>
                    <?= Html::submitButton(
                        '<i class="bi bi-wrench-adjustable me-1"></i>' . Yii::t('app', 'Repair calendar'),
                        [
                            'class' => 'btn btn-outline-danger btn-sm w-100',
                            'encode' => false,
                            'data-confirm' => Yii::t('app', 'Add only the missing fixtures to this unstarted league?'),
                        ]
                    ) ?>
                    <?= Html::endForm() ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <?php if (!empty($pending)): ?>
    <h2 class="h6 text-muted-gm text-uppercase mb-3" style="letter-spacing:.06em">
        <?= Yii::t('app', 'Countries still to open') ?>
    </h2>
    <div class="row g-3">
        <?php foreach ($pending as $code => $meta): ?>
        <div class="col-12 col-md-6 col-xl-4">
            <div class="gm-card h-100 p-3 d-flex flex-column justify-content-between"
                 style="border:1px dashed var(--border)">
                <div class="mb-3">
                    <div class="fw-bold text-white mb-1" style="font-size:.9rem">
                        <?= Html::encode($code) ?> · <?= Html::encode($meta['label']) ?>
                    </div>
                    <div class="text-muted-gm" style="font-size:.72rem">
                        <?php if ($meta['has_teams']): ?>
                            <i class="bi bi-exclamation-triangle text-warning me-1"></i>
                            <?= Yii::t('app', 'Teams exist but no league: seeding will refuse. Needs a look.') ?>
                        <?php else: ?>
                            <?= Yii::t('app', 'Serie A, B and C will be created, each 16 teams over 30 matchdays.') ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!$meta['has_teams']): ?>
                    <?= Html::beginForm(['/admin/seed-country'], 'post') ?>
                    <?= Html::hiddenInput('country', $code) ?>
                    <?= Html::submitButton(
                        '<i class="bi bi-play-fill"></i> ' . Yii::t('app', 'Start league'),
                        ['class' => 'btn btn-gold btn-sm w-100', 'encode' => false]
                    ) ?>
                    <?= Html::endForm() ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

</div>
