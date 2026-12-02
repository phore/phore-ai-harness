<?php

declare(strict_types=1);

namespace Phore\AiHarness\Result;

/** Explicit model-reported task outcome, independent of provider response status. */
final readonly class TaskResultType
{
    /**
     * @param 'completed'|'partial'|'blocked' $status
     * @param list<string> $blockers Remaining work or missing prerequisites.
     */
    public function __construct(
        public string $status,
        public string $summary,
        public array $blockers,
    ) {
    }
}
