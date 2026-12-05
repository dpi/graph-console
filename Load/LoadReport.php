<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Load;

use Symfony\Component\Console\Helper\TableSeparator;
use Symfony\Component\Console\Helper\TableStyle;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reports load results in one table, then the files written, the source notes
 * and the totals.
 *
 * The table has a row per source and connection. A column shows only what
 * varies:
 * - shows the graph when the loads are part of graphs, with a line between
 *   graphs
 * - shows the connection and the namespace when the loads are into more than
 *   one
 * - shows the paths when a load wrote any
 *
 * The connection and namespace are the same for each load of a graph, so only
 * the first row of a graph names the connection and namespace. The totals name
 * the rest once: the connections, each with the adapter class, and the
 * namespace.
 *
 * @internal
 */
final class LoadReport
{
    /**
     * The columns aligned to the right.
     */
    private const NUMBER_COLUMNS = [
        'nodes',
        'edges',
        'paths',
        'time',
        'items/s',
    ];

    /**
     * @param list<LoadResult> $results
     *
     * @return bool
     *   whether every load succeeded
     */
    public static function render(SymfonyStyle $io, array $results): bool
    {
        if ([] === $results) {
            return true;
        }
        $graphs = array_map(static fn (LoadResult $r): ?string => $r->graph, $results)
            |> (static fn (array $graphs): array => array_filter($graphs, is_string(...)))
            |> array_unique(...)
            |> array_values(...);
        $connections = array_map(static fn (LoadResult $r): string => $r->connection, $results)
            |> array_unique(...)
            |> array_values(...);
        $namespaces = array_map(static fn (LoadResult $r): string => $r->namespace ?? '', $results)
            |> array_unique(...)
            |> array_values(...);
        $paths = array_sum(array_map(static fn (LoadResult $r): int => $r->paths, $results));

        $columns = array_filter([
            'graph' => [] !== $graphs,
            'connection' => count($connections) > 1,
            'namespace' => count($namespaces) > 1,
            'source' => true,
            'nodes' => true,
            'edges' => true,
            'paths' => $paths > 0,
            'time' => true,
            'items/s' => true,
            'result' => true,
        ]);
        $rows = [];
        $graph = null;
        foreach ($results as $result) {
            if ([] !== $rows && $result->graph !== $graph) {
                $rows[] = new TableSeparator();
            }
            $loaded = !$result->failed() && !$result->skipped();
            // a later row of the same graph
            $same = null !== $result->graph && $result->graph === $graph;
            $row = [
                'graph' => $same ? '' : $result->graph,
                'connection' => $same ? '' : $result->connection,
                'namespace' => $same ? '' : $result->namespace ?? '-',
                'source' => $result->source ?? '-',
                'nodes' => $loaded ? $result->nodes : '-',
                'edges' => $loaded ? $result->edges : '-',
                'paths' => $loaded ? $result->paths : '-',
                'time' => $result->skipped() ? '-' : sprintf('%.2fs', $result->seconds),
                'items/s' => $loaded ? self::rate($result->nodes + $result->edges, $result->seconds) : '-',
                'result' => match (true) {
                    $result->failed() => '<error>' . $result->error . '</error>',
                    $result->skipped() => '<comment>skipped: no sources</comment>',
                    default => '<info>ok</info>',
                },
            ];
            $rows[] = array_values(array_intersect_key($row, $columns));
            $graph = $result->graph;
        }

        $table = $io->createTable()->setHeaders(array_keys($columns))->setRows($rows);
        $right = (new TableStyle())->setPadType(\STR_PAD_LEFT);
        foreach (array_keys($columns) as $i => $column) {
            if (in_array($column, self::NUMBER_COLUMNS, true)) {
                $table->setColumnStyle($i, $right);
            }
        }
        $table->render();
        $io->newLine();

        $files = array_map(static fn (LoadResult $r): array => $r->files, $results)
            |> (static fn (array $files): array => array_merge(...$files))
            |> array_unique(...)
            |> array_values(...);
        if ([] !== $files) {
            $io->text('Wrote:');
            $io->listing($files);
        }
        $notes = [];
        foreach ($results as $result) {
            foreach ($result->notes as $label => $note) {
                $notes[] = sprintf('%s%s: %s', $label, null === $result->graph ? '' : " ({$result->graph})", $note);
            }
        }
        if ([] !== $notes) {
            $io->text(array_values(array_unique($notes)));
            $io->newLine();
        }

        $loadedSources = array_map(static fn (LoadResult $r): ?string => $r->source, $results)
            |> (static fn (array $sources): array => array_filter($sources, is_string(...)))
            |> array_unique(...);
        $summary = sprintf(
            '%s into %s%s: %s in %.2fs',
            [] === $graphs ? implode(', ', $loadedSources) : self::count(count($graphs), 'graph'),
            implode(', ', array_map(static fn (string $connection): string => $connection . self::adapterOf($connection, $results), $connections)),
            1 === count($namespaces) && '' !== $namespaces[0] ? ', namespace ' . $namespaces[0] : '',
            self::totals($results, $paths > 0),
            array_sum(array_map(static fn (LoadResult $r): float => $r->seconds, $results)),
        );
        $failed = count(array_filter($results, static fn (LoadResult $r): bool => $r->failed()));
        if ($failed > 0) {
            $io->error(sprintf('%s; %d of %d loads failed', $summary, $failed, count($results)));

            return false;
        }
        $io->success($summary);

        return true;
    }

    /**
     * Writes the nodes, edges and paths loaded as words.
     *
     * @param list<LoadResult> $results
     * @param bool $paths
     *   whether to include the paths
     */
    private static function totals(array $results, bool $paths): string
    {
        $loaded = array_filter($results, static fn (LoadResult $r): bool => !$r->failed());
        $nodes = array_sum(array_map(static fn (LoadResult $r): int => $r->nodes, $loaded));
        $edges = array_sum(array_map(static fn (LoadResult $r): int => $r->edges, $loaded));

        return $paths
            ? sprintf('%s, %s and %s', self::count($nodes, 'node'), self::count($edges, 'edge'), self::count(array_sum(array_map(static fn (LoadResult $r): int => $r->paths, $loaded)), 'path'))
            : sprintf('%s and %s', self::count($nodes, 'node'), self::count($edges, 'edge'));
    }

    /**
     * Writes a count with a noun, for example "1 node" or "2 nodes".
     */
    private static function count(int $count, string $noun): string
    {
        return sprintf('%d %s%s', $count, $noun, 1 === $count ? '' : 's');
    }

    /**
     * The short name of the connection adapter class, in parentheses.
     *
     * @param list<LoadResult> $results
     *
     * @return string
     *   an empty string when no load result has the adapter class
     */
    private static function adapterOf(string $connection, array $results): string
    {
        foreach ($results as $result) {
            if ($result->connection === $connection && null !== $result->adapterClass) {
                $short = strrchr($result->adapterClass, '\\');

                return ' (' . (false === $short ? $result->adapterClass : substr($short, 1)) . ')';
            }
        }

        return '';
    }

    /**
     * Writes the nodes and edges written per second.
     */
    private static function rate(int $items, float $seconds): string
    {
        return $seconds > 0 ? number_format($items / $seconds) : '-';
    }
}
