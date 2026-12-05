<?php

declare(strict_types=1);

namespace Dpi\Graph\Console\Bench;

/**
 * A graph:bench run on one connection that threw before the run finished.
 *
 * @internal
 */
final readonly class FailedBench
{
    /**
     * @param string $error
     *   the exception message, followed by the messages of the previous
     *   exceptions
     */
    public function __construct(
        public string $connection,
        public string $error,
    ) {
    }
}
