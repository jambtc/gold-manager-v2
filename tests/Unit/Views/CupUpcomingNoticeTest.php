<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

use app\models\CupTournament;
use Codeception\Test\Unit;
use Yii;

/**
 * Issue #81: while the current season's cup is not drawn yet, the page says when it starts,
 * offers it as "upcoming" (not selectable) and words the qualification banner for the
 * past edition it is showing.
 */
final class CupUpcomingNoticeTest extends Unit
{
    private string $language;

    protected function _before(): void
    {
        $this->language = Yii::$app->language;
        Yii::$app->language = 'en-US';
        // Publish assets to a throwaway folder: the web/assets folder may not exist where tests run.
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

    public function testPastEditionWithUpcomingCup(): void
    {
        $html = $this->render($this->cup(2), true, 3, (int) strtotime('2027-03-08 13:00:00'));

        self::assertStringContainsString('The Season 3 cup starts on', $html);
        self::assertStringContainsString('2027', $html);
        self::assertStringContainsString('Below: the Season 2 edition, completed.', $html);
        self::assertMatchesRegularExpression('/<option value="3" disabled>\s*Season 3 \(upcoming\)/', $html);
        self::assertStringContainsString('Your team took part in the Season 2 edition.', $html);
        self::assertStringNotContainsString('Your team is qualified.', $html);
    }

    public function testUpcomingCupWithoutAKnownDate(): void
    {
        $html = $this->render($this->cup(2), false, 3, null);

        self::assertStringContainsString('The Season 3 cup has not been drawn yet.', $html);
        self::assertStringContainsString('Your team was not in the Season 2 edition.', $html);
    }

    public function testCurrentEditionHasNoNotice(): void
    {
        $html = $this->render($this->cup(3), true, null, null);

        self::assertStringNotContainsString('cup-upcoming', $html);
        self::assertStringNotContainsString('(upcoming)', $html);
        self::assertStringContainsString('Your team is qualified.', $html);
    }

    private function cup(int $season): CupTournament
    {
        $cup = new CupTournament([
            'scope' => CupTournament::SCOPE_NATIONAL,
            'country_code' => 'IT',
            'season' => $season,
            'status' => CupTournament::STATUS_COMPLETED,
            'total_rounds' => 2,
            'current_round' => 2,
        ]);
        $cup->populateRelation('participants', []);
        $cup->populateRelation('ties', []);
        $cup->populateRelation('winnerTeam', null);

        return $cup;
    }

    private function render(CupTournament $cup, bool $qualified, ?int $upcomingSeason, ?int $opensAt): string
    {
        return Yii::$app->view->render('@app/views/cup/index.php', [
            'scope' => CupTournament::SCOPE_NATIONAL,
            'cup' => $cup,
            'available' => [$cup],
            'myTeamId' => null,
            'qualified' => $qualified,
            'currentSeason' => $upcomingSeason ?? (int) $cup->season,
            'upcomingSeason' => $upcomingSeason,
            'upcomingOpensAt' => $opensAt,
            'mode' => 'calendar',
            'selectedRound' => 2,
        ]);
    }
}
