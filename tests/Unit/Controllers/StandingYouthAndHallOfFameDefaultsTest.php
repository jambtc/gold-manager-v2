<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\components\SeasonHelper;
use app\controllers\HallOfFameController;
use app\controllers\StandingController;
use app\models\Competition;
use app\models\User;
use Codeception\Test\Unit;
use Yii;

/**
 * Issue #82: the Primavera switcher lists only this season's leagues with the senior-style
 * label, and the Hall of Fame opens on the manager's own league.
 */
final class StandingYouthAndHallOfFameDefaultsTest extends Unit
{
    private const USER_ID = 998261;
    private const TEAM_ID = 998261;
    private const LEAGUE_ID = 998261;
    private const YOUTH_NOW = 998262;
    private const YOUTH_OLD = 998263;
    private const OTHER_LEAGUE = 998264;
    private const OLD_LEAGUE = 998265;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        $season = SeasonHelper::currentLeagueSeason();
        $db = Yii::$app->db;
        $db->createCommand()->insert('{{%user}}', [
            'id' => self::USER_ID, 'username' => '_std_youth_hof_', 'role' => User::ROLE_MANAGER,
            'status' => User::STATUS_ACTIVE, 'password_hash' => 'x', 'auth_key' => 'std-youth-hof',
            'telegram_enabled' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM_ID, 'user_id' => self::USER_ID, 'name' => '_std_youth_team_',
            'is_cpu' => 0, 'budget' => 0, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $competitions = [
            [self::LEAGUE_ID, '_hof_own_league_', 'league', $season, 'ZZ', 3],
            [self::OTHER_LEAGUE, '_hof_other_league_', 'league', $season, 'AA', 1],
            [self::OLD_LEAGUE, '_hof_old_league_', 'league', max(0, $season - 1), 'AB', 2],
            [self::YOUTH_NOW, '_youth_now_', 'youth', $season, 'ZZ', 3],
            [self::YOUTH_OLD, '_youth_old_', 'youth', max(0, $season - 1), 'ZZ', 3],
        ];
        foreach ($competitions as [$id, $name, $type, $compSeason, $country, $tier]) {
            $db->createCommand()->insert('{{%competition}}', [
                'id' => $id, 'name' => $name, 'type' => $type, 'season' => $compSeason,
                'country_code' => $country, 'tier' => $tier, 'group_number' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        // The old-season league row is inserted first, so an unordered query would pick it.
        foreach ([self::OLD_LEAGUE, self::LEAGUE_ID, self::YOUTH_NOW] as $competitionId) {
            $db->createCommand()->insert('{{%standing}}', [
                'competition_id' => $competitionId, 'team_id' => self::TEAM_ID, 'played' => 0, 'won' => 0,
                'drawn' => 0, 'lost' => 0, 'goals_for' => 0, 'goals_against' => 0, 'points' => 0,
                'clean_sheets' => 0, 'created_at' => $now, 'updated_at' => $now,
            ])->execute();
        }
        // The other league sorts first (country AA): without the fix it would be the default.
        foreach ([[self::OTHER_LEAGUE, 'AA', 1, '_hof_other_league_'], [self::OLD_LEAGUE, 'AB', 2, '_hof_old_league_'], [self::LEAGUE_ID, 'ZZ', 3, '_hof_own_league_']] as [$id, $country, $tier, $name]) {
            $db->createCommand()->insert('{{%competition_honour}}', [
                'source_kind' => 'league', 'source_id' => $id, 'season' => 1, 'series_key' => 'league:' . $id,
                'competition_id' => $id, 'country_code' => $country, 'tier' => $tier, 'group_number' => 1,
                'competition_name' => $name, 'winner_identity' => 1, 'winner_name' => '_hof_winner_',
                'color_left' => '#ffffff', 'color_right' => '#000000', 'points' => 50,
                'completed_at' => $now, 'provenance' => 'test', 'created_at' => $now,
            ])->execute();
        }
        Yii::$app->assetManager->basePath = sys_get_temp_dir() . '/gm-test-assets';
        Yii::$app->assetManager->baseUrl = '/assets';
        if (!is_dir(Yii::$app->assetManager->basePath)) {
            mkdir(Yii::$app->assetManager->basePath, 0777, true);
        }
        Yii::$app->language = 'en-US';
        Yii::$app->user->login(User::findIdentity(self::USER_ID));
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        $this->cleanup();
    }

    public function testYouthSwitcherListsOnlyCurrentSeasonWithSeniorLabel(): void
    {
        $controller = new StandingController('standing', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        $html = $controller->actionYouth(self::YOUTH_NOW);

        $this->assertStringContainsString('value="' . self::YOUTH_NOW . '"', $html);
        $this->assertStringNotContainsString('value="' . self::YOUTH_OLD . '"', $html);
        $label = Competition::findOne(self::YOUTH_NOW)->getYouthLabel();
        $this->assertStringContainsString('(ZZ) - Primavera', $label);
        $this->assertStringContainsString($label, $html);
        // Before the first match no position is shown.
        $this->assertStringContainsString('—', $html);
    }

    public function testHallOfFameOpensOnOwnLeague(): void
    {
        Yii::$app->request->setQueryParams([]);
        $controller = new HallOfFameController('hall-of-fame', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        $html = $controller->actionIndex();

        $this->assertMatchesRegularExpression('#<h2 id="champion-title">_hof_own_league_</h2>#', $html);
    }

    public function testHallOfFameKeepsAnExplicitChoice(): void
    {
        Yii::$app->request->setQueryParams(['country' => 'AA']);
        $controller = new HallOfFameController('hall-of-fame', Yii::$app);
        $controller->layout = false;
        Yii::$app->controller = $controller;

        $html = $controller->actionIndex();

        $this->assertMatchesRegularExpression('#<h2 id="champion-title">_hof_other_league_</h2>#', $html);
    }

    private function cleanup(): void
    {
        $db = Yii::$app->db;
        $ids = [self::LEAGUE_ID, self::OTHER_LEAGUE, self::OLD_LEAGUE, self::YOUTH_NOW, self::YOUTH_OLD];
        $db->createCommand()->delete('{{%competition_honour}}', ['competition_id' => $ids])->execute();
        $db->createCommand()->delete('{{%standing}}', ['competition_id' => $ids])->execute();
        $db->createCommand()->delete('{{%competition}}', ['id' => $ids])->execute();
        $db->createCommand()->delete('{{%team}}', ['id' => self::TEAM_ID])->execute();
        $db->createCommand()->delete('{{%user}}', ['id' => self::USER_ID])->execute();
    }
}
