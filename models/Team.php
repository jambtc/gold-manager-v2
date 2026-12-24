<?php

declare(strict_types=1);

namespace app\models;

use app\components\NotificationService;
use app\components\UserLanguage;
use Yii;
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/**
 * This is the model class for table "team".
 *
 * @property int         $id
 * @property string      $name
 * @property int|null    $user_id
 * @property int|null    $is_cpu
 * @property int         $is_active
 * @property int         $budget
 * @property int         $academy_budget
 * @property int         $season_upgrades
 * @property int|null    $season_upgrades_season
 * @property int         $stadium_upgrades
 * @property int         $facility_upgrades
 * @property int         $academy_upgrades
 * @property int         $stadium_amenity_upgrades
 * @property int         $coach_rest_available
 * @property int         $coach_rest_pending
 * @property int|null    $coach_rest_fixture_id
 * @property int         $coach_motivator_cd
 * @property string|null $logo    LONGBLOB
 * @property string      $country_code
 * @property string|null $color_left
 * @property string|null $color_right
 * @property int         $created_at
 * @property int         $updated_at
 *
 * @property User|null    $user
 * @property Player[]     $players
 * @property Formation[]  $formations
 * @property Staff[]      $staff
 * @property Stadium|null $stadium
 * @property Contract[]   $contracts
 * @property Transfer[]   $transfersOut
 * @property Transfer[]   $transfersIn
 * @property Fixture[]    $homeFixtures
 * @property Fixture[]    $awayFixtures
 * @property Standing[]   $standings
 */
class Team extends ActiveRecord
{
    public const DEFAULT_COLOR_LEFT = '#f59e0b';
    public const DEFAULT_COLOR_RIGHT = '#dc2626';
    private const UI_COLOR_PALETTE = [
        '#f59e0b', '#dc2626', '#2563eb', '#7c3aed', '#059669',
        '#ea580c', '#0891b2', '#be123c', '#4f46e5', '#16a34a',
    ];

    private int $_bankruptUserId = 0;

    public static function tableName(): string
    {
        return '{{%team}}';
    }

    public function behaviors(): array
    {
        return [TimestampBehavior::class];
    }

    /**
     * SIP-0254: cap upgrade per stagione, con tre conteggi SEPARATI per gruppo:
     *  - stadio: 2 (a sé);
     *  - impianti tecnici (medical_center, physio_room, training_fields, performance_lab): 4 complessivi;
     *  - area academy (academy_support, media_room): 2 complessivi.
     * SIP-0279: quarto gruppo separato per gli ampliamenti stadio acquistabili (parcheggio, museo,
     * centro commerciale, ingressi, copertura, campo riscaldato, monitor) — non condividono il tetto
     * di "Impianti tecnici".
     */
    public const MAX_STADIUM_UPGRADES          = 2;
    public const MAX_FACILITY_UPGRADES         = 4;
    public const MAX_ACADEMY_UPGRADES          = 2;
    public const MAX_STADIUM_AMENITY_UPGRADES  = 3;

    /** Retro-compatibilità: vecchio riferimento globale (ora si usano i gruppi). */
    public const MAX_SEASON_UPGRADES = self::MAX_FACILITY_UPGRADES;

    public const UPGRADE_GROUP_STADIUM          = 'stadium';
    public const UPGRADE_GROUP_FACILITY         = 'facility';
    public const UPGRADE_GROUP_ACADEMY          = 'academy';
    public const UPGRADE_GROUP_STADIUM_AMENITY  = 'stadium_amenity';

    /** Gruppo di conteggio upgrade per un tipo di infrastruttura (o 'stadium'). */
    public static function upgradeGroupForType(string $type): string
    {
        return match ($type) {
            self::UPGRADE_GROUP_STADIUM      => self::UPGRADE_GROUP_STADIUM,
            'academy_support', 'media_room'  => self::UPGRADE_GROUP_ACADEMY,
            'parking', 'museum', 'shopping_mall', 'gates', 'roof_upgrade', 'heated_pitch', 'screen_upgrade'
                                              => self::UPGRADE_GROUP_STADIUM_AMENITY,
            default                          => self::UPGRADE_GROUP_FACILITY,
        };
    }

    public static function upgradeGroupCap(string $group): int
    {
        return match ($group) {
            self::UPGRADE_GROUP_STADIUM         => self::MAX_STADIUM_UPGRADES,
            self::UPGRADE_GROUP_ACADEMY         => self::MAX_ACADEMY_UPGRADES,
            self::UPGRADE_GROUP_STADIUM_AMENITY => self::MAX_STADIUM_AMENITY_UPGRADES,
            default                             => self::MAX_FACILITY_UPGRADES,
        };
    }

    private static function upgradeGroupColumn(string $group): string
    {
        return match ($group) {
            self::UPGRADE_GROUP_STADIUM         => 'stadium_upgrades',
            self::UPGRADE_GROUP_ACADEMY         => 'academy_upgrades',
            self::UPGRADE_GROUP_STADIUM_AMENITY => 'stadium_amenity_upgrades',
            default                             => 'facility_upgrades',
        };
    }

    /**
     * Upgrade ancora avviabili questa stagione per il gruppo indicato. Una nuova stagione
     * azzera i conteggi.
     */
    public function seasonUpgradesRemaining(int $season, string $group): int
    {
        $cap = self::upgradeGroupCap($group);
        if ((int) $this->season_upgrades_season !== $season) {
            return $cap;
        }
        $column = self::upgradeGroupColumn($group);
        return max(0, $cap - (int) $this->$column);
    }

    /**
     * Consuma uno slot upgrade del gruppo se disponibile. Al cambio stagione azzera tutti i
     * contatori. Ritorna false (senza consumare) quando il cap del gruppo è già raggiunto.
     */
    public function consumeSeasonUpgrade(int $season, string $group): bool
    {
        $column = self::upgradeGroupColumn($group);
        $values = [];
        foreach (['stadium_upgrades', 'facility_upgrades', 'academy_upgrades', 'stadium_amenity_upgrades'] as $counter) {
            $increment = $counter === $column ? 1 : 0;
            $values[$counter] = new \yii\db\Expression(
                "CASE WHEN [[season_upgrades_season]] = :season_{$counter} THEN [[{$counter}]] + {$increment} ELSE {$increment} END",
                [":season_{$counter}" => $season]
            );
        }
        $values['season_upgrades'] = new \yii\db\Expression(
            'CASE WHEN [[season_upgrades_season]] = :legacy_season THEN [[season_upgrades]] ELSE 0 END',
            [':legacy_season' => $season]
        );
        // Keep the season assignment last: MariaDB evaluates SET expressions left to right.
        $values['season_upgrades_season'] = $season;
        $affected = static::updateAll($values, ['and', ['id' => $this->id], ['or',
            ['season_upgrades_season' => null],
            ['<>', 'season_upgrades_season', $season],
            ['<', $column, self::upgradeGroupCap($group)],
        ]]);
        if ($affected !== 1) {
            return false;
        }
        return $this->refresh();
    }

    public function beforeSave($insert): bool
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }

        $this->budget = (int) $this->budget;
        $this->academy_budget = max(0, (int) $this->academy_budget);

        if (!$insert && $this->budget < 0) {
            $this->_bankruptUserId = (int) ($this->user_id ?? 0);
            $this->budget = 0;
            if ((int) $this->is_cpu === 0 && $this->_bankruptUserId > 0) {
                $this->user_id = null;
                $this->is_cpu = 1;
            }
        }

        return true;
    }

    public function afterSave($insert, $changedAttributes): void
    {
        parent::afterSave($insert, $changedAttributes);

        if ($this->_bankruptUserId > 0) {
            UserLanguage::run($this->_bankruptUserId, fn () => NotificationService::notify(
                $this->_bankruptUserId,
                NewsItem::CAT_FINANCE,
                '💀',
                Yii::t('app', 'Club bankruptcy'),
                Yii::t('app', 'Budget collapsed below zero. The club was taken over by CPU.'),
                '/bankruptcy/index',
                1,
                '💀 <b>' . Yii::t('app', 'Club bankruptcy') . "</b>\n" . Yii::t('app', 'Budget collapsed below zero. The club was taken over by CPU.')
            ));
            Yii::$app->db->createCommand()->update(
                '{{%user}}',
                [
                    'bankrupt_at'        => time(),
                    'bankrupt_team_name' => $this->name,
                ],
                ['id' => $this->_bankruptUserId]
            )->execute();
            $this->_bankruptUserId = 0;
        }
    }

    public function rules(): array
    {
        return [
            [['name'], 'required'],
            [['user_id', 'is_cpu', 'is_active', 'budget', 'academy_budget'], 'integer'],
            [['logo'], 'string'],
            [['color_left', 'color_right'], 'string', 'max' => 7],
            [['country_code'], 'string', 'max' => 2],
            [['country_code'], 'default', 'value' => 'IT'],
            [['country_code'], 'filter', 'filter' => static fn($v) => strtoupper((string) $v)],
            [['color_left', 'color_right'], 'match', 'pattern' => '/^#[0-9A-Fa-f]{6}$/', 'skipOnEmpty' => true],
            [['name'], 'string', 'max' => 255],
            [['name'], 'unique'],
            [['user_id'], 'exist', 'skipOnError' => true, 'targetClass' => User::class, 'targetAttribute' => ['user_id' => 'id']],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            'id'         => 'ID',
            'name'       => 'Name',
            'user_id'    => 'Manager',
            'is_cpu'     => 'CPU Team',
            'budget'     => 'Budget (€)',
            'academy_budget' => Yii::t('app', 'Academy budget'),
            'logo'       => 'Logo',
            'country_code' => Yii::t('app', 'Country'),
            'color_left' => Yii::t('app', 'Left color'),
            'color_right' => Yii::t('app', 'Right color'),
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    public static function sanitizeHexColor(?string $value, string $fallback): string
    {
        $value = strtoupper(trim((string) $value));
        if (preg_match('/^#[0-9A-F]{6}$/', $value) === 1) {
            return $value;
        }
        return strtoupper($fallback);
    }

    public static function randomUiColors(): array
    {
        $pool = self::UI_COLOR_PALETTE;
        shuffle($pool);
        $left = $pool[0];
        $right = $pool[1] ?? self::DEFAULT_COLOR_RIGHT;
        if ($left === $right) {
            $right = self::DEFAULT_COLOR_RIGHT;
        }
        return [strtoupper($left), strtoupper($right)];
    }

    public function ensureUiColors(bool $save = true): void
    {
        $left = self::sanitizeHexColor($this->color_left, self::DEFAULT_COLOR_LEFT);
        $right = self::sanitizeHexColor($this->color_right, self::DEFAULT_COLOR_RIGHT);

        if ($left === strtoupper(self::DEFAULT_COLOR_LEFT) && $this->color_left === null) {
            [$left, $candidateRight] = self::randomUiColors();
            if ($this->color_right === null) {
                $right = $candidateRight;
            }
        }

        if ($right === $left) {
            foreach (self::UI_COLOR_PALETTE as $candidate) {
                $candidate = strtoupper($candidate);
                if ($candidate !== $left) {
                    $right = $candidate;
                    break;
                }
            }
        }

        $dirty = ($this->color_left !== $left) || ($this->color_right !== $right);
        $this->color_left = $left;
        $this->color_right = $right;

        if ($save && !$this->getIsNewRecord() && $dirty) {
            $this->save(false, ['color_left', 'color_right']);
        }
    }

    // ── Domain helpers ─────────────────────────────────────────────────

    /**
     * Total wage bill per season: sum of all active player contracts + staff salaries.
     */
    public function totalWageBill(): int
    {
        return $this->playerWageBill() + $this->staffWageBill();
    }

    /** Season-total salary of all active player contracts. */
    public function playerWageBill(): int
    {
        $sum = Contract::find()
            ->where(['team_id' => $this->id, 'status' => Contract::STATUS_ACTIVE])
            ->sum('salary');

        return (int) $sum;
    }

    /** Season-total salary of all staff. */
    public function staffWageBill(): int
    {
        $sum = Staff::find()
            ->where(['team_id' => $this->id])
            ->sum('salary');

        return (int) $sum;
    }

    // ── Relations ───────────────────────────────────────────────────────

    public function getUser()
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    public function getPlayers()
    {
        return $this->hasMany(Player::class, ['team_id' => 'id']);
    }

    public function getFormations()
    {
        return $this->hasMany(Formation::class, ['team_id' => 'id']);
    }

    public function getStaff()
    {
        return $this->hasMany(Staff::class, ['team_id' => 'id']);
    }

    public function getStadium()
    {
        return $this->hasOne(Stadium::class, ['team_id' => 'id']);
    }

    public function getContracts()
    {
        return $this->hasMany(Contract::class, ['team_id' => 'id']);
    }

    public function getTransfersOut()
    {
        return $this->hasMany(Transfer::class, ['from_team_id' => 'id']);
    }

    public function getTransfersIn()
    {
        return $this->hasMany(Transfer::class, ['to_team_id' => 'id']);
    }

    public function getHomeFixtures()
    {
        return $this->hasMany(Fixture::class, ['home_team_id' => 'id']);
    }

    public function getAwayFixtures()
    {
        return $this->hasMany(Fixture::class, ['away_team_id' => 'id']);
    }

    public function getStandings()
    {
        return $this->hasMany(Standing::class, ['team_id' => 'id']);
    }
}
