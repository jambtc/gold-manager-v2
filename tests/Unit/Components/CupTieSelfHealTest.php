<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\components\CupCompetitionService;
use app\models\CupTie;
use app\models\CupTournament;
use app\models\Fixture;
use Yii;

/**
 * Un tie SCHEDULED con uno slot vuoto (partecipante rimosso dopo il sorteggio) deve diventare un
 * bye per la squadra presente, così il round si chiude e la coppa avanza invece di bloccarsi.
 */
final class CupTieSelfHealTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 995041;
    private const CUP_ID = 995041;
    private const T1 = 995041;
    private const T2 = 995042;
    private const T3 = 995043;
    private const FX_ID = 9950411;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        foreach ([[self::T1, '_cup_t1_'], [self::T2, '_cup_t2_'], [self::T3, '_cup_t3_']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'name' => $name, 'is_cpu' => 1, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }

        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_cup_heal_', 'type' => 'cup',
            'season' => 1, 'country_code' => 'GB', 'tier' => 1, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $db->createCommand()->insert('{{%cup_tournament}}', [
            'id' => self::CUP_ID, 'competition_id' => self::COMP_ID, 'scope' => 'national',
            'country_code' => 'GB', 'season' => 1, 'status' => CupTournament::STATUS_IN_PROGRESS,
            'current_round' => 1, 'total_rounds' => 2, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // Tie A: regolare, fixture finita (T1 batte T2), ancora scheduled -> verrà completata.
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::FX_ID, 'competition_id' => self::COMP_ID,
            'home_team_id' => self::T1, 'away_team_id' => self::T2, 'match_date' => $now - 3600,
            'home_score' => 2, 'away_score' => 0, 'status' => Fixture::STATUS_FINISHED,
            'season' => 1, 'language' => 'en-GB', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%cup_tie}}', [
            'cup_id' => self::CUP_ID, 'round_no' => 1, 'tie_order' => 1,
            'home_team_id' => self::T1, 'away_team_id' => self::T2, 'fixture_id' => self::FX_ID,
            'status' => CupTie::STATUS_SCHEDULED, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // Tie B: slot vuoto (home NULL), T3 senza avversario né fixture -> deve diventare bye.
        $db->createCommand()->insert('{{%cup_tie}}', [
            'cup_id' => self::CUP_ID, 'round_no' => 1, 'tie_order' => 2,
            'home_team_id' => null, 'away_team_id' => self::T3, 'fixture_id' => null,
            'status' => CupTie::STATUS_SCHEDULED, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testEmptySlotTieBecomesByeAndRoundAdvances(): void
    {
        CupCompetitionService::processTournament(CupTournament::findOne(self::CUP_ID));

        $tieB = CupTie::findOne(['cup_id' => self::CUP_ID, 'round_no' => 1, 'tie_order' => 2]);
        $this->assertSame(CupTie::STATUS_BYE, $tieB->status, 'Lo slot vuoto diventa bye.');
        $this->assertSame(self::T3, (int) $tieB->winner_team_id, 'La squadra presente passa.');

        $cup = CupTournament::findOne(self::CUP_ID);
        $this->assertSame(2, (int) $cup->current_round, 'Il round è avanzato al 2.');
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%cup_tie}}', ['cup_id' => self::CUP_ID])->execute();
        $db->createCommand()->delete('{{%cup_participant}}', ['cup_id' => self::CUP_ID])->execute();
        $db->createCommand()->delete('{{%cup_tournament}}', ['id' => self::CUP_ID])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::T1, self::T2, self::T3]])->execute();
    }
}
