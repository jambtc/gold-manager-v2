<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Team $team */
/** @var app\models\AcademyScoutRequest[] $pendingRequests */
/** @var array<int,array{request:app\models\AcademyScoutRequest,index:int,candidate:array<string,mixed>}> $selectedCandidates */
/** @var array<int,array{request:app\models\AcademyScoutRequest,index:int,candidate:array<string,mixed>}> $candidateRows */
/** @var int $candidateTotal */
/** @var int $candidatePage */
/** @var int $candidatePages */
/** @var string $position */
/** @var int $minOverall */
/** @var int $minPotential */
/** @var int $scoutEfficiency */
/** @var int $scoutTier */

use app\assets\AcademyScoutingAsset;
use app\components\FormatHelper;
use app\components\UiIconHelper;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Youth Scouting');
$this->params['breadcrumbs'][] = $this->title;
AcademyScoutingAsset::register($this);

$positions = [
    '' => Yii::t('app', 'All roles'),
    'GK' => Yii::t('app', 'Goalkeeper'),
    'DF' => Yii::t('app', 'Defender'),
    'MF' => Yii::t('app', 'Midfielder'),
    'WG' => Yii::t('app', 'Winger'),
    'FW' => Yii::t('app', 'Forward'),
];
$pagerUrl = static fn(int $page): string => Url::to([
    '/academy/scouting',
    'position' => $position,
    'min_ovr' => $minOverall,
    'min_potential' => $minPotential,
    'candidate-page' => $page,
]);
$defaultFundAmount = max(1, min(10000, (int) $team->budget));
?>

<div class="academy-scouting py-2">
    <header class="academy-scouting-header mb-4">
        <div>
            <h1 class="h3 fw-black mb-1"><i class="bi bi-mortarboard text-gold me-2"></i><?= Yii::t('app', 'Youth Scouting') ?></h1>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Generated academy pool. Expired candidates are permanently removed.') ?></p>
        </div>
        <div class="academy-scouting-summary">
            <span><?= Yii::t('app', 'Academy budget') ?> <strong>€<?= number_format((int) $team->academy_budget, 0, ',', '.') ?></strong></span>
            <span><?= Yii::t('app', 'Scout') ?> <strong><?= Yii::t('app', 'Tier {n}', ['n' => $scoutTier]) ?> · <?= $scoutEfficiency ?></strong></span>
            <?= Html::a(Yii::t('app', 'Academy'), ['/academy/index'], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
        </div>
    </header>

    <?php // SIP-0307 lotto 3: rarely used tools (fund academy, paid pool generation) become a compact bar. ?>
    <section class="academy-scouting-tools mb-4">
        <div class="academy-tool-block">
            <h2><i class="bi bi-cash-coin"></i><?= Yii::t('app', 'Fund academy') ?></h2>
            <?= Html::beginForm(['/academy/fund-academy'], 'post', [
                'id' => 'academy-fund-form',
                'class' => 'academy-inline-form',
                'data-fund-confirm-prefix' => Yii::t('app', 'Transfer'),
                'data-fund-confirm-suffix' => Yii::t('app', 'from club budget to academy budget?'),
                'data-invalid-amount' => Yii::t('app', 'Invalid amount.'),
            ]) ?>
                <input type="number" name="amount" min="1" step="1000" max="<?= (int) $team->budget ?>" value="<?= $defaultFundAmount ?>" class="form-control form-control-sm" aria-label="<?= Html::encode(Yii::t('app', 'Amount to transfer')) ?>">
                <button type="button" class="btn btn-outline-secondary btn-sm js-academy-fund" <?= (int) $team->budget <= 0 ? 'disabled aria-describedby="academy-fund-empty-reason"' : '' ?>><?= Yii::t('app', 'Transfer') ?></button>
            <?= Html::endForm() ?>
            <?php if ((int) $team->budget <= 0): ?>
                <small id="academy-fund-empty-reason" class="academy-budget-reason"><?= Yii::t('app', 'Club budget is empty.') ?></small>
            <?php endif; ?>
            <small><?= Yii::t('app', 'Club budget') ?>: €<?= number_format((int) $team->budget, 0, ',', '.') ?></small>
        </div>

        <div class="academy-tool-block">
            <h2><i class="bi bi-stars"></i><?= Yii::t('app', 'Generate candidate pool') ?></h2>
            <?php if ($pendingRequests !== []): ?>
                <span class="text-warning"><i class="bi bi-hourglass-split me-1"></i><?= Yii::t('app', 'A scout request is already in progress.') ?></span>
            <?php else: ?>
                <?= Html::beginForm(['/academy/request-scout'], 'post', ['class' => 'academy-inline-form', 'data-academy-budget' => (int) $team->academy_budget]) ?>
                    <?= Html::dropDownList('budget', '10000', [10000 => '€10.000', 25000 => '€25.000', 50000 => '€50.000'], ['class' => 'form-select form-select-sm js-scout-budget', 'aria-label' => Yii::t('app', 'Scout budget')]) ?>
                    <?= Html::dropDownList('position', '', $positions, ['class' => 'form-select form-select-sm', 'aria-label' => Yii::t('app', 'Scout role')]) ?>
                    <button type="submit" class="btn btn-gold btn-sm js-scout-submit" aria-describedby="academy-scout-budget-reason"><?= Yii::t('app', 'Send scout') ?></button>
                <?= Html::endForm() ?>
                <small id="academy-scout-budget-reason" class="academy-budget-reason" data-template="<?= Html::encode(Yii::t('app', 'Academy budget too low: €{amount} needed')) ?>" hidden></small>
            <?php endif; ?>
            <small><?= Yii::t('app', 'Results arrive within 8 hours.') ?></small>
        </div>
    </section>

    <?php if ($pendingRequests !== []): ?>
        <section class="academy-pending mb-4">
            <h2 class="visually-hidden"><?= Yii::t('app', 'Scouting in progress') ?></h2>
            <div class="academy-pending-list">
                <?php foreach ($pendingRequests as $request): ?>
                    <div>
                        <strong><i class="bi bi-hourglass-split text-gold me-2"></i><?= Yii::t('app', 'Request') ?> #<?= (int) $request->id ?></strong>
                        <span><?= Yii::t('app', 'Budget spent') ?> €<?= number_format((int) $request->budget_spent, 0, ',', '.') ?></span>
                        <span><?= Yii::t('app', 'Ready at') ?> <?= Yii::$app->formatter->asDatetime((int) $request->ready_at, 'php:d/m/Y H:i') ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($selectedCandidates !== []): ?>
        <?php // SIP-0307 lotto 3: AI selections expire with their request, so they are the dominant zone. ?>
        <section class="academy-today mb-4">
            <h2 class="academy-today-title"><i class="bi bi-stars me-2"></i><?= Yii::t('app', 'Scout selections') ?></h2>
            <div class="academy-ai-picks">
                <?php foreach ($selectedCandidates as $row): $candidate = $row['candidate']; $request = $row['request']; ?>
                    <?php
                    $aiPros = (array) ($candidate['ai_pros'] ?? []);
                    $aiCons = (array) ($candidate['ai_cons'] ?? []);
                    ?>
                    <article>
                        <span class="academy-ai-rank">#<?= (int) ($candidate['ai_rank'] ?? 0) ?></span>
                        <div>
                            <h3 class="academy-pick-name"><?= Html::encode((string) ($candidate['name'] ?? '')) ?></h3>
                            <div class="academy-pick-sub"><?= Html::encode((string) ($candidate['position'] ?? '')) ?> · OVR <?= (int) ($candidate['natural_overall'] ?? 0) ?> · POT <?= (int) ($candidate['potential'] ?? 0) ?> · <?= Yii::t('app', 'AI score') ?> <?= (int) ($candidate['ai_score'] ?? 0) ?></div>
                            <p><?= Html::encode((string) ($candidate['ai_reason'] ?? '')) ?></p>
                            <?php if ($aiPros !== [] || $aiCons !== []): ?>
                                <div class="academy-badges">
                                    <?php foreach ($aiPros as $pro): ?><span class="academy-badge academy-pro"><?= Html::encode((string) $pro) ?></span><?php endforeach; ?>
                                    <?php foreach ($aiCons as $con): ?><span class="academy-badge academy-con"><?= Html::encode((string) $con) ?></span><?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <div class="academy-expiry" title="<?= Html::encode(Yii::$app->formatter->asDatetime((int) $request->expires_at, 'php:d/m/Y H:i')) ?>">
                                <i class="bi bi-clock"></i>
                                <span><?= Yii::t('app', 'Expiry') ?>:</span>
                                <strong class="academy-countdown" data-expires-at="<?= (int) $request->expires_at ?>" data-expired-label="<?= Html::encode(Yii::t('app', 'Expired')) ?>">--</strong>
                            </div>
                        </div>
                        <div class="academy-pick-actions">
                            <?= Html::beginForm(['/academy/sign-talent', 'requestId' => (int) $request->id, 'index' => (int) $row['index']], 'post') ?>
                                <button type="submit" class="btn btn-gold btn-sm"><i class="bi bi-check2 me-1"></i><?= Yii::t('app', 'Sign') ?></button>
                            <?= Html::endForm() ?>
                            <?= Html::beginForm(['/academy/dismiss-candidate', 'requestId' => (int) $request->id, 'index' => (int) $row['index']], 'post') ?>
                                <button type="submit" class="btn btn-outline-secondary btn-sm academy-dismiss"><i class="bi bi-x-lg me-1"></i><?= Yii::t('app', 'Dismiss') ?></button>
                            <?= Html::endForm() ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php // SIP-0307 lotto 3: candidate filters as a compact bar above the consultation table. ?>
    <section class="academy-youth-filter mb-3">
        <div>
            <h2 class="academy-filter-title"><i class="bi bi-funnel text-gold me-2"></i><?= Yii::t('app', 'Candidate filters') ?></h2>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Filter the generated pool before asking the scout for an AI selection.') ?></p>
        </div>
        <form method="get" action="<?= Html::encode(Url::to(['/academy/scouting'])) ?>" class="academy-filter-form">
            <?= Html::dropDownList('position', $position, $positions, ['class' => 'form-select form-select-sm', 'aria-label' => Yii::t('app', 'Role')]) ?>
            <input type="number" name="min_ovr" min="0" max="99" value="<?= $minOverall > 0 ? $minOverall : '' ?>" class="form-control form-control-sm" aria-label="<?= Html::encode(Yii::t('app', 'Minimum OVR')) ?>" placeholder="<?= Html::encode(Yii::t('app', 'Minimum OVR')) ?>">
            <input type="number" name="min_potential" min="0" max="99" value="<?= $minPotential > 0 ? $minPotential : '' ?>" class="form-control form-control-sm" aria-label="<?= Html::encode(Yii::t('app', 'Minimum potential')) ?>" placeholder="<?= Html::encode(Yii::t('app', 'Minimum potential')) ?>">
            <button type="submit" class="btn btn-gold btn-sm"><?= Yii::t('app', 'Filter') ?></button>
            <?= Html::a(Yii::t('app', 'Reset'), ['/academy/scouting'], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
        </form>
        <?= Html::beginForm(['/academy/rank-youth-candidates'], 'post', ['class' => 'academy-ai-form']) ?>
            <?= Html::hiddenInput('position', $position) ?>
            <?= Html::hiddenInput('min_ovr', (string) $minOverall) ?>
            <?= Html::hiddenInput('min_potential', (string) $minPotential) ?>
            <button type="submit" class="btn btn-outline-info btn-sm" <?= $scoutTier <= 0 || $candidateTotal === 0 ? 'disabled' : '' ?>>
                <i class="bi bi-robot me-1"></i><?= Yii::t('app', 'Select best candidates') ?>
            </button>
        <?= Html::endForm() ?>
    </section>

    <section class="gm-card p-0 overflow-hidden mb-4">
        <div class="academy-list-title">
            <div>
                <h2 class="h6 text-white fw-bold mb-1"><i class="bi bi-list-ul text-gold me-2"></i><?= Yii::t('app', 'Available academy candidates') ?></h2>
                <span><?= Yii::t('app', '{count} candidates match your filters', ['count' => $candidateTotal]) ?></span>
            </div>
        </div>
        <?php // SIP-0307 lotto 3: same banded treatment as the Team table (lotto 2) instead of 9 equal-weight columns. ?>
        <div class="table-responsive">
            <table class="academy-candidate-table mb-0">
                <thead>
                    <tr class="academy-group-row">
                        <th class="name-cell" colspan="2"></th>
                        <th colspan="2"><?= Yii::t('app', 'Identity') ?></th>
                        <th colspan="2"><?= Yii::t('app', 'Potential') ?></th>
                        <th colspan="2"><?= Yii::t('app', 'Cost & expiry') ?></th>
                        <th></th>
                    </tr>
                    <tr class="academy-field-row">
                        <th class="name-cell academy-pos-col"><?= Yii::t('app', 'Pos') ?></th>
                        <th class="name-cell academy-name-col"><?= Yii::t('app', 'Player') ?></th>
                        <th><?= Yii::t('app', 'Age') ?></th><th>OVR</th>
                        <th><?= Yii::t('app', 'Potential') ?></th><th><?= Yii::t('app', 'Growth') ?></th>
                        <th><?= Yii::t('app', 'Cost') ?></th><th><?= Yii::t('app', 'Expiry') ?></th>
                        <th class="text-end"><?= Yii::t('app', 'Actions') ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($candidateRows as $row): $candidate = $row['candidate']; $request = $row['request']; ?>
                    <tr>
                        <td class="name-cell academy-grp-identity academy-pos-col"><?= UiIconHelper::renderPositionBadge((string) ($candidate['position'] ?? ''), true, 11) ?></td>
                        <td class="name-cell academy-grp-identity academy-name-col"><strong><?= Html::encode((string) ($candidate['name'] ?? '')) ?></strong><?php if ((int) ($candidate['ai_rank'] ?? 0) > 0): ?><span class="badge academy-ai-badge">#<?= (int) $candidate['ai_rank'] ?> AI</span><?php endif; ?></td>
                        <td class="academy-grp-identity"><?= (int) ($candidate['age'] ?? 0) ?></td>
                        <td class="academy-grp-identity"><strong class="text-gold"><?= (int) ($candidate['natural_overall'] ?? 0) ?></strong></td>
                        <td class="academy-grp-potential academy-potential"><?= (int) ($candidate['potential'] ?? 0) ?></td>
                        <td class="academy-grp-potential"><?= FormatHelper::dec((float) ($candidate['growth_rate'] ?? 1), 2) ?>x</td>
                        <td class="academy-grp-cost">€<?= number_format((int) ($candidate['cost'] ?? 0), 0, ',', '.') ?></td>
                        <td class="academy-grp-cost"><strong class="academy-countdown" data-expires-at="<?= (int) $request->expires_at ?>" data-expired-label="<?= Html::encode(Yii::t('app', 'Expired')) ?>">--</strong><time><?= Yii::$app->formatter->asDatetime((int) $request->expires_at, 'php:d/m/Y H:i') ?></time></td>
                        <td class="text-end"><div class="academy-row-actions">
                            <?= Html::beginForm(['/academy/sign-talent', 'requestId' => (int) $request->id, 'index' => (int) $row['index']], 'post') ?><button type="submit" class="btn-mini gold"><?= Yii::t('app', 'Sign') ?></button><?= Html::endForm() ?>
                            <?= Html::beginForm(['/academy/dismiss-candidate', 'requestId' => (int) $request->id, 'index' => (int) $row['index']], 'post') ?><button type="submit" class="btn-mini danger"><?= Yii::t('app', 'Dismiss') ?></button><?= Html::endForm() ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                <?php if ($candidateRows === []): ?><tr><td colspan="9" class="text-center text-muted-gm py-5"><?= Yii::t('app', 'No academy candidates match the selected filters.') ?></td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($candidatePages > 1): ?>
            <div class="academy-pagination"><span><?= Yii::t('app', 'Total') ?> <?= $candidateTotal ?> · <?= Yii::t('app', 'page') ?> <?= $candidatePage ?>/<?= $candidatePages ?></span><div class="btn-group btn-group-sm">
                <?= Html::a('&lt;', $pagerUrl(max(1, $candidatePage - 1)), ['class' => 'btn btn-outline-secondary' . ($candidatePage <= 1 ? ' disabled' : '')]) ?>
                <?= Html::a('&gt;', $pagerUrl(min($candidatePages, $candidatePage + 1)), ['class' => 'btn btn-outline-secondary' . ($candidatePage >= $candidatePages ? ' disabled' : '')]) ?>
            </div></div>
        <?php endif; ?>
    </section>
</div>
