<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Command;

use Dpi\Graph\DependencyInjection;
use Dpi\Graph\Source;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Loads a graph source, by name, into graph connections.
 *
 * @internal
 */
#[AsCommand(name: 'graph:load', description: 'Create the schema and load a graph source (the demo data by default) into every graph connection, or just the one named')]
final class GraphLoadCommand extends AbstractGraphLoadCommand
{
    /**
     * @param DependencyInjection\GraphAdapterLocator $graphAdapters
     *   the adapter of each connection, by connection name
     *   (GraphServiceRegistrar::ADAPTERS)
     * @param DependencyInjection\GraphSourceLocator $graphSources
     *   the sources to load, by source name (GraphServiceRegistrar::SOURCES)
     */
    public function __construct(
        DependencyInjection\GraphAdapterLocator $graphAdapters,
        private readonly DependencyInjection\GraphSourceLocator $graphSources,
    ) {
        parent::__construct($graphAdapters);
    }

    protected function configure(): void
    {
        parent::configure();
        $this->addOption('source', null, InputOption::VALUE_REQUIRED, 'The graph to load, by name: ' . implode(', ', $this->graphSources->names()), 'demo');
    }

    protected function source(InputInterface $input): Source\GraphSourceInterface
    {
        return DependencyInjection\SourceFinder::find($this->graphSources, $input->getOption('source'));
    }
}
