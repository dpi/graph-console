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
 * The timings and memory use of one operation in a graph:bench run.
 *
 * The JSON keys (cold, p50, load, ...) match the keys written by graph:bench
 * --json.
 *
 * @internal
 */
final readonly class OperationResult implements \JsonSerializable
{
    /**
     * @param float|null $coldMs
     *   the wall time of the first call, or null when every call failed
     * @param float $coldPeakMb
     *   the PHP peak memory above the baseline during the first call
     * @param float|null $p50Ms
     *   the median wall time of the successful warm calls
     * @param float|null $p95Ms
     *   the 95th percentile wall time of the successful warm calls
     * @param float|null $maxMs
     *   the slowest successful warm call
     * @param float|null $loadMs
     *   the average time spent getting the graph into PHP per warm call, or
     *   null when the store does not report the time
     * @param float $peakMb
     *   the PHP peak memory above the baseline during the warm calls
     * @param float $retainedMb
     *   the PHP memory still in use after all calls, compared to before the
     *   first call
     * @param float|null $shmMb
     *   the change in APCu shared memory in use, or null without APCu
     * @param int<0, max> $failedCalls
     *   the calls that threw
     * @param string $error
     *   the message of the first call that threw, or an empty string
     */
    public function __construct(
        public ?float $coldMs = null,
        public float $coldPeakMb = 0.0,
        public ?float $p50Ms = null,
        public ?float $p95Ms = null,
        public ?float $maxMs = null,
        public ?float $loadMs = null,
        public float $peakMb = 0.0,
        public float $retainedMb = 0.0,
        public ?float $shmMb = null,
        public int $failedCalls = 0,
        public string $error = '',
    ) {
    }

    /**
     * @return list<float|null>
     *   every duration, in milliseconds
     */
    public function durations(): array
    {
        return [$this->coldMs, $this->p50Ms, $this->p95Ms, $this->maxMs, $this->loadMs];
    }

    /**
     * @return list<float|null>
     *   every memory size, in megabytes
     */
    public function sizes(): array
    {
        return [$this->coldPeakMb, $this->peakMb, $this->retainedMb, $this->shmMb];
    }

    /**
     * @return array{cold: ?float, coldPeakMb: float, p50: ?float, p95: ?float, max: ?float, load: ?float, peakMb: float, retainedMb: float, shmMb: ?float, failed: int<0, max>, error: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'cold' => $this->coldMs,
            'coldPeakMb' => $this->coldPeakMb,
            'p50' => $this->p50Ms,
            'p95' => $this->p95Ms,
            'max' => $this->maxMs,
            'load' => $this->loadMs,
            'peakMb' => $this->peakMb,
            'retainedMb' => $this->retainedMb,
            'shmMb' => $this->shmMb,
            'failed' => $this->failedCalls,
            'error' => $this->error,
        ];
    }
}
