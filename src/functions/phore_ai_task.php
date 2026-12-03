<?php

declare(strict_types=1);

use Phore\AiHarness\AiContext;
use Phore\AiHarness\Context\AiContextRegistry;
use Phore\AiHarness\PromptType\PromptType;
use Phore\AiHarness\Result\TaskResultType;
use Phore\AiHarness\Task\TaskCompletionException;
use Phore\AiHarness\ToolType\ToolType;

/**
 * Execute a tool-based task until the model returns a valid structured result.
 *
 * The result reports completed, partial or blocked work. Use ai_context to
 * retain the conversation for later operations. Provider and tool errors
 * propagate; missing explicit completion raises TaskCompletionException.
 *
 * @param string|PromptType|ToolType|array $prompts Task, sources and tools.
 * @param array<string, mixed> $options Common options, including ai_context and debug_log.
 * @param callable(): void|null $beforeRequest Cancellation/budget guard.
 * @return TaskResultType Status, summary and unresolved blockers.
 * @throws TaskCompletionException If the completion contract is not satisfied.
 * @example $result = phore_ai_task('Verify all sources.', options: ['ai_context' => 'review']);
 * @see AiContext::task()
 */
function phore_ai_task(
    string|PromptType|ToolType|array $prompts,
    array $options = [],
    ?callable $beforeRequest = null,
): TaskResultType {
    return AiContextRegistry::resolve($options)->task($prompts, $options, $beforeRequest);
}
