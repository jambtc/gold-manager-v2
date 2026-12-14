<?php

declare(strict_types=1);

use yii\db\Migration;

final class m260715_120000_enforce_player_foot_domain extends Migration
{
    private const CHECK_NAME = 'chk_player_foot_domain';

    public function safeUp(): void
    {
        $this->update(
            '{{%player}}',
            ['foot' => 'R'],
            ['or', ['foot' => null], ['not in', 'foot', ['L', 'R', 'LR']]]
        );
        $this->alterColumn(
            '{{%player}}',
            'foot',
            $this->string(2)->notNull()->defaultValue('R')
        );
        $this->execute(
            'ALTER TABLE {{%player}} ADD CONSTRAINT ' . self::CHECK_NAME
            . " CHECK (`foot` IN ('L', 'R', 'LR'))"
        );
    }

    public function safeDown(): void
    {
        $this->execute(
            'ALTER TABLE {{%player}} DROP CONSTRAINT ' . self::CHECK_NAME
        );
    }
}
