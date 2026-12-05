<?php

declare(strict_types=1);

namespace Phore\AiHarness\Usage;

use InvalidArgumentException;

/**
 * Approximate text-token prices, USD per million tokens (snapshot 2026-11-25; current GPT-6 family checked 2026-12-01).
 * Sources: https://developers.openai.com/api/docs/pricing and model pages.
 * GPT-6, GPT-5.6 and GPT-5.5 use long-context standard rates conservatively.
 * GPT-6.2 Astra/Sol, GPT-6.1 Terra and GPT-6 Luna long-context rates apply
 * above 272,000 input tokens; this estimator uses them for all requests.
 * Other exact entries use published standard rates. See README for the policy.
 * Cache-write rates: 1.25x input (30m), 2.5x (12h).
 * https://developers.openai.com/api/docs/guides/prompt-caching
 * Excludes tool fees, image/audio generation, taxes and service-tier adjustments.
 */
final class CostEstimator
{
    /**
     * OpenAI token prices in USD per 1M tokens.
     *
     * @var array<string, array{input: float, cachedInput: float|null, output: float}>
     */
    private const MODEL_PRICES_PER_MILLION_TOKENS_USD = [
        'gpt-6.2-astra' => ['input' => 16.000, 'cachedInput' => 0.800, 'output' => 60.00],
        'gpt-6.2-sol' => ['input' => 4.000, 'cachedInput' => 0.200, 'output' => 15.00],
        'gpt-6.2-astra-law' => ['input' => 8.000, 'cachedInput' => 0.400, 'output' => 40.00],
        'gpt-6.2-astra-healthcare' => ['input' => 8.000, 'cachedInput' => 0.400, 'output' => 40.00],
        'gpt-6.2-sol-healthcare' => ['input' => 2.000, 'cachedInput' => 0.100, 'output' => 10.00],
        'gpt-6.1-terra' => ['input' => 2.000, 'cachedInput' => 0.100, 'output' => 7.50],
        'gpt-6-sol' => ['input' => 4.000, 'cachedInput' => 0.400, 'output' => 15.00],
        'gpt-6-cyber' => ['input' => 20.000, 'cachedInput' => 2.000, 'output' => 100.00],
        'gpt-6-rosalind' => ['input' => 10.000, 'cachedInput' => 1.000, 'output' => 50.00],
        'gpt-6-astra' => ['input' => 20.000, 'cachedInput' => 2.000, 'output' => 75.00],
        'gpt-6.1-sol' => ['input' => 4.000, 'cachedInput' => 0.200, 'output' => 15.00],
        'gpt-6-luna' => ['input' => 0.200, 'cachedInput' => 0.020, 'output' => 0.75],
        'gpt-5.6-sol' => ['input' => 8.000, 'cachedInput' => 0.800, 'output' => 30.00],
        'gpt-5.6-terra' => ['input' => 4.000, 'cachedInput' => 0.400, 'output' => 18.00],
        'gpt-5.6-luna' => ['input' => 0.400, 'cachedInput' => 0.040, 'output' => 1.80],
        'gpt-5.6-cyber' => ['input' => 12.500, 'cachedInput' => 1.250, 'output' => 75.00],
        'gpt-5.5' => ['input' => 10.000, 'cachedInput' => 1.000, 'output' => 45.00],
        'gpt-5.5-pro' => ['input' => 30.000, 'cachedInput' => null, 'output' => 180.00],
        'gpt-5.4' => ['input' => 2.500, 'cachedInput' => 0.250, 'output' => 15.00],
        'gpt-5.4-mini' => ['input' => 0.750, 'cachedInput' => 0.075, 'output' => 4.50],
        'gpt-5.4-nano' => ['input' => 0.200, 'cachedInput' => 0.020, 'output' => 1.25],
        'gpt-5.3-codex' => ['input' => 1.750, 'cachedInput' => 0.175, 'output' => 14.00],
        'gpt-5.2' => ['input' => 1.750, 'cachedInput' => 0.175, 'output' => 14.00],
        'gpt-4.1' => ['input' => 2.000, 'cachedInput' => 0.500, 'output' => 8.00],
        'chat-latest' => ['input' => 5.000, 'cachedInput' => 0.500, 'output' => 30.00],
        'gpt-5' => ['input' => 1.25, 'cachedInput' => 0.125, 'output' => 10.00],
        'gpt-5-mini' => ['input' => 0.25, 'cachedInput' => 0.025, 'output' => 2.00],
        'gpt-5-nano' => ['input' => 0.05, 'cachedInput' => 0.005, 'output' => 0.40],
    ];

    // Upper envelope: GPT-6 Astra long-context Fast input; GPT-5.5 Pro output.
    // Fallbacks deliberately assume no cached-input discount.
    private const HIGH_PRICE_FLOOR = ['input' => 40.0, 'cachedInput' => null, 'output' => 180.0];
    private const MINI_PATTERN = '~(?:^|[-_./:])mini(?:$|[-_./:])~i';
    private const NANO_PATTERN = '~(?:^|[-_./:])nano(?:$|[-_./:])~i';
    private const HIGH_PATTERN = '~(?:^|[-_./:])(?:pro|max|ultra|opus|astra)(?:$|[-_./:])~i';

    public const COST_CATEGORIES = [
        'uncachedInput', 'cachedInput', 'cacheWrite30m', 'cacheWrite12h', 'output', 'reasoning',
    ];

    private array $prices;

    /** @param array<string, array{input: float, cachedInput: float|null, output: float}> $overrides */
    public function __construct(array $overrides = [])
    {
        foreach ($overrides as $model => $rates) {
            if (!is_string($model) || $model === '' || !is_array($rates)) {
                throw new InvalidArgumentException('Expected model names and price arrays.');
            }
            foreach (['input', 'output', 'cachedInput'] as $key) {
                $rate = $rates[$key] ?? null;
                if ($key === 'cachedInput' && $rate === null) {
                    continue;
                }
                if ((!is_int($rate) && !is_float($rate)) || !is_finite((float) $rate) || $rate < 0) {
                    throw new InvalidArgumentException('Token prices must be finite non-negative numbers.');
                }
            }
        }
        $this->prices = array_replace(self::MODEL_PRICES_PER_MILLION_TOKENS_USD, $overrides);
    }

    /**
     * Estimate [input, output, total] USD; null values without a price.
     *
     * @param int $inputTokens Total input incl. reads/writes.
     * @param int $cachedInputTokens Billed reads.
     * @param int $cacheWriteTokens Total billed writes incl. 12h.
     * @param int $cacheWrite12hTokens 12h subset; other writes use 30m rate.
     * @return array{0: ?float, 1: ?float, 2: ?float}
     * @example $estimator->estimate('gpt-6.2-sol', 12000, 4000, 500, 7000, 4000);
     * @see \Phore\AiHarness\Result\UsageInfoType::fromResponseBody()
     */
    public function estimate(
        ?string $model,
        int $inputTokens,
        int $cachedInputTokens,
        int $outputTokens,
        int $cacheWriteTokens = 0,
        int $cacheWrite12hTokens = 0,
    ): array {
        $costs = $this->estimateBreakdown(
            $model, $inputTokens, $cachedInputTokens, $outputTokens, $cacheWriteTokens, $cacheWrite12hTokens,
        );
        if ($costs['uncachedInput'] === null) {
            return [null, null, null];
        }

        $inputCostUsd = $costs['uncachedInput'] + $costs['cachedInput']
            + $costs['cacheWrite30m'] + $costs['cacheWrite12h'];
        $outputCostUsd = $costs['output'];
        return [$inputCostUsd, $outputCostUsd, $inputCostUsd + $outputCostUsd];
    }

    /**
     * Estimate disjoint token-cost categories in USD. Reasoning is a subset of
     * output; cache reads and writes are subsets of input. The 30m category
     * includes writes without a reported TTL, priced at the 30m rate.
     *
     * @param int $inputTokens Total input including reads/writes.
     * @param int $cachedInputTokens Billed cache reads.
     * @param int $outputTokens Total output including reasoning.
     * @param int $cacheWriteTokens Total billed cache writes.
     * @param int $cacheWrite12hTokens 12h subset of writes.
     * @param int $reasoningOutputTokens Reported reasoning subset of output.
     * @return array{uncachedInput: ?float, cachedInput: ?float, cacheWrite30m: ?float, cacheWrite12h: ?float, output: ?float, reasoning: ?float}
     * @example $estimator->estimateBreakdown('gpt-6.2-sol', 12000, 4000, 500, 7000, 4000, 200);
     * @see estimate()
     */
    public function estimateBreakdown(
        ?string $model,
        int $inputTokens,
        int $cachedInputTokens,
        int $outputTokens,
        int $cacheWriteTokens = 0,
        int $cacheWrite12hTokens = 0,
        int $reasoningOutputTokens = 0,
    ): array {
        $prices = $this->getPriceInfo($model)['prices'];
        if ($prices === null) {
            return array_fill_keys(self::COST_CATEGORIES, null);
        }

        $inputTokens = max(0, $inputTokens);
        $outputTokens = max(0, $outputTokens);
        $cachedInputTokens = max(0, min($cachedInputTokens, $inputTokens));
        $cacheWriteTokens = max(0, min($cacheWriteTokens, $inputTokens - $cachedInputTokens));
        $cacheWrite12hTokens = max(0, min($cacheWrite12hTokens, $cacheWriteTokens));
        $cacheWrite30mTokens = $cacheWriteTokens - $cacheWrite12hTokens;
        $regularInputTokens = $inputTokens - $cachedInputTokens - $cacheWriteTokens;
        $reasoningOutputTokens = max(0, min($reasoningOutputTokens, $outputTokens));
        $cachedInputPrice = $prices['cachedInput'] ?? $prices['input'];

        return [
            'uncachedInput' => $regularInputTokens * $prices['input'] / 1_000_000,
            'cachedInput' => $cachedInputTokens * $cachedInputPrice / 1_000_000,
            'cacheWrite30m' => 1.25 * $cacheWrite30mTokens * $prices['input'] / 1_000_000,
            'cacheWrite12h' => 2.5 * $cacheWrite12hTokens * $prices['input'] / 1_000_000,
            'output' => ($outputTokens - $reasoningOutputTokens) * $prices['output'] / 1_000_000,
            'reasoning' => $reasoningOutputTokens * $prices['output'] / 1_000_000,
        ];
    }

    /**
     * Exact overrides and dated snapshots take precedence over regex estimates.
     * @return array{source: string, prices: array{input: float, cachedInput: float|null, output: float}|null}
     */
    public function getPriceInfo(?string $model): array
    {
        if ($model === null || trim($model) === '') {
            return ['source' => 'unknown', 'prices' => null];
        }
        $model = trim($model);
        if (isset($this->prices[$model])) {
            return ['source' => 'exact', 'prices' => $this->prices[$model]];
        }
        $model = strtolower($model);
        if (isset($this->prices[$model])) {
            return ['source' => 'exact', 'prices' => $this->prices[$model]];
        }
        $base = preg_replace('/-\\d{4}-\\d{2}-\\d{2}$/', '', $model);
        if (isset($this->prices[$base])) {
            return ['source' => 'snapshot', 'prices' => $this->prices[$base]];
        }
        // Premium qualifiers win over size qualifiers (e.g. future-mini-pro).
        if (!preg_match(self::HIGH_PATTERN, $model)) {
            foreach (['mini' => self::MINI_PATTERN, 'nano' => self::NANO_PATTERN] as $family => $pattern) {
                if (preg_match($pattern, $model)) {
                    return ['source' => $family . '-fallback', 'prices' => $this->maximumPrices($pattern)];
                }
            }
        }
        return ['source' => 'highest-fallback', 'prices' => $this->maximumPrices()];
    }

    /** Component-wise maxima; overrides can raise but never lower fallback floors. */
    private function maximumPrices(?string $pattern = null): array
    {
        $rates = $pattern === null ? self::HIGH_PRICE_FLOOR
            : ['input' => 0.0, 'cachedInput' => null, 'output' => 0.0];
        foreach ([self::MODEL_PRICES_PER_MILLION_TOKENS_USD, $this->prices] as $table) {
            foreach ($table as $name => $price) {
                if ($pattern !== null && (!preg_match($pattern, $name) || preg_match(self::HIGH_PATTERN, $name))) {
                    continue;
                }
                $rates['input'] = max($rates['input'], $price['input'], $price['cachedInput'] ?? 0.0);
                $rates['output'] = max($rates['output'], $price['output']);
            }
        }
        return $rates;
    }
}
