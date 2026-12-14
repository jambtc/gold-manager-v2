<?php

declare(strict_types=1);

namespace app\components;

use app\models\Team;
use Yii;
use yii\web\ForbiddenHttpException;

/**
 * SIP-0217 Fase B (§2): single source for the authenticated user's team lookup.
 *
 * The audit found the identical lookup `Team::findOne(['user_id' => Yii::$app->user->id])`
 * inlined ~98 times across ~20 controllers. Only the LOOKUP is duplicated; the handling of a
 * missing team legitimately diverges per controller (redirect to /site/index, redirect to a
 * view, throw, or — for admin flows — treat null as valid). So this trait centralises the
 * lookup only and leaves every controller's null-handling untouched:
 *
 *   - currentTeam(): ?Team   — the plain lookup (nullable), a drop-in for the inline query.
 *   - requireTeam(): Team    — for controllers that already throw on a missing team.
 *
 * A controller that defines its own requireTeam() keeps it (class methods override trait ones).
 */
trait TeamAccessTrait
{
    protected function currentTeam(): ?Team
    {
        return Team::findOne(['user_id' => Yii::$app->user->id]);
    }

    protected function requireTeam(): Team
    {
        $team = $this->currentTeam();
        if ($team === null) {
            throw new ForbiddenHttpException(Yii::t('app', 'You do not manage a team.'));
        }

        return $team;
    }
}
