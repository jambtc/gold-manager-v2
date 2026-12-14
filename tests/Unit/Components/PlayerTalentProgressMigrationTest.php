<?php

declare(strict_types=1);

namespace app\tests\Unit\Components;

use Yii;
use yii\db\Migration;

final class PlayerTalentProgressMigrationTest extends \Codeception\Test\Unit
{
    public function testMigrationIsIdempotentAndPreservesTalentLevels(): void
    {
        require_once Yii::getAlias('@app/migrations/m260811_090000_add_player_talent_progress_xp.php');

        $levelSumBefore = (int) Yii::$app->db->createCommand(
            'SELECT COALESCE(SUM([[level]]), 0) FROM {{%player_talent}}'
        )->queryScalar();

        /** @phpstan-ignore-next-line Migration class is loaded by require_once above. */
        $migration = Yii::createObject([
            'class' => 'm260811_090000_add_player_talent_progress_xp',
            'db' => 'db',
        ]);
        $this->assertInstanceOf(Migration::class, $migration);
        /** @phpstan-ignore-next-line Migration class is loaded dynamically. */
        $migration->safeUp();
        /** @phpstan-ignore-next-line Idempotence requires a second invocation. */
        $migration->safeUp();

        $schema = Yii::$app->db->schema->getTableSchema('{{%player_talent}}', true);
        $this->assertNotNull($schema);
        $this->assertArrayHasKey('progress_xp', $schema->columns);
        $this->assertSame(
            $levelSumBefore,
            (int) Yii::$app->db->createCommand(
                'SELECT COALESCE(SUM([[level]]), 0) FROM {{%player_talent}}'
            )->queryScalar()
        );
        $this->assertSame(
            0,
            (int) Yii::$app->db->createCommand(
                'SELECT COUNT(*) FROM {{%player_talent}} WHERE [[progress_xp]] < 0 OR [[progress_xp]] > 0.99'
            )->queryScalar()
        );
    }
}
