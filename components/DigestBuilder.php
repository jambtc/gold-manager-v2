<?php

declare(strict_types=1);

namespace app\components;

use app\components\SponsorService;
use app\models\Competition;
use app\models\MarketBid;
use app\models\Player;
use app\models\Team;
use app\models\TrainingSnapshot;
use app\models\Transfer;
use Yii;

/**
 * SIP-0081: builds the daily digest payload for a single team manager.
 *
 * Reads from DB at call time — no caching. Keep calls infrequent (once/day).
 */
final class DigestBuilder
{
    public readonly string $title;
    public readonly string $body;
    public readonly string $telegramText;

    private function __construct(string $title, string $body, string $telegramText)
    {
        $this->title        = $title;
        $this->body         = $body;
        $this->telegramText = $telegramText;
    }

    public static function build(Team $team): self
    {
        $allPlayers   = Player::find()->where(['team_id' => $team->id])->all();
        $players      = array_filter($allPlayers, fn($p) => !(int)$p->is_youth);
        $youthPlayers = array_filter($allPlayers, fn($p) => (int)$p->is_youth === 1);
        $count        = count($players);

        // ── Squad stats (main team only) ───────────────────────────────────
        $avgForm          = $count > 0 ? (int) round(array_sum(array_map(fn($p) => (int)$p->form,      $players)) / $count) : 0;
        $avgFreshness     = $count > 0 ? (int) round(array_sum(array_map(fn($p) => (int)$p->freshness, $players)) / $count) : 0;
        $injured          = count(array_filter($players,      fn($p) => (int)$p->injury_weeks > 0));
        $suspended        = count(array_filter($players,      fn($p) => (int)$p->suspended_matches > 0));
        $youthSuspended   = count(array_filter($youthPlayers, fn($p) => (int)$p->suspended_matches > 0));

        // ── Finance ────────────────────────────────────────────────────────
        $budget      = (int) $team->budget;
        $weeklyWages = SeasonHelper::periodicWage($team->totalWageBill());

        // Season transfer balance (completed this calendar year)
        $transferIn = (int) (Transfer::find()
            ->where(['from_team_id' => $team->id, 'status' => Transfer::STATUS_COMPLETED])
            ->andWhere(['>=', 'resolved_at', mktime(0, 0, 0, 1, 1, (int)date('Y'))])
            ->sum('fee') ?: 0);

        $transferOut = (int) (Transfer::find()
            ->where(['to_team_id' => $team->id, 'status' => Transfer::STATUS_COMPLETED])
            ->andWhere(['>=', 'resolved_at', mktime(0, 0, 0, 1, 1, (int)date('Y'))])
            ->sum('fee') ?: 0);

        $transferBalance = $transferIn - $transferOut;

        // Active sponsor weekly installment
        $activeSponsor  = SponsorService::getActiveContractForTeam((int)$team->id);
        $weeklySponsors = $activeSponsor ? SponsorService::weeklyInstallment($activeSponsor) : 0;

        // ── Top movers (24h via TrainingSnapshot) ──────────────────────────
        $improvers = TrainingSnapshot::getTopImprovers((int)$team->id, 3);
        $decliners = self::getTopDecliners((int)$team->id, 3);

        // ── Market opportunities ───────────────────────────────────────────
        // Pending bids expiring within 24h
        $expiringBids = (int) MarketBid::find()
            ->where(['team_id' => $team->id, 'status' => MarketBid::STATUS_PENDING])
            ->andWhere(['<=', 'expires_at', time() + 86400])
            ->count();

        // Incoming transfer bids on the team's listed players
        $incomingBids = \app\models\TransferOffer::pendingIncomingCount((int) $team->id);

        // ── Next match ─────────────────────────────────────────────────
        // Issue #76: must agree with SeasonStatusService::forTeam()'s next_fixture, which
        // only looks at league/cup/playoff competitions — otherwise a Youth (Primavera)
        // fixture can slip in here and show a different "next match" than the dashboard.
        $nextFixture = Yii::$app->db->createCommand(
            'SELECT f.match_date, th.name AS home, ta.name AS away
             FROM {{%fixture}} f
             JOIN {{%team}} th ON th.id = f.home_team_id
             JOIN {{%team}} ta ON ta.id = f.away_team_id
             JOIN {{%competition}} c ON c.id = f.competition_id
             WHERE f.status = :s
               AND (f.home_team_id = :tid OR f.away_team_id = :tid2)
               AND f.match_date >= :now
               AND c.type IN (:tLeague, :tCup, :tPlayoff)
             ORDER BY f.match_date ASC LIMIT 1',
            [
                ':s' => 'scheduled', ':tid' => $team->id, ':tid2' => $team->id, ':now' => time(),
                ':tLeague' => Competition::TYPE_LEAGUE, ':tCup' => Competition::TYPE_CUP, ':tPlayoff' => Competition::TYPE_PLAYOFF,
            ]
        )->queryOne();

        // ── Build texts ────────────────────────────────────────────────────
        $title = Yii::t('app', 'Daily Report') . ' — ' . $team->name;

        // Structured payload consumed by views/news/index.php to render a
        // readable card (instead of a single-line wall of text).
        $body = json_encode([
            'squad' => [
                'avgForm'        => $avgForm,
                'avgFreshness'   => $avgFreshness,
                'injured'        => $injured,
                'suspended'      => $suspended,
                'youthSuspended' => $youthSuspended,
            ],
            'finance' => [
                'budget'          => $budget,
                'weeklyWages'     => $weeklyWages,
                'weeklySponsors'  => $weeklySponsors,
                'transferBalance' => $transferBalance,
            ],
            'improvers' => array_map(static fn($r) => ['name' => $r['name'], 'delta' => (int)$r['delta']],
                array_filter($improvers, static fn($r) => (int)$r['delta'] > 0)),
            'decliners' => array_map(static fn($r) => ['name' => $r['name'], 'delta' => (int)$r['delta']],
                array_filter($decliners, static fn($r) => (int)$r['delta'] < 0)),
            'market' => [
                'expiringBids' => $expiringBids,
                'incomingBids' => $incomingBids,
            ],
            'nextFixture' => $nextFixture ? [
                'home'      => $nextFixture['home'],
                'away'      => $nextFixture['away'],
                'matchDate' => (int) $nextFixture['match_date'],
            ] : null,
        ], JSON_UNESCAPED_UNICODE) ?: '{}';

        // Compact Telegram version
        $tgTop = !empty($improvers) && (int)($improvers[0]['delta'] ?? 0) > 0
            ? '📈 ' . NotificationService::tgEscape($improvers[0]['name']) . ' +' . $improvers[0]['delta']
            : '';
        $tgBot = !empty($decliners) && (int)($decliners[0]['delta'] ?? 0) < 0
            ? '📉 ' . NotificationService::tgEscape($decliners[0]['name']) . ' ' . $decliners[0]['delta']
            : '';
        $tgMovers = implode(' | ', array_filter([$tgTop, $tgBot]));

        $tgMarket = array_filter([
            $expiringBids > 0 ? "⏳{$expiringBids} " . Yii::t('app', 'bids exp.') : '',
            $incomingBids > 0 ? "💬{$incomingBids} " . Yii::t('app', 'offers in') : '',
        ]);

        $tgSuspended = "🟥{$suspended}";
        if ($youthSuspended > 0) {
            $tgSuspended .= " · 🌱🟥{$youthSuspended}";
        }
        $matchDateFormatted = $nextFixture
            ? (new \DateTime('@' . (int)$nextFixture['match_date']))
                ->setTimezone(new \DateTimeZone('Europe/Rome'))
                ->format('d/m H:i')
            : '';

        $telegramText = "📊 <b>" . Yii::t('app', 'Daily Report') . "</b> — " . NotificationService::tgEscape($team->name) . "\n"
            . "⚽ " . Yii::t('app', 'Form') . " {$avgForm}% · "
            . Yii::t('app', 'Fresh') . " {$avgFreshness}% · 🏥{$injured} {$tgSuspended}\n"
            . "💰 €" . number_format($budget, 0, ',', '.') . " · "
            . Yii::t('app', 'Wages') . " €" . number_format($weeklyWages, 0, ',', '.') . "/w"
            . ($tgMovers ? "\n" . $tgMovers : '')
            . (!empty($tgMarket) ? "\n🛒 " . implode(' · ', $tgMarket) : '')
            . ($nextFixture ? "\n⏰ {$matchDateFormatted} " . $nextFixture['home'] . ' vs ' . $nextFixture['away'] : '');

        return new self($title, $body, $telegramText);
    }

    /** Top N players by negative general_skill delta (decliners). */
    private static function getTopDecliners(int $teamId, int $limit): array
    {
        $sql = <<<SQL
SELECT s.player_id,
       p.name,
       p.position,
       s.general_skill                                       AS current_skill,
       s.general_skill - COALESCE(prev.general_skill, s.general_skill) AS delta
FROM {{%training_snapshot}} s
JOIN {{%player}} p ON p.id = s.player_id
LEFT JOIN {{%training_snapshot}} prev
       ON prev.player_id = s.player_id
      AND prev.snapshot_date = (
              SELECT MAX(s2.snapshot_date)
              FROM {{%training_snapshot}} s2
              WHERE s2.player_id = s.player_id
                AND s2.snapshot_date < s.snapshot_date
          )
WHERE s.team_id = :t
  AND s.snapshot_date = (SELECT MAX(s3.snapshot_date) FROM {{%training_snapshot}} s3 WHERE s3.team_id = :t2)
ORDER BY delta ASC
LIMIT :lim
SQL;
        return Yii::$app->db->createCommand($sql, [
            ':t' => $teamId, ':t2' => $teamId, ':lim' => $limit,
        ])->queryAll();
    }
}
