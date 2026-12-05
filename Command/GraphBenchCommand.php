<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Command;

use Dpi\Graph\Adapter;
use Dpi\Graph\AdapterGraphStore;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Console;
use Dpi\Graph\DependencyInjection;
use Dpi\Graph\Filter;
use Dpi\Graph\GraphStoreInterface;
use Dpi\Graph\Id;
use Dpi\Graph\Props;
use Dpi\Graph\Source;

use function Safe\apcu_sma_info;
use function Safe\file_put_contents;
use function Safe\ini_get;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * Times every GraphStoreInterface operation on graph connections.
 *
 * The command loads a graph source into each connection, times each operation
 * over source/target pairs, and shows a table per connection. With more than
 * one ranked connection, the command also shows a BenchRanking.
 *
 * @internal
 */
#[AsCommand(name: 'graph:bench', description: 'Load a graph source (a synthetic graph by default) into every graph connection, or just the one named, and time every GraphStoreInterface operation')]
final class GraphBenchCommand extends Command
{
    /**
     * The colours of the table numbers, from the lowest value (cold) to the
     * highest value (hot).
     */
    private const HEAT_COLOURS = [
        '#3b82f6',
        '#06b6d4',
        '#22c55e',
        '#eab308',
        '#f97316',
        '#ef4444',
    ];

    /**
     * The bench table headers, each with what the column measures.
     */
    private const TABLE_COLUMNS = [
        'operation' => 'The GraphStoreInterface call being timed (rows are explained below)',
        '1st call ms' => 'Wall time of the first call, on the first pair: cold caches, connection set-up, and for a graph cache the miss that fills the cache',
        '1st peak MB' => 'PHP peak memory above the baseline during that first call',
        'p50 ms' => 'Median wall time over the --pairs warm calls (successful calls only)',
        'p95 ms' => '95th percentile wall time over the warm calls',
        'max ms' => 'Slowest warm call',
        'load ms (SQL)' => 'Average time spent getting the graph into PHP per warm call, as reported by lastLoad(); - when the driver does not report it or the operation does not read the graph',
        'warm peak MB' => 'PHP peak memory above the baseline during the warm calls',
        'kept MB' => 'PHP memory still in use after all calls compared to before the first, e.g. an in-process cache',
        'APCu MB' => 'Change in APCu shared memory in use (a cache there is invisible to PHP memory); - when APCu is not enabled for the CLI',
        'failed' => 'Warm calls that threw, out of --pairs, with the first error message',
    ];

    /**
     * The ranking table headers, each with what the column measures.
     */
    private const RANKING_COLUMNS = [
        '#' => 'Place, by the overall score. File connections are not ranked: they read the whole graph into PHP once, so they would be the yardstick for every server',
        'connection' => 'The connection',
        'overall' => 'Geometric mean, over every operation all the ranked connections ran, of the connection p50 divided by the fastest p50 for the operation: 1.00x is the fastest at everything, 2.00x typically twice as slow',
        'reads' => 'The same, over the reads only (path queries and loadPath)',
        'writes' => 'The same, over the writes only',
        'p95' => 'The same with p95 instead of p50: how slow the slow calls are',
        'wins' => 'Operations on which the connection had the fastest p50, out of the operations compared',
        'import s' => 'Seconds to import the graph; - with --skip-load',
        'failed' => 'Warm calls that threw, over every operation: a connection that failed calls may look faster than it is',
    ];

    /**
     * @param GraphStoreInterface $graph
     *   the store to bench when there is no adapter locator
     * @param DependencyInjection\GraphAdapterLocator|null $graphAdapters
     *   the adapter of each connection, by connection name
     *   (GraphServiceRegistrar::ADAPTERS)
     * @param DependencyInjection\GraphSourceLocator|null $graphSources
     *   the sources for --source, by source name
     *   (GraphServiceRegistrar::SOURCES)
     */
    public function __construct(
        private readonly GraphStoreInterface $graph,
        private readonly ?DependencyInjection\GraphAdapterLocator $graphAdapters = null,
        private readonly ?DependencyInjection\GraphSourceLocator $graphSources = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        // the generated source is always available, even without the source
        // locator
        $sources = array_values(array_unique([Source\AsGraphSource::nameOf(Source\Bench\GraphGenerator::class), ...(null === $this->graphSources ? [] : $this->graphSources->names())]));
        $this
            ->addArgument('connection', InputArgument::OPTIONAL, 'Bench only this connection (a name under graph.connections); default: all of them but the file ones (see --include-file), one after another')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'The graph to load and query, by name: ' . implode(', ', $sources) . '; --nodes, --degree and --window are for ' . Source\AsGraphSource::nameOf(Source\Bench\GraphGenerator::class), Source\AsGraphSource::nameOf(Source\Bench\GraphGenerator::class))
            ->addOption('nodes', null, InputOption::VALUE_REQUIRED, 'Number of nodes', '10000')
            ->addOption('degree', null, InputOption::VALUE_REQUIRED, 'Outgoing edges per node', '4')
            ->addOption('window', null, InputOption::VALUE_REQUIRED, 'Edges go to nodes within this many positions (small = locality, >= nodes = a random graph)', '50')
            ->addOption('seed', null, InputOption::VALUE_REQUIRED, 'Generator seed', '1')
            ->addOption('pairs', null, InputOption::VALUE_REQUIRED, 'Source/target pairs timed per operation', '20')
            ->addOption('hops', null, InputOption::VALUE_REQUIRED, 'Length of the random walk that finds each target', '6')
            ->addOption('max-hops', null, InputOption::VALUE_REQUIRED, 'maxHops passed to cheapestPaths', '8')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Comma-separated substrings; run only operations whose name contains one')
            ->addOption('include-file', null, InputOption::VALUE_NONE, 'Bench the file connections too when benching them all (file connections load the whole graph into PHP: not ranked against the servers)')
            ->addOption('skip-load', null, InputOption::VALUE_NONE, 'Reuse the graph already in the store (the same --source and its options); for a file:// connection, its own graph and pairs from it')
            ->addOption('json', null, InputOption::VALUE_REQUIRED, 'Also write the results to this JSON file: an object for one bench, a list of them for several connections')
            ->setHelp(self::legend(self::TABLE_COLUMNS, 'Columns') . "\n\n" . self::legend(self::operationHelp('--max-hops', '--hops × 40'), 'Rows'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $connection = $input->getArgument('connection');
        $connection = is_string($connection) && '' !== $connection ? $connection : null;

        if (null === $this->graphAdapters) {
            // no connections to choose from (the tests): benches the store
            // given
            if (null !== $connection) {
                throw new \InvalidArgumentException('A connection needs the graph adapter locator, which this command was not given');
            }
            $phases = new Console\Bench\PhaseBars($output);
            $benches = [$this->bench($input, null, $this->graph, $phases->report(...))];
            $phases->end();
        } else {
            $names = $this->graphAdapters->names();
            if (null !== $connection) {
                if (!$this->graphAdapters->has($connection)) {
                    throw new \InvalidArgumentException(sprintf('The connection must be one of [%s], got "%s"', implode(', ', $names), $connection));
                }
                $names = [$connection];
            } elseif (true !== $input->getOption('include-file')) {
                // file connections load the whole graph into PHP, a different
                // kind of store from the servers: benched only when asked
                $files = array_values(array_filter($names, $this->isFile(...)));
                if ([] !== $files) {
                    $io->writeln(sprintf('<comment>Skipping the file connection%s %s: name one, or pass --include-file.</comment>', 1 === count($files) ? '' : 's', implode(', ', $files)));
                    $names = array_values(array_diff($names, $files));
                }
            }
            if ([] === $names) {
                throw new \InvalidArgumentException('There are no graph connections to bench: see graph.connections and set at least one of their variables');
            }
            $source = $input->getOption('source');
            if (Source\AsGraphSource::nameOf(Source\Bench\GraphGenerator::class) !== $source && null !== $this->graphSources) {
                // an unknown source fails here, not once per connection
                DependencyInjection\SourceFinder::check($this->graphSources, $source);
            }

            // in a terminal, the connections bar goes in a separate section,
            // with a bar per phase of the current connection below, removed
            // when the phase is done; output that cannot redraw a bar in place
            // gets a line per connection and phase instead (PhaseBars)
            $connections = null;
            if ($output->isDecorated()) {
                $connections = new ProgressBar($output instanceof ConsoleOutputInterface ? $output->section() : $output, count($names));
                $connections->setFormat(' Connections %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%  %message%');
                $connections->setMessage($names[0]);
                $connections->start();
            }
            $phases = new Console\Bench\PhaseBars($output);

            $benches = [];
            foreach ($names as $i => $name) {
                if (null === $connections) {
                    $output->writeln(" {$name}");
                } elseif (!$output instanceof ConsoleOutputInterface) {
                    // ends the connections bar line: there is no section for
                    // the connections bar
                    $output->writeln('');
                }
                try {
                    $store = self::phase($phases->report(...), 'Connecting', fn (): GraphStoreInterface => $this->store($name));
                    $benches[] = $this->bench($input, $name, $store, $phases->report(...));
                } catch (\Throwable $e) {
                    // a connection that is down does not stop the remaining
                    // connections
                    $benches[] = new Console\Bench\FailedBench(
                        connection: $name,
                        error: self::causes($e),
                    );
                }
                $phases->end(remove: true);
                $connections?->setMessage($names[$i + 1] ?? 'done');
                $connections?->advance();
            }
            $output->writeln('');
        }

        $failed = false;
        $rows = [];
        // every duration on one scale, every size on another, so a colour means
        // the same in each column
        $scales = [
            'ms' => self::heatScale($benches, static fn (Console\Bench\OperationResult $r): array => $r->durations(), 0.01),
            'MB' => self::heatScale($benches, static fn (Console\Bench\OperationResult $r): array => $r->sizes(), 0.1),
        ];
        foreach ($benches as $bench) {
            if (count($benches) > 1 || null !== $bench->connection) {
                $io->section((string) $bench->connection);
            }
            if ($bench instanceof Console\Bench\FailedBench) {
                $failed = true;
                $io->error($bench->error);
                continue;
            }
            self::render($io, $bench, $scales);
            $rows += $bench->results;
        }

        // file connections read the whole graph into PHP once, so every server
        // would be measured against the file connections: file connections are
        // not ranked
        $ranking = new Console\Bench\BenchRanking();
        foreach ($benches as $bench) {
            if ($bench instanceof Console\Bench\FailedBench || Adapter\File\FileAdapter::class === $bench->storeClass) {
                $ranking->skip();
            } else {
                $ranking->add($bench);
            }
        }
        if ($ranking->count() > 1) {
            self::renderRanking($io, $ranking);
        }

        if ($output->isVerbose()) {
            if ($ranking->count() > 1) {
                $io->writeln(self::legend(self::RANKING_COLUMNS, 'Ranking'));
                $io->newLine();
            }
            $io->writeln(self::legend(self::TABLE_COLUMNS, 'Columns'));
            $io->newLine();
            $io->writeln(self::legend(array_intersect_key(self::operationHelp((string) self::intOption($input, 'max-hops'), (string) (self::intOption($input, 'hops') * 40)), $rows), 'Rows'));
            $io->newLine();
        } else {
            $io->writeln('<comment>Run with -v, or see --help, for what each column and row means.</comment>');
        }
        if ($output->isDecorated()) {
            $io->writeln('<comment>Colours run from blue (fastest, smallest) to red (slowest, largest) on a log scale, durations and sizes each across every table.</comment>');
        }

        $path = $input->getOption('json');
        if (is_string($path) && '' !== $path) {
            file_put_contents($path, json_encode(1 === count($benches) ? $benches[0] : $benches, \JSON_PRETTY_PRINT | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR));
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Loads the source into the store and times every operation on the store.
     *
     * With --skip-load, the bench uses the graph already in the store.
     *
     * @param \Closure(string, int<0, max>, int): void $report
     *   reports progress: the phase, the steps done, and the steps in the
     *   phase; 0 steps starts a phase
     */
    private function bench(InputInterface $input, ?string $connection, GraphStoreInterface $graph, \Closure $report): Console\Bench\BenchResult
    {
        $stopwatch = new Stopwatch(true);
        $gen = self::phase($report, 'Building source', fn (): Source\GraphSourceInterface => $this->source($input, $graph));
        $pairs = self::phase($report, 'Choosing pairs', static fn (): array => $gen->pairs(max(1, self::intOption($input, 'pairs')), max(1, self::intOption($input, 'hops'))));
        $maxHops = self::intOption($input, 'max-hops');
        $hops = self::intOption($input, 'hops');

        // ---- load
        self::phase($report, 'Ensuring schema', $graph->ensureSchema(...));
        $importSeconds = null;
        if (true !== $input->getOption('skip-load')) {
            self::phase($report, 'Resetting', $graph->reset(...));
            $stopwatch->start('import');
            // a phase each, nodes then edges: an edge costs more than a node, so
            // the estimate of a single bar would be wrong
            $max = ['nodes' => $gen->nodeCount(), 'edges' => $gen->edgeCount()];
            $done = ['nodes' => 0, 'edges' => 0];
            $report('Importing nodes', 0, $max['nodes']);
            Source\GraphSourceLoader::load($gen, $graph, static function (string $kind) use ($report, $max, &$done): void {
                if ('edges' === $kind && 0 === $done['edges']) {
                    $report('Importing edges', 0, $max['edges']);
                }
                $report('Importing ' . $kind, ++$done[$kind], $max[$kind]);
            });
            $importSeconds = round($stopwatch->stop('import')->getDuration() / 1000, 2);
        }

        // ---- a saved path to load: the fewest-hops route of the first pair
        self::phase($report, 'Saving bench path', static function () use ($graph, $pairs): void {
            $walk = $graph->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
                from: $pairs[0]->from,
                to: $pairs[0]->to,
                maxHops: 20,
            ));
            if (null !== $walk) {
                $graph->savePath(Id\PathId::of('bench-path'), $walk->ids(), Props\Props::of(['name' => 'bench']));
            }
        });

        $passable = new Filter\PathFilter(
            edges: [Filter\Condition::eq('open', true), Filter\Condition::ne('toll', true)],
            nodes: [Filter\Condition::ne('closed', true)],
        );
        // minutes: generous, so the cap prunes but rarely empties the result
        $cap = $hops * 40;

        // each delete call first creates (untimed) the node, edge or path to
        // delete, so that the remaining operations and a later --skip-load run
        // keep the graph they use; anything left is deleted at the end
        $scratch = ['nodes' => [], 'paths' => []];
        $scratchNode = static function (Id\NodeId $a, ?Id\NodeId $b = null) use ($graph, &$scratch): Id\NodeId {
            $id = Id\NodeId::of('bench-scratch-' . count($scratch['nodes']));
            $scratch['nodes'][] = $id;
            $graph->upsertNode($id, Props\NodeProps::of(['scratch' => true]));
            $graph->connect($a, $id, Props\EdgeProps::of(['minutes' => 1]));
            if (null !== $b) {
                $graph->connect($id, $b, Props\EdgeProps::of(['minutes' => 1]));
            }

            return $id;
        };

        // operation name => [the timed call, whether the call reads the graph,
        // and an untimed call(from, to) that returns the arguments, or null to
        // pass (from, to)]; operationHelp() describes each operation
        /** @var array<string, array{0: \Closure(Id\NodeId|Id\PathId...): mixed, 1: bool, 2?: \Closure(Id\NodeId, Id\NodeId): list<Id\NodeId|Id\PathId>}> $operations */
        $operations = [
            'fewestHops' => [static fn (Id\NodeId $a, Id\NodeId $b) => $graph->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
                from: $a,
                to: $b,
                maxHops: 20,
            )), true],
            'fewestHops +filter' => [static fn (Id\NodeId $a, Id\NodeId $b) => $graph->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
                from: $a,
                to: $b,
                maxHops: 20,
                filter: $passable,
            )), true],
            'cheapest k=3' => [static fn (Id\NodeId $a, Id\NodeId $b) => $graph->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
                from: $a,
                to: $b,
                weightProp: 'distanceKm',
                maxHops: $maxHops,
            )), true],
            'cheapest k=3 +cap' => [static fn (Id\NodeId $a, Id\NodeId $b) => $graph->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
                from: $a,
                to: $b,
                weightProp: 'distanceKm',
                costCap: new Algorithm\CheapestPaths\CostCap(prop: 'minutes', max: $cap),
                maxHops: $maxHops,
            )), true],
            'cheapest k=3 +filter' => [static fn (Id\NodeId $a, Id\NodeId $b) => $graph->algorithm(Algorithm\CheapestPaths\CheapestPaths::class)->find(new Algorithm\CheapestPaths\CheapestPathsQuery(
                from: $a,
                to: $b,
                weightProp: 'distanceKm',
                maxHops: $maxHops,
                filter: $passable,
            )), true],
            'reachable(3)' => [static fn (Id\NodeId $a) => $graph->algorithm(Algorithm\Reachable\Reachable::class)->find(new Algorithm\Reachable\ReachableQuery(
                from: $a,
                maxHops: 3,
            )), true],
            'reachable(3) +filter' => [static fn (Id\NodeId $a) => $graph->algorithm(Algorithm\Reachable\Reachable::class)->find(new Algorithm\Reachable\ReachableQuery(
                from: $a,
                maxHops: 3,
                filter: $passable,
            )), true],
            'loadPath' => [static fn () => $graph->loadPath(Id\PathId::of('bench-path')), false],
            'upsertNode' => [static fn (Id\NodeId $a) => $graph->upsertNode($a, Props\NodeProps::of(['visits' => random_int(1, 1000)])), false],
            'connect' => [static fn (Id\NodeId $a, Id\NodeId $b) => $graph->connect($a, $b, Props\EdgeProps::of(['minutes' => random_int(1, 200)])), false],
            'deleteNode' => [static fn (Id\NodeId $id) => $graph->deleteNode($id), false, static fn (Id\NodeId $a, Id\NodeId $b): array => [$scratchNode($a, $b)]],
            'disconnect' => [static fn (Id\NodeId $a, Id\NodeId $id) => $graph->disconnect($a, $id), false, static fn (Id\NodeId $a): array => [$a, $scratchNode($a)]],
            'deletePath' => [static fn (Id\PathId $id) => $graph->deletePath($id), false, static function (Id\NodeId $a, Id\NodeId $b) use ($graph, &$scratch): array {
                $id = Id\PathId::of('bench-scratch-' . count($scratch['paths']));
                $scratch['paths'][] = $id;
                $graph->savePath($id, [$a, $b], Props\Props::of(['name' => 'scratch']));

                return [$id];
            }],
        ];

        $only = $input->getOption('only');
        $only = explode(',', is_string($only) ? $only : '')
            |> (static fn (array $names): array => array_map(trim(...), $names))
            |> (static fn (array $names): array => array_filter($names, static fn (string $s): bool => '' !== $s));
        $rows = [];
        foreach ($operations as $name => $operation) {
            [$run, $readsGraph, $prepare] = $operation + [2 => null];
            if ([] !== $only && [] === array_filter($only, static fn (string $s): bool => str_contains($name, $s))) {
                continue;
            }

            $times = [];
            $loads = [];
            $failures = [];
            $cold = ['ms' => null, 'peakMb' => 0.0];
            $warmPeak = 0.0;
            $retained = 0.0;
            $shm = self::shmUsedMb();
            $calls = 1 + count($pairs);
            $report($name, 0, $calls);

            try {
                // first call: cold caches, connection set-up, and for a graph
                // cache the miss that fills the cache
                gc_collect_cycles();
                memory_reset_peak_usage();
                $before = memory_get_usage();
                $args = null === $prepare ? [$pairs[0]->from, $pairs[0]->to] : $prepare($pairs[0]->from, $pairs[0]->to);
                $stopwatch->start($name . '.cold');
                $run(...$args);
                $cold = ['ms' => $stopwatch->stop($name . '.cold')->getDuration(), 'peakMb' => (memory_get_peak_usage() - $before) / 1048576];

                // timed calls: a warm cache, if the backend has one
                gc_collect_cycles();
                memory_reset_peak_usage();
                $warmBase = memory_get_usage();
                foreach ($pairs as $i => $pair) {
                    $report($name, 1 + $i, $calls);
                    try {
                        $args = null === $prepare ? [$pair->from, $pair->to] : $prepare($pair->from, $pair->to);
                        $stopwatch->start("{$name}.{$i}");
                        $run(...$args);
                        $times[] = $stopwatch->stop("{$name}.{$i}")->getDuration();
                    } catch (\Throwable $e) {
                        // a timeout or error is a result too: count the failure
                        // and keep going
                        $failures[] = $e->getMessage();
                        continue;
                    }
                    $load = $readsGraph ? $graph->lastLoad() : null;
                    if (null !== $load) {
                        $loads[] = $load->ms;
                    }
                }
                $report($name, $calls, $calls);
                $warmPeak = (memory_get_peak_usage() - $warmBase) / 1048576;
                // what the run left behind, e.g. an in-process cache
                $retained = (memory_get_usage() - $before) / 1048576;
            } catch (\Throwable $e) {
                $failures[] = $e->getMessage();
            }
            $shm = null === self::shmUsedMb() ? null : self::shmUsedMb() - ($shm ?? 0.0);

            if ([] === $times) {
                $rows[$name] = new Console\Bench\OperationResult(
                    failedCalls: count($failures),
                    error: $failures[0] ?? '',
                );
                continue;
            }

            sort($times);
            $rows[$name] = new Console\Bench\OperationResult(
                coldMs: $cold['ms'],
                coldPeakMb: $cold['peakMb'],
                p50Ms: self::percentile($times, 50),
                p95Ms: self::percentile($times, 95),
                maxMs: array_last($times),
                loadMs: [] === $loads ? null : array_sum($loads) / count($loads),
                peakMb: $warmPeak,
                retainedMb: $retained,
                shmMb: $shm,
                failedCalls: count($failures),
                error: $failures[0] ?? '',
            );
        }

        // what the deletes left, when one failed or was skipped by --only
        self::phase($report, 'Cleaning up', static function () use ($graph, $scratch): void {
            foreach ($scratch['paths'] as $id) {
                $graph->deletePath($id);
            }
            foreach ($scratch['nodes'] as $id) {
                $graph->deleteNode($id);
            }
        });

        return new Console\Bench\BenchResult(
            storeClass: $graph instanceof AdapterGraphStore ? $graph->adapter::class : $graph::class,
            connection: $connection,
            source: Source\AsGraphSource::nameOf($gen),
            nodes: $gen->nodeCount(),
            edges: $gen->edgeCount(),
            degree: round($gen->edgeCount() / max(1, $gen->nodeCount()), 2),
            pairs: count($pairs),
            importSeconds: $importSeconds,
            results: $rows,
        );
    }

    /**
     * Runs one step of a bench as a separate phase.
     *
     * A slow step (a reset, for example) then shows what the bench is waiting
     * on.
     *
     * @template T
     *
     * @param \Closure(string, int<0, max>, int): void $report
     *   reports progress, as for bench()
     * @param callable(): T $step
     *
     * @return T
     */
    private static function phase(\Closure $report, string $phase, callable $step): mixed
    {
        $report($phase, 0, 1);
        $result = $step();
        $report($phase, 1, 1);

        return $result;
    }

    /**
     * Finds the log10 range of a kind of value across every bench, for heat().
     *
     * A value below the floor (or negative, for kept MB) counts as the floor,
     * the coldest colour.
     *
     * @param list<Console\Bench\BenchResult|Console\Bench\FailedBench> $benches
     * @param \Closure(Console\Bench\OperationResult): list<float|null> $values
     *   returns the values of one kind from an operation result
     *
     * @return array{float, float, float}
     *   the floor, the lowest log10 value and the highest log10 value
     */
    private static function heatScale(array $benches, \Closure $values, float $floor): array
    {
        $logs = [];
        foreach ($benches as $bench) {
            if ($bench instanceof Console\Bench\FailedBench) {
                continue;
            }
            foreach ($bench->results as $result) {
                foreach ($values($result) as $value) {
                    if (null !== $value) {
                        $logs[] = log10(max($floor, $value));
                    }
                }
            }
        }

        return [$floor, [] === $logs ? 0.0 : min($logs), [] === $logs ? 0.0 : max($logs)];
    }

    /**
     * Colours the text by where the value falls on the scale.
     *
     * The colour is blue for the lowest value and red for the highest value.
     *
     * @param array{float, float, float} $scale
     *   the scale from heatScale()
     */
    private static function heat(array $scale, float $value, string $text): string
    {
        [$floor, $low, $high] = $scale;
        $at = $high > $low ? (log10(max($floor, $value)) - $low) / ($high - $low) : 0.0;

        return sprintf('<fg=%s>%s</>', self::HEAT_COLOURS[(int) round(max(0.0, min(1.0, $at)) * (count(self::HEAT_COLOURS) - 1))], $text);
    }

    /**
     * Prints the bench table of one store.
     *
     * @param array{ms: array{float, float, float}, MB: array{float, float, float}} $scales
     *   the duration and size scales from heatScale()
     */
    private static function render(SymfonyStyle $io, Console\Bench\BenchResult $bench, array $scales): void
    {
        $io->writeln(sprintf('Store: <info>%s</info>', $bench->storeClass));
        if (null !== $bench->importSeconds) {
            $io->writeln(sprintf('Imported %s: %d nodes, up to %d edges in %.2fs', $bench->source, $bench->nodes, $bench->edges, $bench->importSeconds));
        }

        $io->table(
            array_keys(self::TABLE_COLUMNS),
            array_map(
                static fn (string $name, Console\Bench\OperationResult $r): array => [
                    $name,
                    null === $r->coldMs ? '-' : self::heat($scales['ms'], $r->coldMs, self::fmt($r->coldMs)),
                    self::heat($scales['MB'], $r->coldPeakMb, number_format($r->coldPeakMb, 1)),
                    null === $r->p50Ms ? '-' : self::heat($scales['ms'], $r->p50Ms, self::fmt($r->p50Ms)),
                    null === $r->p95Ms ? '-' : self::heat($scales['ms'], $r->p95Ms, self::fmt($r->p95Ms)),
                    null === $r->maxMs ? '-' : self::heat($scales['ms'], $r->maxMs, self::fmt($r->maxMs)),
                    null === $r->loadMs ? '-' : self::heat($scales['ms'], $r->loadMs, self::fmt($r->loadMs)),
                    self::heat($scales['MB'], $r->peakMb, number_format($r->peakMb, 1)),
                    self::heat($scales['MB'], $r->retainedMb, number_format($r->retainedMb, 1)),
                    null === $r->shmMb ? '-' : self::heat($scales['MB'], $r->shmMb, number_format($r->shmMb, 1)),
                    0 === $r->failedCalls ? '' : sprintf('<fg=%s>%d/%d %s</>', array_last(self::HEAT_COLOURS), $r->failedCalls, $bench->pairs, OutputFormatter::escape(mb_strimwidth($r->error, 0, 40, '…'))),
                ],
                array_keys($bench->results),
                $bench->results,
            ),
        );
    }

    /**
     * Prints a ranking of the connections.
     *
     * The ranking is a table of the connections, best overall first, with the
     * best value in each column highlighted, followed by the leaders of each
     * column in words. RANKING_COLUMNS describes the columns, and BenchRanking
     * describes how the values are computed.
     */
    private static function renderRanking(SymfonyStyle $io, Console\Bench\BenchRanking $ranking): void
    {
        $operations = count($ranking->operations());
        if (0 === $operations) {
            $io->writeln('<comment>No ranking: no operation ran on every connection.</comment>');

            return;
        }

        $io->section(sprintf('Ranking: %d connections on %d operations', $ranking->count(), $operations));
        if ($ranking->unranked() > 0) {
            $io->writeln(sprintf('<comment>Not ranked: %d file or failed connection%s.</comment>', $ranking->unranked(), 1 === $ranking->unranked() ? '' : 's'));
        }

        $best = array_combine(Console\Bench\RankedConnection::RANKING_COLUMNS, array_map($ranking->best(...), Console\Bench\RankedConnection::RANKING_COLUMNS));
        $cell = static fn (Console\Bench\RankedConnection $c, string $column, string $text): string => null !== $c->value($column) && $c->value($column) === $best[$column] ? "<info>{$text}</info>" : $text;
        $ratio = static fn (?float $x): string => null === $x ? '-' : sprintf('%.2fx', $x);
        $io->table(array_keys(self::RANKING_COLUMNS), array_map(static fn (int $place, Console\Bench\RankedConnection $c): array => [
            $place + 1,
            $c->connection,
            $cell($c, 'overall', $ratio($c->overall)),
            $cell($c, 'reads', $ratio($c->reads)),
            $cell($c, 'writes', $ratio($c->writes)),
            $cell($c, 'p95', $ratio($c->p95)),
            $cell($c, 'wins', sprintf('%d/%d', $c->wins, $operations)),
            null === $c->importSeconds ? '-' : $cell($c, 'import', number_format($c->importSeconds, 1)),
            0 === $c->failedCalls ? '' : sprintf('<fg=%s>%d</>', array_last(self::HEAT_COLOURS), $c->failedCalls),
        ], array_keys($ranking->connections()), $ranking->connections()));

        $leaders = [];
        foreach (['overall' => 'overall', 'reads' => 'reads', 'writes' => 'writes', 'p95' => 'tail latency (p95)', 'import' => 'import'] as $column => $label) {
            if ([] !== $ranking->leaders($column)) {
                $leaders[] = sprintf('%s <info>%s</info>', $label, implode(', ', $ranking->leaders($column)));
            }
        }
        $io->writeln('Fastest: ' . implode('; ', $leaders) . '.');
        $io->newLine();
    }

    /**
     * Describes each operation, for the bench table rows.
     *
     * Each timed call uses one source/target pair: the target is the end of a
     * random walk of --hops steps from the source.
     *
     * @return array<string, string>
     *   the operation descriptions, by operation name
     */
    private static function operationHelp(string $maxHops, string $cap): array
    {
        $filter = 'only edges with open = true and toll != true, through nodes with closed != true';

        return [
            'fewestHops' => 'Path with the fewest hops from source to target (up to 20 hops), ignoring edge data',
            'fewestHops +filter' => 'The same, using ' . $filter,
            'cheapest k=3' => "The 3 cheapest paths by total distanceKm, up to {$maxHops} hops",
            'cheapest k=3 +cap' => "The same, keeping only paths whose total minutes stay within {$cap}",
            'cheapest k=3 +filter' => 'The 3 cheapest paths, using ' . $filter,
            'reachable(3)' => 'Every node within 3 hops of the source, with the hop count of each node',
            'reachable(3) +filter' => 'The same, using ' . $filter,
            'loadPath' => 'Load the saved path "bench-path" (the fewest-hops route of the first pair)',
            'upsertNode' => 'Write a random visits property on the source node',
            'connect' => 'Create or update the edge source -> target with a random minutes property',
            'deleteNode' => 'Delete a node with one edge in (from the source) and one out (to the target), created just before, untimed',
            'disconnect' => 'Delete an edge from the source to a node, both created just before, untimed',
            'deletePath' => 'Delete a two-node saved path (source, target), created just before, untimed',
        ];
    }

    /**
     * Writes a titled list of terms, each with a meaning.
     *
     * @param array<string, string> $terms
     *   the meanings, by term
     */
    private static function legend(array $terms, string $title): string
    {
        $width = max([0, ...array_map(mb_strlen(...), array_keys($terms))]);
        $lines = ["<comment>{$title}:</comment>"];
        foreach ($terms as $term => $meaning) {
            $lines[] = sprintf('  <info>%s</info>%s  %s', $term, str_repeat(' ', $width - mb_strlen($term)), $meaning);
        }

        return implode("\n", $lines);
    }

    /**
     * The shared memory in use by APCu, in megabytes.
     *
     * A cache in APCu is invisible to memory_get_usage().
     *
     * @return float|null
     *   null when APCu is not enabled for the CLI
     */
    private static function shmUsedMb(): ?float
    {
        if (!function_exists('apcu_sma_info') || in_array(ini_get('apc.enable_cli'), [false, '', '0'], true)) {
            return null;
        }
        $info = apcu_sma_info(true);

        return ($info['num_seg'] * $info['seg_size'] - $info['avail_mem']) / 1048576;
    }

    /**
     * The source to load and query.
     *
     * The source is the --source source, with the generated source built from
     * the options. With --skip-load on a file connection, the source is the
     * graph already in the connection files.
     */
    private function source(InputInterface $input, GraphStoreInterface $graph): Source\GraphSourceInterface
    {
        if (true === $input->getOption('skip-load') && $graph instanceof AdapterGraphStore && $graph->adapter instanceof Adapter\File\FileAdapter) {
            return new Source\File\FileSource($graph->adapter, self::intOption($input, 'seed'));
        }
        $name = $input->getOption('source');
        if (Source\AsGraphSource::nameOf(Source\Bench\GraphGenerator::class) === $name) {
            return new Source\Bench\GraphGenerator(self::intOption($input, 'nodes'), self::intOption($input, 'degree'), self::intOption($input, 'seed'), self::intOption($input, 'window'));
        }
        if (null === $this->graphSources) {
            throw new \InvalidArgumentException('--source needs the graph source locator, which this command was not given');
        }

        return DependencyInjection\SourceFinder::find($this->graphSources, $name);
    }

    /**
     * Whether the connection is a file connection.
     *
     * A connection that the locator fails to build is not a file connection,
     * so that the bench of the connection reports the failure.
     */
    private function isFile(string $id): bool
    {
        try {
            return $this->graphAdapters?->get($id) instanceof Adapter\File\FileAdapter;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Builds a store for the adapter of a connection.
     *
     * @throws \InvalidArgumentException
     *   when there is no adapter locator, or the locator has no connection with
     *   the name
     */
    private function store(string $id): GraphStoreInterface
    {
        if (null === $this->graphAdapters) {
            throw new \InvalidArgumentException('A connection needs the graph adapter locator, which this command was not given');
        }
        if (!$this->graphAdapters->has($id)) {
            throw new \InvalidArgumentException(sprintf('The connection must be one of [%s], got "%s"', implode(', ', $this->graphAdapters->names()), $id));
        }

        return new AdapterGraphStore($this->graphAdapters->get($id));
    }

    /**
     * The exception message, followed by the messages of the previous exceptions.
     *
     * A client message can be a generic guess (for example, the LadybugDB
     * "held by another process"), with the real reason in a previous exception.
     */
    private static function causes(\Throwable $e): string
    {
        $message = $e->getMessage();
        while (null !== $e = $e->getPrevious()) {
            if (!str_contains($message, $e->getMessage())) {
                $message .= ' ' . $e->getMessage();
            }
        }

        return $message;
    }

    private static function intOption(InputInterface $input, string $name): int
    {
        $value = $input->getOption($name);
        if (!is_string($value) || !is_numeric($value)) {
            throw new \InvalidArgumentException(sprintf('--%s must be a number', $name));
        }

        return (int) $value;
    }

    /**
     * @param list<float> $sorted
     *   the times, lowest first
     * @param int<0, 100> $p
     *   the percentile
     */
    private static function percentile(array $sorted, int $p): float
    {
        return $sorted[(int) max(0, ceil($p / 100 * count($sorted)) - 1)];
    }

    private static function fmt(float $ms): string
    {
        return number_format($ms, $ms < 10 ? 2 : ($ms < 100 ? 1 : 0), '.', '');
    }
}
