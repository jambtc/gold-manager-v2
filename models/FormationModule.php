<?php
declare(strict_types=1);

namespace app\models;

use app\components\{FormationStrengthHelper, PitchZoneHelper};
use yii\behaviors\TimestampBehavior;
use yii\db\ActiveRecord;

/** Position-only template. Coordinates are display cells, never player references.
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property string $layout
 * @property int $version
 */
final class FormationModule extends ActiveRecord
{
    public static function tableName(): string { return '{{%formation_module}}'; }
    public function behaviors(): array { return [TimestampBehavior::class]; }
    public function rules(): array
    {
        return [
            [['team_id', 'name', 'layout'], 'required'],
            [['team_id', 'version'], 'integer', 'min' => 1],
            ['name', 'filter', 'filter' => 'trim'],
            ['name', 'string', 'min' => 1, 'max' => 60],
            ['name', 'match', 'pattern' => '/^[^<>\x00-\x1F\x7F]+$/u'],
            ['name', 'unique', 'targetAttribute' => ['team_id', 'name']],
            ['layout', 'validateLayout'],
        ];
    }
    public function validateLayout(): void
    {
        try { $this->slots(); } catch (\InvalidArgumentException $e) { $this->addError('layout', $e->getMessage()); }
    }
    /** @return list<array{zone:int,role:string}> */
    public function slots(): array
    {
        $payload = json_decode($this->layout, true);
        if (!is_array($payload) || ($payload['version'] ?? null) !== 1 || ($payload['format'] ?? null) !== 'display-v1'
            || !is_array($payload['zones'] ?? null) || !array_is_list($payload['zones']) || count($payload['zones']) !== 11
            || count($payload) !== 3) { throw new \InvalidArgumentException('Invalid module layout.'); }
        $slots = []; $seen = []; $keepers = 0;
        foreach ($payload['zones'] as $zone) {
            if (!is_int($zone) || $zone < 1 || $zone > 64 || isset($seen[$zone])) { throw new \InvalidArgumentException('Invalid module positions.'); }
            $seen[$zone] = true; $keepers += $zone === PitchZoneHelper::DISPLAY_GK_ZONE ? 1 : 0;
            $stored = $zone === 64 ? $zone : PitchZoneHelper::encodeStoredDisplayZone($zone);
            $slots[] = ['zone' => $zone, 'role' => FormationStrengthHelper::expectedRoleForZone($stored)];
        }
        if ($keepers !== 1) { throw new \InvalidArgumentException('Module needs exactly one goalkeeper.'); }
        return $slots;
    }
    public function key(): string { return 'custom:' . $this->id; }

    public static function layoutFromFormation(Formation $formation): string
    {
        if ((int) $formation->is_youth !== 0 || (int) $formation->is_snapshot !== 0) { throw new \InvalidArgumentException('Senior editable formation required.'); }
        $zones = []; $players = [];
        foreach (FormationSlot::find()->where(['formation_id' => $formation->id])->all() as $slot) {
            $zone = (int) $slot->zone;
            if (!PitchZoneHelper::isOnPitch($zone) || !$slot->player_id) { continue; }
            $player = Player::findOne(['id' => $slot->player_id, 'team_id' => $formation->team_id, 'is_youth' => 0]);
            if (isset($players[(int) $slot->player_id]) || !$player
                || PitchZoneHelper::isGoalkeeperZone($zone) !== (strtoupper($player->position) === 'GK')) {
                throw new \InvalidArgumentException('Invalid formation players.');
            }
            $players[(int) $slot->player_id] = true;
            $zones[] = PitchZoneHelper::toLegacyDisplayZone($zone);
        }
        sort($zones, SORT_NUMERIC);
        $payload = json_encode(['version' => 1, 'format' => 'display-v1', 'zones' => $zones], JSON_THROW_ON_ERROR);
        (new self(['layout' => $payload]))->slots();
        return $payload;
    }
}
