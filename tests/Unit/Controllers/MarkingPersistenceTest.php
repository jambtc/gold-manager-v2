<?php

declare(strict_types=1);

namespace app\tests\Unit\Controllers;

use app\controllers\MarkingController;
use app\models\Fixture;
use app\models\ManMarking;
use app\models\User;
use Yii;
use yii\db\Transaction;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;

/** DB integration checks; these do not replace browser or HTTP-filter tests. */
final class MarkingPersistenceTest extends \Codeception\Test\Unit
{
    private const ID = 99881;
    private const OPPONENT = 99882;
    private ?Transaction $_transaction = null;

    protected function _before(): void
    {
        $db = Yii::$app->db;
        $this->assertSame('gold_manager_test', $db->createCommand('SELECT DATABASE()')->queryScalar());
        $this->_transaction = $db->beginTransaction();
        $timestamps = ['created_at' => time(), 'updated_at' => time()];
        $db->createCommand()->insert('{{%user}}', $timestamps + [
            'id' => self::ID, 'username' => '_test_marking_persistence_',
            'password_hash' => 'x', 'auth_key' => 'test-marking-key',
        ])->execute();
        foreach ([self::ID, self::OPPONENT] as $id) {
            $db->createCommand()->insert('{{%team}}', $timestamps + [
                'id' => $id, 'user_id' => $id === self::ID ? self::ID : null, 'name' => "Test marking $id",
            ])->execute();
        }
        $db->createCommand()->insert('{{%formation}}', $timestamps + [
            'id' => self::ID, 'team_id' => self::ID, 'name' => 'Test marking', 'is_active' => 1, 'is_youth' => 0,
        ])->execute();
        $db->createCommand()->insert('{{%competition}}', $timestamps + [
            'id' => self::ID, 'name' => 'Test marking', 'type' => 'friendly', 'season' => 1,
        ])->execute();
        $db->createCommand()->insert('{{%fixture}}', $timestamps + [
            'id' => self::ID, 'competition_id' => self::ID, 'home_team_id' => self::ID,
            'away_team_id' => self::OPPONENT, 'season' => 1, 'match_date' => time() + 3600,
            'status' => Fixture::STATUS_SCHEDULED, 'home_score' => 0, 'away_score' => 0,
        ])->execute();
        foreach ([self::ID, self::OPPONENT] as $team) {
            foreach (['DF', 'MF', 'DF', 'MF', 'GK', 'FW', 'DF'] as $index => $position) {
                $player = $team * 10 + $index;
                $db->createCommand()->insert('{{%player}}', $timestamps + [
                    'id' => $player, 'team_id' => $team, 'name' => "Test marking $player",
                    'number' => null, 'position' => $position, 'is_youth' => 0, 'general_skill' => 50,
                ])->execute();
                if ($team === self::ID && $index < 6) {
                    $db->createCommand()->insert('{{%formation_slot}}', [
                        'formation_id' => self::ID, 'player_id' => $player,
                        'zone' => $position === 'GK' ? 64 : 1030 + $index,
                    ])->execute();
                }
            }
        }
        $user = User::findIdentity(self::ID);
        $this->assertNotNull($user);
        Yii::$app->user->login($user);
        Yii::$app->request->headers->set('X-Requested-With', 'XMLHttpRequest');
    }

    protected function _after(): void
    {
        Yii::$app->user->logout();
        Yii::$app->request->headers->remove('X-Requested-With');
        Yii::$app->request->setBodyParams([]);
        if ($this->_transaction?->isActive) {
            $this->_transaction->rollBack();
        }
    }

    private function assign(int $marker, int $target): bool
    {
        Yii::$app->request->setBodyParams([
            'fixture_id' => self::ID, 'marker_id' => self::ID * 10 + $marker,
            'marked_id' => self::OPPONENT * 10 + $target,
        ]);
        $response = (new MarkingController('marking', Yii::$app))->actionAssign();
        return ($response->data['success'] ?? false) === true;
    }

    /** @return array<int, int> */
    private function saved(): array
    {
        $result = [];
        foreach (ManMarking::forFixtureTeam(self::ID, self::ID) as $marking) {
            $result[(int) $marking->marker_id] = (int) $marking->marked_id;
        }
        ksort($result);
        return $result;
    }

    private function markingId(): int
    {
        $marking = ManMarking::findOne(['fixture_id' => self::ID, 'team_id' => self::ID]);
        $this->assertNotNull($marking);
        return (int) $marking->id;
    }

    public function testAssignAndRemovePersistAcrossFreshDatabaseReads(): void
    {
        $this->assertTrue($this->assign(0, 0));
        $this->assertSame([self::ID * 10 => self::OPPONENT * 10], $this->saved());
        (new MarkingController('marking', Yii::$app))->actionRemove($this->markingId());
        $this->assertSame([], $this->saved());
    }

    public function testLimitAndConflictReplacement(): void
    {
        foreach ([0, 1, 2] as $index) {
            $this->assertTrue($this->assign($index, $index));
        }
        $before = $this->saved();
        $this->assertFalse($this->assign(3, 3));
        $this->assertSame($before, $this->saved());
        $this->assertTrue($this->assign(0, 1));
        $this->assertSame([self::ID * 10 => self::OPPONENT * 10 + 1, self::ID * 10 + 2 => self::OPPONENT * 10 + 2], $this->saved());
    }

    public function testGoalkeeperForwardBenchAndUnavailablePlayersCannotMark(): void
    {
        foreach ([4, 5, 6] as $index) {
            $this->assertFalse($this->assign($index, 0));
        }
        Yii::$app->db->createCommand()->update('{{%player}}', ['injury_weeks' => 1], ['id' => self::ID * 10])->execute();
        Yii::$app->db->createCommand()->update('{{%player}}', ['suspended_matches' => 1], ['id' => self::ID * 10 + 1])->execute();
        Yii::$app->db->createCommand()->update('{{%player}}', ['injury_weeks' => 1], ['id' => self::OPPONENT * 10])->execute();
        foreach ([[0, 1], [1, 1], [2, 0]] as [$marker, $target]) {
            $this->assertFalse($this->assign($marker, $target));
        }
        $this->assertSame([], $this->saved());
    }

    public function testForeignTeamCannotAssignOrRemoveMarkings(): void
    {
        $this->assertTrue($this->assign(0, 0));
        $id = $this->markingId();
        $before = $this->saved();
        Yii::$app->db->createCommand()->update('{{%team}}', ['user_id' => null], ['id' => self::ID])->execute();
        Yii::$app->db->createCommand()->update('{{%team}}', ['user_id' => self::ID], ['id' => self::OPPONENT])->execute();
        $this->assertFalse($this->assign(0, 0));
        (new MarkingController('marking', Yii::$app))->actionRemove($id);
        $this->assertSame($before, $this->saved());
    }

    public function testStartedOrFinishedMatchCannotAssignOrRemoveMarkings(): void
    {
        $this->assertTrue($this->assign(0, 0));
        $id = $this->markingId();
        $before = $this->saved();
        foreach ([Fixture::STATUS_PLAYING, Fixture::STATUS_FINISHED] as $status) {
            Yii::$app->db->createCommand()->update('{{%fixture}}', ['status' => $status], ['id' => self::ID])->execute();
            $this->assertFalse($this->assign(1, 1));
            $response = (new MarkingController('marking', Yii::$app))->actionRemove($id);
            $this->assertFalse($response->data['success']);
            $this->assertSame($before, $this->saved());
        }
    }

    public function testYouthMatchCannotAssignOrRemoveMarkings(): void
    {
        $this->assertTrue($this->assign(0, 0));
        $id = $this->markingId();
        Yii::$app->db->createCommand()->update('{{%competition}}', ['type' => 'youth'], ['id' => self::ID])->execute();
        $this->assertFalse($this->assign(1, 1));
        (new MarkingController('marking', Yii::$app))->actionRemove($id);
        $this->assertCount(1, $this->saved());
    }

    public function testAuthenticatedPostWithoutCsrfIsRejectedBeforeMutation(): void
    {
        $this->assertTrue($this->assign(0, 0));
        $id = $this->markingId();
        $before = $this->saved();
        $request = Yii::$app->request;
        $previousCsrf = $request->enableCsrfValidation;
        $previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $request->enableCsrfValidation = true;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request->setBodyParams([
            'fixture_id' => self::ID, 'marker_id' => self::ID * 10, 'marked_id' => self::OPPONENT * 10,
        ]);
        try {
            foreach (['assign', 'remove'] as $action) {
                try {
                    (new MarkingController('marking', Yii::$app))->runAction($action, ['id' => $id]);
                    $this->fail('Missing CSRF must reject the request.');
                } catch (BadRequestHttpException $exception) {
                    $this->assertSame(400, $exception->statusCode);
                }
            }
            $this->assertSame($before, $this->saved());
        } finally {
            $request->enableCsrfValidation = $previousCsrf;
            if ($previousMethod === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $previousMethod;
            }
        }
    }

    public function testGetCannotAssignOrRemoveMarkings(): void
    {
        $this->assertTrue($this->assign(0, 0));
        $id = $this->markingId();
        $before = $this->saved();
        $previousMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        try {
            foreach (['assign', 'remove'] as $action) {
                try {
                    (new MarkingController('marking', Yii::$app))->runAction($action, ['id' => $id]);
                    $this->fail('Mutating endpoints must reject GET.');
                } catch (MethodNotAllowedHttpException $exception) {
                    $this->assertSame(405, $exception->statusCode);
                }
            }
            $this->assertSame($before, $this->saved());
        } finally {
            if ($previousMethod === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $previousMethod;
            }
        }
    }
}
