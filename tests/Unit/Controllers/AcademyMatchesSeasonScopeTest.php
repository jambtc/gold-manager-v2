<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\models\Fixture;
use Yii;

/**
 * SIP-0256: il calendario youth (Academy › Matches) deve mostrare solo la stagione corrente della
 * competizione, non fondere le stagioni (es. 32/60). Verifica l'invariante di scoping usata da
 * AcademyController::actionMatches (filtro fixture per competition_id + season corrente).
 */
final class AcademyMatchesSeasonScopeTest extends \Codeception\Test\Unit
{
    private const COMP_ID = 995111; // youth competition, season 2
    private const HOME_ID = 995111;
    private const AWAY_ID = 995112;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        foreach ([[self::HOME_ID, '_ym_home_'], [self::AWAY_ID, '_ym_away_']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'name' => $name, 'is_cpu' => 1, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_ym_youth_', 'type' => 'youth',
            'season' => 2, 'country_code' => 'IT', 'tier' => 3, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        $day = 86400;
        // Stagione 1 (storico youth fuso): 3 giornate finite — NON devono comparire.
        for ($i = 1; $i <= 3; $i++) {
            $this->insertFixture($now - (30 - $i) * $day, Fixture::STATUS_FINISHED, 1);
        }
        // Stagione 2 (corrente): 4 giornate.
        for ($i = 1; $i <= 4; $i++) {
            $this->insertFixture($now + $i * $day, Fixture::STATUS_SCHEDULED, 2);
        }
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testCurrentSeasonScopingIsolatesYouthCalendar(): void
    {
        $competition = \app\models\Competition::findOne(self::COMP_ID);

        // Senza scoping (bug): 7 giornate fuse (3 + 4).
        $fused = (int) (new \yii\db\Query())
            ->select('COUNT(DISTINCT DATE(FROM_UNIXTIME(match_date)))')
            ->from('{{%fixture}}')
            ->where(['competition_id' => self::COMP_ID])
            ->scalar();
        $this->assertSame(7, $fused);

        // Con lo scoping usato da actionMatches: solo la stagione corrente (4 giornate).
        $scoped = Fixture::find()
            ->where(['competition_id' => $competition->id, 'season' => (int) $competition->season])
            ->all();
        $days = [];
        foreach ($scoped as $f) {
            $days[date('Y-m-d', (int) $f->match_date)] = true;
        }
        $this->assertSame(4, count($days), 'Solo le 4 giornate della stagione 2.');
        foreach ($scoped as $f) {
            $this->assertSame(2, (int) $f->season);
        }
    }

    private function insertFixture(int $matchDate, int $status, int $season): void
    {
        Yii::$app->db->createCommand()->insert('{{%fixture}}', [
            'competition_id' => self::COMP_ID,
            'home_team_id' => self::HOME_ID,
            'away_team_id' => self::AWAY_ID,
            'match_date' => $matchDate,
            'status' => $status,
            'season' => $season,
            'language' => 'it-IT',
            'created_at' => time(),
            'updated_at' => time(),
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
    }
}
