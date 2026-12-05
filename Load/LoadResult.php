<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Load;

/**
 * How the load of one source into one connection went.
 *
 * AbstractGraphLoadCommand::load() returns a load result per source and
 * connection, and LoadReport shows each load result as a row.
 *
 * @internal
 */
final readonly class LoadResult
{
    /**
     * @param string|null $source
     *   the source name, or null when nothing was loaded: a graph with no
     *   sources (skipped), or a load that failed before any source
     * @param string|null $namespace
     *   null for the default namespace of the connection
     * @param class-string|null $adapterClass
     *   the class of the connection adapter, or null when the locator failed to
     *   build the adapter
     * @param int<0, max> $nodes
     * @param int<0, max> $edges
     * @param int<0, max> $paths
     * @param list<string> $files
     *   the files written, for a file connection
     * @param array<string, string> $notes
     *   what the source adds to the report, by label
     *   (AbstractGraphLoadCommand::notes())
     * @param string|null $error
     *   why the load failed, or null when the load succeeded
     * @param string|null $graph
     *   the graph the load is part of, or null for a load on its own
     */
    public function __construct(
        public ?string $source,
        public string $connection,
        public ?string $namespace,
        public ?string $adapterClass = null,
        public int $nodes = 0,
        public int $edges = 0,
        public int $paths = 0,
        public float $seconds = 0.0,
        public array $files = [],
        public array $notes = [],
        public ?string $error = null,
        public ?string $graph = null,
    ) {
    }

    public function failed(): bool
    {
        return null !== $this->error;
    }

    public function skipped(): bool
    {
        return null === $this->source && null === $this->error;
    }

    /**
     * The same load result, as part of the named graph.
     */
    #[\NoDiscard]
    public function inGraph(string $graph): self
    {
        return clone($this, ['graph' => $graph]);
    }
}
