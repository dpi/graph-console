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

/**
 * Tests the statistics behind the graph:bench ranking, on made-up results.
 */
#[CoversClass(Console\Bench\BenchRanking::class)]
final class BenchRankingTest extends TestCase
{
    /**
     * It scores each connection against the fastest per operation.
     */
    public function testRanking(): void
    {
        $ranking = new Console\Bench\BenchRanking();
        // slow: 4x on the read, fastest on the write; fast: fastest on the read,
        // 2x on the write
        $ranking->add(self::bench('slow', ['fewestHops' => 4.0, 'upsertNode' => 0.1], import: null));
        $ranking->add(self::bench('fast', ['fewestHops' => 1.0, 'upsertNode' => 0.2, 'reachable(3)' => null], import: 3.0, failed: 2));
        $ranking->skip();

        self::assertSame(2, $ranking->count());
        self::assertSame(1, $ranking->unranked());
        self::assertSame(['fewestHops', 'upsertNode'], $ranking->operations(), 'reachable(3) did not run on every connection');

        [$first, $second] = $ranking->connections();
        self::assertSame('fast', $first->connection);
        // geometric mean of 1x and 2x
        self::assertEqualsWithDelta(sqrt(1 * 2), $first->overall, 1e-9);
        self::assertEqualsWithDelta(1.0, $first->reads, 1e-9);
        self::assertEqualsWithDelta(2.0, $first->writes, 1e-9);
        self::assertSame(1, $first->wins);
        self::assertSame(3.0, $first->importSeconds);
        self::assertSame(2, $first->failedCalls);

        self::assertSame('slow', $second->connection);
        self::assertEqualsWithDelta(sqrt(4 * 1), $second->overall, 1e-9);
        self::assertNull($second->importSeconds);

        self::assertSame(['fast'], $ranking->leaders('overall'));
        self::assertSame(['fast'], $ranking->leaders('reads'));
        self::assertSame(['slow'], $ranking->leaders('writes'));
        self::assertSame(['fast'], $ranking->leaders('import'), 'a connection without an import time is not compared on it');
        self::assertSame(['fast', 'slow'], $ranking->leaders('wins'), 'a tie leads together');
        self::assertSame(1, $ranking->best('wins'));
    }

    /**
     * Without an operation in common there is nothing to rank.
     */
    public function testRankingNoCommonOperation(): void
    {
        $ranking = new Console\Bench\BenchRanking();
        $ranking->add(self::bench('a', ['fewestHops' => 1.0]));
        $ranking->add(self::bench('b', ['upsertNode' => 1.0]));

        self::assertSame([], $ranking->operations());
        self::assertSame([], $ranking->connections());
        self::assertNull($ranking->best('overall'));
        self::assertSame([], $ranking->leaders('overall'));
    }

    /**
     * A column is one it knows.
     */
    public function testBestUnknownColumn(): void
    {
        $ranking = new Console\Bench\BenchRanking();
        $ranking->add(self::bench('a', ['fewestHops' => 1.0]));

        $this->expectException(\InvalidArgumentException::class);
        $ranking->best('nope');
    }

    /**
     * Builds a bench result as GraphBenchCommand does, with p95 twice the p50.
     *
     * A null p50 is an operation whose calls all failed.
     *
     * @param array<string, float|null> $p50s
     *   the p50 in milliseconds, by operation name
     * @param int<0, max> $failed
     *   the failed calls, counted on the first operation
     */
    private static function bench(string $connection, array $p50s, ?float $import = null, int $failed = 0): Console\Bench\BenchResult
    {
        $results = [];
        foreach ($p50s as $op => $p50) {
            $results[$op] = new Console\Bench\OperationResult(
                coldMs: $p50,
                p50Ms: $p50,
                p95Ms: null === $p50 ? null : 2 * $p50,
                maxMs: $p50,
                failedCalls: $failed,
            );
            // counted once
            $failed = 0;
        }

        return new Console\Bench\BenchResult(
            storeClass: \stdClass::class,
            connection: $connection,
            source: 'generated',
            nodes: 1,
            edges: 1,
            degree: 1.0,
            pairs: 1,
            importSeconds: $import,
            results: $results,
        );
    }
}
