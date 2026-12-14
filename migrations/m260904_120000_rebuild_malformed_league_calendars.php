<?php

declare(strict_types=1);

use app\components\LeagueCalendarRepairService;
use app\models\Competition;
use app\models\Fixture;
use app\models\Standing;
use yii\db\Migration;

/**
 * Rigenera i calendari di lega malformati (non ancora iniziati).
 *
 * Se le fixture di una stagione erano state generate da una lista squadre con doppioni (prima che
 * le classifiche venissero deduplicate — vedi m260904_100000), il doppio girone risulta gonfiato e
 * con partite di una squadra contro sé stessa (es. su localhost la Serie B IT: 552 partite e 46
 * giornate invece di 240/30). Qui, per ogni lega con calendario malformato e non ancora iniziato,
 * si ricostruisce un doppio girone pulito dalle squadre in classifica.
 *
 * Idempotente e sicura: i calendari corretti (conteggio giusto, nessun self-match) non vengono
 * toccati; le competizioni con partite già giocate vengono saltate.
 */
final class m260904_120000_rebuild_malformed_league_calendars extends Migration
{
    public function safeUp(): void
    {
        $leagues = Competition::find()->where(['type' => 'league'])->all();

        foreach ($leagues as $league) {
            $competitionId = (int) $league->id;
            $season = (int) $league->season;

            $teamCount = (int) Standing::find()->where(['competition_id' => $competitionId])->count();
            if ($teamCount < 2 || $teamCount % 2 !== 0) {
                continue;
            }
            $expected = $teamCount * ($teamCount - 1);

            $fixtureCount = (int) Fixture::find()
                ->where(['competition_id' => $competitionId, 'season' => $season])
                ->count();
            $selfMatches = (int) Fixture::find()
                ->where(['competition_id' => $competitionId, 'season' => $season])
                ->andWhere('home_team_id = away_team_id')
                ->count();

            if ($fixtureCount === $expected && $selfMatches === 0) {
                continue; // calendario sano
            }
            if ($fixtureCount === 0) {
                continue; // nessun calendario da ricostruire
            }

            try {
                $result = LeagueCalendarRepairService::rebuildUnstarted($competitionId);
                echo "    > Lega #{$competitionId}: calendario rigenerato ({$result['total']} partite).\n";
            } catch (\Throwable $e) {
                echo "    > Lega #{$competitionId}: saltata ({$e->getMessage()}).\n";
            }
        }
    }

    public function safeDown(): bool
    {
        echo "m260904_120000_rebuild_malformed_league_calendars: riparazione dati, non reversibile.\n";
        return false;
    }
}
