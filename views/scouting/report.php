<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\ScoutingReport $report */
/** @var array $data */

use app\components\UiIconHelper;
use app\components\ScoutingService;
use yii\helpers\Html;
use yii\helpers\Url;

$this->title = Yii::t('app', 'Report') . ': ' . ($data['name'] ?? Yii::t('app', 'Player'));
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Scouting'), 'url' => ['/scouting/index']];
$this->params['breadcrumbs'][] = $this->title;

$position = strtoupper((string) ($data['position'] ?? 'MF'));
$scoutTier = ScoutingService::scoutDetailTier((int) $report->scout_eff);
$tierLabel = match ($scoutTier) {
    0 => Yii::t('app', 'No Scout'),
    1 => Yii::t('app', 'Junior Scout'),
    2 => Yii::t('app', 'Professional Scout'),
    3 => Yii::t('app', 'Senior Scout'),
    default => Yii::t('app', 'Elite Scout'),
};
$tierColor = match ($scoutTier) {
    0 => '#6b7280', 1 => '#94a3b8', 2 => '#3b82f6', 3 => '#a855f7', default => '#f59e0b',
};

$val = fn(string $key): string => Html::encode($data[$key] ?? '?');
$isApprox = fn(string $key): bool => str_starts_with((string)($data[$key] ?? ''), '~');
$statColor = fn(string $key): string => $isApprox($key) ? 'var(--gold)' : 'var(--accent-green)';
$confidence = (int) ($data['confidence'] ?? 0);
$strengths = is_array($data['strengths'] ?? null) ? array_values($data['strengths']) : [];
$weaknesses = is_array($data['weaknesses'] ?? null) ? array_values($data['weaknesses']) : [];
$fitNote = (string) ($data['fit_note'] ?? '');
$ai = is_array($data['ai_analysis'] ?? null) ? $data['ai_analysis'] : [];
$isArchived = (string) $report->status === \app\models\ScoutingReport::STATUS_ARCHIVED;

$footLbl = ['R' => Yii::t('app', 'Right foot'), 'L' => Yii::t('app', 'Left foot'), 'LR' => Yii::t('app', 'Both feet')];
?>

<div class="py-2">
    <div class="mb-3">
        <a href="<?= Url::to(['/scouting/index']) ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i><?= Yii::t('app', 'All reports') ?>
        </a>
    </div>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="gm-card">
                <div class="d-flex align-items-center gap-3 mb-4 flex-wrap">
                    <?= UiIconHelper::renderPositionBadge($position, true, 14, 'font-size:.75rem;padding:.25rem .5rem') ?>
                    <span class="badge" style="background:<?= $tierColor ?>22;color:<?= $tierColor ?>;border:1px solid <?= $tierColor ?>44;font-size:.65rem"><?= Html::encode($tierLabel) ?></span>
                    <?php if ($isArchived): ?>
                        <span class="badge rounded-pill" style="background:rgba(148,163,184,.15);border:1px solid rgba(148,163,184,.35);color:#cbd5e1"><?= Yii::t('app', 'Archived') ?></span>
                    <?php endif; ?>
                    <div>
                        <h2 class="mb-0 fw-black"><?= Html::encode($data['name'] ?? Yii::t('app', 'Unknown')) ?></h2>
                        <div class="text-muted-gm small">
                            <?= Html::encode($data['age'] ?? '?') ?> <?= Yii::t('app', 'years') ?>
                            · <?= Html::encode($footLbl[$data['foot'] ?? ''] ?? $data['foot'] ?? '?') ?>
                        </div>
                    </div>
                    <div class="ms-auto text-end">
                        <div class="fw-black text-gold" style="font-size:1.8rem"><?= Html::encode($data['natural_overall'] ?? $data['general_skill'] ?? '?') ?></div>
                        <div class="text-muted-gm" style="font-size:.68rem"><?= Yii::t('app', 'EST. OVR') ?></div>
                    </div>
                </div>

                <div class="d-flex flex-wrap gap-2 mb-4">
                    <span class="badge rounded-pill" style="background:rgba(245,158,11,.12);border:1px solid rgba(245,158,11,.25);color:var(--gold)"><?= Yii::t('app', 'Confidence') ?> <?= $confidence ?>%</span>
                    <?php if ($fitNote !== ''): ?>
                        <span class="badge rounded-pill" style="background:rgba(255,255,255,.05);border:1px solid var(--border);color:var(--text-secondary)"><?= Html::encode($fitNote) ?></span>
                    <?php endif; ?>
                </div>

                <?php if ($scoutTier >= 2): ?>
                <div class="row g-3 mb-4">
                    <?php foreach ([
                        ['PO', 'skill_po'], ['DF', 'skill_df'], ['CN', 'skill_cn'], ['PA', 'skill_pa'],
                        ['RG', 'skill_rg'], ['CR', 'skill_cr'], ['TC', 'skill_tc'], ['TR', 'skill_tr'],
                    ] as [$label, $key]): ?>
                        <div class="col-3">
                            <div class="text-center p-2 rounded-2" style="background:rgba(255,255,255,.04);border:1px solid var(--border)">
                                <div style="font-size:.58rem;color:var(--text-secondary);text-transform:uppercase"><?= $label ?></div>
                                <div style="font-weight:800;font-size:.9rem;color:<?= $statColor($key) ?>"><?= $val($key) ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="text-muted-gm small mb-4" style="font-style:italic">
                    <i class="bi bi-lock me-1"></i><?= Yii::t('app', 'Detailed skills require a more experienced scout.') ?>
                </div>
                <?php endif; ?>

                <?php if (!empty($strengths) || !empty($weaknesses)): ?>
                    <div class="row g-3 mb-4">
                        <?php if (!empty($strengths)): ?>
                            <div class="col-md-6">
                                <div class="p-3 rounded-3 h-100" style="background:rgba(16,185,129,.06);border:1px solid rgba(16,185,129,.2)">
                                    <div class="fw-bold text-white mb-2" style="font-size:.85rem"><?= Yii::t('app', 'Strengths') ?></div>
                                    <div class="d-flex flex-wrap gap-2">
                                        <?php foreach ($strengths as $label): ?>
                                            <span class="badge rounded-pill" style="background:rgba(16,185,129,.14);border:1px solid rgba(16,185,129,.3);color:#8ef0c8"><?= Html::encode((string) $label) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($weaknesses)): ?>
                            <div class="col-md-6">
                                <div class="p-3 rounded-3 h-100" style="background:rgba(239,68,68,.05);border:1px solid rgba(239,68,68,.18)">
                                    <div class="fw-bold text-white mb-2" style="font-size:.85rem"><?= Yii::t('app', 'Risks') ?></div>
                                    <div class="d-flex flex-wrap gap-2">
                                        <?php foreach ($weaknesses as $label): ?>
                                            <span class="badge rounded-pill" style="background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.28);color:#ffb6b6"><?= Html::encode((string) $label) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($ai)): ?>
                    <div class="p-3 rounded-3 mb-3" style="background:rgba(14,165,233,.06);border:1px solid rgba(14,165,233,.22)">
                        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
                            <div class="fw-bold text-white" style="font-size:.9rem">
                                <i class="bi bi-robot text-info me-1"></i><?= Yii::t('app', 'AI analysis') ?>
                            </div>
                            <div class="d-flex gap-2 flex-wrap">
                                <span class="badge rounded-pill" style="background:rgba(14,165,233,.14);color:#bae6fd"><?= Yii::t('app', 'AI score') ?> <?= (int) ($ai['score'] ?? 0) ?></span>
                                <span class="badge rounded-pill" style="background:rgba(255,255,255,.06);color:var(--text-secondary)"><?= Html::encode((string) ($ai['model'] ?? '')) ?></span>
                            </div>
                        </div>
                        <?php if (!empty($ai['summary'])): ?>
                            <div style="font-size:.82rem;color:#dbeafe"><?= Html::encode((string) $ai['summary']) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($ai['reason'])): ?>
                            <div class="mt-2" style="font-size:.82rem;color:var(--text-secondary)"><?= Html::encode((string) $ai['reason']) ?></div>
                        <?php endif; ?>
                        <?php if (!empty($ai['pros']) || !empty($ai['cons'])): ?>
                            <div class="d-flex flex-wrap gap-2 mt-2">
                                <?php foreach ((array) ($ai['pros'] ?? []) as $label): ?>
                                    <span class="badge rounded-pill" style="background:rgba(16,185,129,.14);border:1px solid rgba(16,185,129,.3);color:#8ef0c8"><?= Html::encode((string) $label) ?></span>
                                <?php endforeach; ?>
                                <?php foreach ((array) ($ai['cons'] ?? []) as $label): ?>
                                    <span class="badge rounded-pill" style="background:rgba(239,68,68,.12);border:1px solid rgba(239,68,68,.28);color:#ffb6b6"><?= Html::encode((string) $label) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($data['note'])): ?>
                    <div class="p-3 rounded-3 mb-3" style="background:rgba(245,158,11,.06);border:1px solid rgba(245,158,11,.2);border-left:3px solid var(--gold)">
                        <div class="fw-bold text-white mb-1" style="font-size:.78rem">👤 <?= Yii::t('app', 'Scout Evaluation') ?></div>
                        <em style="color:var(--text-secondary);font-size:.85rem">"<?= Html::encode($data['note']) ?>"</em>
                    </div>
                <?php endif; ?>

                <div class="mt-3" style="font-size:.68rem;color:var(--text-secondary)">
                    <i class="bi bi-info-circle me-1"></i>
                    <?= Yii::t('app', 'Values with ~ are approximate. Precision based on "scout efficiency"') ?> (<?= (int) $report->scout_eff ?>%).
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="gm-card">
                <h5 class="text-white fw-bold mb-3"><?= Yii::t('app', 'Actions') ?></h5>
                <?= Html::a('<i class="bi bi-shop me-1"></i> ' . Yii::t('app', 'Go to market'), ['/transfer/market'], ['class' => 'btn btn-gold w-100 mb-2', 'encode' => false]) ?>
                <?= Html::a('<i class="bi bi-person me-1"></i> ' . Yii::t('app', 'Player card'), ['/player/view', 'id' => $report->player_id, 'back' => Url::to(['/scouting/index'])], ['class' => 'btn btn-outline-secondary w-100 mb-2', 'encode' => false]) ?>
                <?= Html::beginForm(['/scouting/refresh-ai-report', 'id' => $report->id], 'post') ?>
                    <button type="submit" class="btn btn-outline-info w-100 mb-2">
                        <i class="bi bi-robot me-1"></i><?= Yii::t('app', 'AI ranking for player') ?>
                    </button>
                <?= Html::endForm() ?>
                <?php if ($isArchived): ?>
                    <?= Html::beginForm(['/scouting/restore', 'id' => $report->id], 'post') ?>
                        <button type="submit" class="btn btn-outline-gold w-100 btn-sm"><?= Yii::t('app', 'Restore report') ?></button>
                    <?= Html::endForm() ?>
                <?php else: ?>
                    <?= Html::beginForm(['/scouting/dismiss', 'id' => $report->id], 'post') ?>
                        <button type="submit" class="btn btn-outline-danger w-100 btn-sm"><?= Yii::t('app', 'Archive report') ?></button>
                    <?= Html::endForm() ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
