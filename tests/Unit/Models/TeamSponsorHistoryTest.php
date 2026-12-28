<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\TeamSponsor;
use Codeception\Test\Unit;
use Yii;

/**
 * Issue #79: proposals nobody accepted end as STATUS_EXPIRED like expired contracts.
 * The history tells them apart by their window: hours for a proposal, a season for a contract.
 */
final class TeamSponsorHistoryTest extends Unit
{
    private const TEAM_ID = 99865;
    private const SPONSOR_ID = 99865;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => null, 'is_cpu' => 1,
            'name' => '_test_sponsor_history_', 'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%sponsor}}', [
            'id' => self::SPONSOR_ID, 'name' => '_test_sponsor_', 'base_payment' => 100_000,
        ])->execute();
        $rows = [
            ['expired', $now - 10 * 86400, $now - 10 * 86400 + 5 * 3600],   // lapsed proposal
            ['expired', $now - 400 * 86400, $now - 35 * 86400],            // expired contract
            ['terminated', $now - 100 * 86400, $now - 99 * 86400],         // contract ended early
            ['active', $now - 5 * 86400, $now + 360 * 86400],              // current contract
            ['offered', $now, $now + 4 * 3600],                            // open proposal
        ];
        foreach ($rows as [$status, $signed, $ends]) {
            $db->createCommand()->insert('{{%team_sponsor}}', [
                'team_id' => self::TEAM_ID, 'sponsor_id' => self::SPONSOR_ID,
                'signed_at' => $signed, 'ends_at' => $ends, 'status' => $status,
            ])->execute();
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testLapsedProposalsAreSeparatedFromContracts(): void
    {
        $base = TeamSponsor::find()->where(['team_id' => self::TEAM_ID])
            ->andWhere(['not in', 'status', [TeamSponsor::STATUS_OFFERED]]);
        $lapsed = TeamSponsor::lapsedOfferCondition();

        $this->assertSame(1, (int) (clone $base)->andWhere($lapsed)->count());
        $this->assertSame(3, (int) (clone $base)->andWhere(['not', $lapsed])->count());
    }

    public function testHistoryLabels(): void
    {
        Yii::$app->language = 'en-US';
        $labels = [];
        foreach (TeamSponsor::find()->where(['team_id' => self::TEAM_ID])->orderBy(['signed_at' => SORT_ASC])->all() as $row) {
            $labels[$row->status . ($row->isLapsedOffer() ? '-lapsed' : '')] = $row->historyStatusLabel();
        }

        $this->assertSame('Proposal lapsed', $labels['expired-lapsed']);
        $this->assertSame('Expired', $labels['expired']);
        $this->assertSame('Terminated', $labels['terminated']);
        $this->assertSame('Active', $labels['active']);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%team_sponsor}}', ['team_id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%sponsor}}', ['id' => self::SPONSOR_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
    }
}
