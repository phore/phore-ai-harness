<?php

declare(strict_types=1);

namespace Phore\AiHarness\Logging;

final readonly class RunStatistics
{
    /**
     * Immutable invocation statistics. Input includes ordinary input, cache reads
     * and cache writes; never add them again to tokens_in or tokens_total.
     * Null means the corresponding usage was unavailable. Missing cache-write
     * fields count as zero when input usage is available.
     * Optional trailing parameters preserve existing constructor calls.
     *
     * @example $cached = $event->statistics?->tokens_cached;
     * @see ConsoleLogger
     * @see RunContext::finish()
     */
    public function __construct(
        public string $status,
        public int $requests,
        public int $tool_calls,
        public int $errors,
        public int $retries,
        public ?int $tokens_in,
        public ?int $tokens_out,
        public ?int $tokens_total,
        public float $duration_total,
        public float $duration_api,
        public float $duration_tools,
        public ?int $tokens_cached = null,
        public ?int $tokens_uncached = null,
        public ?int $tokens_cache_write = null,
        public ?int $tokens_cache_write_30m = null,
        public ?int $tokens_cache_write_12h = null,
    ) {
    }
}
