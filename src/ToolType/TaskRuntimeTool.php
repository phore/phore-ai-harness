<?php

declare(strict_types=1);

namespace Phore\AiHarness\ToolType;

use Phore\AiHarness\Task\TaskRuntime;

/** @internal Opt-in tool configuration for the task loop, not other run modes. */
interface TaskRuntimeTool extends ToolType
{
    /** Create fresh runtime state for each task invocation. */
    public function createRuntime(): TaskRuntime;
}
