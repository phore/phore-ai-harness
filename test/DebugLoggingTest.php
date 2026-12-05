<?php

declare(strict_types=1);

namespace Phore\AiHarness\Test;

use Phore\AiHarness\AiContext;
use Phore\AiHarness\Client\AiRequestException;
use Phore\AiHarness\Task\TaskCompletionException;
use Phore\AiHarness\Client\OpenAiClient;
use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\Logging\ConsoleLogger;
use Phore\AiHarness\Logging\LoggerInterface;
use Phore\AiHarness\Logging\LogEvent;
use Phore\AiHarness\Logging\RunStatistics;
use Phore\AiHarness\PhoreAi;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\TaskErrorException;
use Phore\AiHarness\ToolType\RecoverableToolException;
use Phore\AiHarness\Tools\ContextRewind\ContextRewindToolSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DebugValue
{
    public int $value;
}

final class RecordingDebugLogger implements LoggerInterface
{
    public array $events = [];
    public function log(LogEvent $event): void { $this->events[] = $event; }
    public function stats(): RunStatistics
    {
        $events = array_values(array_filter($this->events, fn ($event) => $event->type === 'stats'));
        TestCase::assertCount(1, $events);
        return $events[0]->statistics;
    }
}

final class DebugLoggingTest extends TestCase
{
    private static $server;
    private static array $pipes = [];
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is needed for the local HTTP fixture.');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('Loopback sockets unavailable.');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$baseUrl = 'http://' . $address;
        self::$server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/debug-server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], self::$pipes);
        if (!is_resource(self::$server)) {
            self::fail('Cannot start local HTTP fixture.');
        }
        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.05);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(10000);
        }
        self::tearDownAfterClass();
        self::fail('Local HTTP fixture did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            foreach (self::$pipes as $pipe) {
                fclose($pipe);
            }
            proc_close(self::$server);
        }
    }

    private function client(string $scenario): OpenAiClient
    {
        return new OpenAiClient('fixture-key', baseUrl: self::$baseUrl . '/' . $scenario, timeout: 2);
    }

    public function testAvailableSkillsAndEagerLoadsAreLoggedWithoutContent(): void
    {
        $logger = new RecordingDebugLogger();
        $ai = (new PhoreAi($this->client('text')))
            ->withLogger($logger)
            ->withSkillCatalog([
                ['name' => 'pdf-tools', 'initialLoad' => true],
                ['name' => 'php-style', 'initialLoad' => false],
            ]);
        self::assertSame("First line\nSecond line", $ai->run());

        $available = array_values(array_filter(
            $logger->events,
            static fn (LogEvent $event): bool => $event->type === 'skills_available',
        ));
        self::assertCount(1, $available);
        self::assertSame(['pdf-tools', 'php-style'], $available[0]->context['names']);
        self::assertSame(2, $available[0]->context['count']);
        $loaded = array_values(array_filter(
            $logger->events,
            static fn (LogEvent $event): bool => $event->type === 'skill_loaded',
        ));
        self::assertCount(1, $loaded);
        self::assertSame('pdf-tools', $loaded[0]->context['skill']);
        self::assertSame('initial', $loaded[0]->context['source']);
    }

    public function testDefaultIsNonStreamingAndLoggerConfigurationIsImmutable(): void
    {
        $ai = new PhoreAi($this->client('mode'));
        $logger = new RecordingDebugLogger();
        $debug = $ai->withLogger($logger);
        self::assertSame('json', $ai->run());
        self::assertSame('stream', $debug->run());
        self::assertSame('json', $debug->withLogger(null)->run());
        self::assertSame(1, $logger->stats()->requests);
    }

    public function testStreamingDoesNotChangeTheReturnedText(): void
    {
        $plain = new PhoreAi($this->client('text'));
        $logger = new RecordingDebugLogger();
        self::assertSame($plain->run(), $plain->withLogger($logger)->run());
        self::assertSame(12, $logger->stats()->tokens_total);
    }

    public function testTaskContinuesAfterCommentaryAndFinishesWithoutAcknowledgement(): void
    {
        $logger = new RecordingDebugLogger();
        $values = [];
        $context = new AiContext(
            prompts: new CallbackTool(static function (int $value) use (&$values): int {
                $values[] = $value;
                return $value;
            }, name: 'sample'),
            options: [
                'client' => $this->client('finish-complete'),
                'debug_log' => $logger,
                'max_callback_rounds' => 2,
            ],
        );
        $result = $context->task('Complete the task.');
        self::assertSame('Task report', $result->summary);
        self::assertSame([1], $values);
        self::assertSame('r_3', $context->getResponseId());
        self::assertSame(4, $logger->stats()->requests);
        self::assertSame(1, $logger->stats()->tool_calls);
        $commentary = array_values(array_filter($logger->events, fn (LogEvent $e) => $e->type === 'commentary'));
        self::assertSame(['Work in progress 0', 'Work in progress 2'], array_column($commentary, 'message'));
        $continuations = array_values(array_filter($logger->events, fn (LogEvent $e) => $e->type === 'continuation'));
        self::assertSame([1, 1], array_map(fn (LogEvent $e) => $e->context['attempt'], $continuations));
        self::assertCount(1, array_filter($logger->events, fn (LogEvent $e) => $e->type === 'task_finish'));
    }

    public function testTaskFinalResponseCanDescribeMissingInput(): void
    {
        $logger = new RecordingDebugLogger();
        $ai = (new PhoreAi($this->client('finish-question')))->withLogger($logger);
        $result = $ai->runTask();
        self::assertSame('Missing input: please supply the source.', $result->summary);
        self::assertSame('r_0', $ai->getLastResponseId());
        self::assertSame(1, $logger->stats()->requests);
        self::assertSame('ok', $logger->stats()->status);
    }

    public function testMissingFinishStopsWithoutLogging(): void
    {
        $ai = new PhoreAi($this->client('finish-missing'));
        $this->expectException(TaskCompletionException::class);
        $this->expectExceptionMessage('3 automatic continuations');
        try {
            $ai->runTask();
        } finally {
            self::assertNull($ai->getLastResponseId());
        }
    }

    public function testRepeatedCallbackDoesNotResetContinuationLimit(): void
    {
        $logger = new RecordingDebugLogger();
        $ai = (new PhoreAi($this->client('finish-repeat')))->withLogger($logger)->with(
            new CallbackTool(static fn (int $value): int => $value, name: 'sample'),
        );
        $this->expectException(TaskCompletionException::class);
        try {
            $ai->runTask();
        } finally {
            self::assertSame(8, $logger->stats()->requests);
            self::assertSame(4, $logger->stats()->tool_calls);
            self::assertSame('failed', $logger->stats()->status);
        }
    }

    public function testInvalidFinalResultIsNotAccepted(): void
    {
        $logger = new RecordingDebugLogger();
        $ai = (new PhoreAi($this->client('finish-invalid')))->withLogger($logger);
        $result = $ai->runTask();
        self::assertSame('Task report', $result->summary);
        self::assertSame('r_1', $ai->getLastResponseId());
        self::assertSame(2, $logger->stats()->requests);
    }

    public function testOrderedWriteCallbacksShareOneRound(): void
    {
        $logger = new RecordingDebugLogger();
        $values = [];
        $record = static function (int $value) use (&$values): int {
            $values[] = $value;
            return $value;
        };
        $ai = (new PhoreAi($this->client('finish-batch-ordered')))->withLogger($logger)->with(
            new CallbackTool($record, name: 'move'),
            new CallbackTool($record, name: 'edit'),
            new CallbackTool($record, name: 'delete'),
        );
        self::assertSame('Task report', $ai->runTask()->summary);
        self::assertSame([1, 2, 3], $values);
        self::assertSame(2, $logger->stats()->requests);
        self::assertSame(3, $logger->stats()->tool_calls);
        self::assertSame('r_1', $ai->getLastResponseId());
    }

    public function testExclusiveToolBatchIsRejectedBeforeSideEffects(): void
    {
        $logger = new RecordingDebugLogger();
        $reads = [];
        $writes = [];
        $ai = (new PhoreAi($this->client('finish-batch-exclusive')))->withLogger($logger)->with(
            new CallbackTool(static function (int $value) use (&$reads): int {
                $reads[] = $value;
                return $value;
            }, name: 'sample'),
            new CallbackTool(static function (int $value) use (&$writes): int {
                $writes[] = $value;
                return $value;
            }, name: 'mutate', singleCall: true),
        );
        self::assertSame('Task report', $ai->runTask()->summary);
        self::assertSame([], $reads);
        self::assertSame([2], $writes);
        self::assertSame(3, $logger->stats()->requests);
        self::assertSame(1, $logger->stats()->tool_calls);
        self::assertSame(1, $logger->stats()->retries);
        self::assertSame('r_2', $ai->getLastResponseId());
        $rejections = array_values(array_filter(
            $logger->events,
            static fn (LogEvent $event): bool => $event->type === 'warning' && isset($event->context['call_ids']),
        ));
        self::assertCount(1, $rejections);
        self::assertCount(2, $rejections[0]->context['call_ids']);
    }

    public function testBatchStopsAfterReportedFailureAndResumesWithoutRepeatingSuccess(): void
    {
        foreach (['finish-batch-error', 'finish-batch-result-error'] as $scenario) {
            $logger = new RecordingDebugLogger();
            $values = [];
            $record = static function (int $value) use (&$values, $scenario): string {
                $values[] = $value;
                if ($value === 2) {
                    if ($scenario === 'finish-batch-error') {
                        throw new RecoverableToolException('Edit failed.');
                    }
                    return '{"error":"Edit failed.","ok":false}';
                }

                return (string) $value;
            };
            $ai = (new PhoreAi($this->client($scenario)))->withLogger($logger)->with(
                new CallbackTool($record, name: 'move'),
                new CallbackTool($record, name: 'edit'),
                new CallbackTool($record, name: 'delete'),
            );
            self::assertSame('Task report', $ai->runTask()->summary);
            self::assertSame([1, 2, 4, 3], $values);
            self::assertSame(3, $logger->stats()->requests);
            self::assertSame(4, $logger->stats()->tool_calls);
            self::assertSame('r_2', $ai->getLastResponseId());
            $skipped = array_values(array_filter(
                $logger->events,
                static fn (LogEvent $event): bool => $event->type === 'tool_skipped',
            ));
            self::assertCount(1, $skipped);
            self::assertSame('delete_3', $skipped[0]->context['call_id']);
            self::assertSame('edit_2', $skipped[0]->context['failed_call_id']);
            $failures = array_values(array_filter(
                $logger->events,
                static fn (LogEvent $event): bool => $event->type === 'tool_result_error',
            ));
            self::assertCount(1, $failures);
            self::assertSame('edit_2', $failures[0]->context['call_id']);
        }

        // Output-Limit: auch formal gültige Calls aus der abgebrochenen Response verwerfen.
        foreach ([null, new RecordingDebugLogger()] as $logger) {
            $values = [];
            $ai = (new PhoreAi($this->client('output-limit')))
                ->withLogger($logger)
                ->withResponseOptions(maxOutputTokens: 128)
                ->withMaxCallbackRounds(2)
                ->with(new CallbackTool(static function (int $value) use (&$values): int {
                    $values[] = $value;
                    return $value;
                }, name: 'sample'));
            self::assertSame('Task report', $ai->runTask()->summary);
            self::assertSame([1, 2], $values);
            self::assertSame('r_2', $ai->getLastResponseId());
            if ($logger !== null) {
                self::assertSame(5, $logger->stats()->requests);
                self::assertSame(2, $logger->stats()->tool_calls);
                self::assertSame(2, $logger->stats()->retries);
                self::assertSame(2, $logger->stats()->errors);
                self::assertSame(60, $logger->stats()->tokens_total);
            }
        }
    }

    public function testContextRewindIsOptInAndTaskOnly(): void
    {
        $context = new AiContext(options: ['client' => $this->client('rewind-disabled')]);
        self::assertSame('Rewind completed.', $context->task('No rewind tool.')->summary);

        $context = new AiContext(options: ['client' => $this->client('rewind-text')]);
        $context->addToolSet(new ContextRewindToolSet());
        self::assertSame('ready', $context->text('Normal text.'));
    }

    public function testContextRewindRestoresRootAndIntermediateInputsWithoutReexecutingCallbacks(): void
    {
        $toolSet = new ContextRewindToolSet();
        foreach (['rewind-root', 'rewind-middle', 'rewind-resumed', 'rewind-root'] as $scenario) {
            $logger = new RecordingDebugLogger();
            $values = [];
            $context = new AiContext(
                prompts: new CallbackTool(static function (int $value) use (&$values): int {
                    $values[] = $value;
                    return $value;
                }, name: 'sample'),
                options: ['client' => $this->client($scenario), 'debug_log' => $logger],
            );
            $context->addToolSet($toolSet);
            if ($scenario === 'rewind-resumed') {
                $context->resumeFromResponseId('r_prior');
            }
            $result = $context->task('Original rewind task.');
            self::assertSame('Rewind completed.', $result->summary);
            self::assertSame([1, 2], $values);
            self::assertSame(4, $logger->stats()->requests);
            self::assertSame(3, $logger->stats()->tool_calls);
            self::assertSame('r_3', $context->getResponseId());
            $events = array_values(array_filter(
                $logger->events,
                static fn (LogEvent $event): bool => $event->type === 'context_rewind',
            ));
            self::assertCount(1, $events);
            self::assertSame($scenario === 'rewind-middle' ? 'C2' : 'C1', $events[0]->context['checkpoint']);
            self::assertSame('r_2', $events[0]->context['from_response_id']);
            self::assertSame(1, $events[0]->context['rewinds']);
        }
    }

    public function testContextRewindRejectsUnknownAbandonedAndOverLimitCheckpoints(): void
    {
        // The fixture verifies all three errors, also when no logger is installed.
        foreach ([new RecordingDebugLogger(), null] as $logger) {
            $values = [];
            $options = ['client' => $this->client('rewind-errors')];
            if ($logger !== null) {
                $options['debug_log'] = $logger;
            }
            $context = new AiContext(
                prompts: new CallbackTool(static function (int $value) use (&$values): int {
                    $values[] = $value;
                    return $value;
                }, name: 'sample'),
                options: $options,
            );
            $context->addToolSet(new ContextRewindToolSet(maxRewinds: 1));
            self::assertSame('Rewind completed.', $context->task('Original rewind task.')->summary);
            self::assertSame([1], $values);
            self::assertSame('r_5', $context->getResponseId());
            if ($logger !== null) {
                self::assertSame(6, $logger->stats()->requests);
                self::assertSame(5, $logger->stats()->tool_calls);
                self::assertSame(3, $logger->stats()->retries);
            }
        }
    }

    public function testContextRewindIsUnlimitedByDefault(): void
    {
        $logger = new RecordingDebugLogger();
        $context = new AiContext(options: [
            'client' => $this->client('rewind-unlimited'),
            'debug_log' => $logger,
        ]);
        $context->addToolSet(new ContextRewindToolSet());

        self::assertSame('Rewind completed.', $context->task('Original rewind task.')->summary);
        self::assertSame('r_6', $context->getResponseId());
        self::assertSame(7, $logger->stats()->requests);
        self::assertSame(6, $logger->stats()->tool_calls);
        $events = array_values(array_filter(
            $logger->events,
            static fn (LogEvent $event): bool => $event->type === 'context_rewind',
        ));
        self::assertCount(6, $events);
        self::assertSame(6, $events[5]->context['rewinds']);
    }

    public function testContextRewindDoesNotResetCallbackRoundLimit(): void
    {
        $logger = new RecordingDebugLogger();
        $values = [];
        $context = new AiContext(
            prompts: new CallbackTool(static function (int $value) use (&$values): int {
                $values[] = $value;
                return $value;
            }, name: 'sample'),
            options: [
                'client' => $this->client('rewind-limit'),
                'debug_log' => $logger,
                'max_callback_rounds' => 3,
            ],
        );
        $context->addToolSet(new ContextRewindToolSet());
        $this->expectException(\Phore\AiHarness\ToolType\CallbackRoundLimitException::class);
        try {
            $context->task('Original rewind task.');
        } finally {
            self::assertSame([1, 2], $values);
            self::assertSame(4, $logger->stats()->requests);
            self::assertSame(3, $logger->stats()->tool_calls);
            self::assertNull($context->getResponseId());
        }
    }

    public function testTaskCancellationGuardPreventsCallbackExecution(): void
    {
        $calls = 0;
        $checks = 0;
        $ai = (new PhoreAi($this->client('finish-repeat')))->with(
            new CallbackTool(static function (int $value) use (&$calls): int {
                $calls++;
                return $value;
            }, name: 'sample'),
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Task cancelled');
        try {
            $ai->runTask(beforeRequest: static function () use (&$checks): void {
                if (++$checks >= 2) {
                    throw new \RuntimeException('Task cancelled');
                }
            });
        } finally {
            self::assertSame(0, $calls);
        }
    }

    public function testCorrectsExplicitRecoverableCallsAndAggregatesEveryRound(): void
    {
        $scenario = 'retry';
        $logger = new RecordingDebugLogger();
        $values = [];
        $ai = (new PhoreAi($this->client($scenario)))->withLogger($logger)->with(new CallbackTool(
            static function (int $value) use (&$values): int {
                if ($value === 0) {
                    throw new RecoverableToolException('Value must be positive.');
                }
                $values[] = $value;
                return $value;
            }, name: 'sample',
        ));
        self::assertSame("First line\nSecond line", $ai->run());
        self::assertSame([7], $values);
        $stats = $logger->stats();
        self::assertSame(3, $stats->requests);
        self::assertSame(2, $stats->tool_calls);
        self::assertSame(1, $stats->errors);
        self::assertSame(1, $stats->retries);
        self::assertSame(30, $stats->tokens_in);
        self::assertSame(6, $stats->tokens_out);
        self::assertSame(36, $stats->tokens_total);
        self::assertGreaterThanOrEqual($stats->duration_api + $stats->duration_tools, $stats->duration_total);
        self::assertCount(2, array_filter($logger->events, fn ($event) => $event->type === 'tool_start'));
        self::assertCount(2, array_filter($logger->events, fn ($event) => $event->type === 'tool_end'));
    }

    public function testTwoFailedCallsCauseOnlyOneRetryRequest(): void
    {
        $logger = new RecordingDebugLogger();
        (new PhoreAi($this->client('two-errors')))->withLogger($logger)->with(
            new CallbackTool(static function (int $value): int { throw new RecoverableToolException('Correct the value.'); }, name: 'sample'),
        )->run();
        self::assertSame(2, $logger->stats()->errors);
        self::assertSame(1, $logger->stats()->retries);
    }

    public function testWithoutLoggingInvalidCallStillThrowsImmediately(): void
    {
        $this->expectException(\JsonException::class);
        (new PhoreAi($this->client('invalid-json')))->with(
            new CallbackTool(static function (int $value): int { throw new RecoverableToolException('Correct the value.'); }, name: 'sample'),
        )->run();
    }

    public function testLimitDoesNotExecuteASixthRoundAndEmitsFailedSummary(): void
    {
        $logger = new RecordingDebugLogger();
        try {
            (new PhoreAi($this->client('limit')))->withMaxCallbackRounds(5)->withLogger($logger)->with(
                new CallbackTool(static function (int $value): int { throw new RecoverableToolException('Correct the value.'); }, name: 'sample'),
            )->run();
            self::fail('Expected round-limit exception.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('round limit', $error->getMessage());
        }
        self::assertSame('failed', $logger->stats()->status);
        self::assertSame(5, $logger->stats()->tool_calls);
        self::assertSame(6, $logger->stats()->requests);
    }

    public function testUnlimitedAndExactConfiguredRoundLimitAllowFinalResponse(): void
    {
        foreach ([null, 8] as $limit) {
            $logger = new RecordingDebugLogger();
            $ai = (new PhoreAi($this->client('limit')))->withLogger($logger);
            if ($limit !== null) {
                $ai = $ai->withMaxCallbackRounds($limit);
            }
            $ai = $ai->with(new CallbackTool(static fn (int $value): int => $value, name: 'sample'));

            self::assertSame("First line\nSecond line", $ai->run());
            self::assertSame(8, $logger->stats()->tool_calls);
            self::assertSame(9, $logger->stats()->requests);
        }
    }

    public function testOrdinaryExceptionIsFatalWithLoggingAndDoesNotLeakItsMessage(): void
    {
        $logger = new RecordingDebugLogger();
        $original = new \RuntimeException('secret credential: do-not-log');
        try {
            (new PhoreAi($this->client('business')))->withLogger($logger)->with(new CallbackTool(
                static function (int $value) use ($original): int { throw $original; }, name: 'sample',
            ))->run();
            self::fail('Expected ordinary exception.');
        } catch (\RuntimeException $error) {
            self::assertSame($original, $error);
        }
        self::assertSame(0, $logger->stats()->retries);
        self::assertSame(1, $logger->stats()->requests);
        self::assertStringNotContainsString('do-not-log', json_encode($logger->events));
    }

    public static function fatalArgumentScenarios(): array
    {
        return [['invalid-json', \JsonException::class], ['binding', \TypeError::class], ['named', \Error::class]];
    }

    #[DataProvider('fatalArgumentScenarios')]
    public function testArgumentErrorsRemainFatalWithLogging(string $scenario, string $errorClass): void
    {
        $logger = new RecordingDebugLogger();
        $caught = null;
        try {
            (new PhoreAi($this->client($scenario)))->withLogger($logger)->with(
                new CallbackTool(static fn (int $value): int => $value, name: 'sample'),
            )->run();
        } catch (\Throwable $error) {
            $caught = $error;
        }
        self::assertInstanceOf($errorClass, $caught);
        self::assertSame(0, $logger->stats()->retries);
        self::assertSame(1, $logger->stats()->requests);
        self::assertSame('failed', $logger->stats()->status);
    }

    public function testInternalErrorIsNotRetriedAndIsRethrownUnchanged(): void
    {
        $logger = new RecordingDebugLogger();
        $original = new \Error('Internal error');
        try {
            (new PhoreAi($this->client('internal')))->withLogger($logger)->with(new CallbackTool(
                static function (int $value) use ($original): int { throw $original; }, name: 'sample',
            ))->run();
            self::fail('Expected internal error.');
        } catch (\Error $error) {
            self::assertSame($original, $error);
        }
        self::assertSame(0, $logger->stats()->retries);
        self::assertSame(1, $logger->stats()->errors);
        self::assertSame('failed', $logger->stats()->status);
    }

    public function testTaskErrorIsRethrownUnchangedWithoutRetry(): void
    {
        $logger = new RecordingDebugLogger();
        $original = new TaskErrorException('missing', '', 'value', 'fixture', 'cannot proceed');
        try {
            (new PhoreAi($this->client('task')))->withLogger($logger)->with(new CallbackTool(
                static function (int $value) use ($original): int { throw $original; }, name: 'sample',
            ))->run();
            self::fail('Expected task error.');
        } catch (TaskErrorException $error) {
            self::assertSame($original, $error);
        }
        self::assertSame(0, $logger->stats()->retries);
        self::assertSame(1, $logger->stats()->errors);
    }

    public function testSerializationFailureDoesNotRepeatCallback(): void
    {
        $logger = new RecordingDebugLogger();
        $calls = 0;
        try {
            (new PhoreAi($this->client('serialize')))->withLogger($logger)->with(new CallbackTool(
                static function (int $value) use (&$calls): float { $calls++; return INF; }, name: 'sample',
            ))->run();
            self::fail('Expected serialization failure.');
        } catch (\JsonException) {
        }
        self::assertSame(1, $calls);
        self::assertSame(0, $logger->stats()->retries);
        self::assertSame('failed', $logger->stats()->status);
    }

    public function testTransportFailureIsNotRetried(): void
    {
        $logger = new RecordingDebugLogger();
        try {
            (new PhoreAi($this->client('transport')))->withLogger($logger)->run();
            self::fail('Expected transport failure.');
        } catch (AiRequestException) {
        }
        self::assertSame(1, $logger->stats()->requests);
        self::assertSame(0, $logger->stats()->retries);
        self::assertSame('failed', $logger->stats()->status);

        // Nur der Output-Limit-Abbruch ist retrybar; keine Endlosschleife bei zu kleinem Budget.
        foreach (['output-limit-exhausted' => 3, 'output-limit-filter' => 1] as $scenario => $requests) {
            $logger = new RecordingDebugLogger();
            $calls = 0;
            $ai = (new PhoreAi($this->client($scenario)))
                ->withLogger($logger)
                ->withResponseOptions(maxOutputTokens: 128)
                ->with(new CallbackTool(static function (int $value) use (&$calls): int {
                    $calls++;
                    return $value;
                }, name: 'sample'));
            try {
                $ai->runTask();
                self::fail('Expected response failure: ' . $scenario);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString(
                    $scenario === 'output-limit-exhausted' ? 'max_output_tokens after 2 retries' : 'content_filter',
                    $error->getMessage(),
                );
            }
            self::assertSame(0, $calls);
            self::assertNull($ai->getLastResponseId());
            self::assertSame($requests, $logger->stats()->requests);
            self::assertSame($requests - 1, $logger->stats()->retries);
            self::assertSame('failed', $logger->stats()->status);
        }
    }

    public function testStructAndArrayFunctionsEmitOneSummaryAfterHydration(): void
    {
        foreach (['struct', 'array'] as $scenario) {
            $logger = new RecordingDebugLogger();
            $options = ['client' => $this->client($scenario), 'debug_log' => $logger];
            $result = $scenario === 'struct' ? phore_ai_struct('test', DebugValue::class, $options)
                : phore_ai_struct_array('test', DebugValue::class, $options);
            self::assertSame(7, ($scenario === 'struct' ? $result : $result[0])->value);
            self::assertSame('ok', $logger->stats()->status);
        }
    }

    public function testHydrationPreparationFailureStillProducesOneFailedSummary(): void
    {
        $logger = new RecordingDebugLogger();
        try {
            (new PhoreAi($this->client('text')))->withLogger($logger)->runCasted('MissingDebugClass');
            self::fail('Expected missing class exception.');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame('failed', $logger->stats()->status);
        self::assertSame(0, $logger->stats()->requests);
    }

    public function testInvalidStructuredOutputIsReportedAsFailed(): void
    {
        $logger = new RecordingDebugLogger();
        try {
            phore_ai_struct('test', DebugValue::class, ['client' => $this->client('invalid-struct'), 'debug_log' => $logger]);
            self::fail('Expected invalid JSON.');
        } catch (\JsonException) {
        }
        self::assertSame('failed', $logger->stats()->status);
    }

    public function testImageUsesJsonAndFileUsesStreamingWithLogging(): void
    {
        $logger = new RecordingDebugLogger();
        $image = phore_ai_image('test', ['client' => $this->client('image'), 'debug_log' => $logger]);
        self::assertSame('image-bytes', $image->data);
        self::assertSame('ok', $logger->stats()->status);
        $file = tempnam(sys_get_temp_dir(), 'harness-debug-');
        try {
            file_put_contents($file, 'original');
            $logger = new RecordingDebugLogger();
            phore_ai_edit_file('test', $file, options: ['client' => $this->client('file'), 'debug_log' => $logger]);
            self::assertSame('updated', file_get_contents($file));
            self::assertSame(1, $logger->stats()->tool_calls);
            self::assertSame(2, $logger->stats()->requests);
        } finally {
            unlink($file);
        }
    }

    public function testTextFunctionAndMissingUsage(): void
    {
        $logger = new RecordingDebugLogger();
        self::assertSame("First line\nSecond line", phore_ai_text('test', ['client' => $this->client('no-usage'), 'debug_log' => $logger]));
        self::assertNull($logger->stats()->tokens_total);
    }

    public function testTrueCreatesConsoleLoggerAndInvalidOptionsFailBeforeClientConstruction(): void
    {
        $ai = Toolkit::createAi(['client' => $this->client('mode'), 'debug_log' => true]);
        self::assertInstanceOf(ConsoleLogger::class, (new \ReflectionProperty($ai, 'logger'))->getValue($ai));
        foreach ([null, 1, 'yes', [], new \stdClass()] as $invalid) {
            try {
                Toolkit::createAi(['client' => 'invalid-dsn', 'debug_log' => $invalid]);
                self::fail('Expected invalid debug_log exception.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('debug_log', $error->getMessage());
            }
        }
    }
}
