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
 * Ranks the connections of a graph:bench run against each other.
 *
 * Call add() for each bench to rank and skip() for each connection that is not
 * ranked (a file connection, or a connection that failed), then read the
 * results. The results are computed on first use.
 *
 * Times differ by orders of magnitude between operations (a cheapest-paths
 * search compared to a write), so each time is divided by the fastest
 * connection time for the same operation, and the ratios are combined by
 * geometric mean, so that no one operation outweighs the rest. Only the
 * operations that every added connection ran with at least one successful call
 * count.
 *
 * @internal
 */
final class BenchRanking
{
    /**
     * The operations that change the graph; every other operation reads the
     * graph.
     */
    private const WRITES = [
        'upsertNode',
        'connect',
        'deleteNode',
        'disconnect',
        'deletePath',
    ];

    /**
     * @var list<BenchResult>
     */
    private array $benches = [];

    /**
     * @var int<0, max>
     */
    private int $unranked = 0;

    /**
     * @var list<string>|null
     *   null until compute() runs
     */
    private ?array $operations = null;

    /**
     * @var list<RankedConnection>
     */
    private array $connections = [];

    public function add(BenchResult $bench): void
    {
        $this->benches[] = $bench;
        $this->operations = null;
    }

    /**
     * Counts a connection that was benched, or tried, but is not ranked.
     */
    public function skip(): void
    {
        $this->unranked++;
    }

    /**
     * Counts the added connections; a ranking needs two.
     *
     * @return int<0, max>
     */
    public function count(): int
    {
        return count($this->benches);
    }

    /**
     * @return int<0, max>
     */
    public function unranked(): int
    {
        return $this->unranked;
    }

    /**
     * The operations compared.
     *
     * The compared operations are those that every connection ran with at
     * least one successful call.
     *
     * @return list<string>
     */
    public function operations(): array
    {
        return $this->compute()->operations ?? [];
    }

    /**
     * Every connection, best overall score first.
     *
     * The list is empty when no operation was compared.
     *
     * @return list<RankedConnection>
     */
    public function connections(): array
    {
        return $this->compute()->connections;
    }

    /**
     * The best value of a column: the lowest score or import time, the most wins.
     *
     * @param string $column
     *   one of RankedConnection::RANKING_COLUMNS
     *
     * @return int|float|null
     *   null when no connection has a value in the column
     */
    public function best(string $column): int|float|null
    {
        $values = $this->connections()
            |> (static fn (array $connections): array => array_map(static fn (RankedConnection $c): int|float|null => $c->value($column), $connections))
            |> (static fn (array $values): array => array_filter($values, static fn (int|float|null $v): bool => null !== $v))
            |> array_values(...);
        if ([] === $values) {
            return null;
        }

        return 'wins' === $column ? max($values) : min($values);
    }

    /**
     * The connections with the best value of a column, in rank order.
     *
     * @param string $column
     *   one of RankedConnection::RANKING_COLUMNS
     *
     * @return list<string>
     */
    public function leaders(string $column): array
    {
        $best = $this->best($column);
        if (null === $best) {
            return [];
        }

        return $this->connections()
            |> (static fn (array $connections): array => array_filter($connections, static fn (RankedConnection $c): bool => $c->value($column) === $best))
            |> (static fn (array $connections): array => array_map(static fn (RankedConnection $c): string => $c->connection, $connections))
            |> array_values(...);
    }

    private function compute(): self
    {
        if (null !== $this->operations) {
            return $this;
        }

        $operations = [] === $this->benches ? [] : array_keys($this->benches[0]->results);
        foreach ($this->benches as $bench) {
            $operations = array_filter($operations, static fn (string $op): bool => null !== ($bench->results[$op]->p50Ms ?? null));
        }
        $this->operations = array_values($operations);
        $this->connections = [];
        if ([] === $this->operations) {
            return $this;
        }

        // the fastest p50 and p95 of each operation, to divide by
        $fastest = [];
        foreach ($this->operations as $op) {
            $fastest['p50'][$op] = min(\INF, ...array_map(static fn (BenchResult $bench): float => self::positive($bench->results[$op]->p50Ms), $this->benches));
            $fastest['p95'][$op] = min(\INF, ...array_map(static fn (BenchResult $bench): float => self::positive($bench->results[$op]->p95Ms), $this->benches));
        }
        $score = static function (BenchResult $bench, string $stat, array $ops) use ($fastest): ?float {
            if ([] === $ops) {
                return null;
            }
            $logs = array_map(static fn (string $op): float => log(self::positive('p50' === $stat ? $bench->results[$op]->p50Ms : $bench->results[$op]->p95Ms) / $fastest[$stat][$op]), $ops);

            return exp(array_sum($logs) / count($logs));
        };
        $operations = $this->operations;
        $writes = array_values(array_intersect($operations, self::WRITES));
        $reads = array_values(array_diff($operations, self::WRITES));

        $connections = array_map(static fn (BenchResult $bench): RankedConnection => new RankedConnection(
            connection: $bench->connection ?? $bench->storeClass,
            overall: (float) $score($bench, 'p50', $operations),
            reads: $score($bench, 'p50', $reads),
            writes: $score($bench, 'p50', $writes),
            p95: (float) $score($bench, 'p95', $operations),
            wins: count(array_filter($operations, static fn (string $op): bool => self::positive($bench->results[$op]->p50Ms) === $fastest['p50'][$op])),
            importSeconds: $bench->importSeconds,
            failedCalls: array_sum(array_map(static fn (OperationResult $r): int => $r->failedCalls, $bench->results)),
        ), $this->benches);
        usort($connections, static fn (RankedConnection $a, RankedConnection $b): int => $a->overall <=> $b->overall);
        $this->connections = $connections;

        return $this;
    }

    /**
     * Keeps a duration above 0 ms, to divide by: a call can round to 0 ms.
     */
    private static function positive(?float $ms): float
    {
        return max(0.001, $ms ?? 0.0);
    }
}
