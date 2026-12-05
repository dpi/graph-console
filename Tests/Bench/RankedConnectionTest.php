<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Tests\Bench;

use Dpi\Graph\Console;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Console\Bench\RankedConnection::class)]
final class RankedConnectionTest extends TestCase
{
    /**
     * Every column has a value.
     */
    public function testValue(): void
    {
        $connection = new Console\Bench\RankedConnection(
            connection: 'a',
            overall: 1.0,
            reads: 1.0,
            writes: null,
            p95: 1.5,
            wins: 2,
            importSeconds: null,
            failedCalls: 0,
        );

        self::assertSame([1.0, 1.0, null, 1.5, 2, null], array_map($connection->value(...), Console\Bench\RankedConnection::RANKING_COLUMNS));
    }

    public function testValueUnknownColumn(): void
    {
        $connection = new Console\Bench\RankedConnection(
            connection: 'a',
            overall: 1.0,
            reads: null,
            writes: null,
            p95: 1.0,
            wins: 0,
            importSeconds: null,
            failedCalls: 0,
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A ranking column is one of overall, reads, writes, p95, wins, import, got "nope"');
        $connection->value('nope');
    }
}
