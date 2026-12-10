<?php

declare(strict_types=1);

namespace app\tests\unit\models;

use app\models\AnalyticsQuery;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AnalyticsQueryTest extends TestCase
{
    public function testValidInputPassesValidation(): void
    {
        $q = new AnalyticsQuery();
        $q->date_from = '2026-01-01';
        $q->date_to = '2026-01-31';
        $q->project_id = 1;
        $q->template_id = 2;
        $q->user_id = 3;
        $q->runner_group_id = 4;
        $q->granularity = AnalyticsQuery::GRANULARITY_WEEKLY;
        $this->assertTrue($q->validate());
    }

    public function testInvalidDateFormatFailsValidation(): void
    {
        $q = new AnalyticsQuery();
        $q->date_from = 'not-a-date';
        $this->assertFalse($q->validate());
        $this->assertTrue($q->hasErrors('date_from'));
    }

    public function testInvalidGranularityFails(): void
    {
        $q = new AnalyticsQuery();
        $q->granularity = 'hourly';
        $this->assertFalse($q->validate());
        $this->assertTrue($q->hasErrors('granularity'));
    }

    public function testValidateDateRangeToBeforeFrom(): void
    {
        $q = new AnalyticsQuery();
        $q->date_from = '2026-03-15';
        $q->date_to = '2026-03-01';
        $this->assertFalse($q->validate());
        $this->assertTrue($q->hasErrors('date_to'));
    }

    public function testValidateDateRangeExceeds365Days(): void
    {
        $q = new AnalyticsQuery();
        $q->date_from = '2025-01-01';
        $q->date_to = '2026-02-01';
        $this->assertFalse($q->validate());
        $this->assertTrue($q->hasErrors('date_to'));
    }

    public function testValidateDateRangeSkipsWhenNullDates(): void
    {
        $q = new AnalyticsQuery();
        // Both null — validateDateRange should short-circuit
        $this->assertTrue($q->validate());
    }

    public function testValidateDateRangeSkipsWhenInvalidDates(): void
    {
        $q = new AnalyticsQuery();
        // Set dates that pass format validation but would fail strtotime
        // We can't easily make strtotime return false for a valid Y-m-d string,
        // so test the branch where one date is null
        $q->date_from = '2026-01-01';
        $q->date_to = null;
        $this->assertTrue($q->validate());

        $q2 = new AnalyticsQuery();
        $q2->date_from = null;
        $q2->date_to = '2026-01-31';
        $this->assertTrue($q2->validate());
    }

    /**
     * Dates of only whitespace that trim() strips.
     *
     * @return array<string, array{0: string}>
     */
    public static function whitespaceOnlyDateProvider(): array
    {
        return [
            'a space' => [' '],
            'a tab' => ["\t"],
            'a line break' => ["\n"],
            'a carriage return' => ["\r"],
            'a vertical tab' => ["\v"],
            'a NUL byte' => ["\0"],
            'two spaces' => ['  '],
            'all of them' => [" \t\n\r\v\0"],
        ];
    }

    /**
     * Regression: a date of only whitespace failed the date rule (422 from
     * the API), and on PHP 8.3 the range check too, which read it as now
     * with strtotime(); PHP 8.4 and later read it as no date. One with a
     * NUL byte answered 500 on every version (see below). The dates are
     * trimmed first: such a date is empty on every version, as an empty one
     * is, which the controllers leave as it is (they apply the defaults
     * before they validate): no lower bound, and the end of today.
     */
    #[DataProvider('whitespaceOnlyDateProvider')]
    public function testRegressionAWhitespaceOnlyDateIsEmpty(string $value): void
    {
        $q = new AnalyticsQuery();
        $q->load(['date_from' => $value, 'date_to' => $value], '');
        $q->applyDefaults();

        $this->assertTrue($q->validate(), 'no error');
        $this->assertSame('', $q->date_from);
        $this->assertSame('', $q->date_to);
        $this->assertSame(0, $q->dateFromTimestamp, 'no lower bound');
        $this->assertSame((int)strtotime('23:59:59'), $q->dateToTimestamp, 'the end of today, as for an empty date');
    }

    /**
     * Regression: on PHP 8.3 a date_from of only whitespace was now to the
     * range check, so a date_to before today also failed it ("End date must
     * be on or after start date."). The check reads the trimmed dates.
     */
    public function testRegressionTheRangeCheckReadsAWhitespaceOnlyDateFromAsNoDate(): void
    {
        $q = new AnalyticsQuery();
        $q->date_from = ' ';
        $q->date_to = '2020-01-01';

        $this->assertTrue($q->validate());
        $this->assertFalse($q->hasErrors('date_to'));
    }

    /**
     * Whitespace around a date is trimmed, so the date is valid, and the
     * range check reads the trimmed dates; a date that is not set stays
     * null, so that no bound is set for it.
     */
    public function testTheDatesAreTrimmed(): void
    {
        $q = new AnalyticsQuery();
        $q->load(['date_from' => " 2026-01-01\t", 'date_to' => "\n2026-01-31 "], '');
        $reversed = new AnalyticsQuery();
        $reversed->load(['date_from' => ' 2026-03-15', 'date_to' => '2026-03-01 '], '');
        $unset = new AnalyticsQuery();

        $this->assertTrue($q->validate());
        $this->assertSame('2026-01-01', $q->date_from);
        $this->assertSame('2026-01-31', $q->date_to);
        $this->assertFalse($reversed->validate());
        $this->assertSame('End date must be on or after start date.', $reversed->getFirstError('date_to'));
        $this->assertTrue($unset->validate());
        $this->assertNull($unset->date_from);
        $this->assertNull($unset->date_to);
    }

    /**
     * Regression: a date with a NUL byte answered 500 on every PHP version:
     * the date rule's DateTime::createFromFormat() throws a ValueError for
     * it. The trim strips one at either end, and a rule before the date rule
     * refuses one inside, so the date rule skips that date.
     */
    public function testRegressionADateWithANulByteFailsValidationInsteadOfThrowing(): void
    {
        $q = new AnalyticsQuery();
        $q->load(['date_from' => "2026-01\0-15", 'date_to' => "2026-01-31\0"], '');

        $this->assertFalse($q->validate());
        $this->assertSame(['date_from' => 'Date From is invalid.'], $q->getFirstErrors());
        $this->assertSame('2026-01-31', $q->date_to);
    }

    public function testApplyDefaultsSetsLast30Days(): void
    {
        $q = new AnalyticsQuery();
        $this->assertNull($q->date_from);
        $this->assertNull($q->date_to);

        $q->applyDefaults();

        $this->assertSame(date('Y-m-d', strtotime('-30 days')), $q->date_from);
        $this->assertSame(date('Y-m-d'), $q->date_to);
    }

    public function testApplyDefaultsDoesNotOverwriteExisting(): void
    {
        $q = new AnalyticsQuery();
        $q->date_from = '2026-01-01';
        $q->date_to = '2026-01-15';
        $q->applyDefaults();
        $this->assertSame('2026-01-01', $q->date_from);
        $this->assertSame('2026-01-15', $q->date_to);
    }

    public function testGetDateFromTimestampReturnsUnixTimestamp(): void
    {
        $q = new AnalyticsQuery();
        $q->date_from = '2026-03-01';
        $expected = strtotime('2026-03-01');
        $this->assertSame($expected, $q->dateFromTimestamp);
    }

    public function testGetDateFromTimestampReturnsZeroWhenNull(): void
    {
        $q = new AnalyticsQuery();
        $this->assertSame(0, $q->dateFromTimestamp);
    }

    public function testGetDateToTimestampReturnsEndOfDay(): void
    {
        $q = new AnalyticsQuery();
        $q->date_to = '2026-03-01';
        $expected = strtotime('2026-03-01 23:59:59');
        $this->assertSame($expected, $q->dateToTimestamp);
    }

    public function testGetDateToTimestampReturnsZeroWhenNull(): void
    {
        $q = new AnalyticsQuery();
        $this->assertSame(0, $q->dateToTimestamp);
    }

    /**
     * Regression: empty-string dropdown values ("All") must not cause a
     * TypeError when assigned to the integer filter properties (GitHub #8).
     */
    public function testEmptyStringFilterFieldsNormalisedToNull(): void
    {
        $q = new AnalyticsQuery();
        // Simulate Yii2 setAttributes from GET params with empty "All" selections
        $q->setAttributes([
            'project_id' => '',
            'template_id' => '',
            'user_id' => '',
            'runner_group_id' => '',
        ]);

        $this->assertTrue($q->validate(), 'Validation must pass with empty filter strings');
        $this->assertNull($q->project_id);
        $this->assertNull($q->template_id);
        $this->assertNull($q->user_id);
        $this->assertNull($q->runner_group_id);
    }

    public function testToArray(): void
    {
        $q = new AnalyticsQuery();
        $q->date_from = '2026-01-01';
        $q->date_to = '2026-01-31';
        $q->project_id = 5;
        $q->template_id = 10;
        $q->user_id = 3;
        $q->runner_group_id = 7;
        $q->granularity = AnalyticsQuery::GRANULARITY_WEEKLY;

        $arr = $q->toArray();

        $this->assertSame('2026-01-01', $arr['date_from']);
        $this->assertSame('2026-01-31', $arr['date_to']);
        $this->assertSame(5, $arr['project_id']);
        $this->assertSame(10, $arr['template_id']);
        $this->assertSame(3, $arr['user_id']);
        $this->assertSame(7, $arr['runner_group_id']);
        $this->assertSame('weekly', $arr['granularity']);
        $this->assertCount(7, $arr);
    }

    /**
     * Team scoping: the scope user comes from the session, never from the
     * request, and is not echoed as a filter.
     */
    public function testLoadNeverSetsTheScopeUser(): void
    {
        $q = new AnalyticsQuery();
        $q->scopeUserId = 5;

        $q->load(['scopeUserId' => '1', 'project_id' => '2'], '');

        $this->assertSame(5, $q->scopeUserId);
        $this->assertSame('2', $q->project_id);
        $this->assertNotContains('scopeUserId', $q->safeAttributes());
        $this->assertArrayNotHasKey('scopeUserId', $q->toArray());
    }

    public function testTheScopeUserDefaultsToNobody(): void
    {
        $this->assertNull((new AnalyticsQuery())->scopeUserId);
    }
}
