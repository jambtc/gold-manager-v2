<?php

declare(strict_types=1);

namespace app\commands;

use app\models\Player;
use app\models\Team;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Developer and testing utility commands.
 */
class DevController extends Controller
{
    /**
     * Sets a specific attribute (e.g. freshness, form, condition, morale) for all players of a team.
     *
     * Example: ./yii dev/set-team-attribute 1 freshness 100
     *
     * @param int $teamId ID of the team
     * @param string $attribute Attribute name (freshness, form, condition, morale, etc.)
     * @param int $value Value to set (usually 0 to 100)
     * @return int
     */
    public function actionSetTeamAttribute(int $teamId, string $attribute, int $value): int
    {
        $team = Team::findOne($teamId);
        if (!$team) {
            $this->stderr("Error: Team with ID $teamId not found.\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $allowedAttributes = [
            'freshness',
            'form',
            'condition',
            'morale',
            'experience',
            'skill_po',
            'skill_df',
            'skill_cn',
            'skill_pa',
            'skill_rg',
            'skill_cr',
            'skill_tc',
            'skill_tr',
            'skill_cp',
        ];

        if (!in_array($attribute, $allowedAttributes, true)) {
            $this->stderr("Error: Attribute '$attribute' is not allowed. Choose from: " . implode(', ', $allowedAttributes) . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        // Clamp values for safety if 0-100 attributes
        if (in_array($attribute, ['freshness', 'form', 'condition', 'morale'], true)) {
            if ($value < 0 || $value > 100) {
                $this->stdout("Warning: Value $value is out of bounds (0-100) for '$attribute'. Clamping value.\n", Console::FG_YELLOW);
                $value = max(0, min(100, $value));
            }
        }

        $count = Player::updateAll([$attribute => $value], ['team_id' => $teamId]);

        $this->stdout("Success: Set '$attribute' to $value for $count players of team '{$team->name}' (ID: $teamId).\n", Console::FG_GREEN);
        return ExitCode::OK;
    }

    /**
     * Shortcut to set freshness for all players of a team.
     *
     * Example: ./yii dev/set-team-freshness 1 100
     *
     * @param int $teamId ID of the team
     * @param int $value Freshness value (0-100)
     * @return int
     */
    public function actionSetTeamFreshness(int $teamId, int $value): int
    {
        return $this->actionSetTeamAttribute($teamId, 'freshness', $value);
    }

    /**
     * Lists all real (non-CPU) teams with their IDs, names, and owner usernames.
     *
     * Example: ./yii dev/list-teams
     *
     * @return int
     */
    public function actionListTeams(): int
    {
        $teams = Team::find()
            ->joinWith('user')
            ->where(['team.is_cpu' => 0])
            ->all();

        if (empty($teams)) {
            $this->stdout("No human-managed teams found.\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        $this->stdout(str_pad("ID", 10) . str_pad("Team Name", 30) . str_pad("Manager", 20) . "\n", Console::BOLD);
        $this->stdout(str_repeat("-", 60) . "\n");

        foreach ($teams as $team) {
            $username = $team->user ? $team->user->username : 'No owner';
            $this->stdout(
                str_pad((string)$team->id, 10) . 
                str_pad($team->name, 30) . 
                str_pad($username, 20) . "\n"
            );
        }

        return ExitCode::OK;
    }
}
