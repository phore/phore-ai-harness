<?php

declare(strict_types=1);

namespace Phore\AiHarness\Logging;

final readonly class RunStatistics
{
    /**
     * Immutable run totals. tokens_in includes regular input, reads and writes;
     * never add them again to tokens_in/tokens_total. null: missing usage.
     * Missing writes: 0 if input is reported. Optional trailing parameters preserve
     * constructor compatibility.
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
