<?php

declare(strict_types=1);

namespace OpenHosting\Support;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Minimal five-field cron matcher used by `backup:run --scheduled`.
 *
 * It supports the forms every backup schedule needs: `*`, a number, a list
 * (`1,15`), a range (`1-5`) and a step (`* /6`, `0-30/10`). Names (`mon`) and
 * the `@daily` shortcuts are deliberately not accepted: a target row with a
 * typo should fail loudly instead of silently never running.
 */
final class CronExpression
{
    /**
     * @return array{minute: string, hour: string, day: string, month: string, weekday: string}
     */
    public static function parse(string $expression): array
    {
        $fields = preg_split('/\s+/', trim($expression)) ?: [];

        if (count($fields) !== 5) {
            throw new InvalidArgumentException(sprintf(
                'Cron expression "%s" must have five fields (minute hour day month weekday).',
                $expression,
            ));
        }

        foreach (['minute' => 0, 'hour' => 1, 'day' => 2, 'month' => 3, 'weekday' => 4] as $name => $index) {
            $range = $name === 'minute' ? [0, 59]
                : ($name === 'hour' ? [0, 23]
                : ($name === 'month' ? [1, 12]
                : ($name === 'weekday' ? [0, 6] : [1, 31])));
            self::assertField($fields[$index], $range[0], $range[1], $name);
        }

        return [
            'minute' => $fields[0],
            'hour' => $fields[1],
            'day' => $fields[2],
            'month' => $fields[3],
            'weekday' => $fields[4],
        ];
    }

    public static function matches(string $expression, DateTimeImmutable $now): bool
    {
        $fields = self::parse($expression);

        return self::fieldMatches($fields['minute'], (int) $now->format('i'))
            && self::fieldMatches($fields['hour'], (int) $now->format('G'))
            && self::fieldMatches($fields['day'], (int) $now->format('j'))
            && self::fieldMatches($fields['month'], (int) $now->format('n'))
            && self::fieldMatches($fields['weekday'], (int) $now->format('w'));
    }

    private static function fieldMatches(string $field, int $value): bool
    {
        foreach (explode(',', $field) as $part) {
            $part = trim($part);

            if ($part === '*') {
                return true;
            }

            $step = 1;
            $base = $part;

            if (str_contains($part, '/')) {
                [$base, $stepText] = explode('/', $part, 2);

                if (!ctype_digit($stepText) || (int) $stepText < 1) {
                    continue;
                }

                $step = (int) $stepText;
            }

            if ($base === '*') {
                if ($value % $step === 0) {
                    return true;
                }

                continue;
            }

            if (str_contains($base, '-')) {
                [$from, $to] = array_map('intval', explode('-', $base, 2));

                if ($value >= $from && $value <= $to && ($value - $from) % $step === 0) {
                    return true;
                }

                continue;
            }

            if (ctype_digit($base) && (int) $base === $value) {
                return true;
            }
        }

        return false;
    }

    private static function assertField(string $field, int $minimum, int $maximum, string $name): void
    {
        foreach (explode(',', $field) as $part) {
            $part = trim($part);
            $base = str_contains($part, '/') ? explode('/', $part, 2)[0] : $part;

            if ($base === '*') {
                continue;
            }

            if (str_contains($base, '-')) {
                $range = array_map('intval', explode('-', $base, 2));

                if (count($range) !== 2 || $range[0] < $minimum || $range[1] > $maximum || $range[0] > $range[1]) {
                    throw new InvalidArgumentException(sprintf('Invalid %s field "%s" in the cron expression.', $name, $field));
                }

                continue;
            }

            if (!ctype_digit($base) || (int) $base < $minimum || (int) $base > $maximum) {
                throw new InvalidArgumentException(sprintf('Invalid %s field "%s" in the cron expression.', $name, $field));
            }
        }
    }
}
