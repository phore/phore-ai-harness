<?php

declare(strict_types=1);

namespace Phore\AiHarness\Task;

use Closure;
use Phore\AiHarness\Client\AiResponse;
use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\Logging\RunContext;
use Phore\AiHarness\Result\TaskResultType;
use Phore\AiHarness\ToolType\RecoverableToolException;

/** @internal State belongs to one task invocation, not the conversation. */
final class TaskCompletion
{
    // Der bisherige interne Tool-Name bleibt für Task-Aufträge reserviert.
    public const TOOL_NAME = 'finish_task';
    public const SCHEMA_NAME = 'TaskResultType';
    public const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'status' => [
                'type' => 'string',
                'enum' => ['completed', 'partial', 'blocked'],
                'description' => 'Actual task outcome after all permitted work and validations.',
            ],
            'summary' => [
                'type' => 'string',
                'description' => 'Actual results in the user language.',
            ],
            'blockers' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Concrete obstacles preventing further execution, '
                    . 'not merely unfinished work; empty only for completed.',
            ],
        ],
        'required' => ['status', 'summary', 'blockers'],
        'additionalProperties' => false,
    ];
    public const INSTRUCTIONS = 'Complete all permitted work and validations before returning the final JSON result. '
        . 'Continue using tools until no permitted work remains. '
        . 'Never stop after completing only a subtask while more work is executable. '
        . 'Use completed only for fully completed work; use partial or blocked only when no permitted work remains. '
        . 'Unfinished work is not a blocker. Report only blockers that actually prevent further execution. '
        . 'Intermediate text does not end this task. Do not return the final result while tool calls remain.';
    private const MAX_CONTINUATIONS = 3;

    public ?TaskResultType $result = null;

    private ?Closure $beforeRequest;
    private int $continuations = 0;
    private bool $singleCallMode = false;
    /** @var array<string, true> */
    private array $seenCalls = [];

    public function __construct(?callable $beforeRequest)
    {
        $this->beforeRequest = $beforeRequest === null ? null : Closure::fromCallable($beforeRequest);
    }

    /** Accept only an explicit, semantically valid final result without open callbacks. */
    public function acceptFinal(AiResponse $response): bool
    {
        try {
            $value = json_decode($response->getOutputText(), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (!$value instanceof \stdClass || count(get_object_vars($value)) !== 3
            || !is_string($value->status ?? null)
            || !in_array($value->status, ['completed', 'partial', 'blocked'], true)
            || !is_string($value->summary ?? null) || trim($value->summary) === ''
            || !is_array($value->blockers ?? null) || !array_is_list($value->blockers)) {
            return false;
        }
        foreach ($value->blockers as $blocker) {
            if (!is_string($blocker) || trim($blocker) === '') {
                return false;
            }
        }
        if (($value->status === 'completed') !== ($value->blockers === [])) {
            return false;
        }

        $this->result = new TaskResultType($value->status, $value->summary, $value->blockers);
        return true;
    }

    /** Cancellation or application budget checks may throw before requests and callbacks. */
    public function checkActive(): void
    {
        if ($this->beforeRequest !== null) {
            ($this->beforeRequest)();
        }
    }

    public function requiresSingleCallMode(): bool
    {
        return $this->singleCallMode;
    }

    /** @param list<string> $names */
    public function rejectBatch(array $names): RecoverableToolException
    {
        $reason = 'Task callback batch rejected; no callbacks were executed: ' . implode(', ', $names) . '.';
        if ($this->singleCallMode) {
            throw new TaskCompletionException($reason . ' Provider violated single-call mode.');
        }
        $this->singleCallMode = true;

        return new RecoverableToolException($reason . ' Call one tool at a time.');
    }

    /**
     * Record progress and return false for an explicitly reported tool failure.
     * A scalar false can be a valid result, but does not count as progress.
     */
    public function recordToolOutcome(string $name, string $arguments, string|array $output): bool
    {
        if (is_string($output)) {
            $text = ltrim($output);
            $result = str_starts_with($text, '{') ? json_decode($text, true) : null;
            if (is_array($result) && ($result['ok'] ?? null) === false) {
                return false;
            }
            if (trim($text) === 'false') {
                return true;
            }
        }
        $decoded = json_decode($arguments, true, 512, JSON_THROW_ON_ERROR);
        ksort($decoded);
        $fingerprint = hash('sha256', $name . "\0" . Toolkit::jsonEncode($decoded));
        if (!isset($this->seenCalls[$fingerprint])) {
            $this->seenCalls[$fingerprint] = true;
            $this->continuations = 0;
        }

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function continuationInput(string $responseId, ?RunContext $context): array
    {
        if ($this->continuations >= self::MAX_CONTINUATIONS) {
            throw new TaskCompletionException(
                'Task stopped after ' . self::MAX_CONTINUATIONS
                . ' automatic continuations without new successful tool calls; valid final task result missing at ' . $responseId . '.',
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
                'text' => 'Continue this unfinished task or return a valid final JSON result if no permitted work remains.',
            ]],
        ]];
    }

    /** Log progress, but never duplicate the accepted final result as commentary. */
    public function logResponse(AiResponse $response, ?RunContext $context): void
    {
        if ($context === null) {
            return;
        }
        $output = $response->body['output'] ?? null;
        if (!is_array($output) || $output === []) {
            $text = $response->getOutputText();
            if ($this->result === null && trim($text) !== '') {
                $context->emit('commentary', ['response_id' => $response->getId()], $text, 'info');
            }
            return;
        }
        foreach ($output as $item) {
            if (!is_array($item) || ($item['type'] ?? null) !== 'message'
                || ($item['role'] ?? 'assistant') !== 'assistant'
                || ($this->result !== null && ($item['phase'] ?? null) !== 'commentary')) {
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
