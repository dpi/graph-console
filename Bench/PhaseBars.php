<?php

/*
 * This file is part of dpi/graph-console.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Console\Bench;

use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows a progress bar per phase of a bench, stacked in terminal sections.
 *
 * Each bar goes in a new section of the terminal, below any earlier sections.
 * Output that cannot redraw a bar in place (a CI log, a pipe) gets a line per
 * phase instead, written when the phase starts.
 *
 * @internal
 */
final class PhaseBars
{
    /**
     * @var list<array{ProgressBar, OutputInterface}>
     */
    private array $bars = [];

    private ?string $phase = null;

    public function __construct(
        private readonly OutputInterface $output,
    ) {
    }

    /**
     * Shows the progress of a phase.
     *
     * A new phase, or 0 steps, starts a new bar.
     *
     * @param int<0, max> $step
     *   the steps done
     * @param int $max
     *   the steps in the phase
     */
    public function report(string $phase, int $step, int $max): void
    {
        if (!$this->output->isDecorated()) {
            if (0 === $step || $phase !== $this->phase) {
                $this->output->writeln("   {$phase}");
                $this->phase = $phase;
            }

            return;
        }
        if ([] === $this->bars || 0 === $step || $phase !== $this->phase) {
            $this->endLast();
            $out = $this->output instanceof ConsoleOutputInterface ? $this->output->section() : $this->output;
            $bar = new ProgressBar($out, $max);
            $bar->setFormat(' %message:-20s% %current%/%max% [%bar%] %percent:3s%% %elapsed:6s% (est. %estimated:-6s%)');
            $bar->setMessage($phase);
            $bar->setRedrawFrequency(max(1, intdiv($max, 200)));
            $bar->start();
            $this->bars[] = [$bar, $out];
            $this->phase = $phase;
        }
        array_last($this->bars)[0]->setProgress($step);
    }

    /**
     * Ends the bars.
     *
     * @param bool $remove
     *   whether to clear the bars from the terminal, where the bars are in
     *   sections
     */
    public function end(bool $remove = false): void
    {
        $this->endLast();
        if ($remove) {
            foreach ($this->bars as [, $out]) {
                if ($out instanceof ConsoleSectionOutput) {
                    $out->clear();
                }
            }
        }
        $this->bars = [];
        $this->phase = null;
    }

    /**
     * Draws the last bar at the step reached.
     *
     * A redraw can be skipped when updates come quickly, so the last bar may
     * show an earlier step until drawn again.
     */
    private function endLast(): void
    {
        if ([] === $this->bars) {
            return;
        }
        [$bar, $out] = array_last($this->bars);
        $bar->display();
        // a decorated output without sections, such as the CommandTester
        // output, needs a new line to end the bar line
        if (!$out instanceof ConsoleSectionOutput) {
            $out->writeln('');
        }
    }
}
