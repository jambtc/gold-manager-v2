<?php

declare(strict_types=1);

namespace app\tests\Unit\Views;

/**
 * Issue #77: buttons that already know they'll fail (budget too low, max level) must be
 * disabled with a visible reason, not just silently active.
 */
final class DisabledActionReasonTest extends \Codeception\Test\Unit
{
    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testAcademyFundButtonExplainsAnEmptyBudget(): void
    {
        $src = $this->source('views/academy/scouting.php');
        $this->assertStringContainsString('aria-describedby="academy-fund-empty-reason"', $src);
        $this->assertStringContainsString("Yii::t('app', 'Club budget is empty.')", $src);
    }

    public function testScoutingSendButtonReactsToTheSelectedMissionCost(): void
    {
        $src = $this->source('views/academy/scouting.php');
        $this->assertStringContainsString('js-scout-budget', $src);
        $this->assertStringContainsString('js-scout-submit', $src);
        $this->assertStringContainsString("data-academy-budget", $src);
        $this->assertStringContainsString("Yii::t('app', 'Academy budget too low: \u{20ac}{amount} needed')", $src);
    }

    public function testBuildingCardConsolidatesInsufficientBudgetIntoOneReason(): void
    {
        $src = $this->source('views/club-infrastructure/_building_card.php');
        $this->assertStringNotContainsString("Yii::t('app', 'Insufficient budget')", $src);
        $this->assertSame(2, substr_count($src, "Yii::t('app', 'Insufficient budget: \u{20ac}{amount} needed'"));
        $this->assertStringContainsString("Yii::t('app', 'Maximum level reached')", $src);
    }

    public function testStadiumExpansionConsolidatesInsufficientBudgetIntoOneReason(): void
    {
        $src = $this->source('views/stadium/view.php');
        $this->assertStringContainsString("Yii::t('app', 'Insufficient budget: \u{20ac}{amount} needed', ['amount' => number_format(\$expansionCost", $src);
    }

    public function testStadiumRepairConsolidatesInsufficientBudgetIntoOneReason(): void
    {
        $src = $this->source('views/stadium/view.php');
        $this->assertStringContainsString("Yii::t('app', 'Insufficient budget: \u{20ac}{amount} needed', ['amount' => number_format(\$stadium->repairCost()", $src);
    }

    public function testMarketAuctionBidDisablesWhenTheMinimumExceedsBudget(): void
    {
        $src = $this->source('views/transfer/market.php');
        $this->assertStringContainsString('$marketBidTooLow = !$myMarketBid && $team && $marketEntry->minimumBid() > $team->budget;', $src);
        $this->assertStringContainsString("<?= \$marketBidTooLow ? 'disabled' : '' ?>", $src);
        $this->assertStringContainsString("class=\"market-budget-reason\"><?= Yii::t('app', 'Insufficient budget: \u{20ac}{amount} needed', ['amount' => number_format(\$marketEntry->minimumBid()", $src);
    }

    public function testMarketDirectBidDisablesOnlyWhenBudgetIsEmpty(): void
    {
        $src = $this->source('views/transfer/market.php');
        $this->assertStringContainsString('$directBidBlocked = $team && !$isFreeTransfer && (int) $team->budget <= 0;', $src);
        $this->assertStringContainsString("<?= \$directBidBlocked ? 'disabled' : '' ?>", $src);
        $this->assertStringContainsString("class=\"market-budget-reason\"><?= Yii::t('app', 'Club budget is empty.')", $src);
    }

    public function testMarketDirectBidStaysActiveWithANoteWhenAskExceedsBudget(): void
    {
        $src = $this->source('views/transfer/market.php');
        $this->assertStringContainsString('$directBidBelowAsk = $team && !$isFreeTransfer && !$directBidBlocked && $ask > $team->budget;', $src);
        $this->assertStringContainsString("class=\"market-budget-note\"><?= Yii::t('app', 'Asking price above your budget: you can offer up to \u{20ac}{amount}', ['amount' => number_format((int) \$team->budget", $src);
    }

    public function testMarketDirectBidSkipsBudgetChecksForFreeTransfers(): void
    {
        $src = $this->source('views/transfer/market.php');
        $this->assertStringContainsString('$isFreeTransfer = $transfer && $transfer->transfer_type === Transfer::TYPE_FREE;', $src);
    }

    public function testMarketRaiseAndEditButtonsAreUntouched(): void
    {
        $src = $this->source('views/transfer/market.php');
        $this->assertStringContainsString("Yii::t('app', 'Raise')", $src);
        $this->assertStringContainsString("Yii::t('app', 'Edit')", $src);
    }
}
