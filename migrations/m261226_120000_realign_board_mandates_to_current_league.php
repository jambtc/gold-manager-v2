<?php

declare(strict_types=1);

use app\components\BoardMandateService;
use app\models\BoardMandate;
use yii\db\Migration;

/**
 * Issue #80: at the season rollover the board mandate was assigned while iterating last
 * season's table, so a promoted or relegated team got the objective of the league it had
 * just left (e.g. "top 5 in Serie B" while playing Serie C). The rollover now uses next
 * season's members; this re-targets the active mandates already assigned to the wrong league.
 *
 * Only active mandates whose league differs from the league the team plays now. Objective,
 * bonus and penalty are recomputed for that league, without news (BoardMandateService).
 */
class m261226_120000_realign_board_mandates_to_current_league extends Migration
{
    public function safeUp(): void
    {
        $rows = $this->db->createCommand(
            'SELECT bm.id, s.competition_id AS current_competition_id
             FROM {{%board_mandate}} bm
             JOIN {{%standing}} s ON s.team_id = bm.team_id
             JOIN {{%competition}} c ON c.id = s.competition_id AND c.type = :league
             WHERE bm.status = :active AND bm.competition_id <> s.competition_id',
            [':league' => 'league', ':active' => BoardMandate::STATUS_ACTIVE]
        )->queryAll();

        $realigned = 0;
        foreach ($rows as $row) {
            $mandate = BoardMandate::findOne((int) $row['id']);
            if ($mandate !== null && BoardMandateService::realignToLeague($mandate, (int) $row['current_competition_id'])) {
                $realigned++;
            }
        }
        echo "    > board mandates realigned to the current league: {$realigned}\n";
    }

    public function safeDown(): bool
    {
        // A data repair: the previous values pointed at a league the team no longer plays.
        echo "m261226_120000_realign_board_mandates_to_current_league cannot be reverted.\n";
        return false;
    }
}
