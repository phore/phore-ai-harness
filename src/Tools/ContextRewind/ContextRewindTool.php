<?php

declare(strict_types=1);

namespace Phore\AiHarness\Tools\ContextRewind;

use InvalidArgumentException;
use LogicException;
use Phore\AiHarness\Task\TaskRuntime;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\TaskRuntimeTool;

/** @internal Stable tool definition; the callback is bound to a fresh task runtime. */
final readonly class ContextRewindTool extends CallbackTool implements TaskRuntimeTool
{
    public const NAME = 'context_rewind';

    public function __construct(private ?int $maxRewinds)
    {
        if ($maxRewinds !== null && $maxRewinds < 1) {
            throw new InvalidArgumentException('Context rewind maxRewinds must be positive or null.');
        }

        parent::__construct(
            static function (string $checkpoint, string $summary): string {
                throw new LogicException('Context rewind requires an active task runtime.');
            },
            name: self::NAME,
            description: 'Discard temporary context after a completed research, inspection or correction step. '
                . 'Developer messages "Context checkpoint: C1", "Context checkpoint: C2", etc. mark '
                . 'the input of each request in this task. C1 is the current task_start; ignore markers '
                . 'from earlier tasks. Choose a checkpoint on the current path before the temporary work. '
                . 'Supply a concise cumulative summary of findings, sources, completed actions, '
                . 'errors and remaining work; include relevant earlier rewind summaries. '
                . 'Rewind keeps external changes and costs; never repeat already completed actions. '
                . 'Call alone, after receiving the results of relevant tool calls. '
                . 'Resume the original task using the retained summary.'
                . ($maxRewinds === null ? '' : ' Maximum accepted rewinds: ' . $maxRewinds . '.'),
            singleCall: true,
        );
    }

    public function createRuntime(): TaskRuntime
    {
        return new ContextRewindRuntime($this->maxRewinds, $this->description);
    }
}
