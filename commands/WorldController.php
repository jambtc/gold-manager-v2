<?php

declare(strict_types=1);

namespace app\commands;

use app\models\Competition;
use app\models\Player;
use app\models\Team;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * World maintenance: remove a whole country's league so it can be re-seeded aligned.
 *
 * A country added mid-championship starts at round 1 while the world is at round 10 —
 * permanently behind. The chosen fix keeps IT (the reference, with human managers) untouched
 * and rebuilds the CPU-only worlds between seasons. This command performs the "remove" half.
 *
 * FK cascades do most of the work (fixture, match_event/state/command, standing, staff,
 * formation, stadium, sponsors, transfers all ON DELETE CASCADE). The one exception is
 * player → team (SET NULL): players must be deleted explicitly WHILE they still carry the
 * country's team_id, or 1000+ of them would be left orphaned and indistinguishable from the
 * legitimately unattached free agents.
 */
class WorldController extends Controller
{
    /** Preview only; nothing is deleted. */
    public bool $dryRun = true;

    /** Country code to remove (e.g. DE). Required. */
    public string $country = '';

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['dryRun', 'country']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['d' => 'dryRun', 'c' => 'country']);
    }

    /**
     * Remove every league, team, player and match record of a country.
     *
     * Usage:
     *   ./yii world/remove-country --country=DE            (preview, deletes nothing)
     *   ./yii world/remove-country --country=DE --dryRun=0 (applies)
     */
    public function actionRemoveCountry(): int
    {
        $cc = strtoupper(trim($this->country));
        if ($cc === '') {
            $this->stderr("--country è obbligatorio (es. --country=DE)\n");
            return ExitCode::USAGE;
        }
        if ($cc === 'IT') {
            $this->stderr("IT è il mondo di riferimento e non va rimosso.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $teamIds = Team::find()->select('id')->where(['country_code' => $cc])->column();
        if (empty($teamIds)) {
            $this->stdout("Nessuna squadra per il paese {$cc}: niente da rimuovere.\n");
            return ExitCode::OK;
        }

        // A country with a human manager must never be wiped.
        $humans = Team::find()
            ->where(['country_code' => $cc])
            ->andWhere(['not', ['user_id' => null]])
            ->count();
        if ($humans > 0) {
            $this->stderr("RIFIUTO: {$cc} ha {$humans} squadre con un manager umano. Non si rimuove un mondo con iscritti.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $players = (int) Player::find()->where(['team_id' => $teamIds])->count();
        $comps   = (int) Competition::find()->where(['country_code' => $cc])->count();

        $this->stdout($this->dryRun
            ? "ANTEPRIMA — nessuna cancellazione. Aggiungi --dryRun=0 per applicare.\n"
            : "APPLICO la rimozione di {$cc}.\n");
        $this->stdout(sprintf(
            "  paese %s: %d competizioni, %d squadre, %d giocatori (+ fixture/eventi/classifiche a cascata)\n",
            $cc, $comps, count($teamIds), $players
        ));

        if ($this->dryRun) {
            return ExitCode::OK;
        }

        $tx = Yii::$app->db->beginTransaction();
        try {
            // 1) Players first — SET NULL would orphan them, mixing them with real free agents.
            $delPlayers = Player::deleteAll(['team_id' => $teamIds]);
            // 2) Competitions — cascades fixture → match_event/state/command, and standings.
            $delComps = Competition::deleteAll(['country_code' => $cc]);
            // 3) Teams — cascades staff, formation → formation_slot, stadium, sponsors, transfers.
            $delTeams = Team::deleteAll(['country_code' => $cc]);
            $tx->commit();
            $this->stdout(sprintf("  rimossi: %d giocatori, %d competizioni, %d squadre.\n", $delPlayers, $delComps, $delTeams));
        } catch (\Throwable $e) {
            $tx->rollBack();
            $this->stderr('  ERRORE (rollback): ' . $e->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        // Post-check: no fixture may reference a now-gone competition, and no new orphan player.
        $orphanFixtures = (int) Yii::$app->db->createCommand(
            "SELECT COUNT(*) FROM {{%fixture}} f LEFT JOIN {{%competition}} c ON c.id = f.competition_id WHERE c.id IS NULL"
        )->queryScalar();
        if ($orphanFixtures > 0) {
            $this->stderr("  ATTENZIONE: {$orphanFixtures} fixture orfane rimaste — verificare le FK.\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout("  verifica: nessuna fixture orfana. FATTO.\n");

        return ExitCode::OK;
    }
}
