# Context Rewind

Optional model-controlled context reduction for multi-step tasks. Research,
screenshots and intermediate tool results can be replaced by a concise
summary without an extra summarization request.

## Enable

Register the tool set on the context before running a task. No registration
means no tool definition, checkpoints or marker tokens. The module has no
additional package dependencies.

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\Tools\ContextRewind\ContextRewindToolSet;
use Phore\AiHarness\ToolType\WebAccessTool;

$context = new AiContext(prompts: [new WebAccessTool()]);
$context->addToolSet(new ContextRewindToolSet());

$result = $context->task(
    'Find the relevant OpenAI documentation and report the verified API behavior.'
);

echo $result->summary;
```

The optional constructor argument `maxRewinds` defaults to null (unlimited).
Set a positive integer to enforce a per-task rewind limit. Without such a
limit, repeated rewinds can continue indefinitely unless the task finishes
or a task-level limit intervenes. Use `max_callback_rounds` or the
`beforeRequest` guard for execution budgets. Enable only on contexts where
the model may discard temporary context. Other run modes, including text
and structured output, never expose this tool.

## Model contract

Each request of the current task receives one short developer input message:

```text
Context checkpoint: C1
```

IDs increase monotonically within the task, including after a rewind. The
first marker, C1, is also addressable as task_start. A new task has its own
checkpoint namespace; previous task markers are not valid targets. No
checkpoint creation tool or extra checkpoint request is required.

The model calls context_rewind alone, after receiving the relevant results:

```json
{
    "checkpoint": "C1",
    "summary": "Verified behavior and source URLs; completed actions, errors and remaining work."
}
```

The summary must be nonempty and at most 16,384 UTF-8 bytes. Include any
relevant earlier rewind summaries when returning to an older checkpoint.
Do not repeat work that has already changed external state.

## Branch behavior

A checkpoint retains the parent response ID and the request's original
input. The next request after a rewind uses that parent ID and input,
with the model's summary appended as assistant commentary and a new
checkpoint marker. This retains the original task at C1 and any
function_call_output items needed by the selected parent. Their callbacks
are not executed again. The rewind call's own output is not sent to the
older parent: its call_id belongs to the abandoned branch.

Only checkpoints of the current path are accepted. A rewind invalidates
later checkpoints on the abandoned path, retains the selected checkpoint,
and does not reuse their IDs. Invalid targets, empty or oversized summaries,
and exhausted rewind limits return recoverable tool errors. The model
continues on its existing branch.

The rewind callback requires a separate callback batch so that its summary
is based on actual earlier tool results. The rewind itself does not issue
a separate provider request; it redirects the normal follow-up request.

## Limits and side effects

- Files, browser state, network operations and other external effects are
  **not** rolled back. The model must preserve successful actions in its
  summary; the harness cannot guarantee that the model never requests
  a duplicate operation.
- Request and callback limits, cancellation checks, usage and costs keep
  accumulating. The context's final response ID follows the new branch.
- Checkpoints are held in memory during the task and retain their input
  payloads, including images where applicable. Abandoned checkpoints are
  released. Checkpoints do not persist across separate task invocations.
- Rewind does not delete provider-stored responses or refund prior tokens.
  Savings depend on the discarded context, subsequent requests and caching.
- Enable debug_log for context_rewind events (target, response IDs, rewind
  count and summary size). Summary contents follow ordinary callback logging
  and redaction rules.

The provider must retain response IDs and support continuation from an
earlier response. See the [OpenAI conversation state guide](https://developers.openai.com/api/docs/guides/conversation-state).
