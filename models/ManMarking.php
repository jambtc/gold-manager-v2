<?php

declare(strict_types=1);

namespace app\models;

use app\components\PitchZoneHelper;
use yii\db\ActiveRecord;
use yii\db\Expression;

/**
 * @property int $id
 * @property int $fixture_id
 * @property int $team_id
 * @property int $marker_id
 * @property int $marked_id
 * @property int $created_at
 *
 * @property Player|null $marker no foreign key: the player may be gone
 * @property Player|null $marked no foreign key: the player may be gone
 */
class ManMarking extends ActiveRecord
{
    public static function tableName(): string { return '{{%man_marking}}'; }

    public function getMarker() { return $this->hasOne(Player::class, ['id' => 'marker_id']); }
    public function getMarked() { return $this->hasOne(Player::class, ['id' => 'marked_id']); }

    /** Load all markings for a fixture+team, indexed by marker_id */
    public static function forFixtureTeam(int $fixtureId, int $teamId): array
    {
        return self::find()
            ->where(['fixture_id' => $fixtureId, 'team_id' => $teamId])
            ->with(['marker', 'marked'])
            ->all();
    }

    /** Clear markings when a match finishes */
    public static function clearForFixture(int $fixtureId): void
    {
        self::deleteAll(['fixture_id' => $fixtureId]);
    }

    /**
     * Remove every marking involving a player who left a club.
     */
    public static function clearForPlayer(int $playerId): int
    {
        return self::deleteAll([
            'or',
            ['marker_id' => $playerId],
            ['marked_id' => $playerId],
        ]);
    }

    /**
     * Remove assignments made invalid by a senior-lineup change.
     *
     * Own markers must still be starters. Opponents cannot keep marking a
     * player from this team after that player moves to the bench.
     */
    public static function pruneForFormation(int $teamId, int $formationId, bool $scheduledOnly = false): int
    {
        $formation = Formation::findOne(['id' => $formationId, 'team_id' => $teamId]);
        if (!$formation || (int) $formation->is_youth === 1) {
            return 0;
        }

        $starterIds = array_map('intval', FormationSlot::find()
            ->alias('fs')
            ->select('fs.player_id')
            ->innerJoin(Player::tableName() . ' p', 'p.id = fs.player_id')
            ->where(['fs.formation_id' => $formationId])
            ->andWhere(['not', ['fs.player_id' => null]])
            ->andWhere(['or', ['p.injury_weeks' => null], ['p.injury_weeks' => 0]])
            ->andWhere(['or', ['p.suspended_matches' => null], ['p.suspended_matches' => 0]])
            ->andWhere(new Expression(PitchZoneHelper::onPitchSql('fs.zone')))
            ->column());

        $rosterIds = array_map('intval', Player::find()
            ->select('id')
            ->where(['team_id' => $teamId, 'is_youth' => 0])
            ->column());

        $scope = $scheduledOnly ? ['in', 'fixture_id', Fixture::find()->select('id')->where(['status' => Fixture::STATUS_SCHEDULED])] : new Expression('1=1');
        $removed = self::deleteAll([
            'and',
            $scope,
            ['team_id' => $teamId],
            empty($starterIds)
                ? new Expression('1=1')
                : ['not in', 'marker_id', $starterIds],
        ]);

        $benchedIds = array_values(array_diff($rosterIds, $starterIds));
        if (!empty($benchedIds)) {
            $removed += self::deleteAll(['and', $scope, ['marked_id' => $benchedIds]]);
        }

        return $removed;
    }
}
