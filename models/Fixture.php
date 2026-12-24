<?php

declare(strict_types=1);

namespace app\models;

use app\components\MatchWeather;
use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * This is the model class for table "fixture".
 *
 * @property int $id
 * @property int $competition_id
 * @property int $home_team_id
 * @property int $away_team_id
 * @property int $match_date
 * @property int|null $started_at Actual committed kickoff; match_date remains scheduled time.
 * @property int|null $home_score
 * @property int|null $away_score
 * @property int|null $home_penalties
 * @property int|null $away_penalties
 * @property int    $play_to_penalties
 * @property int    $status
 * @property int|null $season Null only before central season assignment in beforeSave().
 * @property int    $pre_match_notified
 * @property string $language   BCP-47 language tag for commentary (it-IT|en-US) — SIP-0079
 * @property string|null $weather SIP-0315: stable weather code (see MatchWeather::CODES), null until assigned
 * @property int    $created_at
 * @property int    $updated_at
 *
 * @property Competition|null $competition
 * @property Team|null $awayTeam
 * @property Team|null $homeTeam
 */
class Fixture extends ActiveRecord
{
    public const STATUS_SCHEDULED = 0;
    public const STATUS_PLAYING = 1;
    public const STATUS_FINISHED = 2;

    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return '{{%fixture}}';
    }

    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            TimestampBehavior::class,
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        return [
            [['competition_id', 'home_team_id', 'away_team_id', 'match_date'], 'required'],
            [['competition_id', 'home_team_id', 'away_team_id', 'match_date', 'home_score', 'away_score', 'home_penalties', 'away_penalties', 'play_to_penalties', 'status', 'season', 'pre_match_notified'], 'integer'],
            [['play_to_penalties'], 'boolean'],
            [['play_to_penalties'], 'default', 'value' => 0],
            [['language'], 'string', 'max' => 10],
            [['language'], 'default', 'value' => 'it-IT'],
            [['weather'], 'default', 'value' => null],
            [['weather'], 'in', 'range' => MatchWeather::CODES, 'strict' => true],
            [['competition_id'], 'exist', 'skipOnError' => true, 'targetClass' => Competition::class, 'targetAttribute' => ['competition_id' => 'id']],
            [['away_team_id'], 'exist', 'skipOnError' => true, 'targetClass' => Team::class, 'targetAttribute' => ['away_team_id' => 'id']],
            [['home_team_id'], 'exist', 'skipOnError' => true, 'targetClass' => Team::class, 'targetAttribute' => ['home_team_id' => 'id']],
        ];
    }

    public function beforeSave($insert): bool
    {
        if ($this->season === null && (int) $this->competition_id > 0) {
            $season = Competition::find()
                ->select('season')
                ->where(['id' => (int) $this->competition_id])
                ->scalar();
            if ($season !== false && $season !== null) {
                $this->season = (int) $season;
            }
        }

        // SIP-0315: a fixture created inside the 24h window gets its weather at once;
        // the others receive it from the periodic MatchWeather::assignDue() pass.
        if ($insert
            && $this->weather === null
            && (int) $this->status === self::STATUS_SCHEDULED
            && MatchWeather::isDue((int) $this->match_date, time())
        ) {
            $this->weather = MatchWeather::pick((int) $this->match_date);
        }

        return parent::beforeSave($insert);
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'competition_id' => 'Competition ID',
            'home_team_id' => 'Home Team ID',
            'away_team_id' => 'Away Team ID',
            'match_date' => 'Match Date',
            'home_score' => 'Home Score',
            'away_score' => 'Away Score',
            'status' => 'Status',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    /**
     * SIP-0079: Derive commentary language from home team's manager.
     * Falls back to 'it-IT' for CPU vs CPU or unregistered manager.
     */
    public static function langFromHomeTeam(int $homeTeamId): string
    {
        $row = Yii::$app->db->createCommand(
            'SELECT u.language FROM {{%team}} t
             JOIN {{%user}} u ON u.id = t.user_id
             WHERE t.id = :tid AND t.is_cpu = 0 LIMIT 1',
            [':tid' => $homeTeamId]
        )->queryScalar();

        return ($row && in_array($row, ['it-IT', 'en-US'], true)) ? (string) $row : 'it-IT';
    }

    /**
     * Gets query for [[Competition]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getCompetition()
    {
        return $this->hasOne(Competition::class, ['id' => 'competition_id']);
    }

    /**
     * Gets query for [[AwayTeam]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getAwayTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'away_team_id']);
    }

    /**
     * Gets query for [[HomeTeam]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getHomeTeam()
    {
        return $this->hasOne(Team::class, ['id' => 'home_team_id']);
    }
}
