<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\components\SeasonHelper;
use app\controllers\TeamController;
use app\models\ClubFixturesSearch;
use app\models\Fixture;
use app\models\Team;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\base\Event;
use yii\db\Transaction;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\data\ActiveDataProvider;
use yii\web\BadRequestHttpException;

final class ClubFixturesSearchTest extends Unit
{
    private ?Transaction $_transaction = null;
    private array $_teams = [];
    private array $_competitions = [];
    private int $_season;
    private mixed $_identity;
    private array $_params;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_params = Yii::$app->request->queryParams;
        $this->_season = SeasonHelper::currentLeagueSeason() + 1;
        $now = time();
        for ($i = 0; $i < 3; $i++) {
            Yii::$app->db->createCommand()->insert('{{%team}}', ['name' => 'Club history ' . bin2hex(random_bytes(6)),
                'is_cpu' => 1, 'created_at' => $now, 'updated_at' => $now])->execute();
            $this->_teams[] = (int) Yii::$app->db->getLastInsertID();
        }
        foreach (['league', 'cup', 'friendly', 'youth', 'playoff', 'admin_test'] as $type) {
            Yii::$app->db->createCommand()->insert('{{%competition}}', ['name' => 'History ' . $type,
                'type' => $type, 'season' => $this->_season, 'created_at' => $now, 'updated_at' => $now])->execute();
            $this->_competitions[$type] = (int) Yii::$app->db->getLastInsertID();
        }
        Yii::$app->request->setQueryParams([]);
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->request->setQueryParams($this->_params);
        $this->_transaction?->rollBack();
    }

    private function fixture(string $type, int $status = Fixture::STATUS_FINISHED, ?int $season = null, bool $away = false, bool $unrelated = false): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', ['competition_id' => $this->_competitions[$type],
            'home_team_id' => $unrelated ? $this->_teams[2] : $this->_teams[$away ? 1 : 0],
            'away_team_id' => $this->_teams[$away ? 0 : 1], 'status' => $status,
            'season' => $season ?? $this->_season, 'match_date' => $now, 'created_at' => $now, 'updated_at' => $now])->execute();
        return (int) Yii::$app->db->getLastInsertID();
    }

    public function testDefaultSeasonIncludesEveryPublicCompetitionAndBothVenues(): void
    {
        $expected = [];
        foreach (['league', 'cup', 'friendly', 'youth', 'playoff'] as $type) {
            $expected[] = $this->fixture($type);
            $expected[] = $this->fixture($type, Fixture::STATUS_SCHEDULED, null, true);
        }
        $this->fixture('league', Fixture::STATUS_FINISHED, $this->_season - 1);
        $this->fixture('admin_test');
        $this->fixture('league', Fixture::STATUS_FINISHED, $this->_season + 1, false, true);
        $search = new ClubFixturesSearch();
        $provider = $search->search($this->_teams[0], ['team_id' => $this->_teams[2], 'per-page' => 10000]);
        $this->assertSame($this->_season, $search->season);
        $this->assertSame($expected, array_map(static fn(Fixture $f) => (int) $f->id, $provider->getModels()));
        $this->assertNotContains($this->_season + 1, $search->seasons);
        $this->assertSame(20, $provider->pagination->pageSize);
        foreach ($provider->getModels() as $fixture) {
            foreach (['competition', 'homeTeam', 'awayTeam'] as $relation) {
                $this->assertTrue($fixture->isRelationPopulated($relation));
            }
        }
    }

    public function testHistoricalSeasonUsesFixtureStampAcrossDifferentCompetitions(): void
    {
        $old = $this->fixture('cup', Fixture::STATUS_FINISHED, $this->_season - 1, true);
        $this->fixture('league', Fixture::STATUS_SCHEDULED);
        $provider = (new ClubFixturesSearch())->search($this->_teams[0], ['season' => (string) ($this->_season - 1)]);
        $this->assertSame([$old], array_map(static fn(Fixture $f) => (int) $f->id, $provider->getModels()));
    }

    /** @dataProvider statusProvider */
    public function testStatusAndCompetitionFilters(string $status, int $value): void
    {
        $wanted = $this->fixture('friendly', $value);
        $this->fixture('league', $value);
        $this->fixture('friendly', $value === Fixture::STATUS_FINISHED ? Fixture::STATUS_SCHEDULED : Fixture::STATUS_FINISHED);
        $provider = (new ClubFixturesSearch())->search($this->_teams[0], ['type' => 'friendly', 'status' => $status]);
        $this->assertSame([$wanted], array_map(static fn(Fixture $f) => (int) $f->id, $provider->getModels()));
    }

    public static function statusProvider(): array
    {
        return [['scheduled', 0], ['playing', 1], ['finished', 2]];
    }

    public function testPaginationLoadsOnlyDisplayedModels(): void
    {
        $ids = [];
        for ($i = 0; $i < 23; $i++) {
            $ids[] = $this->fixture('league');
        }
        $loaded = 0;
        $handler = static function () use (&$loaded): void {
            $loaded++;
        };
        Event::on(Fixture::class, Fixture::EVENT_AFTER_FIND, $handler);
        try {
            $provider = (new ClubFixturesSearch())->search($this->_teams[0], ['page' => '2']);
            $this->assertSame(23, $provider->getTotalCount());
            $this->assertSame(array_slice($ids, 20), array_map(static fn(Fixture $f) => (int) $f->id, $provider->getModels()));
            $this->assertSame(3, $loaded);
            $url = $provider->pagination->createUrl(0);
            $this->assertStringContainsString('club-matches', $url);
            $this->assertStringContainsString('season=', $url);
        } finally {
            Event::off(Fixture::class, Fixture::EVENT_AFTER_FIND, $handler);
        }
    }

    /** @dataProvider invalidProvider */
    public function testMalformedOrUnavailableFiltersAreRejected(array $params): void
    {
        $this->expectException(BadRequestHttpException::class);
        (new ClubFixturesSearch())->search($this->_teams[0], $params);
    }

    public static function invalidProvider(): array
    {
        return [[['season' => ['1']]], [['season' => '1 OR 1=1']], [['season' => '999999']],
            [['page' => ['1']]], [['page' => 0]], [['page' => '999999999999999999']],
            [['type' => ['league']]], [['type' => 'admin_test']], [['status' => ['all']]], [['status' => 'bogus']]];
    }

    public function testEmptyClubStillOffersCurrentSeason(): void
    {
        $search = new ClubFixturesSearch();
        $provider = $search->search($this->_teams[0], []);
        $this->assertSame([$this->_season], $search->seasons);
        $this->assertSame(0, $provider->getTotalCount());
    }

    public function testRenderedNamesAreEncodedAndYouthHasNoReplay(): void
    {
        $senior = $this->fixture('cup');
        $youth = $this->fixture('youth');
        $name = '<img src=x onerror=alert(1)>';
        Yii::$app->db->createCommand()->update('{{%team}}', ['name' => $name], ['id' => $this->_teams[0]])->execute();
        Yii::$app->db->createCommand()->update('{{%fixture}}', ['home_penalties' => 4, 'away_penalties' => 3], ['id' => $senior])->execute();
        $filters = new ClubFixturesSearch();
        $provider = $filters->search($this->_teams[0], []);
        $html = Yii::$app->view->renderFile('@app/views/team/_matches.php', [
            'team' => Team::findOne($this->_teams[0]), 'filters' => $filters, 'provider' => $provider,
        ]);
        $this->assertStringNotContainsString($name, $html);
        $this->assertStringContainsString('&lt;img', $html);
        $this->assertStringContainsString(Html::encode(Url::to(['/fixture/replay', 'id' => $senior])), $html);
        $this->assertStringNotContainsString(Html::encode(Url::to(['/fixture/replay', 'id' => $youth])), $html);
        $this->assertStringContainsString('4-3', $html);
    }

    public function testProfileKeepsGuestPublicWithoutLoadingMatchHistory(): void
    {
        $controller = new class ('team', Yii::$app) extends TeamController {
            public array $captured = [];

            public function render($view, $params = []): string
            {
                $this->captured = $params;
                return '';
            }
        };
        Yii::$app->user->setIdentity(null);
        $controller->actionProfile($this->_teams[0]);
        $this->assertNull($controller->captured['matchProvider']);
        $this->assertNull($controller->captured['matchFilters']);
        Yii::$app->user->setIdentity(new User(['id' => 123, 'role' => User::ROLE_MANAGER, 'status' => User::STATUS_ACTIVE]));
        $controller->actionProfile($this->_teams[0]);
        $this->assertInstanceOf(ClubFixturesSearch::class, $controller->captured['matchFilters']);
        $this->assertInstanceOf(ActiveDataProvider::class, $controller->captured['matchProvider']);
        $this->assertSame(0, $controller->captured['matchProvider']->getTotalCount());
    }
}
