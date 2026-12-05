<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Bench;

/**
 * The place of one connection in a BenchRanking.
 *
 * Each score is a geometric mean, over the operations, of the connection time
 * divided by the fastest connection time: 1.0 is the fastest at every
 * operation.
 *
 * @internal
 */
final readonly class RankedConnection
{
    /**
     * The columns that value() returns, and BenchRanking::best() and leaders()
     * accept.
     */
    public const RANKING_COLUMNS = [
        'overall',
        'reads',
        'writes',
        'p95',
        'wins',
        'import',
    ];

    /**
     * @param float|null $reads
     *   null when no read was compared
     * @param float|null $writes
     *   null when no write was compared
     * @param int<0, max> $wins
     *   the operations on which the connection had the fastest p50
     * @param float|null $importSeconds
     *   seconds to import the graph, or null when the graph was not imported
     * @param int<0, max> $failedCalls
     *   the warm calls that threw, over every operation
     */
    public function __construct(
        public string $connection,
        public float $overall,
        public ?float $reads,
        public ?float $writes,
        public float $p95,
        public int $wins,
        public ?float $importSeconds,
        public int $failedCalls,
    ) {
    }

    /**
     * @param string $column
     *   one of RANKING_COLUMNS
     *
     * @throws \InvalidArgumentException
     *   when the column is not one of RANKING_COLUMNS
     */
    public function value(string $column): int|float|null
    {
        return match ($column) {
            'overall' => $this->overall,
            'reads' => $this->reads,
            'writes' => $this->writes,
            'p95' => $this->p95,
            'wins' => $this->wins,
            'import' => $this->importSeconds,
            default => throw new \InvalidArgumentException(sprintf('A ranking column is one of %s, got "%s"', implode(', ', self::RANKING_COLUMNS), $column)),
        };
    }
}
