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
            'summary' => [
                'type' => 'string',
                'description' => 'Final response in the user language.',
            ],
        ],
        'required' => ['summary'],
        'additionalProperties' => false,
    ];
    public const INSTRUCTIONS = 'You are an assistant running in an automated environment. '
        . 'Use the available tools to inspect and modify files and complete the requested task.';
    private const MAX_CONTINUATIONS = 3;

    public ?TaskResultType $result = null;

    private ?Closure $beforeRequest;
    private int $continuations = 0;
    private bool $singleCallMode = false;
    /** @var array<string, true> */
    private array $seenCalls = [];

    public function __construct(?callable $beforeRequest, public readonly ?TaskRuntime $runtime = null)
    {
        $this->beforeRequest = $beforeRequest === null ? null : Closure::fromCallable($beforeRequest);
    }

    /** Accept only a valid final response without open callbacks. */
    public function acceptFinal(AiResponse $response): bool
    {
        try {
            $value = json_decode($response->getOutputText(), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (!$value instanceof \stdClass || count(get_object_vars($value)) !== 1
            || !is_string($value->summary ?? null) || trim($value->summary) === '') {
            return false;
        }

        $this->result = new TaskResultType($value->summary);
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
        ], 'Requesting valid final response.', 'info');
        // Kein erneuter User-Auftrag und keine Wiederholung des gesamten Inputs.
        return [[
            'role' => 'developer',
            'content' => [[
                'type' => 'input_text',
                'text' => 'Use the available tools as needed and return your final response in the required format.',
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
