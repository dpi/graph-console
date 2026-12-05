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
use Dpi\Graph\DependencyInjection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes the graph of a connection, or of a namespace of the connection.
 *
 * The command deletes the nodes, edges and saved paths, and keeps the schema
 * (GraphAdapterInterface::reset()), as `graph:load --reset` does before a
 * load.
 *
 * The command:
 * - requires the connection name, so that only a named connection is emptied
 * - fails for a namespace with no graph, so that a mistyped namespace is
 *   reported
 * - asks before deleting, unless run with `--no-interaction`
 *
 * @internal
 */
#[AsCommand(name: 'graph:reset', description: 'Delete the graph of a connection, or of a namespace of the connection, keeping the schema')]
final class GraphResetCommand extends Command
{
    /**
     * @param DependencyInjection\GraphAdapterLocator $graphAdapters
     *   the adapter of each connection, by connection name
     *   (GraphServiceRegistrar::ADAPTERS)
     */
    public function __construct(
        private readonly DependencyInjection\GraphAdapterLocator $graphAdapters,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('connection', InputArgument::REQUIRED, 'The connection, by name: ' . implode(', ', $this->graphAdapters->names()))
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Delete the graph of this namespace of the connection, not the default namespace\'s');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $connection = $input->getArgument('connection');
        if (!is_string($connection) || !$this->graphAdapters->has($connection)) {
            $io->error(sprintf('There is no connection %s: %s', var_export($connection, true), implode(', ', $this->graphAdapters->names())));

            return Command::INVALID;
        }
        $namespace = $input->getOption('namespace');
        $namespace = is_string($namespace) && '' !== $namespace ? $namespace : null;

        $adapter = $this->graphAdapters->get($connection);
        $graph = sprintf('the graph of %s%s', $connection, null === $namespace ? '' : ", namespace {$namespace}");
        if (null !== $namespace) {
            if (!$adapter->acceptsNamespace($namespace)) {
                $io->error(sprintf('%s is not a namespace the %s connection accepts.', var_export($namespace, true), $connection));

                return Command::INVALID;
            }
            if (!in_array($namespace, $adapter->namespaces(), true)) {
                $io->error(sprintf('The %s connection has no graph in the namespace %s: %s', $connection, $namespace, [] === $adapter->namespaces() ? 'the connection has no namespaces' : implode(', ', $adapter->namespaces())));

                return Command::FAILURE;
            }
            $adapter = $adapter->withNamespace($namespace);
        }

        $counts = $adapter->counts();
        $found = sprintf('%d nodes and %d edges', $counts->nodes(), $counts->edges());
        if ($input->isInteractive() && !$io->confirm(sprintf('Delete %s (%s)?', $graph, $found), false)) {
            $io->warning('Nothing was deleted.');

            return Command::FAILURE;
        }

        $store = new AdapterGraphStore($adapter, $connection);
        $store->ensureSchema();
        $store->reset();
        if ($adapter instanceof Adapter\File\FileAdapter) {
            // the file adapter writes the files only when saved
            $adapter->save();
        }
        $io->success(sprintf('Deleted %s: %s.', $graph, $found));

        return Command::SUCCESS;
    }
}
