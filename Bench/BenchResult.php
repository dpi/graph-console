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
 * The results of a graph:bench run on one store.
 *
 * The JSON keys match the keys written by graph:bench --json; importSeconds
 * is written only when the graph was imported.
 *
 * @internal
 */
final readonly class BenchResult implements \JsonSerializable
{
    /**
     * @param class-string $storeClass
     *   the class of the connection adapter, or of the store without a
     *   connection
     * @param string|null $connection
     *   the connection name, or null for the store given to the command
     * @param string $source
     *   the source name, for example `generated`
     * @param int $nodes
     *   the node count of the source
     * @param int $edges
     *   the maximum edge count of the source
     * @param float $degree
     *   the edges per node
     * @param int<0, max> $pairs
     *   the source/target pairs timed per operation
     * @param float|null $importSeconds
     *   seconds to import the graph, or null with --skip-load
     * @param array<string, OperationResult> $results
     *   the operation results, by operation name
     */
    public function __construct(
        public string $storeClass,
        public ?string $connection,
        public string $source,
        public int $nodes,
        public int $edges,
        public float $degree,
        public int $pairs,
        public ?float $importSeconds,
        public array $results,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $json = [
            'store' => $this->storeClass,
            'connection' => $this->connection,
            'source' => $this->source,
            'nodes' => $this->nodes,
            'edges' => $this->edges,
            'degree' => $this->degree,
            'pairs' => $this->pairs,
        ];
        if (null !== $this->importSeconds) {
            $json['importSeconds'] = $this->importSeconds;
        }

        return $json + ['results' => $this->results];
    }
}
