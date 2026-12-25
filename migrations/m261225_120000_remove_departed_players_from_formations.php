<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Players released at the end of a contract, sold, recalled from loan or retired were left in
 * their old club's editable line-up (formation_slot) and in its captain / penalty / free-kick /
 * corner roles, so the match engine kept fielding them. The code now removes them when they
 * leave (FormationAvailabilityService); this cleans the rows already left behind.
 *
 * Only editable formations (is_snapshot = 0): the snapshots of played fixtures are history and
 * keep who started. Same rule as an injured or suspended player: the slot is emptied, the
 * manager picks the replacement.
 */
class m261225_120000_remove_departed_players_from_formations extends Migration
{
    private const ROLE_COLUMNS = ['captain_player_id', 'penalty_player_id', 'freekick_player_id', 'corner_player_id'];

    public function safeUp(): void
    {
        // slots whose player is gone (retired: NULL after ON DELETE SET NULL), has no club or plays elsewhere
        $slots = $this->db->createCommand(
            'DELETE s FROM {{%formation_slot}} s
             JOIN {{%formation}} fo ON fo.id = s.formation_id
             LEFT JOIN {{%player}} p ON p.id = s.player_id
             WHERE fo.is_snapshot = 0
               AND (s.player_id IS NULL OR p.id IS NULL OR p.team_id IS NULL OR p.team_id <> fo.team_id)'
        )->execute();
        echo "    > formation slots removed: {$slots}\n";

        foreach (self::ROLE_COLUMNS as $column) {
            $roles = $this->db->createCommand(
                "UPDATE {{%formation}} fo
                 LEFT JOIN {{%player}} p ON p.id = fo.{$column}
                 SET fo.{$column} = NULL
                 WHERE fo.is_snapshot = 0 AND fo.{$column} IS NOT NULL
                   AND (p.id IS NULL OR p.team_id IS NULL OR p.team_id <> fo.team_id)"
            )->execute();
            echo "    > {$column} cleared: {$roles}\n";
        }
    }

    public function safeDown(): bool
    {
        // A data cleanup: the removed rows pointed at players who had already left.
        echo "m261225_120000_remove_departed_players_from_formations cannot be reverted.\n";
        return false;
    }
}
