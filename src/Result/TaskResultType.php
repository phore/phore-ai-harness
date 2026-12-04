<?php

declare(strict_types=1);

namespace Phore\AiHarness\Result;

/** Final task response; returning it ends the run without asserting semantic success. */
final readonly class TaskResultType
{
    public function __construct(
        public string $summary,
    ) {
    }
}
