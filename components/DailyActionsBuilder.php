<?php

declare(strict_types=1);

namespace app\components;

use app\models\Contract;
use app\models\Formation;
use app\models\FormationSlot;
use app\models\MarketBid;
use app\models\Player;
use app\models\ScoutingReport;
use app\models\Team;
use app\models\TeamSponsor;
use app\models\TransferOffer;
use Yii;
use yii\helpers\Url;

/**
 * SIP-0099: Builds the list of recommended daily actions for a manager.
 *
 * Each action: ['icon', 'label', 'url', 'urgency' => high|medium|low]
 */
final class DailyActionsBuilder
{
    /** @return array<int, array{icon:string, label:string, url:string, urgency:string}> */
    public static function build(Team $team): array
    {
        $actions = [];
        $teamId  = (int) $team->id;

        $currentSeason = (int) (Yii::$app->db->createCommand(
            'SELECT MIN(season) FROM {{%competition}}'
        )->queryScalar() ?: 1);

        $formationUrl = Url::to(['/formation/view']);

        // ── 1. Formation incomplete ────────────────────────────────────────
        $formation = Formation::activeForTeam((int) $teamId);
        if ($formation) {
            $starters = (int) FormationSlot::find()
                ->where(['formation_id' => $formation->id])
                ->andWhere(['IS NOT', 'player_id', null])
                ->count();
            if ($starters < 11) {
                $actions[] = [
                    'icon'    => 'bi-person-plus-fill',
                    'label'   => Yii::t('app', 'Formation incomplete: {n}/11 starters set.', ['n' => $starters]),
                    'url'     => $formationUrl,
                    'urgency' => 'high',
                ];
            }
        }

        // ── 2. Contracts expiring this season ──────────────────────────────
        $expiringContracts = Contract::find()
            ->where(['team_id' => $teamId, 'status' => Contract::STATUS_ACTIVE])
            ->andWhere(['season_end' => $currentSeason])
            ->count();
        if ($expiringContracts > 0) {
            $actions[] = [
                'icon'    => 'bi-file-earmark-x',
                'label'   => Yii::t('app', '{n} contract(s) expire at end of this season.', ['n' => $expiringContracts]),
                'url'     => Url::to(['/contract/index']),
                'urgency' => 'high',
            ];
        }

        // ── 3. No active sponsor ───────────────────────────────────────────
        $activeSponsor = TeamSponsor::find()
            ->where(['team_id' => $teamId, 'status' => TeamSponsor::STATUS_ACTIVE])
            ->exists();
        if (!$activeSponsor) {
            $actions[] = [
                'icon'    => 'bi-briefcase',
                'label'   => Yii::t('app', 'No active sponsor. Check available offers.'),
                'url'     => Url::to(['/sponsor/index']),
                'urgency' => 'medium',
            ];
        }

        // ── 4. Injured players ─────────────────────────────────────────────
        $injured = (int) Player::find()
            ->where(['team_id' => $teamId, 'is_youth' => 0])
            ->andWhere(['>', 'injury_weeks', 0])
            ->count();
        if ($injured > 0) {
            $actions[] = [
                'icon'    => 'bi-hospital',
                'label'   => Yii::t('app', '{n} player(s) injured — check formation.', ['n' => $injured]),
                'url'     => $formationUrl,
                'urgency' => 'medium',
            ];
        }

        // ── 5. Suspended players ──────────────────────────────────────────
        $suspended = (int) Player::find()
            ->where(['team_id' => $teamId, 'is_youth' => 0])
            ->andWhere(['>', 'suspended_matches', 0])
            ->count();
        if ($suspended > 0) {
            $actions[] = [
                'icon'    => 'bi-card-text',
                'label'   => Yii::t('app', '{n} player(s) suspended for next match.', ['n' => $suspended]),
                'url'     => $formationUrl,
                'urgency' => 'medium',
            ];
        }

        // ── 6. Ready scout reports ─────────────────────────────────────────
        $readyReports = (int) ScoutingReport::find()
            ->where(['team_id' => $teamId, 'status' => 'ready'])
            ->andWhere(['>=', 'ready_at', time() - 7 * 86400])
            ->count();
        if ($readyReports > 0) {
            $actions[] = [
                'icon'    => 'bi-binoculars',
                'label'   => Yii::t('app', '{n} scout report(s) ready.', ['n' => $readyReports]),
                'url'     => Url::to(['/scouting/index']),
                'urgency' => 'low',
            ];
        }

        // ── 7. Bids expiring within 4 hours ───────────────────────────────
        $urgentBids = (int) MarketBid::find()
            ->where(['team_id' => $teamId, 'status' => MarketBid::STATUS_PENDING])
            ->andWhere(['<=', 'expires_at', time() + 4 * 3600])
            ->count();
        if ($urgentBids > 0) {
            $actions[] = [
                'icon'    => 'bi-clock-history',
                'label'   => Yii::t('app', '{n} bid(s) expiring in less than 4 hours.', ['n' => $urgentBids]),
                'url'     => Url::to(['/transfer/market']),
                'urgency' => 'high',
            ];
        }

        // ── 8. Incoming transfer offers ────────────────────────────────────
        $incomingBids = TransferOffer::pendingIncomingCount($teamId);
        if ($incomingBids > 0) {
            $actions[] = [
                'icon'    => 'bi-envelope-open',
                'label'   => Yii::t('app', '{n} transfer offer(s) waiting for your response.', ['n' => $incomingBids]),
                'url'     => Url::to(['/transfer/market']),
                'urgency' => 'high',
            ];
        }

        // ── 9. Low budget warning ─────────────────────────────────────────
        // Issue #39: totalWageBill() is the season total; compare the weekly share.
        $weeklyWages = SeasonHelper::periodicWage($team->totalWageBill());
        if ($weeklyWages > 0 && (int) $team->budget < $weeklyWages * 2) {
            $actions[] = [
                'icon'    => 'bi-exclamation-triangle',
                'label'   => Yii::t('app', 'Budget covers less than 2 weeks of wages.'),
                'url'     => Url::to(['/site/index']),
                'urgency' => 'high',
            ];
        }

        usort($actions, fn($a, $b) => match(true) {
            $a['urgency'] === 'high'   && $b['urgency'] !== 'high'   =>  -1,
            $a['urgency'] !== 'high'   && $b['urgency'] === 'high'   =>   1,
            $a['urgency'] === 'medium' && $b['urgency'] === 'low'    =>  -1,
            $a['urgency'] === 'low'    && $b['urgency'] === 'medium' =>   1,
            default => 0,
        });

        return $actions;
    }
}
