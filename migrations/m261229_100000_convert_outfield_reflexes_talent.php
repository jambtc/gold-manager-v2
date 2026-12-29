<?php

declare(strict_types=1);

use app\components\TalentRoleRepair;
use yii\db\Migration;

/**
 * Issue #87: the goalkeeper-only "Reflexes" talent of outfield players becomes a primary
 * talent of their role at the same level (see TalentRoleRepair), and their "Reflexes"
 * training share goes to 0. The original rows are kept in two backup tables, which the
 * down migration uses to restore them.
 */
class m261229_100000_convert_outfield_reflexes_talent extends Migration
{
    private const TALENT_BACKUP = '{{%issue87_talent_backup}}';
    private const TRAINING_BACKUP = '{{%issue87_training_backup}}';

    public function safeUp(): void
    {
        $this->createTable(self::TALENT_BACKUP, [
            'player_talent_id' => $this->integer()->notNull(),
            'player_id' => $this->integer()->notNull(),
            'code' => $this->string(32)->notNull(),
            'level' => $this->tinyInteger()->notNull(),
            'progress_weeks' => $this->smallInteger()->notNull()->defaultValue(0),
            'progress_xp' => $this->decimal(8, 4)->notNull()->defaultValue(0),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
            'new_code' => $this->string(32)->null(),
            'PRIMARY KEY(player_talent_id)',
        ]);
        $this->createTable(self::TRAINING_BACKUP, [
            'team_id' => $this->integer()->notNull(),
            'season' => $this->integer()->notNull(),
            'player_id' => $this->integer()->notNull(),
            'alloc_riflessi' => $this->integer()->notNull(),
            'PRIMARY KEY(team_id, season, player_id)',
        ]);

        $result = TalentRoleRepair::apply(TalentRoleRepair::plan(), self::TALENT_BACKUP);
        echo "    > outfield Reflexes talents converted: {$result['converted']}, removed: {$result['removed']}\n";

        $this->execute(
            'INSERT INTO ' . self::TRAINING_BACKUP . ' (team_id, season, player_id, alloc_riflessi)
             SELECT tp.team_id, tp.season, tp.player_id, tp.alloc_riflessi
             FROM {{%training_player}} tp JOIN {{%player}} p ON p.id = tp.player_id
             WHERE p.position <> \'GK\' AND tp.alloc_riflessi <> 0'
        );
        $reset = $this->db->createCommand(
            'UPDATE {{%training_player}} tp JOIN ' . self::TRAINING_BACKUP . ' b
               ON b.team_id = tp.team_id AND b.season = tp.season AND b.player_id = tp.player_id
             SET tp.alloc_riflessi = 0'
        )->execute();
        echo "    > outfield Reflexes training shares set to 0: {$reset}\n";
    }

    public function safeDown(): void
    {
        $this->execute(
            'UPDATE {{%training_player}} tp JOIN ' . self::TRAINING_BACKUP . ' b
               ON b.team_id = tp.team_id AND b.season = tp.season AND b.player_id = tp.player_id
             SET tp.alloc_riflessi = b.alloc_riflessi'
        );
        $this->execute(
            'UPDATE {{%player_talent}} pt JOIN ' . self::TALENT_BACKUP . ' b ON b.player_talent_id = pt.id
             SET pt.code = b.code, pt.level = b.level, pt.progress_weeks = b.progress_weeks,
                 pt.progress_xp = b.progress_xp, pt.updated_at = b.updated_at
             WHERE b.new_code IS NOT NULL'
        );
        $this->execute(
            'INSERT INTO {{%player_talent}} (id, player_id, code, level, progress_weeks, progress_xp, created_at, updated_at)
             SELECT b.player_talent_id, b.player_id, b.code, b.level, b.progress_weeks, b.progress_xp, b.created_at, b.updated_at
             FROM ' . self::TALENT_BACKUP . ' b
             WHERE b.new_code IS NULL AND EXISTS (SELECT 1 FROM {{%player}} p WHERE p.id = b.player_id)'
        );
        $this->dropTable(self::TRAINING_BACKUP);
        $this->dropTable(self::TALENT_BACKUP);
    }
}
