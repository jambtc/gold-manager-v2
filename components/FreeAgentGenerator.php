<?php

declare(strict_types=1);

namespace app\components;

use app\models\Player;

/**
 * SIP-0302: generates free agents from their natural-role OVR. The OVR is drawn first,
 * inside the range of a band, and the skills are shaped to reach it.
 */
final class FreeAgentGenerator
{
    public const BAND_PROSPECT = 'prospect';
    public const BAND_READY = 'ready';
    public const BAND_TOP = 'top';

    /** @var array<string,array{share:int,ovr:array{int,int},age:array{int,int}}> share is a percentage */
    public const BANDS = [
        self::BAND_PROSPECT => ['share' => 40, 'ovr' => [45, 55], 'age' => [17, 21]],
        self::BAND_READY => ['share' => 40, 'ovr' => [55, 65], 'age' => [22, 30]],
        self::BAND_TOP => ['share' => 20, 'ovr' => [65, 75], 'age' => [25, 33]],
    ];

    /** Distance of each skill group from the target OVR, before the final adjustment. */
    private const PRIMARY_OFFSET = [6, 14];
    private const SECONDARY_OFFSET = [-5, 5];
    private const LOW_OFFSET = [-26, -12];

    private const MIN_SKILL = 5;
    private const MAX_SKILL = 95;

    private const TECHNICAL_SKILLS = [
        'skill_po', 'skill_df', 'skill_cn', 'skill_pa',
        'skill_rg', 'skill_cr', 'skill_tc', 'skill_tr',
    ];

    /**
     * Bands for a batch, in random order. Whole shares are exact; the slots left over by
     * rounding are drawn by weight, so small batches follow the shares over time too.
     *
     * @return list<string>
     */
    public static function bandsForBatch(int $count): array
    {
        $bands = [];
        foreach (self::BANDS as $band => $spec) {
            $whole = intdiv(max(0, $count) * $spec['share'], 100);
            for ($i = 0; $i < $whole; $i++) {
                $bands[] = $band;
            }
        }
        while (count($bands) < $count) {
            $bands[] = self::randomBand();
        }
        shuffle($bands);

        return $bands;
    }

    /** Builds an unsaved free agent of the given band. */
    public static function build(string $position, string $band): Player
    {
        $spec = self::BANDS[$band] ?? throw new \InvalidArgumentException("Unknown band: $band");
        $nationality = WorldData::pickNationality();

        $player = new Player();
        $player->team_id = null;
        $player->number = random_int(1, 99);
        $player->name = WorldData::randomFirstName($nationality) . ' ' . WorldData::randomLastName($nationality);
        $player->nationality = $nationality;
        $player->age = random_int(...$spec['age']);
        $player->height_cm = PhysicalHelper::randomHeight($position);
        $player->weight_kg = PhysicalHelper::randomWeight($position);
        $player->position = $position;
        $player->foot = WorldData::randomFoot();
        $player->skill_cp = random_int(5, 40);
        $player->experience = random_int(1, 20);
        $player->form = random_int(78, 100);
        $player->freshness = random_int(80, 100);
        $player->condition = random_int(80, 100);
        $player->character = WorldData::CHARACTERS[array_rand(WorldData::CHARACTERS)];

        self::shapeSkills($player, random_int(...$spec['ovr']));

        return $player;
    }

    private static function shapeSkills(Player $player, int $targetOvr): void
    {
        $profile = WorldData::statProfile((string) $player->position);
        $offsets = [
            'primary' => self::PRIMARY_OFFSET,
            'secondary' => self::SECONDARY_OFFSET,
            'low' => self::LOW_OFFSET,
        ];
        foreach ($offsets as $group => $range) {
            foreach ($profile[$group] as $skill) {
                $player->{$skill} = self::clampSkill($targetOvr + random_int(...$range));
            }
        }

        // Moving every skill by one point moves the OVR by one point, unless some skill is
        // already at its limit: then another round closes the remaining gap.
        for ($round = 0; $round < 20; $round++) {
            $gap = $targetOvr - $player->getNaturalOverall();
            if ($gap === 0) {
                break;
            }
            foreach (self::TECHNICAL_SKILLS as $skill) {
                $player->{$skill} = self::clampSkill((int) $player->{$skill} + $gap);
            }
        }

        $sum = 0;
        foreach (self::TECHNICAL_SKILLS as $skill) {
            $sum += (int) $player->{$skill};
        }
        $player->general_skill = (int) round($sum / count(self::TECHNICAL_SKILLS));
    }

    private static function clampSkill(int $value): int
    {
        return max(self::MIN_SKILL, min(self::MAX_SKILL, $value));
    }

    private static function randomBand(): string
    {
        $roll = random_int(1, 100);
        foreach (self::BANDS as $band => $spec) {
            $roll -= $spec['share'];
            if ($roll <= 0) {
                return $band;
            }
        }

        return self::BAND_READY;
    }
}
