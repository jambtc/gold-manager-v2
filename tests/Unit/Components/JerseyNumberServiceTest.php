<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use app\models\Player;
use Yii;

final class JerseyNumberServiceTest extends \Codeception\Test\Unit
{
    private const TEAM = 990701;
    private const P1 = 990711;
    private const P2 = 990712;
    private const FREE = 990713;

    protected function _before(): void
    {
        $this->cleanup();
        $now = time();
        Yii::$app->db->createCommand()->insert('{{%team}}', [
            'id' => self::TEAM,
            'name' => '_jersey_team',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    protected function _after(): void
    {
        $this->cleanup();
    }

    public function testDuplicateNumberIsReassignedWithinOneToNinetyNine(): void
    {
        $first = $this->player(self::P1, self::TEAM, 7);
        $second = $this->player(self::P2, self::TEAM, 7);

        $this->assertTrue($first->save(false));
        $this->assertTrue($second->save(false));
        $this->assertSame(7, (int) $first->number);
        $this->assertSame(1, (int) $second->number);
    }

    public function testPlayerWithoutTeamHasNoJerseyNumber(): void
    {
        $player = $this->player(self::FREE, null, 120);

        $this->assertTrue($player->save(false));
        $this->assertNull($player->number);
    }

    private function player(int $id, ?int $teamId, int $number): Player
    {
        $player = new Player();
        $player->id = $id;
        $player->team_id = $teamId;
        $player->number = $number;
        $player->name = '_jersey_' . $id;
        $player->position = 'MF';
        $player->age = 24;
        $player->foot = 'R';
        return $player;
    }

    private function cleanup(): void
    {
        Yii::$app->db->createCommand()->delete('{{%player}}', ['id' => [self::P1, self::P2, self::FREE]])->execute();
        Yii::$app->db->createCommand()->delete('{{%team}}', ['id' => self::TEAM])->execute();
    }
}
