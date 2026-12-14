<?php

declare(strict_types=1);

namespace app\tests\Unit\Models;

use app\models\Player;
use app\models\WageDemand;

final class PlayerTest extends \Codeception\Test\Unit
{
    /**
     * @dataProvider thresholdProvider
     */
    public function testYellowCardBanLengthAtThresholds(int $yellowCount): void
    {
        verify(Player::yellowCardBanLength($yellowCount))->equals(1);
    }

    public function thresholdProvider(): array
    {
        return [
            'fifth' => [5],
            'ninth' => [9],
            'thirteenth' => [13],
            'sixteenth' => [16],
            'eighteenth' => [18],
        ];
    }

    /**
     * @dataProvider intermediateProvider
     */
    public function testYellowCardBanLengthBetweenThresholds(int $yellowCount): void
    {
        verify(Player::yellowCardBanLength($yellowCount))->equals(0);
    }

    public function intermediateProvider(): array
    {
        return [
            'zero' => [0],
            'one' => [1],
            'four' => [4],
            'six' => [6],
            'eight' => [8],
            'ten' => [10],
            'fourteen' => [14],
            'seventeen' => [17],
        ];
    }

    public function testYellowCardBanLengthFromNineteenthEscalatesWithCap(): void
    {
        putenv('GM_DISCIPLINE_LATE_BAN_CAP');

        verify(Player::yellowCardBanLength(19))->equals(1);
        verify(Player::yellowCardBanLength(22))->equals(4);
        verify(Player::yellowCardBanLength(23))->equals(5);
        verify(Player::yellowCardBanLength(30))->equals(5);
    }

    public function testYellowCardBanLengthRespectsCustomCap(): void
    {
        putenv('GM_DISCIPLINE_LATE_BAN_CAP=3');

        verify(Player::yellowCardBanLength(22))->equals(3);

        putenv('GM_DISCIPLINE_LATE_BAN_CAP');
    }

    /**
     * SIP-0165: top scorer is rewarded with Shooting, top assist with Passing.
     */
    public function testAwardSkillBonusMapsTopScorerToShooting(): void
    {
        verify(Player::AWARD_SKILL_BONUS[WageDemand::AWARD_TOP_SCORER])->equals('skill_tr');
    }

    public function testAwardSkillBonusMapsTopAssistToPassing(): void
    {
        verify(Player::AWARD_SKILL_BONUS[WageDemand::AWARD_TOP_ASSIST])->equals('skill_pa');
    }
}
