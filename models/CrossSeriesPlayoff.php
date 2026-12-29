<?php

declare(strict_types=1);

namespace app\models;

use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * SIP-0158: cross-series champions playoff record.
 *
 * @property int         $id
 * @property int         $season
 * @property int         $tier
 * @property string      $country_code
 * @property int         $playoff_competition_id
 * @property string      $status               pending|in_progress|completed
 * @property string      $format               final|semifinal_final|final_four|bracket
 * @property int|null    $winner_team_id
 * @property int|null    $runner_up_team_id
 * @property int         $created_at
 * @property int         $updated_at
 *
 * @property Competition|null              $playoffCompetition
 * @property CrossSeriesPlayoffParticipant[] $participants
 */
class CrossSeriesPlayoff extends ActiveRecord
{
    public const STATUS_PENDING     = 'pending';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_COMPLETED   = 'completed';

    public const FORMAT_FINAL            = 'final';
    public const FORMAT_SEMIFINAL_FINAL  = 'semifinal_final';
    public const FORMAT_FINAL_FOUR       = 'final_four';
    public const FORMAT_BRACKET          = 'bracket';

    public static function tableName(): string
    {
        return '{{%cross_series_playoff}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    public function rules(): array
    {
        return [
            [['season', 'tier', 'playoff_competition_id'], 'required'],
            [['season', 'tier', 'playoff_competition_id', 'winner_team_id', 'runner_up_team_id'], 'integer'],
            [['country_code'], 'string', 'max' => 2],
            [['status'], 'in', 'range' => [self::STATUS_PENDING, self::STATUS_IN_PROGRESS, self::STATUS_COMPLETED]],
            [['format'], 'in', 'range' => [self::FORMAT_FINAL, self::FORMAT_SEMIFINAL_FINAL, self::FORMAT_FINAL_FOUR, self::FORMAT_BRACKET]],
        ];
    }

    public function getPlayoffCompetition(): \yii\db\ActiveQuery
    {
        return $this->hasOne(Competition::class, ['id' => 'playoff_competition_id']);
    }

    public function getParticipants(): \yii\db\ActiveQuery
    {
        return $this->hasMany(CrossSeriesPlayoffParticipant::class, ['playoff_id' => 'id'])
            ->orderBy(['seed' => SORT_ASC]);
    }

    public static function formatForCount(int $count): string
    {
        return match (true) {
            $count <= 2 => self::FORMAT_FINAL,
            $count === 3 => self::FORMAT_SEMIFINAL_FINAL,
            $count === 4 => self::FORMAT_FINAL_FOUR,
            default     => self::FORMAT_BRACKET,
        };
    }
}
