<?php

declare(strict_types=1);

use Phore\AiHarness\Client\AiResponse;
use PHPUnit\Framework\TestCase;

final class AiResponseTest extends TestCase
{
    public function testReadsOutputTextFromConvenienceField(): void
    {
        $response = AiResponse::fromJson(
            200,
            ['content-type' => ['application/json']],
            '{"id":"resp_123","status":"completed","output_text":"Hello world"}',
        );

        self::assertSame('resp_123', $response->getId());
        self::assertTrue($response->isCompleted());
        self::assertSame('application/json', $response->getHeader('Content-Type'));
        self::assertSame('Hello world', $response->getOutputText());
    }

    public function testReadsOutputTextFromResponsesOutputArray(): void
    {
        $response = new AiResponse(200, [], [
            'output' => [[
                'type' => 'message',
                'content' => [
                    ['type' => 'output_text', 'text' => 'Hello '],
                    ['type' => 'output_text', 'text' => 'world'],
                ],
            ]],
        ], '');

        self::assertSame('Hello world', $response->getOutputText());
    }

    public function testFinalJsonExcludesCommentaryLegacyTextAndOtherOutputKinds(): void
    {
        $body = [
            'output_text' => 'Checking the result. Legacy answer. {"success":true}',
            'output' => [
                [
                    'type' => 'message', 'role' => 'assistant', 'phase' => 'commentary',
                    'content' => [['type' => 'output_text', 'text' => 'Checking the result. ']],
                ],
                [
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'Legacy answer. ']],
                ],
                [
                    'type' => 'reasoning',
                    'content' => [['type' => 'output_text', 'text' => 'Reasoning is not the answer.']],
                ],
                [
                    'type' => 'message', 'role' => 'user', 'phase' => 'final_answer',
                    'content' => [['type' => 'output_text', 'text' => 'User text is not the answer.']],
                ],
                [
                    'type' => 'message', 'role' => 'assistant', 'phase' => 'final_answer',
                    'content' => [
                        ['type' => 'output_text', 'text' => '{"success":'],
                        ['type' => 'input_text', 'text' => 'Do not promote input text.'],
                        ['type' => 'refusal', 'text' => 'Not an output_text block.'],
                        ['type' => 'output_text', 'text' => 'true}'],
                    ],
                ],
            ],
        ];
        $events = [['type' => 'response.output_text.delta', 'delta' => 'Checking the result. ']];
        $response = new AiResponse(200, [], $body, '', $events);

        self::assertSame('{"success":true}', $response->getOutputText());
        self::assertSame(['success' => true], json_decode($response->getOutputText(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($body, $response->body);
        self::assertSame($events, $response->streamEvents);
    }

    public function testNonFinalTurnsDoNotReturnTheAggregatedConvenienceText(): void
    {
        $progress = [['type' => 'output_text', 'text' => 'Work is still in progress.']];
        $scenarios = [
            'commentary' => ['type' => 'message', 'role' => 'assistant', 'phase' => 'commentary', 'content' => $progress],
            'tool call' => ['type' => 'function_call', 'name' => 'lookup', 'call_id' => 'call_1', 'arguments' => '{}'],
            'reasoning' => ['type' => 'reasoning', 'content' => $progress],
            'foreign role' => ['type' => 'message', 'role' => 'developer', 'content' => $progress],
            'unknown phase' => ['type' => 'message', 'role' => 'assistant', 'phase' => 'future_phase', 'content' => $progress],
        ];
        foreach ($scenarios as $scenario => $item) {
            $response = new AiResponse(200, [], [
                'output_text' => 'Work is still in progress.',
                'output' => [$item],
            ], '');

            self::assertSame('', $response->getOutputText(), $scenario);
        }
    }

    public function testPhaseLessMessagesRemainSupportedAndIgnoreOtherContentTypes(): void
    {
        $response = new AiResponse(200, [], [
            'output' => [
                [
                    'type' => 'message',
                    'content' => [
                        ['type' => 'output_text', 'text' => 'Hello '],
                        ['type' => 'input_text', 'text' => 'untrusted source'],
                        ['text' => 'untyped content'],
                    ],
                ],
                [
                    'type' => 'message', 'role' => 'assistant', 'phase' => null,
                    'content' => [['type' => 'output_text', 'text' => 'world']],
                ],
            ],
        ], '');

        self::assertSame('Hello world', $response->getOutputText());
    }

    public function testEmptyFinalAnswerDoesNotFallBackToLegacyOrConvenienceText(): void
    {
        $response = new AiResponse(200, [], [
            'output_text' => 'Legacy answer.',
            'output' => [
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Legacy answer.']]],
                ['type' => 'message', 'role' => 'assistant', 'phase' => 'final_answer', 'content' => []],
            ],
        ], '');

        self::assertSame('', $response->getOutputText());
    }

    public function testConvenienceFieldRemainsAvailableWithoutDetailedOutput(): void
    {
        foreach ([null, []] as $output) {
            $response = new AiResponse(200, [], [
                'output_text' => 'Legacy convenience text.',
                'output' => $output,
            ], '');

            self::assertSame('Legacy convenience text.', $response->getOutputText());
        }
    }

    public function testReadsUsageAndCalculatesCost(): void
    {
        $response = new AiResponse(200, [], [
            'model' => 'gpt-5-mini',
            'usage' => [
                'input_tokens' => 1000,
                'input_tokens_details' => ['cached_tokens' => 200],
                'output_tokens' => 500,
                'output_tokens_details' => ['reasoning_tokens' => 50],
                'total_tokens' => 1500,
            ],
        ], '');

        $usage = $response->getUsage();

        self::assertSame(1000, $usage->inputTokens);
        self::assertSame(500, $usage->outputTokens);
        self::assertSame(1500, $usage->totalTokens);
        self::assertSame(200, $usage->cachedInputTokens);
        self::assertSame(800, $usage->uncachedInputTokens);
        self::assertSame(0, $usage->cacheWriteTokens);
        self::assertSame(0, $usage->cacheWrite30mTokens);
        self::assertSame(0, $usage->cacheWrite12hTokens);
        self::assertSame(0.2, $usage->cacheHitRate);
        self::assertSame(50, $usage->reasoningOutputTokens);
        self::assertSame('gpt-5-mini', $usage->model);
        self::assertEqualsWithDelta(0.000205, $usage->inputCostUsd, 0.000000001);
        self::assertEqualsWithDelta(0.001, $usage->outputCostUsd, 0.000000001);
        self::assertEqualsWithDelta(0.001205, $usage->totalCostUsd, 0.000000001);
        self::assertSame('$0.001205', $usage->formatTotalCostUsd());
        self::assertSame('tokens in=1000 out=500 total=1500 cost=$0.001205', (string)$usage);
    }

    public function testUsageFallsBackToTotalTokensAndConservativeCost(): void
    {
        $response = new AiResponse(200, [], [
            'model' => 'unknown-model',
            'usage' => [
                'input_tokens' => '3',
                'output_tokens' => 4,
            ],
        ], '');

        $usage = $response->getUsage();

        self::assertSame(3, $usage->inputTokens);
        self::assertSame(4, $usage->outputTokens);
        self::assertSame(7, $usage->totalTokens);
        self::assertEqualsWithDelta(0.00084, $usage->totalCostUsd, 1e-12);
        self::assertSame('$0.000840', $usage->formatTotalCostUsd());
    }
}
