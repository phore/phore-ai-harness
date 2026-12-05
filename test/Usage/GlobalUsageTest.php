<?php

declare(strict_types=1);

namespace Phore\AiHarness\Test\Usage;

use Phore\AiHarness\Usage\CostEstimator;
use Phore\AiHarness\Usage\GlobalUsage;
use Phore\AiHarness\Result\UsageInfoType;
use PHPUnit\Framework\TestCase;

final class GlobalUsageTest extends TestCase
{
    public function testRequestMetadataIsReportedThroughScopedUsage(): void
    {
        $global = GlobalUsage::instance();
        $usage = new GlobalUsage();
        self::assertNull($usage->getStats()['model']);
        $events = [];
        $usage->track(function () use ($global): void {
            $call = $global->begin('requested-model', 'low');
            $global->finish($call, [
                'model' => 'provider-model',
                'reasoning' => ['effort' => 'medium'],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 2],
            ]);
        }, static function (array $stats) use (&$events): void { $events[] = $stats; });
        self::assertSame('requested-model', $events[0]['model']);
        self::assertSame('low', $events[0]['reasoningEffort']);
        self::assertSame('provider-model', $events[1]['model']);
        self::assertSame('medium', $events[1]['reasoningEffort']);
        $usage->track(function () use ($global): void {
            $global->finish($global->begin('next-model', 'low'), []);
        });
        self::assertSame('low', $usage->getStats()['reasoningEffort']);
        $usage->track(function () use ($global): void {
            $global->finish($global->begin('no-reasoning'), []);
        });
        self::assertNull($usage->getStats()['reasoningEffort']);
    }

    public function testScopedUsageIsolatedAcrossNestedAndConcurrentOperations(): void
    {
        $global = GlobalUsage::instance();
        $outer = new GlobalUsage();
        $inner = new GlobalUsage();
        $other = new GlobalUsage();
        $events = [];
        $body = ['usage' => ['input_tokens' => 100, 'output_tokens' => 20]];
        $before = $global->getStats()['requests'];

        $result = $outer->track(function () use ($global, $inner, $other, $body): string {
            $call = $global->begin('gpt-5-mini');
            $fiber = new \Fiber(fn () => $other->track(function () use ($global, $body): void {
                $request = $global->begin('gpt-5-nano');
                \Fiber::suspend();
                $global->finish($request, $body);
            }));
            $fiber->start();
            $inner->track(fn () => $global->finish($global->begin('gpt-5'), $body));
            $fiber->resume();
            $global->finish($call, $body);
            $global->finish($call, $body);

            return 'done';
        }, static function (array $stats) use (&$events): void {
            $events[] = $stats;
        });
        self::assertSame('done', $result);
        self::assertCount(2, $events);
        self::assertSame(1, $events[0]['pendingRequests']);
        self::assertNull($events[0]['totalCostUsd']);
        self::assertSame(120, $events[1]['totalTokens']);
        self::assertEqualsWithDelta(0.000065, $events[1]['totalCostUsd'], 1e-12);
        self::assertSame(1, $outer->getStats()['requests']);
        self::assertSame(1, $inner->getStats()['requests']);
        self::assertSame(1, $other->getStats()['requests']);
        self::assertSame($before + 3, $global->getStats()['requests']);

        try {
            $outer->track(static function (): void {
                throw new \RuntimeException('Operation failed');
            });
        } catch (\RuntimeException) {
        }
        $global->finish($global->begin('gpt-5'), $body);
        self::assertSame(1, $outer->getStats()['requests']);
    }

    public function testAggregatesModelsCachesErrorsAndDetachedSnapshots(): void
    {
        $usage = new GlobalUsage();
        self::assertSame(0.0, $usage->getStats()['totalCostUsd']);
        $first = $usage->begin('gpt-5-mini');
        $second = $usage->begin('gpt-5-nano');
        self::assertSame(2, $usage->getStats()['pendingRequests']);
        self::assertNull($usage->getStats()['totalCostUsd']);
        $body = ['model' => 'gpt-5-mini-2025-08-07', 'usage' => [
            'input_tokens' => 1000, 'output_tokens' => 100,
            'input_tokens_details' => ['cached_tokens' => 400],
            'output_tokens_details' => ['reasoning_tokens' => 50],
        ]];
        $usage->finish($first, $body);
        $snapshot = $usage->getStats();
        $usage->finish($first, $body, true); // Must never count twice.
        $usage->finish($second, ['status' => 'incomplete', 'usage' => [
            'input_tokens' => 1000, 'output_tokens' => 100,
        ]]);
        $stats = $usage->getStats();
        self::assertSame(2, $stats['requests']);
        self::assertSame(1, $stats['errors']);
        self::assertSame(0, $stats['pendingRequests']);
        self::assertSame(2000, $stats['inputTokens']);
        self::assertSame(200, $stats['outputTokens']);
        self::assertSame(2200, $stats['totalTokens']);
        self::assertSame(400, $stats['cachedInputTokens']);
        self::assertSame(1600, $stats['uncachedInputTokens']);
        self::assertSame(0, $stats['cacheWriteTokens']);
        self::assertSame(0.2, $stats['cacheHitRate']);
        self::assertSame(50, $stats['reasoningOutputTokens']);
        self::assertEqualsWithDelta(0.00045, $stats['totalCostUsd'], 1e-12);
        self::assertArrayNotHasKey('gpt-5-mini', $stats['models']);
        self::assertSame(1, $snapshot['pendingRequests']);
        self::assertNull($snapshot['totalCostUsd']);
        self::assertSame($stats, $usage->getStats());
    }

    public function testCacheWritesAreCountedOnceAndPricedByLifetime(): void
    {
        $model = 'gpt-6.2-sol';
        $body = ['model' => $model, 'usage' => [
            'input_tokens' => 12000, 'output_tokens' => 500,
            'input_tokens_details' => [
                'cached_tokens' => 4000, 'cache_write_tokens' => 7000,
                'cache_write_tokens_details' => ['ttl_30m_tokens' => 3000, 'ttl_12h_tokens' => 4000],
            ],
        ]];
        $response = UsageInfoType::fromResponseBody($body);
        self::assertSame(12000, $response->inputTokens);
        self::assertSame(12500, $response->totalTokens);
        self::assertSame(1000, $response->uncachedInputTokens);
        self::assertSame(4000, $response->cachedInputTokens);
        self::assertSame(7000, $response->cacheWriteTokens);
        self::assertSame(3000, $response->cacheWrite30mTokens);
        self::assertSame(4000, $response->cacheWrite12hTokens);
        self::assertEqualsWithDelta(1 / 3, $response->cacheHitRate, 1e-12);
        self::assertEqualsWithDelta(0.0598, $response->inputCostUsd, 1e-12);
        self::assertEqualsWithDelta(0.0673, $response->totalCostUsd, 1e-12);
        self::assertSame(7000, $response->toArray()['cacheWriteTokens']);

        $usage = new GlobalUsage();
        $usage->finish($usage->begin($model), $body);
        // Missing TTL: 30m pricing, no fabricated TTL counts.
        $usage->finish($usage->begin($model), ['usage' => [
            'input_tokens' => 8000, 'output_tokens' => 200,
            'input_tokens_details' => ['cached_tokens' => 6000, 'cache_write_tokens' => 1000],
        ]]);
        $stats = $usage->getStats();
        self::assertSame(20000, $stats['inputTokens']);
        self::assertSame(20700, $stats['totalTokens']);
        self::assertSame(2000, $stats['uncachedInputTokens']);
        self::assertSame(10000, $stats['cachedInputTokens']);
        self::assertSame(8000, $stats['cacheWriteTokens']);
        self::assertSame(3000, $stats['cacheWrite30mTokens']);
        self::assertSame(4000, $stats['cacheWrite12hTokens']);
        self::assertSame(0.5, $stats['cacheHitRate']);
        self::assertSame(0.5, $stats['models'][$model]['cacheHitRate']);
        self::assertEqualsWithDelta(0.0805, $stats['totalCostUsd'], 1e-12);
        self::assertEqualsWithDelta(0.0805, $stats['models'][$model]['totalCostUsd'], 1e-12);

        $estimator = new CostEstimator([$model => ['input' => 2.0, 'cachedInput' => 0.1, 'output' => 10.0]]);
        self::assertEqualsWithDelta(0.042, $usage->getStats($estimator)['totalCostUsd'], 1e-12);
    }

    public function testDisjointCostsAndToolCountsAcrossModelsAndFailedCalls(): void
    {
        $usage = new GlobalUsage();
        $first = $usage->begin('gpt-6.2-sol');
        $usage->finish($first, [
            'usage' => [
                'input_tokens' => 12000, 'output_tokens' => 500,
                'input_tokens_details' => [
                    'cached_tokens' => 4000, 'cache_write_tokens' => 7000,
                    'cache_write_tokens_details' => ['ttl_30m_tokens' => 3000, 'ttl_12h_tokens' => 4000],
                ],
                'output_tokens_details' => ['reasoning_tokens' => 200],
            ],
            'output' => [
                ['type' => 'function_call'], ['type' => 'function_call'],
                ['type' => 'web_search_call'], ['type' => 'message'],
            ],
        ]);
        $firstStats = $usage->getStats();
        self::assertEqualsWithDelta(0.004, $firstStats['costBreakdownUsd']['uncachedInput'], 1e-12);
        self::assertEqualsWithDelta(0.0008, $firstStats['costBreakdownUsd']['cachedInput'], 1e-12);
        self::assertEqualsWithDelta(0.015, $firstStats['costBreakdownUsd']['cacheWrite30m'], 1e-12);
        self::assertEqualsWithDelta(0.04, $firstStats['costBreakdownUsd']['cacheWrite12h'], 1e-12);
        self::assertEqualsWithDelta(0.0045, $firstStats['costBreakdownUsd']['output'], 1e-12);
        self::assertEqualsWithDelta(0.003, $firstStats['costBreakdownUsd']['reasoning'], 1e-12);
        self::assertEqualsWithDelta(0.0673, $firstStats['totalCostUsd'], 1e-12);
        self::assertSame(['function_call' => 2, 'web_search_call' => 1], $firstStats['toolCallsByType']);

        $usage->finish($usage->begin('gpt-5-mini'), [
            'usage' => [
                'input_tokens' => 1000, 'output_tokens' => 100,
                'input_tokens_details' => ['cached_tokens' => 200, 'cache_write_tokens' => 400],
                'output_tokens_details' => ['reasoning_tokens' => 50],
            ],
            'output' => [['type' => 'function_call']],
        ], true);
        $usage->finish($usage->begin('gpt-5-mini'), failed: true);
        $stats = $usage->getStats();
        self::assertSame(3, $stats['requests']);
        self::assertSame(2, $stats['errors']);
        self::assertSame(1, $stats['missingUsageRequests']);
        self::assertNull($stats['totalCostUsd']);
        self::assertEqualsWithDelta(0.06773, $stats['knownCostUsd'], 1e-12);
        self::assertEqualsWithDelta($stats['knownCostUsd'], array_sum($stats['costBreakdownUsd']), 1e-12);
        self::assertEqualsWithDelta(0.0031, $stats['costBreakdownUsd']['reasoning'], 1e-12);
        self::assertSame(['function_call' => 3, 'web_search_call' => 1], $stats['toolCallsByType']);
        self::assertSame(2, $firstStats['toolCallsByType']['function_call']);
        self::assertSame(3000, $stats['cacheWrite30mTokens']);
        self::assertSame(7400, $stats['cacheWriteTokens']);
    }

    public function testCostBreakdownClampsSubsetsAndUsesTheSameRatesAsEstimate(): void
    {
        $estimator = new CostEstimator();
        $costs = $estimator->estimateBreakdown('gpt-5-mini', 100, 200, 30, 50, 50, 90);
        self::assertSame(0.0, $costs['uncachedInput']);
        self::assertSame(0.0, $costs['cacheWrite12h']);
        self::assertSame(0.0, $costs['output']);
        self::assertEqualsWithDelta(0.00006, $costs['reasoning'], 1e-12);
        self::assertEqualsWithDelta($estimator->estimate('gpt-5-mini', 100, 200, 30, 50, 50)[2],
            array_sum($costs), 1e-12);
        self::assertSame(array_fill_keys(CostEstimator::COST_CATEGORIES, null),
            $estimator->estimateBreakdown(null, 100, 0, 30));
    }

    public function testUnknownPricesAndMissingUsageAreExplicitAndCanBeRepriced(): void
    {
        $usage = new GlobalUsage();
        $usage->finish($usage->begin('custom'), ['usage' => ['input_tokens' => 100, 'output_tokens' => 20]]);
        $stats = $usage->getStats();
        self::assertSame(0, $stats['unpricedRequests']);
        self::assertSame(1, $stats['fallbackRequests']);
        self::assertSame('highest-fallback', $stats['models']['custom']['pricingSource']);
        self::assertEqualsWithDelta(0.0076, $stats['totalCostUsd'], 1e-12);
        $estimator = new CostEstimator(['custom' => ['input' => 1.0, 'cachedInput' => null, 'output' => 5.0]]);
        self::assertEqualsWithDelta(0.0002, $usage->getStats($estimator)['totalCostUsd'], 1e-12);
        $usage->finish($usage->begin('gpt-5'), failed: true);
        $stats = $usage->getStats($estimator);
        self::assertSame(1, $stats['missingUsageRequests']);
        self::assertSame(1, $stats['errors']);
        self::assertNull($stats['totalCostUsd']);
        self::assertEqualsWithDelta(0.0002, $stats['knownCostUsd'], 1e-12);
    }

    public function testEstimatorSharesSingleResponsePricesAndEstimatesUnknownVariants(): void
    {
        $estimator = new CostEstimator();
        self::assertEqualsWithDelta(0.0058, $estimator->estimate('gpt-5-unknown', 100, 0, 10)[2], 1e-12);
        self::assertEqualsWithDelta(0.0058, $estimator->estimate('gpt-5.999', 100, 0, 10)[2], 1e-12);
        $body = ['model' => 'gpt-5-mini', 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]];
        self::assertSame(UsageInfoType::fromResponseBody($body)->totalCostUsd, $estimator->estimate('gpt-5-mini', 100, 0, 10)[2]);
        $this->expectException(\InvalidArgumentException::class);
        new CostEstimator(['bad' => ['input' => -1.0, 'output' => 1.0]]);
    }

    public function testRegexFamiliesPremiumPriorityAndCacheConservatism(): void
    {
        $estimator = new CostEstimator();
        foreach (['future-mini', 'GPT-9-MINI-2028-01-01', 'provider/model_mini'] as $model) {
            self::assertSame('mini-fallback', $estimator->getPriceInfo($model)['source']);
            self::assertSame([0.75, 4.5, 5.25], $estimator->estimate($model, 1_000_000, 1_000_000, 1_000_000));
        }
        self::assertSame([0.2, 1.25, 1.45], $estimator->estimate('future-nano', 1_000_000, 1_000_000, 1_000_000));
        foreach (['future-mini-pro', 'future-ultra-nano', 'minified', 'gpt-99', 'unknown'] as $model) {
            self::assertSame('highest-fallback', $estimator->getPriceInfo($model)['source']);
            self::assertSame([40.0, 180.0, 220.0], $estimator->estimate($model, 1_000_000, 1_000_000, 1_000_000));
        }
        self::assertSame([null, null, null], $estimator->estimate(null, 10, 0, 10));
        self::assertSame([null, null, null], $estimator->estimate(' ', 10, 0, 10));
    }

    public function testCurrentModelsSnapshotsAndOverridesTakePrecedence(): void
    {
        $estimator = new CostEstimator();
        self::assertSame([20.0, 75.0, 95.0], $estimator->estimate('gpt-6-astra', 1_000_000, 0, 1_000_000));
        self::assertSame([0.4, 1.8, 2.2], $estimator->estimate('gpt-5.6-luna', 1_000_000, 0, 1_000_000));
        self::assertSame('snapshot', $estimator->getPriceInfo('gpt-5.4-mini-2026-03-17')['source']);
        self::assertSame([0.075, 4.5, 4.575], $estimator->estimate('gpt-5.4-mini-2026-03-17', 1_000_000, 1_000_000, 1_000_000));
        $custom = new CostEstimator([
            'future-mini' => ['input' => 0.1, 'cachedInput' => 0.01, 'output' => 0.2],
            'expensive' => ['input' => 100.0, 'cachedInput' => null, 'output' => 300.0],
            'gpt-5.4-mini' => ['input' => 0.1, 'output' => 0.2],
        ]);
        self::assertSame('exact', $custom->getPriceInfo('future-mini')['source']);
        self::assertEqualsWithDelta(0.21, $custom->estimate('future-mini', 1_000_000, 1_000_000, 1_000_000)[2], 1e-12);
        self::assertSame([0.75, 4.5, 5.25], $custom->estimate('other-mini', 1_000_000, 0, 1_000_000));
        self::assertSame([100.0, 300.0, 400.0], $custom->estimate('other-large', 1_000_000, 1_000_000, 1_000_000));
    }
}
