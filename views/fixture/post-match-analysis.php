<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var string $side */
/** @var array<string,mixed> $analysis */
/** @var app\models\FixtureOpponentAnalysis|null $request */

use app\models\FixtureOpponentAnalysis;
use app\components\PostMatchAnalysisService;
use yii\helpers\Html;

$this->title = Yii::t('app', 'Post-match analysis');

$assistant = $analysis['assistant'] ?? [];
$facts = $analysis['facts'] ?? [];
$tier = (int) ($assistant['detail_tier'] ?? 0);

// Youth matches have no assistant-coach LLM debrief: the whole on-demand read is hidden.
$isYouth = $fixture->competition?->type === 'youth';

// Prefer the persisted AI narrative once ready.
$aiNarrative = '';
$aiStatus = $request ? (string) $request->ai_status : FixtureOpponentAnalysis::STATUS_IDLE;
if ($request && $aiStatus === FixtureOpponentAnalysis::STATUS_READY && $request->ai_payload) {
    $payload = json_decode((string) $request->ai_payload, true);
    if (PostMatchAnalysisService::hasCurrentStatistics((string) $request->ai_payload)) {
        $aiNarrative = trim((string) ($payload['llm']['narrative'] ?? ''));
    }
}
?>

<div class="container py-4" style="max-width:820px">
    <h1 class="h4 fw-black text-white mb-1"><i class="bi bi-clipboard-data text-gold me-2"></i><?= Html::encode($this->title) ?></h1>
    <p class="text-muted-gm mb-3">
        <?= Html::encode($fixture->homeTeam->name) ?> <?= (int) $fixture->home_score ?>–<?= (int) $fixture->away_score ?> <?= Html::encode($fixture->awayTeam->name) ?>
    </p>

    <div class="gm-card mb-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="h6 fw-bold text-white mb-0"><i class="bi bi-person-vcard text-gold me-2"></i><?= Yii::t('app', 'Assistant coach') ?></h2>
            <?php if (!empty($assistant['present'])): ?>
                <span class="text-muted-gm small"><?= Html::encode((string) $assistant['name']) ?> · <?= Yii::t('app', 'Tier {t}', ['t' => $tier]) ?></span>
            <?php else: ?>
                <span class="badge bg-dark text-gold"><?= Yii::t('app', 'No assistant coach') ?></span>
            <?php endif; ?>
        </div>
        <p class="text-white mb-0" style="line-height:1.5"><?= Html::encode((string) ($analysis['summary'] ?? '')) ?></p>
    </div>

    <div class="gm-card mb-3">
        <h2 class="h6 fw-bold text-white mb-3"><i class="bi bi-bar-chart text-gold me-2"></i><?= Yii::t('app', 'Match facts') ?></h2>
        <?php
        // The facts come from OUR point of view (mine/opp). Here they're re-projected onto the
        // real home/away sides so the numbers read like a scoreboard, and each row highlights
        // its better value — that is how a "we dominated midfield but lost" match becomes legible.
        $userIsHome = ($side === 'home');
        $pct = (int) ($facts['possession'] ?? 0);
        // Each row: label, our value, their value.
        $rows = [
            [Yii::t('app', 'Possession'),   $pct . '%',                          (100 - $pct) . '%'],
            [Yii::t('app', 'Attempts'),     (int) ($facts['shots'] ?? 0),            (int) ($facts['opp_shots'] ?? 0)],
            [Yii::t('app', 'On target'),    (int) ($facts['shots_on_target'] ?? 0),  (int) ($facts['opp_shots_on_target'] ?? 0)],
            [Yii::t('app', 'Near misses'),  (int) ($facts['near_misses'] ?? 0),      (int) ($facts['opp_near_misses'] ?? 0)],
            [Yii::t('app', 'Midfield duels'), $facts['midfield_wins'] ?? '-',  $facts['opp_midfield'] ?? '-'],
            [Yii::t('app', 'Keeper saves'), (int) ($facts['saves_made'] ?? 0),       (int) ($facts['saves_conceded'] ?? 0)],
            [Yii::t('app', 'Attacking moves'), (int) ($facts['attacks'] ?? 0),       (int) ($facts['opp_attacks'] ?? 0)],
        ];
        $num = static fn($v): float => (float) rtrim((string) $v, '%');
        ?>
        <table class="table-gm w-100 mb-0" style="font-size:.85rem">
            <thead>
                <tr>
                    <th class="text-end" style="width:38%"><?= Html::encode($fixture->homeTeam->name) ?><?= $userIsHome ? ' <span class="text-gold">●</span>' : '' ?></th>
                    <th class="text-center text-muted-gm" style="font-size:.7rem"><?= (int) $fixture->home_score ?>–<?= (int) $fixture->away_score ?></th>
                    <th class="text-start" style="width:38%"><?= !$userIsHome ? '<span class="text-gold">●</span> ' : '' ?><?= Html::encode($fixture->awayTeam->name) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as [$label, $mine, $opp]):
                    $homeVal = $userIsHome ? $mine : $opp;
                    $awayVal = $userIsHome ? $opp : $mine;
                    $homeBetter = $num($homeVal) > $num($awayVal);
                    $awayBetter = $num($awayVal) > $num($homeVal);
                ?>
                <tr>
                    <td class="text-end <?= $homeBetter ? 'fw-bold text-gold' : 'text-white' ?>"><?= Html::encode((string) $homeVal) ?></td>
                    <td class="text-center text-muted-gm" style="font-size:.72rem"><?= Html::encode($label) ?></td>
                    <td class="text-start <?= $awayBetter ? 'fw-bold text-gold' : 'text-white' ?>"><?= Html::encode((string) $awayVal) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if (!$isYouth): ?>
    <div class="gm-card mb-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="h6 fw-bold text-white mb-0"><i class="bi bi-robot text-gold me-2"></i><?= Yii::t('app', 'Assistant coach — detailed read') ?></h2>
            <?php if ($aiStatus === FixtureOpponentAnalysis::STATUS_PENDING): ?>
                <span class="badge bg-dark text-gold"><?= Yii::t('app', 'In queue…') ?></span>
            <?php endif; ?>
        </div>

        <?php if ($aiNarrative !== ''): ?>
            <p class="text-white mb-3" style="line-height:1.55"><?= nl2br(Html::encode($aiNarrative)) ?></p>
        <?php elseif ($aiStatus === FixtureOpponentAnalysis::STATUS_PENDING): ?>
            <p class="text-muted-gm mb-3" style="font-size:.85rem"><?= Yii::t('app', 'The assistant coach is reviewing the match. You will get a notification when the report is ready.') ?></p>
        <?php elseif ($aiStatus === FixtureOpponentAnalysis::STATUS_FAILED): ?>
            <p class="text-muted-gm mb-3" style="font-size:.85rem"><?= Yii::t('app', 'Assistant Coach not available right now.') ?></p>
        <?php else: ?>
            <p class="text-muted-gm mb-3" style="font-size:.85rem"><?= Yii::t('app', 'Request a detailed reading of the match from your assistant coach.') ?></p>
        <?php endif; ?>

        <?php
        // Allow replacing obsolete statistics, not regenerating an already current report.
        $canAsk = !empty($assistant['present'])
            && $aiStatus !== FixtureOpponentAnalysis::STATUS_PENDING
            && ($aiStatus !== FixtureOpponentAnalysis::STATUS_READY
                || !PostMatchAnalysisService::hasCurrentStatistics($request?->ai_payload));
        ?>
        <?php if ($canAsk): ?>
            <?= Html::beginForm(['request-post-match-analysis', 'id' => $fixture->id], 'post') ?>
                <?= Html::hiddenInput('side', $side) ?>
                <?= Html::submitButton(
                    '<i class="bi bi-stars me-1"></i>' . Yii::t('app', 'Ask the assistant coach'),
                    ['class' => 'btn btn-outline-gold btn-sm', 'encode' => false]
                ) ?>
            <?= Html::endForm() ?>
        <?php elseif (empty($assistant['present'])): ?>
            <p class="text-muted-gm mb-0" style="font-size:.8rem"><?= Yii::t('app', 'Hire an Assistant Coach to unlock the post-match read.') ?></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="text-center">
        <?= Html::a('← ' . Yii::t('app', 'Back to match report'), ['view', 'id' => $fixture->id], ['class' => 'btn btn-outline-gold btn-sm']) ?>
    </div>
</div>
