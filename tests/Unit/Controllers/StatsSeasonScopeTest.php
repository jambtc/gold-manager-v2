<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\StatsController;
use app\models\User;
use Yii;

/**
 * SIP-0250: le statistiche giocatori sono scopate per fixture.season, non per competition.season
 * (che è sempre quella corrente). Così i dati della stagione 1 non appaiono sotto la stagione 2.
 */
final class StatsSeasonScopeTest extends \Codeception\Test\Unit
{
    private const USER_ID = 995091;
    private const COMP_ID = 995091;
    private const HOME_ID = 995091;
    private const AWAY_ID = 995092;
    private const PLAYER_ID = 9950911;
    private const FIXTURE_ID = 9950911;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_stats_scope_', 'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE, 'password_hash' => 'x', 'auth_key' => 'stats-scope',
            'telegram_enabled' => 0, 'country_code' => 'IT', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        // Competizione alla stagione 2 (riusata), ma la fixture con dati è di stagione 1.
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_stats_league_', 'type' => 'league',
            'season' => 2, 'country_code' => 'IT', 'tier' => 1, 'group_number' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([[self::HOME_ID, '_stats_home_'], [self::AWAY_ID, '_stats_away_']] as [$id, $name]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'name' => $name, 'is_cpu' => 1, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID, 'team_id' => self::HOME_ID, 'name' => 'Bomber ScopeTest',
            'number' => null, 'position' => 'FW', 'age' => 25, 'nationality' => 'IT', 'foot' => 'R',
            'is_youth' => 0, 'growth_rate' => 1.0, 'is_academy_player' => 0,
            'skill_po' => 20, 'skill_df' => 40, 'skill_cn' => 60, 'skill_pa' => 60,
            'skill_rg' => 50, 'skill_cr' => 60, 'skill_tc' => 65, 'skill_tr' => 60,
            'experience' => 20, 'general_skill' => 70, 'form' => 60, 'freshness' => 100,
            'condition' => 100, 'morale' => 60, 'morale_low_weeks' => 0, 'injury_weeks' => 0,
            'yellow_cards' => 0, 'red_cards' => 0, 'suspended_matches' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        // Fixture di STAGIONE 1, finita.
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::FIXTURE_ID, 'competition_id' => self::COMP_ID,
            'home_team_id' => self::HOME_ID, 'away_team_id' => self::AWAY_ID,
            'match_date' => $now - 30 * 86400, 'home_score' => 3, 'away_score' => 0,
            'status' => 2, 'season' => 1, 'language' => 'it-IT',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%player_stat}}', [
            'fixture_id' => self::FIXTURE_ID, 'player_id' => self::PLAYER_ID, 'team_id' => self::HOME_ID,
            'goals' => 3, 'assists' => 0, 'yellow_cards' => 0, 'red_cards' => 0,
            'minutes_played' => 90, 'penalties_scored' => 0, 'saves' => 0, 'clean_sheet' => 0,
            'created_at' => $now,
        ])->execute();
        // Fixture di STAGIONE 2 (programmata, senza statistiche): rende la stagione 2 selezionabile.
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => self::FIXTURE_ID + 1, 'competition_id' => self::COMP_ID,
            'home_team_id' => self::AWAY_ID, 'away_team_id' => self::HOME_ID,
            'match_date' => $now + 7 * 86400, 'status' => 0, 'season' => 2, 'language' => 'it-IT',
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->request->setQueryParams([]);
        $this->cleanup();
    }

    public function testSeasonOneGoalsDoNotLeakIntoSeasonTwo(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $controller = new StatsController('stats', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        // Stagione 1: il bomber compare (3 gol reali).
        Yii::$app->request->setQueryParams(['season' => 1, 'tier' => '', 'country' => 'ALL']);
        $html1 = $controller->actionScorers();
        $this->assertStringContainsString('Bomber ScopeTest', $html1);

        // Stagione 2: nessun dato (la fixture coi gol è di stagione 1) → niente leak.
        Yii::$app->request->setQueryParams(['season' => 2, 'tier' => '', 'country' => 'ALL']);
        $html2 = $controller->actionScorers();
        $this->assertStringNotContainsString('Bomber ScopeTest', $html2);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%player_stat}}', ['fixture_id' => self::FIXTURE_ID])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::HOME_ID, self::AWAY_ID]])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}
