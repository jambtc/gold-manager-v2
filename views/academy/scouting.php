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

    <section class="academy-scouting-tools gm-card mb-4">
        <div class="academy-tool-block">
            <h2><i class="bi bi-cash-coin"></i><?= Yii::t('app', 'Fund academy') ?></h2>
            <?= Html::beginForm(['/academy/fund-academy'], 'post', [
                'id' => 'academy-fund-form',
                'class' => 'academy-inline-form',
                'data-confirm-prefix' => Yii::t('app', 'Transfer'),
                'data-confirm-suffix' => Yii::t('app', 'from club budget to academy budget?'),
                'data-invalid-amount' => Yii::t('app', 'Invalid amount.'),
            ]) ?>
                <input type="number" name="amount" min="1" step="1000" max="<?= (int) $team->budget ?>" value="<?= $defaultFundAmount ?>" class="form-control form-control-sm">
                <button type="button" class="btn btn-outline-gold btn-sm js-academy-fund" <?= (int) $team->budget <= 0 ? 'disabled' : '' ?>><?= Yii::t('app', 'Transfer') ?></button>
            <?= Html::endForm() ?>
            <small><?= Yii::t('app', 'Club budget') ?>: €<?= number_format((int) $team->budget, 0, ',', '.') ?></small>
        </div>

        <div class="academy-tool-block">
            <h2><i class="bi bi-stars"></i><?= Yii::t('app', 'Generate candidate pool') ?></h2>
            <?php if ($pendingRequests !== []): ?>
                <span class="text-warning"><i class="bi bi-hourglass-split me-1"></i><?= Yii::t('app', 'A scout request is already in progress.') ?></span>
            <?php else: ?>
                <?= Html::beginForm(['/academy/request-scout'], 'post', ['class' => 'academy-inline-form']) ?>
                    <?= Html::dropDownList('budget', '10000', [10000 => '€10.000', 25000 => '€25.000', 50000 => '€50.000'], ['class' => 'form-select form-select-sm']) ?>
                    <?= Html::dropDownList('position', '', $positions, ['class' => 'form-select form-select-sm']) ?>
                    <button type="submit" class="btn btn-gold btn-sm"><?= Yii::t('app', 'Send scout') ?></button>
                <?= Html::endForm() ?>
            <?php endif; ?>
            <small><?= Yii::t('app', 'Results arrive within 8 hours.') ?></small>
        </div>
    </section>

    <?php if ($pendingRequests !== []): ?>
        <section class="gm-card mb-4">
            <h2 class="h6 text-white fw-bold mb-3"><i class="bi bi-hourglass-split text-warning me-2"></i><?= Yii::t('app', 'Scouting in progress') ?></h2>
            <div class="academy-pending-list">
                <?php foreach ($pendingRequests as $request): ?>
                    <div>
                        <strong><?= Yii::t('app', 'Request') ?> #<?= (int) $request->id ?></strong>
                        <span><?= Yii::t('app', 'Budget spent') ?> €<?= number_format((int) $request->budget_spent, 0, ',', '.') ?></span>
                        <span><?= Yii::t('app', 'Ready at') ?> <?= Yii::$app->formatter->asDatetime((int) $request->ready_at, 'php:d/m/Y H:i') ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="gm-card academy-youth-filter mb-4">
        <div>
            <h2 class="h6 text-white fw-bold mb-1"><i class="bi bi-funnel text-gold me-2"></i><?= Yii::t('app', 'Candidate filters') ?></h2>
            <p class="text-muted-gm mb-0"><?= Yii::t('app', 'Filter the generated pool before asking the scout for an AI selection.') ?></p>
        </div>
        <form method="get" action="<?= Html::encode(Url::to(['/academy/scouting'])) ?>" class="academy-filter-form">
            <?= Html::dropDownList('position', $position, $positions, ['class' => 'form-select form-select-sm']) ?>
            <input type="number" name="min_ovr" min="0" max="99" value="<?= $minOverall > 0 ? $minOverall : '' ?>" class="form-control form-control-sm" placeholder="<?= Html::encode(Yii::t('app', 'Minimum OVR')) ?>">
            <input type="number" name="min_potential" min="0" max="99" value="<?= $minPotential > 0 ? $minPotential : '' ?>" class="form-control form-control-sm" placeholder="<?= Html::encode(Yii::t('app', 'Minimum potential')) ?>">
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

    <?php if ($selectedCandidates !== []): ?>
        <section class="gm-card mb-4">
            <h2 class="h6 text-white fw-bold mb-3"><i class="bi bi-stars text-info me-2"></i><?= Yii::t('app', 'Scout selections') ?></h2>
            <div class="academy-ai-picks">
                <?php foreach ($selectedCandidates as $row): $candidate = $row['candidate']; $request = $row['request']; ?>
                    <article>
                        <span class="academy-ai-rank">#<?= (int) ($candidate['ai_rank'] ?? 0) ?></span>
                        <div>
                            <strong><?= Html::encode((string) ($candidate['name'] ?? '')) ?></strong>
                            <span><?= Html::encode((string) ($candidate['position'] ?? '')) ?> · OVR <?= (int) ($candidate['natural_overall'] ?? 0) ?> · POT <?= (int) ($candidate['potential'] ?? 0) ?> · <?= Yii::t('app', 'AI score') ?> <?= (int) ($candidate['ai_score'] ?? 0) ?></span>
                            <p><?= Html::encode((string) ($candidate['ai_reason'] ?? '')) ?></p>
                            <?php foreach ((array) ($candidate['ai_pros'] ?? []) as $pro): ?><span class="badge academy-pro"><?= Html::encode((string) $pro) ?></span><?php endforeach; ?>
                            <?php foreach ((array) ($candidate['ai_cons'] ?? []) as $con): ?><span class="badge academy-con"><?= Html::encode((string) $con) ?></span><?php endforeach; ?>
                        </div>
                        <div class="academy-row-actions">
                            <?= Html::beginForm(['/academy/sign-talent', 'requestId' => (int) $request->id, 'index' => (int) $row['index']], 'post') ?>
                                <button type="submit" class="btn btn-outline-gold btn-sm"><?= Yii::t('app', 'Sign') ?></button>
                            <?= Html::endForm() ?>
                            <?= Html::beginForm(['/academy/dismiss-candidate', 'requestId' => (int) $request->id, 'index' => (int) $row['index']], 'post') ?>
                                <button type="submit" class="btn btn-outline-secondary btn-sm"><?= Yii::t('app', 'Dismiss') ?></button>
                            <?= Html::endForm() ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="gm-card p-0 overflow-hidden mb-4">
        <div class="academy-list-title">
            <div>
                <h2 class="h6 text-white fw-bold mb-1"><i class="bi bi-list-ul text-gold me-2"></i><?= Yii::t('app', 'Available academy candidates') ?></h2>
                <span><?= Yii::t('app', '{count} candidates match your filters', ['count' => $candidateTotal]) ?></span>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table academy-candidate-table align-middle mb-0">
                <thead><tr>
                    <th><?= Yii::t('app', 'Pos') ?></th><th><?= Yii::t('app', 'Player') ?></th><th><?= Yii::t('app', 'Age') ?></th>
                    <th>OVR</th><th><?= Yii::t('app', 'Potential') ?></th><th><?= Yii::t('app', 'Growth') ?></th>
                    <th><?= Yii::t('app', 'Cost') ?></th><th><?= Yii::t('app', 'Expiry') ?></th><th class="text-end"><?= Yii::t('app', 'Actions') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($candidateRows as $row): $candidate = $row['candidate']; $request = $row['request']; ?>
                    <tr>
                        <td><?= UiIconHelper::renderPositionBadge((string) ($candidate['position'] ?? ''), true, 11) ?></td>
                        <td><strong><?= Html::encode((string) ($candidate['name'] ?? '')) ?></strong><?php if ((int) ($candidate['ai_rank'] ?? 0) > 0): ?><span class="badge academy-ai-badge">#<?= (int) $candidate['ai_rank'] ?></span><?php endif; ?></td>
                        <td><?= (int) ($candidate['age'] ?? 0) ?></td>
                        <td><strong class="text-gold"><?= (int) ($candidate['natural_overall'] ?? 0) ?></strong></td>
                        <td><?= (int) ($candidate['potential'] ?? 0) ?></td>
                        <td><?= number_format((float) ($candidate['growth_rate'] ?? 1), 2) ?>x</td>
                        <td>€<?= number_format((int) ($candidate['cost'] ?? 0), 0, ',', '.') ?></td>
                        <td><strong class="academy-countdown" data-expires-at="<?= (int) $request->expires_at ?>" data-expired-label="<?= Html::encode(Yii::t('app', 'Expired')) ?>">--</strong><time><?= Yii::$app->formatter->asDatetime((int) $request->expires_at, 'php:d/m/Y H:i') ?></time></td>
                        <td class="text-end"><div class="academy-row-actions">
                            <?= Html::beginForm(['/academy/sign-talent', 'requestId' => (int) $request->id, 'index' => (int) $row['index']], 'post') ?><button type="submit" class="btn btn-outline-gold btn-sm"><?= Yii::t('app', 'Sign') ?></button><?= Html::endForm() ?>
                            <?= Html::beginForm(['/academy/dismiss-candidate', 'requestId' => (int) $request->id, 'index' => (int) $row['index']], 'post') ?><button type="submit" class="btn btn-outline-secondary btn-sm"><?= Yii::t('app', 'Dismiss') ?></button><?= Html::endForm() ?>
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
