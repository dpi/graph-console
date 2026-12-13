<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Tests\Fixtures;

use Dpi\Graph\Source;

/**
 * The demo data, read in 4 steps of cities.
 */
#[Source\AsGraphSource(name: 'stepped')]
final class StepDemoData implements Source\StepSourceInterface
{
    /**
     * @var (\Closure(int<0, max>): void)|null
     */
    private ?\Closure $step = null;

    private readonly Source\DemoData $demo;

    public function __construct()
    {
        $this->demo = new Source\DemoData();
    }

    public function stepUnit(): string
    {
        return 'cities';
    }

    public function stepCount(): int
    {
        return 4;
    }

    #[\NoDiscard]
    public function withStep(?\Closure $step): static
    {
        return clone($this, ['step' => $step]);
    }

    /**
     * Estimates far too few nodes, which the bar does not use.
     */
    public function nodeCount(): int
    {
        return 1;
    }

    public function edgeCount(): int
    {
        return $this->demo->edgeCount();
    }

    public function nodes(): iterable
    {
        foreach ([1, 1, 1, 1] as $steps) {
            $this->step?->__invoke($steps);
        }

        return $this->demo->nodes();
    }

    public function edges(): iterable
    {
        return $this->demo->edges();
    }

    public function paths(): iterable
    {
        return $this->demo->paths();
    }

    public function pairs(int $count, int $hops): array
    {
        return $this->demo->pairs($count, $hops);
    }
}
