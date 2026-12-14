<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\PlayerController;
use app\models\User;
use Yii;

/**
 * SIP-0250: la scheda giocatore scopa le statistiche per fixture.season (selettore stagioni),
 * mostra la stagione scelta e una card dei totali di carriera.
 */
final class PlayerViewSeasonTest extends \Codeception\Test\Unit
{
    private const USER_ID = 995101;
    private const TEAM_ID = 995101;
    private const RIVAL_ID = 995102;
    private const COMP_ID = 995101;
    private const PLAYER_ID = 9951011;
    private const FX1 = 9951011; // stagione 1
    private const FX2 = 9951012; // stagione 2

    protected function _before(): void
    {
        $this->cleanup();
        Yii::$app->set('playerValuator', ['class' => \app\components\PlayerValuator::class]);
        $now = time();
        $db = Yii::$app->db;

        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_pv_season_', 'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE, 'password_hash' => 'x', 'auth_key' => 'pv-season',
            'telegram_enabled' => 0, 'country_code' => 'IT', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        foreach ([[self::TEAM_ID, self::USER_ID, '_pv_home_', 0], [self::RIVAL_ID, null, '_pv_away_', 1]] as [$id, $uid, $name, $cpu]) {
            $db->createCommand()->insert('{{%team}}', [
                'id' => $id, 'user_id' => $uid, 'name' => $name, 'is_cpu' => $cpu, 'budget' => 0,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        $db->createCommand()->insert('{{%competition}}', [
            'id' => self::COMP_ID, 'name' => '_pv_league_', 'type' => 'league', 'season' => 2,
            'country_code' => 'IT', 'tier' => 1, 'group_number' => 1, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%player}}', [
            'id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID, 'name' => 'Career TestMan',
            'position' => 'FW', 'age' => 26, 'nationality' => 'IT', 'foot' => 'R',
            'is_youth' => 0, 'growth_rate' => 1.0, 'is_academy_player' => 0,
            'skill_po' => 20, 'skill_df' => 40, 'skill_cn' => 60, 'skill_pa' => 60,
            'skill_rg' => 50, 'skill_cr' => 60, 'skill_tc' => 65, 'skill_tr' => 60,
            'experience' => 20, 'general_skill' => 70, 'form' => 60, 'freshness' => 100,
            'condition' => 100, 'morale' => 60, 'morale_low_weeks' => 0, 'injury_weeks' => 0,
            'yellow_cards' => 0, 'red_cards' => 0, 'suspended_matches' => 0, 'number' => 9,
            'created_at' => $now, 'updated_at' => $now,
        ])->execute();

        // Stagione 1: 5 gol / 1 assist. Stagione 2: 3 gol / 2 assist. Carriera: 8 / 3.
        $this->insertStat(self::FX1, 1, $now - 30 * 86400, 5, 1);
        $this->insertStat(self::FX2, 2, $now - 2 * 86400, 3, 2);
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->request->setQueryParams([]);
        $this->cleanup();
    }

    public function testSeasonSelectorScopingAndCareerCard(): void
    {
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $controller = new PlayerController('player', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        // Default: stagione corrente (2). Card carriera coi totali (8 / 3).
        $html = $controller->actionView(self::PLAYER_ID);
        $this->assertStringContainsString('Career totals', $html);
        $this->assertStringContainsString('8 / 3', $html, 'Totali carriera gol/assist.');
        $this->assertStringContainsString('3 / 2', $html, 'Stagione 2 selezionata di default.');

        // Selezione stagione 1: la card stagione mostra 5 / 1, i totali restano 8 / 3.
        Yii::$app->request->setQueryParams(['season' => 1]);
        $html1 = $controller->actionView(self::PLAYER_ID);
        $this->assertStringContainsString('5 / 1', $html1, 'Stagione 1 scopata correttamente.');
        $this->assertStringContainsString('8 / 3', $html1, 'Totali carriera invariati.');
    }

    public function testCurrentSeasonIsShownEvenIfNotPlayedYet(): void
    {
        // Il giocatore ha giocato solo la stagione 1 (rimuovo le statistiche di stagione 2).
        Yii::$app->db->createCommand()->delete('{{%player_stat}}', ['fixture_id' => self::FX2])->execute();

        Yii::$app->user->login(User::findIdentity(self::USER_ID));
        $controller = new PlayerController('player', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        // Default = stagione corrente (2), pur senza dati; i totali carriera restano 5 / 1.
        $html = $controller->actionView(self::PLAYER_ID);
        $this->assertStringContainsString('Career totals', $html);
        $this->assertStringContainsString('5 / 1', $html, 'Totali carriera dalla stagione 1.');
        // Il selettore include la stagione passata giocabile.
        $this->assertStringContainsString('value="1"', $html);
        $this->assertStringContainsString('value="2"', $html);
    }

    private function insertStat(int $fixtureId, int $season, int $date, int $goals, int $assists): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%fixture}}', [
            'id' => $fixtureId, 'competition_id' => self::COMP_ID,
            'home_team_id' => self::TEAM_ID, 'away_team_id' => self::RIVAL_ID,
            'match_date' => $date, 'home_score' => $goals, 'away_score' => 0, 'status' => 2,
            'season' => $season, 'language' => 'it-IT', 'created_at' => time(), 'updated_at' => time(),
        ])->execute();
        $db->createCommand()->insert('{{%player_stat}}', [
            'fixture_id' => $fixtureId, 'player_id' => self::PLAYER_ID, 'team_id' => self::TEAM_ID,
            'goals' => $goals, 'assists' => $assists, 'yellow_cards' => 0, 'red_cards' => 0,
            'minutes_played' => 90, 'penalties_scored' => 0, 'saves' => 0, 'clean_sheet' => 0,
            'rating' => 7.0, 'created_at' => time(),
        ])->execute();
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $db->createCommand()->delete('{{%player_stat}}', ['player_id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%fixture}}', ['competition_id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%player}}', ['id' => self::PLAYER_ID])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => self::COMP_ID])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => [self::TEAM_ID, self::RIVAL_ID]])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}
