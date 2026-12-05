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
            description: 'Discard temporary context after completed work. Choose a current-path "Context checkpoint: Cn" before that work (C1 = task_start); ignore earlier tasks. '
                . 'Summarize findings, sources, actions, errors and remaining work, including earlier summaries. '
                . 'External changes/costs remain; do not repeat actions. Call alone after tool results, then resume.'
                . ($maxRewinds === null ? '' : ' Maximum accepted rewinds: ' . $maxRewinds . '.'),
            singleCall: true,
        );
    }

    public function createRuntime(): TaskRuntime
    {
        return new ContextRewindRuntime($this->maxRewinds, $this->description);
    }
}
