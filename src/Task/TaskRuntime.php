<?php

declare(strict_types=1);

namespace Phore\AiHarness\Task;

use Phore\AiHarness\Client\AiRequest;
use Phore\AiHarness\Logging\RunContext;
use Phore\AiHarness\ToolType\CallbackTool;

/** @internal Per-task extension state; never share it across invocations. */
interface TaskRuntime
{
    /** Return the bound callback, including its provider-facing definition. */
    public function getTool(): CallbackTool;

    /** Prepare the actual request without issuing an additional provider call. */
    public function prepareRequest(AiRequest $request): AiRequest;

    /**
     * Optionally replace the next request after callback execution.
     * The runtime owns the validity of any substituted input and parent cursor.
     */
    public function afterCallbacks(AiRequest $request, ?RunContext $context): AiRequest;
}
