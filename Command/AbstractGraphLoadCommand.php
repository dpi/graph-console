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
use Dpi\Graph\Console;
use Dpi\Graph\DependencyInjection;
use Dpi\Graph\Source;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * Creates the schema and loads graph sources into graph connections.
 *
 * The command loads into every connection, or into the connection named by the
 * `connection` argument. A subclass:
 * - returns the source to load (source()), or several sources to load one
 *   after another (sources()); each later source is merged into the graph the
 *   earlier sources wrote
 * - adds options for the source
 * - adds notes to the report (notes())
 *
 * `--reset` empties each connection before the first source only.
 *
 * In a terminal, the command shows a progress bar for the connections when
 * there is more than one connection, and a progress bar for the nodes and
 * edges going into the current connection, cleared once the source is loaded.
 * The command then shows one LoadReport of every source, with a row per source
 * and connection, and the totals. load() returns the load results without the
 * report, for a command that reports several loads in one LoadReport.
 *
 * A command that routes the log messages written while loading (routesLogs())
 * keeps the log messages off the progress bars: with `--logs`, logTo() sends
 * the last LOG_LINES log messages to a section below the bars, and without
 * `--logs`, logTo() discards the log messages. restoreLogs() sends the log
 * messages back once the bars are done. Without bars, the command calls
 * neither logTo() nor restoreLogs().
 */
abstract class AbstractGraphLoadCommand extends Command
{
    /**
     * The number of latest log messages shown in the log section.
     */
    final protected const LOG_LINES = 10;

    /**
     * @param DependencyInjection\GraphAdapterLocator $graphAdapters
     *   the adapter of each connection, by connection name
     *   (GraphServiceRegistrar::ADAPTERS)
     */
    public function __construct(
        protected readonly DependencyInjection\GraphAdapterLocator $graphAdapters,
    ) {
        parent::__construct();
    }

    /**
     * The source to load, from the input.
     */
    abstract protected function source(InputInterface $input): Source\GraphSourceInterface;

    /**
     * The sources to load from the input, in order.
     *
     * By default, the one source that source() returns.
     *
     * @return non-empty-list<Source\GraphSourceInterface>
     */
    protected function sources(InputInterface $input): array
    {
        return [$this->source($input)];
    }

    /**
     * Runs the load into a namespace of a connection.
     *
     * A subclass can wrap the load, to load each namespace differently.
     *
     * @param string|null $namespace
     *   null for the default namespace of the connection
     * @param \Closure(): Source\Loaded $load
     */
    protected function loadInto(string $connection, ?string $namespace, \Closure $load): Source\Loaded
    {
        return $load();
    }

    /**
     * The notes that the source adds to the report once loaded.
     *
     * For example, a note can list what the source loaded.
     *
     * @param bool $verbose
     *   whether to return more detail
     *
     * @return array<string, string>
     *   the notes, by label
     */
    protected function notes(Source\GraphSourceInterface $source, bool $verbose): array
    {
        return [];
    }

    /**
     * Whether the command routes the log messages written while loading.
     *
     * A command that routes log messages implements logTo() and restoreLogs(),
     * and has the `--logs` option.
     */
    protected function routesLogs(): bool
    {
        return false;
    }

    /**
     * Sends the log messages written while loading to an output.
     *
     * @param OutputInterface|null $logs
     *   the output for the log messages, or null to discard the log messages
     */
    protected function logTo(?OutputInterface $logs): void
    {
    }

    /**
     * Sends the log messages back to the output used before logTo().
     */
    protected function restoreLogs(OutputInterface $output): void
    {
    }

    protected function configure(): void
    {
        $this
            ->addArgument('connection', InputArgument::OPTIONAL, 'Load into only this connection, by name: ' . implode(', ', $this->graphAdapters->names()) . '; default: all of them, one after another')
            ->addOption('reset', null, InputOption::VALUE_NONE, 'Delete everything first (a file connection: ignore the files already there)')
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Load into this namespace of each connection, a graph of its own beside the default one (lower-case letters, digits and underscores)');
        if ($this->routesLogs()) {
            $this->addOption('logs', null, InputOption::VALUE_NONE, sprintf('Show the log messages written while loading below the progress bars, the last %d of them; without it, they are kept off the console while the bars show', self::LOG_LINES));
        }
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return Console\Load\LoadReport::render(
            io: new SymfonyStyle($input, $output),
            results: $this->results($input, $output),
        ) ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Loads the sources and connections named by the input, without a report.
     *
     * The load is the same as a run of the command, and returns the load
     * results instead of reporting the load results, for a command that
     * reports several loads in one LoadReport.
     *
     * @return list<Console\Load\LoadResult>
     *
     * @throws \InvalidArgumentException
     *   when the input names an unknown connection or source, or there are no
     *   connections
     */
    final public function load(InputInterface $input, OutputInterface $output): array
    {
        $input->bind($this->getDefinition());
        $input->validate();

        return $this->results($input, $output);
    }

    /**
     * @return list<Console\Load\LoadResult>
     *   a load result per source and connection, in the order loaded
     */
    private function results(InputInterface $input, OutputInterface $output): array
    {
        $sources = $this->sources($input);
        $known = $this->graphAdapters->names();
        $name = $input->getArgument('connection');
        if (is_string($name) && '' !== $name) {
            if (!$this->graphAdapters->has($name)) {
                throw new \InvalidArgumentException(sprintf('The connection must be one of [%s], got "%s"', implode(', ', $known), $name));
            }
            $known = [$name];
        }
        if ([] === $known) {
            throw new \InvalidArgumentException('There are no graph connections to load into: see graph.connections and set at least one of their variables');
        }
        $reset = true === $input->getOption('reset');
        $namespace = $input->getOption('namespace');
        // each adapter checks the namespace
        $namespace = is_string($namespace) && '' !== $namespace ? $namespace : null;

        $results = [];
        foreach ($sources as $source) {
            $results = [...$results, ...$this->loadSource($input, $output, $source, $known, $namespace, $reset)];
            // each later source adds to the graph the first source wrote
            $reset = false;
        }

        return $results;
    }

    /**
     * Loads one source into each connection.
     *
     * In a terminal, the load shows progress bars, cleared once done when the
     * terminal has sections.
     *
     * @param list<string> $known
     *   the connection names
     *
     * @return list<Console\Load\LoadResult>
     *   a load result per connection
     */
    private function loadSource(InputInterface $input, OutputInterface $output, Source\GraphSourceInterface $source, array $known, ?string $namespace, bool $reset): array
    {
        $sourceName = Source\AsGraphSource::nameOf($source);
        // a step source counts its own progress through nodes(), as the node
        // count is only an estimate
        $stepped = $source instanceof Source\StepSourceInterface;
        $nodeCount = $stepped ? $source->stepCount() : $source->nodeCount();
        $nodeUnit = $stepped ? $source->stepUnit() : 'nodes';

        // a progress bar per terminal section: the connections (when there are
        // several), and the data going into the current connection
        $bars = $output->isDecorated();
        $sections = $output instanceof ConsoleOutputInterface;
        $barSections = [];
        $connections = null;
        $data = null;
        if ($bars && count($known) > 1) {
            $connections = new ProgressBar($barSections[] = $sections ? $output->section() : $output, count($known));
            $connections->setFormat(' Connections %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%  %message%');
            $connections->setMessage('');
            $connections->start();
        }
        if ($bars) {
            $data = new ProgressBar($barSections[] = $sections ? $output->section() : $output, $nodeCount + $source->edgeCount());
            $data->setFormat(' Data        %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%  %message%');
        }
        if (null !== $data && $source instanceof Source\StepSourceInterface) {
            $source = $source->withStep(static fn (int $steps) => $data->advance($steps));
        }
        // the log messages, kept off the progress bars: in a section below the
        // bars, or discarded
        $routed = $bars && $this->routesLogs();
        if ($routed) {
            $logs = null;
            if (true === $input->getOption('logs')) {
                $logs = $sections ? $output->section() : $output;
                if ($logs instanceof ConsoleSectionOutput) {
                    $logs->setMaxHeight(self::LOG_LINES);
                }
            }
            $this->logTo($logs);
        }

        $results = [];
        $stopwatch = new Stopwatch(true);
        foreach ($known as $connection) {
            $connections?->setMessage($connection);
            $connections?->display();
            if (null !== $data) {
                // restarts the data bar at 0 for each connection; a source may
                // only know the edge count once the nodes are loaded
                $data->setMaxSteps($nodeCount + $source->edgeCount());
                $data->setRedrawFrequency(max(1, intdiv($data->getMaxSteps(), 100)));
                $data->setMessage("{$sourceName}: loading {$nodeUnit}");
                $data->start();
            }

            $stopwatch->start('connection.' . $connection);
            $adapterClass = null;
            try {
                $adapter = $this->graphAdapters->get($connection);
                if (null !== $namespace) {
                    $adapter = $adapter->withNamespace($namespace);
                }
                $adapterClass = $adapter::class;
                if ($adapter instanceof Adapter\File\FileAdapter && $source instanceof Source\File\AbstractFileSource && $source->sameFormatAs($adapter)) {
                    throw new \InvalidArgumentException(sprintf('Cannot seed a file connection from the %s source: both are the same format; copy the files instead', $sourceName));
                }
                $graph = new AdapterGraphStore($adapter);
                $graph->ensureSchema();
                if ($reset) {
                    $graph->reset();
                }
                $edges = false;
                $loaded = $this->loadInto(
                    connection: $connection,
                    namespace: $namespace,
                    load: static fn (): Source\Loaded => Source\GraphSourceLoader::load($source, $graph, static function (string $kind) use ($data, $source, $sourceName, $stepped, &$edges): void {
                        if (null === $data || ('nodes' === $kind && $stepped)) {
                            return;
                        }
                        if ('edges' === $kind && !$edges) {
                            $edges = true;
                            $data->setMaxSteps(max($data->getMaxSteps(), $data->getProgress() + $source->edgeCount()));
                            $data->setMessage("{$sourceName}: writing edges");
                        }
                        $data->advance();
                    }),
                );
                $results[] = new Console\Load\LoadResult(
                    source: $sourceName,
                    connection: $connection,
                    namespace: $namespace,
                    adapterClass: $adapterClass,
                    nodes: $loaded->nodes,
                    edges: $loaded->edges,
                    paths: $loaded->paths,
                    seconds: $stopwatch->stop('connection.' . $connection)->getDuration() / 1000,
                    files: $loaded->files,
                    notes: $this->notes($source, $output->isVerbose()),
                );
                $data?->setMessage("{$sourceName}: done");
            } catch (\Throwable $e) {
                $results[] = new Console\Load\LoadResult(
                    source: $sourceName,
                    connection: $connection,
                    namespace: $namespace,
                    adapterClass: $adapterClass,
                    seconds: $stopwatch->stop('connection.' . $connection)->getDuration() / 1000,
                    error: $e->getMessage(),
                );
                $data?->setMessage("{$sourceName}: <error>failed</error>");
            }

            $data?->finish();
            // shows the done or failed message
            $data?->display();
            $connections?->advance();
        }
        if ($routed) {
            $this->restoreLogs($output);
        }
        $connections?->setMessage('done');
        $connections?->finish();
        if ($bars) {
            // the report shows what the progress bars showed
            foreach ($barSections as $section) {
                if ($section instanceof ConsoleSectionOutput) {
                    $section->clear();
                }
            }
            if (!$sections) {
                $output->writeln('');
            }
        }

        return $results;
    }
}
