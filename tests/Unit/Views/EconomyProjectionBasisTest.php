<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use app\models\Team;
use Codeception\Test\Unit;
use Yii;

/**
 * Issue #86: the weekly projection names what it is really based on (home/away/no
 * league match, sponsor or none) instead of always claiming a 70% stadium and a sponsor.
 */
final class EconomyProjectionBasisTest extends Unit
{
    private string $language;

    protected function _before(): void
    {
        $this->language = Yii::$app->language;
        Yii::$app->language = 'en-US';
        $assetDir = sys_get_temp_dir() . '/gm-test-assets';
        if (!is_dir($assetDir)) {
            mkdir($assetDir, 0777, true);
        }
        Yii::$app->assetManager->basePath = $assetDir;
        Yii::$app->assetManager->baseUrl = '/assets';
    }

    protected function _after(): void
    {
        Yii::$app->language = $this->language;
    }

    public function testAwayMatchAndNoSponsorAreNamed(): void
    {
        $html = $this->render('away', false);

        self::assertStringNotContainsString('stadium at 70% and active sponsor', $html);
        self::assertStringContainsString('Stadium: no gate receipts, the next league match is away.', $html);
        self::assertStringContainsString('Sponsor: none active.', $html);
        self::assertStringContainsString('Next league match is away', $html);
        self::assertStringContainsString('No active sponsor', $html);
    }

    public function testHomeMatchWithSponsor(): void
    {
        $html = $this->render('home', true);

        self::assertStringContainsString('Stadium: next league match at home, 70% attendance.', $html);
        self::assertStringContainsString('Sponsor: active contract.', $html);
        self::assertStringNotContainsString('Next league match is away', $html);
        self::assertStringNotContainsString('No active sponsor', $html);
    }

    public function testNoLeagueMatch(): void
    {
        $html = $this->render('none', false);

        self::assertStringContainsString('Stadium: no league match scheduled.', $html);
        self::assertStringContainsString('No league match scheduled', $html);
    }

    private function render(string $basis, bool $sponsor): string
    {
        return Yii::$app->view->render('@app/views/economy/index.php', [
            'team' => new Team(['budget' => 1_000_000, 'academy_budget' => 50_000]),
            'playerWagesWeekly' => 10_000,
            'staffWagesWeekly' => 2_000,
            'totalWagesWeekly' => 12_000,
            'weeklyStadiumIncome' => $basis === 'home' ? 30_000 : 0,
            'stadiumIncomeBasis' => $basis,
            'weeklySponsorIncome' => $sponsor ? 5_000 : 0,
            'hasActiveSponsor' => $sponsor,
            'weeklyTvRights' => 3_000,
            'weeklyAmenityIncome' => 0,
            'stadiumMaintenance' => 1_000,
            'infrastructureMaintenance' => 0,
            'actualIncome' => 0,
            'actualExpenses' => 0,
            'wageDue' => null,
        ]);
    }
}
