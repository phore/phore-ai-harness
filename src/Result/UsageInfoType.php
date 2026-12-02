<?php

declare(strict_types=1);

namespace Phore\AiHarness\Result;

use Phore\AiHarness\Usage\CostEstimator;

final readonly class UsageInfoType
{
    /** Ordinary input tokens, excluding cache reads and writes. */
    public int $uncachedInputTokens;

    /** Fraction of all input tokens billed as cache reads; null without input. */
    public ?float $cacheHitRate;

    /**
     * @param int $inputTokens Total provider input, including cache reads and writes.
     * @param int $cachedInputTokens Billed cache reads, excluding writes.
     * @param array<string, mixed> $rawUsage Original provider usage.
     * @param int $cacheWriteTokens All billed cache writes.
     * @param int $cacheWrite30mTokens Reported 30-minute writes.
     * @param int $cacheWrite12hTokens Reported 12-hour writes.
     */
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $totalTokens = 0,
        public int $cachedInputTokens = 0,
        public int $reasoningOutputTokens = 0,
        public ?string $model = null,
        public ?float $inputCostUsd = null,
        public ?float $outputCostUsd = null,
        public ?float $totalCostUsd = null,
        public array $rawUsage = [],
        public int $cacheWriteTokens = 0,
        public int $cacheWrite30mTokens = 0,
        public int $cacheWrite12hTokens = 0,
    ) {
        $this->uncachedInputTokens = max(0, $inputTokens - $cachedInputTokens - $cacheWriteTokens);
        $this->cacheHitRate = $inputTokens > 0
            ? max(0, min($cachedInputTokens, $inputTokens)) / $inputTokens : null;
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function fromResponseBody(array $body): self
    {
        $usage = isset($body['usage']) && is_array($body['usage']) ? $body['usage'] : [];
        $model = isset($body['model']) && is_string($body['model']) ? $body['model'] : null;

        $inputTokens = self::readInt($usage, 'input_tokens');
        $outputTokens = self::readInt($usage, 'output_tokens');
        $totalTokens = self::readInt($usage, 'total_tokens');

        if ($totalTokens === 0 && ($inputTokens > 0 || $outputTokens > 0)) {
            $totalTokens = $inputTokens + $outputTokens;
        }

        $inputDetails = isset($usage['input_tokens_details']) && is_array($usage['input_tokens_details'])
            ? $usage['input_tokens_details']
            : [];
        $outputDetails = isset($usage['output_tokens_details']) && is_array($usage['output_tokens_details'])
            ? $usage['output_tokens_details']
            : [];

        // Reads and writes are disjoint subsets of the total input.
        $cachedInputTokens = max(0, min(self::readInt($inputDetails, 'cached_tokens'), $inputTokens));
        $writeDetails = is_array($inputDetails['cache_write_tokens_details'] ?? null)
            ? $inputDetails['cache_write_tokens_details'] : [];
        $cacheWrite30mTokens = max(0, self::readInt($writeDetails, 'ttl_30m_tokens'));
        $cacheWrite12hTokens = max(0, self::readInt($writeDetails, 'ttl_12h_tokens'));
        $cacheWriteTokens = isset($inputDetails['cache_write_tokens'])
            ? self::readInt($inputDetails, 'cache_write_tokens')
            : $cacheWrite30mTokens + $cacheWrite12hTokens;
        $cacheWriteTokens = max(0, min($cacheWriteTokens, $inputTokens - $cachedInputTokens));
        $cacheWrite12hTokens = min($cacheWrite12hTokens, $cacheWriteTokens);
        $cacheWrite30mTokens = min($cacheWrite30mTokens, $cacheWriteTokens - $cacheWrite12hTokens);
        $reasoningOutputTokens = self::readInt($outputDetails, 'reasoning_tokens');

        [$inputCostUsd, $outputCostUsd, $totalCostUsd] = (new CostEstimator())->estimate(
            $model,
            $inputTokens,
            $cachedInputTokens,
            $outputTokens,
            $cacheWriteTokens,
            $cacheWrite12hTokens,
        );

        return new self(
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            totalTokens: $totalTokens,
            cachedInputTokens: $cachedInputTokens,
            reasoningOutputTokens: $reasoningOutputTokens,
            model: $model,
            inputCostUsd: $inputCostUsd,
            outputCostUsd: $outputCostUsd,
            totalCostUsd: $totalCostUsd,
            rawUsage: $usage,
            cacheWriteTokens: $cacheWriteTokens,
            cacheWrite30mTokens: $cacheWrite30mTokens,
            cacheWrite12hTokens: $cacheWrite12hTokens,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'inputTokens' => $this->inputTokens,
            'outputTokens' => $this->outputTokens,
            'totalTokens' => $this->totalTokens,
            'cachedInputTokens' => $this->cachedInputTokens,
            'uncachedInputTokens' => $this->uncachedInputTokens,
            'cacheWriteTokens' => $this->cacheWriteTokens,
            'cacheWrite30mTokens' => $this->cacheWrite30mTokens,
            'cacheWrite12hTokens' => $this->cacheWrite12hTokens,
            'cacheHitRate' => $this->cacheHitRate,
            'reasoningOutputTokens' => $this->reasoningOutputTokens,
            'model' => $this->model,
            'inputCostUsd' => $this->inputCostUsd,
            'outputCostUsd' => $this->outputCostUsd,
            'totalCostUsd' => $this->totalCostUsd,
        ];
    }

    public function formatTotalCostUsd(int $decimals = 6): ?string
    {
        if ($this->totalCostUsd === null) {
            return null;
        }

        return '$' . number_format($this->totalCostUsd, $decimals, '.', '');
    }

    public function __toString(): string
    {
        $cost = $this->formatTotalCostUsd() ?? 'n/a';

        return sprintf(
            'tokens in=%d out=%d total=%d cost=%s',
            $this->inputTokens,
            $this->outputTokens,
            $this->totalTokens,
            $cost,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function readInt(array $data, string $key): int
    {
        $value = $data[$key] ?? 0;
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int)$value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int)$value;
        }

        return 0;
    }

}
