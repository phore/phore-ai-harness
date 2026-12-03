<?php

declare(strict_types=1);

namespace Phore\AiHarness\Tools\ContextRewind;

use Phore\AiHarness\Client\AiRequest;
use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\Logging\RunContext;
use Phore\AiHarness\Task\TaskRuntime;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\RecoverableToolException;

/** @internal Checkpoints belong exclusively to one running task and its active branch. */
final class ContextRewindRuntime implements TaskRuntime
{
    private const MAX_SUMMARY_BYTES = 16_384;

    private int $sequence = 0;
    private int $rewinds = 0;
    private readonly CallbackTool $tool;

    /** @var array<string, array{parent: ?string, input: list<array<string, mixed>>}> */
    private array $checkpoints = [];

    /** @var array{checkpoint: string, summary: string}|null */
    private ?array $pending = null;

    public function __construct(private readonly ?int $maxRewinds, string $description)
    {
        $this->tool = new CallbackTool(
            [$this, 'rewind'],
            name: ContextRewindTool::NAME,
            description: $description,
            singleCall: true,
        );
    }

    public function getTool(): CallbackTool
    {
        return $this->tool;
    }

    public function prepareRequest(AiRequest $request): AiRequest
    {
        // Ein Checkpoint umfasst den Parent und den vollständigen Input dieser Runde,
        // damit auch Tool-Ergebnisse des Parents bei einem Rewind gültig bleiben.
        $id = 'C' . ++$this->sequence;
        $input = is_array($request->input) ? $request->input : (
            $request->input === '' ? [] : [['role' => 'user', 'content' => $request->input]]
        );
        $this->checkpoints[$id] = ['parent' => $request->previousResponseId, 'input' => $input];

        return $request->withFollowUp([...$input, [
            'role' => 'developer',
            'content' => [['type' => 'input_text', 'text' => 'Context checkpoint: ' . $id]],
        ]], $request->previousResponseId);
    }

    /**
     * Schedule a context rewind after the callback returns.
     *
     * @param string $checkpoint A current-task marker (C1, C2, ...) or task_start.
     * @param string $summary Concise cumulative results, sources, side effects and remaining work.
     * @return string JSON success; the next request is redirected instead of sending this output.
     * @throws RecoverableToolException For an unknown checkpoint, invalid summary or exhausted limit.
     */
    public function rewind(string $checkpoint, string $summary): string
    {
        $checkpoint = $checkpoint === 'task_start' ? 'C1' : $checkpoint;
        if (!isset($this->checkpoints[$checkpoint])) {
            throw new RecoverableToolException(
                'Context checkpoint ' . $checkpoint . ' is not on the active path of this task.',
            );
        }
        if ($this->maxRewinds !== null && $this->rewinds >= $this->maxRewinds) {
            throw new RecoverableToolException(
                'Context rewind limit (' . $this->maxRewinds . ') reached; continue without rewinding.',
            );
        }
        $summary = trim($summary);
        if ($summary === '' || strlen($summary) > self::MAX_SUMMARY_BYTES) {
            throw new RecoverableToolException(
                'Context rewind summary must contain 1 to ' . self::MAX_SUMMARY_BYTES . ' bytes.',
            );
        }

        $this->pending = ['checkpoint' => $checkpoint, 'summary' => $summary];

        return Toolkit::jsonEncode(['ok' => true, 'checkpoint' => $checkpoint]);
    }

    public function afterCallbacks(AiRequest $request, ?RunContext $context): AiRequest
    {
        if ($this->pending === null) {
            return $request;
        }

        $checkpoint = $this->pending['checkpoint'];
        $summary = $this->pending['summary'];
        $this->pending = null;
        $target = $this->checkpoints[$checkpoint];

        // Verlassene Branches können nicht erneut ausgewählt werden. Der Zielmarker
        // bleibt für wiederholte Rewinds verfügbar; die Nummerierung läuft weiter.
        $discard = false;
        foreach (array_keys($this->checkpoints) as $id) {
            if ($discard) {
                unset($this->checkpoints[$id]);
            }
            if ($id === $checkpoint) {
                $discard = true;
            }
        }

        ++$this->rewinds;
        $context?->emit('context_rewind', [
            'checkpoint' => $checkpoint,
            'from_response_id' => $request->previousResponseId,
            'target_response_id' => $target['parent'],
            'rewinds' => $this->rewinds,
            'summary_bytes' => strlen($summary),
        ], 'Context rewound to ' . $checkpoint . '.', 'info');

        // Der Rewind-Call gehört zum verlassenen Branch. Nur die ursprünglichen
        // Ziel-Inputs und die Summary als Assistant-Text an den Parent senden.
        return $request->withFollowUp([...$target['input'], [
            'role' => 'assistant',
            'phase' => 'commentary',
            'content' => 'Context rewind to ' . $checkpoint
                . ". Results of discarded work (external changes remain):\n" . $summary,
        ]], $target['parent']);
    }
}
