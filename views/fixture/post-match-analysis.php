<?php

declare(strict_types=1);

/** @var yii\web\View $this */
/** @var app\models\Fixture $fixture */
/** @var string $side */
/** @var array<string,mixed> $analysis */
/** @var app\models\FixtureOpponentAnalysis|null $request */

use app\assets\FixtureAnalysisAsset;
use app\components\FixtureViewHelper;
use app\components\PostMatchAnalysisService;
use app\models\FixtureOpponentAnalysis;
use app\models\Team;
use yii\helpers\Html;

FixtureAnalysisAsset::register($this);

$this->title = Yii::t('app', 'Post-match analysis');
$this->params['breadcrumbs'][] = ['label' => Yii::t('app', 'Calendar'), 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;

$assistant = $analysis['assistant'] ?? [];
$facts = $analysis['facts'] ?? [];
$tier = (int) ($assistant['detail_tier'] ?? 0);
$assistantPresent = !empty($assistant['present']);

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
// Allow replacing obsolete statistics, not regenerating an already current report.
$canAsk = $assistantPresent
    && $aiStatus !== FixtureOpponentAnalysis::STATUS_PENDING
    && ($aiStatus !== FixtureOpponentAnalysis::STATUS_READY
        || !PostMatchAnalysisService::hasCurrentStatistics($request?->ai_payload));

$userIsHome = ($side === 'home');
$teams = [];
foreach (['home' => $fixture->homeTeam, 'away' => $fixture->awayTeam] as $key => $team) {
    $teams[$key] = [
        'name' => (string) $team->name,
        'you' => $userIsHome === ($key === 'home'),
        'shield' => FixtureViewHelper::renderShieldSvg(
            Team::sanitizeHexColor($team->color_left ?? null, Team::DEFAULT_COLOR_LEFT),
            Team::sanitizeHexColor($team->color_right ?? null, Team::DEFAULT_COLOR_RIGHT),
            mb_substr((string) $team->name, 0, 1),
            54,
            60,
            'pmShield'
        ),
    ];
}

// The facts come from OUR point of view (mine/opp): they are re-projected onto the real
// home/away sides so they read like a scoreboard, with the better value highlighted and a
// bar split by share — that is how "we dominated midfield but lost" becomes legible.
$pct = (int) ($facts['possession'] ?? 0);
$rows = [
    [Yii::t('app', 'Possession'), $pct . '%', (100 - $pct) . '%'],
    [Yii::t('app', 'Shots'), (int) ($facts['shots'] ?? 0), (int) ($facts['opp_shots'] ?? 0)],
    [Yii::t('app', 'On target'), (int) ($facts['shots_on_target'] ?? 0), (int) ($facts['opp_shots_on_target'] ?? 0)],
    [Yii::t('app', 'Near misses'), (int) ($facts['near_misses'] ?? 0), (int) ($facts['opp_near_misses'] ?? 0)],
    [Yii::t('app', 'Midfield duels'), $facts['midfield_wins'] ?? '-', $facts['opp_midfield'] ?? '-'],
    [Yii::t('app', 'Keeper saves'), (int) ($facts['saves_made'] ?? 0), (int) ($facts['saves_conceded'] ?? 0)],
    [Yii::t('app', 'Attacking moves'), (int) ($facts['attacks'] ?? 0), (int) ($facts['opp_attacks'] ?? 0)],
];
$num = static fn($v): float => max(0.0, (float) rtrim((string) $v, '%'));
$askForm = static function () use ($fixture, $side): string {
    return Html::beginForm(['request-post-match-analysis', 'id' => $fixture->id], 'post')
        . Html::hiddenInput('side', $side)
        . Html::submitButton(
            '<i class="bi bi-stars me-1" aria-hidden="true"></i>' . Html::encode(Yii::t('app', 'Ask the assistant coach')),
            ['class' => 'btn btn-gold']
        )
        . Html::endForm();
};
?>

<div class="fx-an pm-wrap">
    <h1 class="visually-hidden"><?= Html::encode($this->title) ?></h1>

    <section class="an-board" aria-label="<?= Html::encode(Yii::t('app', 'Result')) ?>">
        <div class="an-board-meta">
            <?= Html::encode($this->title) ?> · <?= Html::encode((string) $fixture->competition?->name) ?> · <?= Html::encode(Yii::$app->formatter->asDate($fixture->match_date, 'medium')) ?>
        </div>
        <div class="an-board-row">
            <?php foreach (['home', 'away'] as $key): ?>
                <?php if ($key === 'away'): ?>
                    <div class="an-score"><?= (int) $fixture->home_score ?>–<?= (int) $fixture->away_score ?></div>
                <?php endif; ?>
                <div class="an-side<?= $key === 'away' ? ' right' : '' ?>">
                    <?php if ($key === 'home'): ?><?= $teams[$key]['shield'] ?><?php endif; ?>
                    <div>
                        <strong><?= Html::encode($teams[$key]['name']) ?></strong>
                        <?php if ($teams[$key]['you']): ?><span class="an-you"><?= Yii::t('app', 'You') ?></span><?php endif; ?>
                    </div>
                    <?php if ($key === 'away'): ?><?= $teams[$key]['shield'] ?><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="an-today" aria-labelledby="pm-coach-h">
        <div class="an-today-head">
            <h2 id="pm-coach-h"><i class="bi bi-person-vcard" aria-hidden="true"></i> <?= Yii::t('app', 'Assistant coach') ?></h2>
            <?php if ($assistantPresent): ?>
                <span class="an-who"><?= Html::encode((string) $assistant['name']) ?> · <?= Yii::t('app', 'Tier {t}', ['t' => $tier]) ?></span>
            <?php else: ?>
                <span class="an-chip"><?= Yii::t('app', 'No assistant coach') ?></span>
            <?php endif; ?>
        </div>
        <p class="an-summary"><?= Html::encode((string) ($analysis['summary'] ?? '')) ?></p>

        <?php if (!$isYouth): ?>
            <div class="pm-ai">
                <h3><i class="bi bi-robot" aria-hidden="true"></i> <?= Yii::t('app', 'Detailed read') ?></h3>
                <?php if ($aiNarrative !== ''): ?>
                    <p class="pm-narr"><?= nl2br(Html::encode($aiNarrative)) ?></p>
                    <?php if ($canAsk): ?><div class="mt-3"><?= $askForm() ?></div><?php endif; ?>
                <?php elseif ($aiStatus === FixtureOpponentAnalysis::STATUS_PENDING): ?>
                    <div class="an-empty">
                        <p><i class="bi bi-hourglass-split an-queued" aria-hidden="true"></i><?= Yii::t('app', 'The assistant coach is reviewing the match. You will get a notification when the report is ready.') ?></p>
                        <span class="an-chip"><?= Yii::t('app', 'In queue…') ?></span>
                    </div>
                <?php elseif (!$assistantPresent): ?>
                    <div class="an-empty">
                        <p><?= Yii::t('app', 'Hire an Assistant Coach to unlock the post-match read.') ?></p>
                        <?= Html::a('<i class="bi bi-person-plus" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Go to staff')), ['/staff/view'], ['class' => 'btn btn-outline-gold']) ?>
                    </div>
                <?php else: ?>
                    <div class="an-empty">
                        <p<?= $aiStatus === FixtureOpponentAnalysis::STATUS_FAILED ? ' class="an-warn"' : '' ?>><?= $aiStatus === FixtureOpponentAnalysis::STATUS_FAILED
                            ? Yii::t('app', 'Assistant Coach not available right now.')
                            : Yii::t('app', 'Request a detailed reading of the match from your assistant coach.') ?></p>
                        <?= $canAsk ? $askForm() : '' ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="gm-card" aria-labelledby="pm-facts-h">
        <h2 id="pm-facts-h"><i class="bi bi-bar-chart" aria-hidden="true"></i> <?= Yii::t('app', 'Match facts') ?></h2>
        <div class="pm-facts-head">
            <?php foreach (['home', 'away'] as $key): ?>
                <span><?= Html::encode($teams[$key]['name']) ?><?php if ($teams[$key]['you']): ?><i class="bi bi-circle-fill" title="<?= Html::encode(Yii::t('app', 'Your team')) ?>" aria-hidden="true"></i><span class="visually-hidden"> (<?= Yii::t('app', 'Your team') ?>)</span><?php endif; ?></span>
            <?php endforeach; ?>
        </div>
        <ul class="pm-facts">
            <?php foreach ($rows as [$label, $mine, $opp]):
                $homeVal = $userIsHome ? $mine : $opp;
                $awayVal = $userIsHome ? $opp : $mine;
                $h = $num($homeVal);
                $a = $num($awayVal);
                // No bar when the engine has no value for this fact ("-"): an even split would lie.
                $measured = is_numeric(rtrim((string) $homeVal, '%')) && is_numeric(rtrim((string) $awayVal, '%'));
                $share = ($h + $a) > 0 ? (int) round($h / ($h + $a) * 100) : 50;
            ?>
                <li<?= $measured ? ' style="--h:' . $share . '"' : '' ?>>
                    <b<?= $h > $a ? ' class="win"' : '' ?>><?= Html::encode((string) $homeVal) ?></b>
                    <span><?= Html::encode($label) ?></span>
                    <b<?= $a > $h ? ' class="win"' : '' ?>><?= Html::encode((string) $awayVal) ?></b>
                    <?php if ($measured): ?><i aria-hidden="true"></i><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <div class="an-back">
        <?= Html::a('<i class="bi bi-arrow-left" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Back to match report')), ['view', 'id' => $fixture->id], ['class' => 'btn btn-outline-gold']) ?>
        <?php if (!$isYouth): ?>
            <?= Html::a('<i class="bi bi-play-circle" aria-hidden="true"></i> ' . Html::encode(Yii::t('app', 'Watch Replay')), ['replay', 'id' => $fixture->id], ['class' => 'btn btn-outline-gold']) ?>
        <?php endif; ?>
    </div>
</div>
