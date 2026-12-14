<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Removes lineup slots and man-marking rows left behind by past transfers
 * or lineup changes. Future writes are guarded by model/controller cleanup.
 */
final class m260728_120000_cleanup_stale_lineup_markings extends Migration
{
    public function safeUp(): void
    {
        $this->execute(
            'DELETE fs
             FROM {{%formation_slot}} fs
             INNER JOIN {{%formation}} f ON f.id = fs.formation_id
             LEFT JOIN {{%player}} p ON p.id = fs.player_id
             WHERE fs.player_id IS NOT NULL
               AND (
                   p.id IS NULL
                   OR p.team_id <> f.team_id
                   OR COALESCE(p.is_youth, 0) <> COALESCE(f.is_youth, 0)
               )'
        );

        $this->execute(
            'DELETE mm
             FROM {{%man_marking}} mm
             LEFT JOIN {{%fixture}} fx ON fx.id = mm.fixture_id
             LEFT JOIN {{%player}} marker ON marker.id = mm.marker_id
             LEFT JOIN {{%player}} marked ON marked.id = mm.marked_id
             WHERE fx.id IS NULL
                OR marker.id IS NULL
                OR marker.team_id <> mm.team_id
                OR COALESCE(marker.is_youth, 0) = 1
                OR (fx.home_team_id <> mm.team_id AND fx.away_team_id <> mm.team_id)
                OR marked.id IS NULL
                OR COALESCE(marked.is_youth, 0) = 1
                OR marked.team_id <> CASE
                    WHEN fx.home_team_id = mm.team_id THEN fx.away_team_id
                    ELSE fx.home_team_id
                END'
        );
    }

    public function safeDown(): void
    {
        // Deleted stale references cannot be reconstructed safely.
    }
}
