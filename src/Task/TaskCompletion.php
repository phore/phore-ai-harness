<?php

declare(strict_types=1);

namespace Phore\AiHarness\Task;

use Closure;
use Phore\AiHarness\Client\AiResponse;
use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\Logging\RunContext;
use Phore\AiHarness\Result\TaskResultType;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\RecoverableToolException;

/** @internal State belongs to one task invocation, not the conversation. */
final class TaskCompletion
{
    public const TOOL_NAME = 'finish_task';
    public const INSTRUCTIONS = 'Complete all permitted work and validations, then call finish_task alone. '
        . 'Use partial or blocked only when no permitted work remains. Text alone does not end this task.';
    private const MAX_CONTINUATIONS = 3;

    public readonly CallbackTool $tool;
    public ?TaskResultType $result = null;

    private ?Closure $beforeRequest;
    private int $continuations = 0;
    private int $rejectedFinishes = 0;
    /** @var array<string, true> */
    private array $seenCalls = [];

    public function __construct(?callable $beforeRequest)
    {
        $this->beforeRequest = $beforeRequest === null ? null : Closure::fromCallable($beforeRequest);
        $this->tool = new CallbackTool(
            /**
             * @param string $status completed, partial or blocked.
             * @param string $summary Actual results in the user's language.
             * @param string[] $blockers Unresolved work and reasons; empty for completed.
             */
            function (string $status, string $summary, array $blockers): string {
                if (!in_array($status, ['completed', 'partial', 'blocked'], true) || trim($summary) === '') {
                    throw $this->rejectFinish('Provide a valid status and a non-empty summary.');
                }
                if (!array_is_list($blockers)) {
                    throw $this->rejectFinish('Blockers must be a list of strings.');
                }
                foreach ($blockers as $blocker) {
                    if (!is_string($blocker) || trim($blocker) === '') {
                        throw $this->rejectFinish('Each blocker must describe unresolved work or its cause.');
                    }
                }
                if (($status === 'completed') !== ($blockers === [])) {
                    throw $this->rejectFinish('Completed requires no blockers; partial or blocked requires blockers.');
                }

                $this->result = new TaskResultType($status, $summary, $blockers);
                return 'Task finish accepted. No further work or tool calls.';
            },
            name: self::TOOL_NAME,
            description: 'Finish the current task only after all permitted work and validations. '
                . 'Use completed for fully completed work, partial for completed and unresolved work, '
                . 'or blocked when the task cannot proceed. List unresolved work and reasons. '
                . 'Call alone, never together with other tools.',
        );
    }

    /** Cancellation or application budget checks may throw before requests and callbacks. */
    public function checkActive(): void
    {
        if ($this->beforeRequest !== null) {
            ($this->beforeRequest)();
        }
    }

    public function rejectFinish(string $reason): RecoverableToolException
    {
        if (++$this->rejectedFinishes > self::MAX_CONTINUATIONS) {
            throw new TaskCompletionException('finish_task rejected repeatedly: ' . $reason);
        }

        return new RecoverableToolException($reason);
    }

    /** A novel successful callback is a progress heuristic, not proof of completed work. */
    public function observeTool(string $name, string $arguments, string|array $output): void
    {
        if ($name === self::TOOL_NAME
            || (is_string($output) && (str_starts_with(ltrim($output), '{"ok":false') || trim($output) === 'false'))) {
            return;
        }
        $decoded = json_decode($arguments, true, 512, JSON_THROW_ON_ERROR);
        ksort($decoded);
        $fingerprint = hash('sha256', $name . "\0" . Toolkit::jsonEncode($decoded));
        if (!isset($this->seenCalls[$fingerprint])) {
            $this->seenCalls[$fingerprint] = true;
            $this->continuations = 0;
        }
    }

    /** @return list<array<string, mixed>> */
    public function continuationInput(string $responseId, ?RunContext $context): array
    {
        if ($this->continuations >= self::MAX_CONTINUATIONS) {
            throw new TaskCompletionException(
                'Task stopped after ' . self::MAX_CONTINUATIONS
                . ' automatic continuations without new successful tool calls; finish_task missing at ' . $responseId . '.',
            );
        }
        $this->continuations++;
        $context?->emit('continuation', [
            'attempt' => $this->continuations,
            'limit' => self::MAX_CONTINUATIONS,
            'response_id' => $responseId,
        ], 'Continuing unfinished task.', 'info');
        // Kein erneuter User-Auftrag und keine Wiederholung des gesamten Inputs.
        return [[
            'role' => 'developer',
            'content' => [[
                'type' => 'input_text',
                'text' => 'Continue this unfinished task or call finish_task if no permitted work remains.',
            ]],
        ]];
    }

    /** Every assistant message before finish_task is intermediate, regardless of provider phase. */
    public function logResponse(AiResponse $response, ?RunContext $context): void
    {
        if ($context === null) {
            return;
        }
        $output = $response->body['output'] ?? null;
        if (!is_array($output) || $output === []) {
            $text = $response->getOutputText();
            if (trim($text) !== '') {
                $context->emit('commentary', ['response_id' => $response->getId()], $text, 'info');
            }
            return;
        }
        foreach ($output as $item) {
            if (!is_array($item) || ($item['type'] ?? null) !== 'message'
                || ($item['role'] ?? 'assistant') !== 'assistant') {
                continue;
            }
            $text = '';
            foreach (is_array($item['content'] ?? null) ? $item['content'] : [] as $block) {
                if (is_array($block) && ($block['type'] ?? null) === 'output_text'
                    && is_string($block['text'] ?? null)) {
                    $text .= $block['text'];
                }
            }
            if (trim($text) !== '') {
                $context->emit('commentary', [
                    'phase' => $item['phase'] ?? null,
                    'response_id' => $response->getId(),
                ], $text, 'info');
            }
        }
    }
}
