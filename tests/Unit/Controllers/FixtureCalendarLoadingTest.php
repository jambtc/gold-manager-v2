<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\FixtureController;
use app\models\Fixture;
use app\models\User;
use Codeception\Test\Unit;
use Yii;
use yii\base\Event;
use yii\db\Transaction;

final class FixtureCalendarLoadingTest extends Unit
{
    private ?Transaction $_transaction = null;
    private int $_competitionId;
    private int $_teamId;
    private int $_rivalId;
    private mixed $_identity;
    private array $_query;
    private string $_timezone;

    protected function _before(): void
    {
        $this->_transaction = Yii::$app->db->beginTransaction();
        $this->_identity = Yii::$app->user->identity;
        $this->_query = Yii::$app->request->queryParams;
        $this->_timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Rome');
        $db = Yii::$app->db;
        $now = time();
        $db->createCommand()->insert('{{%user}}', ['username' => 'calendar-' . bin2hex(random_bytes(6)), 'role' => 'manager', 'status' => 'active', 'password_hash' => 'unused', 'auth_key' => 'unused', 'created_at' => $now, 'updated_at' => $now])->execute();
        $userId = (int) $db->getLastInsertID();
        Yii::$app->user->setIdentity(User::findOne($userId));
        $teams = [];
        for ($i = 0; $i < 2; $i++) {
            $db->createCommand()->insert('{{%team}}', ['name' => 'Calendar ' . bin2hex(random_bytes(6)), 'user_id' => $i === 0 ? $userId : null, 'is_cpu' => $i, 'budget' => 0, 'created_at' => $now, 'updated_at' => $now])->execute();
            $teams[] = (int) $db->getLastInsertID();
        }
        [$this->_teamId, $this->_rivalId] = $teams;
        $db->createCommand()->insert('{{%competition}}', ['name' => 'Calendar test', 'type' => 'league', 'season' => 2, 'created_at' => $now, 'updated_at' => $now])->execute();
        $this->_competitionId = (int) $db->getLastInsertID();
        $db->createCommand()->insert('{{%standing}}', ['competition_id' => $this->_competitionId, 'team_id' => $this->_teamId, 'created_at' => $now, 'updated_at' => $now])->execute();
        Yii::$app->request->setQueryParams([]);
    }

    protected function _after(): void
    {
        Yii::$app->user->setIdentity($this->_identity);
        Yii::$app->request->setQueryParams($this->_query);
        date_default_timezone_set($this->_timezone);
        $this->_transaction?->rollBack();
    }

    private function insert(string $date, int $status = Fixture::STATUS_SCHEDULED): int
    {
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%fixture}}', ['competition_id' => $this->_competitionId, 'home_team_id' => $this->_teamId, 'away_team_id' => $this->_rivalId, 'season' => 2, 'match_date' => strtotime($date), 'status' => $status, 'created_at' => $now, 'updated_at' => $now])->execute();
        return (int) Yii::$app->db->getLastInsertID();
    }

    private function capture(): array
    {
        $controller = new class ('fixture', Yii::$app) extends FixtureController {
            public array $captured = [];

            public function render($view, $params = []): string
            {
                $this->captured = $params;
                return '';
            }
        };
        $loaded = [];
        $handler = static function (Event $event) use (&$loaded): void {
            if ($event->sender instanceof Fixture) {
                $loaded[] = (int) $event->sender->id;
            }
        };
        Event::on(Fixture::class, Fixture::EVENT_AFTER_FIND, $handler);
        try {
            $controller->actionIndex();
        } finally {
            Event::off(Fixture::class, Fixture::EVENT_AFTER_FIND, $handler);
        }
        return [$controller->captured, $loaded];
    }

    public function testOnlySelectedDayModelsAreLoaded(): void
    {
        $first = new \DateTimeImmutable('2030-01-01 15:00:00');
        for ($day = 0; $day < 100; $day++) {
            $this->insert($first->modify('+' . $day . ' days')->format('Y-m-d H:i:s'), Fixture::STATUS_FINISHED);
        }
        $extra = $this->insert('2030-02-10 16:00:00');
        Yii::$app->request->setQueryParams(['round' => 41]);
        [$page, $loaded] = $this->capture();
        $this->assertSame('2030-02-10', $page['matchday']);
        $this->assertSame(100, $page['totalRounds']);
        $this->assertCount(2, $page['fixtures']);
        $this->assertCount(2, $loaded, 'Metadata queries must not hydrate off-screen fixture models.');
        $this->assertContains($extra, $loaded);
        $this->assertArrayNotHasKey('allFixtures', $page);
        $this->assertArrayNotHasKey('rounds', $page);
        $this->assertCount(2, $page['scoreSnapshot']['fixtures']);
        foreach ($page['fixtures'] as $fixture) {
            $this->assertTrue($fixture->isRelationPopulated('homeTeam'));
            $this->assertTrue($fixture->isRelationPopulated('awayTeam'));
        }
        Yii::$app->request->setQueryParams([]);
        [$default] = $this->capture();
        $this->assertSame(41, $default['round'], 'Unfinished fixture later in an otherwise finished day selects that day.');
    }

    /** @dataProvider dstProvider */
    public function testDayRangeUsesLocalMidnightsAcrossDst(string $day, string $nextDay): void
    {
        $this->insert($day . ' 00:00:00');
        $this->insert($day . ' 23:59:59');
        $this->insert($nextDay . ' 00:00:00');
        Yii::$app->request->setQueryParams(['round' => 1]);
        [$page, $loaded] = $this->capture();
        $this->assertSame($day, $page['matchday']);
        $this->assertSame(2, $page['totalRounds']);
        $this->assertCount(2, $page['fixtures']);
        $this->assertCount(2, $loaded);
    }

    public static function dstProvider(): array
    {
        return [['2030-03-31', '2030-04-01'], ['2030-10-27', '2030-10-28']];
    }

    public function testEmptyAndFinishedCalendarsKeepDefaultNavigation(): void
    {
        [$page, $loaded] = $this->capture();
        $this->assertSame(0, $page['totalRounds']);
        $this->assertNull($page['matchday']);
        $this->assertSame([], $page['fixtures']);
        $this->assertSame([], $loaded);
        $this->insert('2030-01-01', Fixture::STATUS_FINISHED);
        $last = $this->insert('2030-01-02', Fixture::STATUS_FINISHED);
        [$page, $loaded] = $this->capture();
        $this->assertSame(2, $page['round']);
        $this->assertSame([$last], $loaded);
    }

    public function testFriendlyRowsKeepDescendingKickoffOrder(): void
    {
        Yii::$app->db->createCommand()->update('{{%competition}}', ['type' => 'friendly'], ['id' => $this->_competitionId])->execute();
        $morning = $this->insert('2030-01-01 09:00');
        $evening = $this->insert('2030-01-01 21:00');
        $this->insert('2030-01-02 10:00');
        Yii::$app->request->setQueryParams(['type' => 'friendly', 'round' => 1]);
        [$page, $loaded] = $this->capture();
        $this->assertSame([$evening, $morning], $loaded);
        $this->assertSame('2030-01-01', $page['matchday']);
    }

    public function testAdminOnlyHydratesSelectedDayAcrossCompetitions(): void
    {
        $first = $this->insert('2030-05-01 10:00');
        $second = $this->insert('2030-05-01 11:00');
        $this->insert('2030-05-02 10:00');
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%competition}}', ['name' => 'Other calendar league', 'type' => 'league', 'season' => 1, 'created_at' => $now, 'updated_at' => $now])->execute();
        $otherCompetition = (int) Yii::$app->db->getLastInsertID();
        Yii::$app->db->createCommand()->update('{{%fixture}}', ['competition_id' => $otherCompetition, 'season' => 1], ['id' => $second])->execute();
        $identity = Yii::$app->user->identity;
        $this->assertInstanceOf(User::class, $identity);
        $identity->role = 'admin';
        $base = Fixture::find()->joinWith('competition', false)->where(['competition.type' => 'league']);
        $days = [];
        foreach ((clone $base)->select('fixture.match_date')->distinct()->column() as $timestamp) {
            $days[date('Y-m-d', (int) $timestamp)] = true;
        }
        ksort($days);
        $round = array_search('2030-05-01', array_keys($days), true) + 1;
        Yii::$app->request->setQueryParams(['round' => $round]);
        [$page, $loaded] = $this->capture();
        $this->assertSame('2030-05-01', $page['matchday']);
        $this->assertSame(count($days), $page['totalRounds']);
        $this->assertContains($first, $loaded);
        $this->assertContains($second, $loaded);
        $expectedCount = (int) $base->andWhere(['>=', 'fixture.match_date', strtotime('2030-05-01')])
            ->andWhere(['<', 'fixture.match_date', strtotime('2030-05-02')])->count();
        $this->assertCount($expectedCount, $loaded, 'Admin must not hydrate any off-screen date.');
    }

    /** @dataProvider invalidRoundProvider */
    public function testMalformedRoundIsRejected(mixed $round): void
    {
        Yii::$app->request->setQueryParams(['round' => $round]);
        $this->expectException(\yii\web\BadRequestHttpException::class);
        $this->capture();
    }

    public static function invalidRoundProvider(): array
    {
        return [[['1']], ['1junk'], ['1 OR 1=1'], ['99999999999999999999']];
    }
}
