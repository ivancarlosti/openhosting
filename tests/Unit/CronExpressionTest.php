<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenHosting\Support\CronExpression;
use PHPUnit\Framework\TestCase;

final class CronExpressionTest extends TestCase
{
    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function testMatchesAnExactMinuteAndHour(): void
    {
        self::assertTrue(CronExpression::matches('15 3 * * *', $this->at('2026-12-06 03:15:00')));
        self::assertFalse(CronExpression::matches('15 3 * * *', $this->at('2026-12-06 03:16:00')));
        self::assertFalse(CronExpression::matches('15 3 * * *', $this->at('2026-12-06 04:15:00')));
    }

    public function testSupportsListsRangesAndSteps(): void
    {
        self::assertTrue(CronExpression::matches('0,30 * * * *', $this->at('2026-12-06 10:30:00')));
        self::assertTrue(CronExpression::matches('0-10/5 * * * *', $this->at('2026-12-06 10:05:00')));
        self::assertFalse(CronExpression::matches('0-10/5 * * * *', $this->at('2026-12-06 10:06:00')));
        self::assertTrue(CronExpression::matches('*/15 * * * *', $this->at('2026-12-06 10:45:00')));
    }

    public function testMatchesTheWeekday(): void
    {
        // 2026-12-06 is a Sunday (0).
        self::assertTrue(CronExpression::matches('0 4 * * 0', $this->at('2026-12-06 04:00:00')));
        self::assertFalse(CronExpression::matches('0 4 * * 1', $this->at('2026-12-06 04:00:00')));
    }

    public function testRejectsMalformedExpressions(): void
    {
        foreach (['* * * *', '61 * * * *', '* 24 * * *', '* * 0 * *', '@daily', '* * * * mon'] as $expression) {
            try {
                CronExpression::parse($expression);
                self::fail(sprintf('"%s" should be rejected.', $expression));
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
