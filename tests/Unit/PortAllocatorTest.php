<?php

declare(strict_types=1);

namespace OpenHosting\Tests\Unit;

use OpenHosting\Site\PortAllocator;
use OpenHosting\System\CommandResult;
use OpenHosting\Tests\Support\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PortAllocatorTest extends TestCase
{
    public function testAllocatesTheFirstFreePortBelowTheFirstListeningOne(): void
    {
        $allocator = new PortAllocator(new RecordingCommandRunner(static function (array $command): CommandResult {
            self::assertSame('/usr/bin/ss', $command[0]);

            return new CommandResult(0, implode("\n", [
                'LISTEN 0 511 127.0.0.1:9100 0.0.0.0:*',
                'LISTEN 0 511 127.0.0.1:9102 0.0.0.0:*',
                'LISTEN 0 511 [::]:9103 [::]:*',
            ]) . "\n");
        }));

        self::assertSame(9101, $allocator->allocate());
        self::assertSame(9104, $allocator->allocate([9101]));
    }

    public function testSkipsPortsRecordedInTheDatabaseEvenWhenNothingListens(): void
    {
        $allocator = new PortAllocator(new RecordingCommandRunner());

        self::assertSame(9101, $allocator->allocate([9100]));
    }

    public function testSurvivesAnUnavailableSs(): void
    {
        $allocator = new PortAllocator(new RecordingCommandRunner(
            static fn (array $command): CommandResult => new CommandResult(127, '', 'ss: not found'),
        ));

        self::assertSame(9100, $allocator->allocate());
    }

    public function testThrowsWhenTheRangeIsExhausted(): void
    {
        $allocator = new PortAllocator(new RecordingCommandRunner(), first: 9100, last: 9100);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No free PHP-FPM port between 9100 and 9100');

        $allocator->allocate([9100]);
    }

    public function testAvailabilityRejectsReservedPrivilegedAndListeningPorts(): void
    {
        $allocator = new PortAllocator(new RecordingCommandRunner(static function (array $command): CommandResult {
            return new CommandResult(0, "LISTEN 0 511 127.0.0.1:9200 0.0.0.0:*\n");
        }));

        self::assertFalse($allocator->isAvailable(80));
        self::assertFalse($allocator->isAvailable(9200));
        self::assertFalse($allocator->isAvailable(9201, [9201]));
        self::assertTrue($allocator->isAvailable(9201));
    }
}
