# phore-ai-harness

PHP helpers for the OpenAI Responses API: typed results, multi-step
conversations, tool calls, text/file/DTO edits, image generation and audio
transcription. PHP >= 8.5; schema generation, validation and hydration via
phore/schema.

- [AI Usage Info](.ai-usage-info.md): concise API and example index.
- [Context API](docs/ai-context.md): state, prompts, options and edit contracts.
- [AI content](docs/ai-content.md), [AI filesystem](docs/ai-filesystem.md),
  [struct patches](docs/struct-patch.md): specialized APIs.

## Quick start: functions first

```bash
composer require phore/ai-harness
```

With Composer autoloading and configured credentials:

```php
echo phore_ai_text('Summarize the project status.', ['model' => 'gpt-5-mini']);
```

### API credentials

The default Keystore reads OpenAI credentials from the environment or
`/var/run/secrets/open_ai`. Configure a different path before the first call:

```php
use Phore\AiHarness\Keystore\Keystore;

Keystore::instance()->addKeyFromFile('/run/secrets/open_ai');
```

No custom client required. Existing clients retain their original credentials.

### Convenience functions

| Function | Result |
|---|---|
| `phore_ai_text()` | Generated or edited string |
| `phore_ai_do()` | Work step; boolean success |
| `phore_ai_choice()` / `phore_ai_choices()` | One or multiple values |
| `phore_ai_yes_no()` | Boolean, optionally null |
| `phore_ai_rank()` / `phore_ai_score()` | Sorted values / score 0–1 |
| `phore_ai_struct()` / `phore_ai_struct_array()` | New DTO / DTO list |
| `phore_ai_edit_struct()` | Patched DTO copy |
| `phore_ai_image()` | ImageResultType |
| `phore_ai_speech_to_text()` | Transcript |
| `phore_ai_edit_file()` | Edits explicit files |
| `get_last_ai_request()` / `get_last_ai_response()` | Latest request / response |
| `get_ai_usage_stats()` | Process-wide usage and estimated cost |

Use global helpers for independent requests. Attach source files directly:

```php
use Phore\AiHarness\PromptType\FilePrompt;

$summary = phore_ai_text([
    'Summarize the file in three bullets.',
    FilePrompt::fromFile('/path/to/File.pdf'),
]);
```

[Example 01](examples/01-basic-functions.php).

### Speech-to-text

```php
$text = phore_ai_speech_to_text($audioBytes, 'webm');
```

Completed recording, raw bytes (not base64), max. 25 MB. Formats include
WebM, MP4/M4A, Ogg, WAV, MP3 and FLAC. Default: `gpt-transcribe`.
Optional named arguments: `model`, `prompt`, `client`. No conversation.

## When several requests belong together

Global helpers share state through the same `options['ai_context']` string.
A typo selects a new context. Prefer one `AiContext` for repeated operations:

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\FilePrompt;
use Phore\AiHarness\ToolType\WebAccessTool;

$context = new AiContext(prompts: [
    FilePrompt::fromFile('/path/to/article.pdf'),
    new WebAccessTool(),
]);
$context->do('Verify the claims against current web sources.', throw: true);
$context->setCheckpoint('verified');
$correct = $context->yesNo('Are the central claims correct?');
$summary = $context->text('Summarize necessary corrections.');
```

Prepared prompts and tools share the conversation cursor. `do()` performs
work without a text result; `throw: true` raises DoException on failure.
[Example 02](examples/02-context.php) compares both APIs; subsequent examples
use AiContext. Replace illustrative file paths with real inputs.

### State, checkpoints and sessions

- `setCheckpoint()` / `rollback()`: save/restore the cursor and applied
  skill catalog state, not the collection itself, file writes, tool side
  effects or cost.
- `clone $context`: independent cursor/checkpoint branch; external
  dependencies and toolset objects remain shared.
- `exportState()` / `importState()`: persist across PHP requests.

```php
session_start();

$context = new AiContext(prompts: [new WebAccessTool()]);
if (isset($_SESSION['ai_state'])) {
    $context->importState($_SESSION['ai_state']);
}
$answer = $context->text($userMessage);
$_SESSION['ai_state'] = $context->exportState();
```

Export includes provider/cursor metadata, checkpoints and applied catalog
fingerprints, not prompts, skill files, tools, client or model. Rebuild the
matching setup before import. Provider/setup mismatches fail by default;
`ResumeOptions::ON_MISMATCH_RESTART` explicitly starts fresh.
Import is not configuration migration. Provider retention limits resume.

### Resume a single response ID

```php
use Phore\AiHarness\PromptType\DeveloperPrompt;

$context = new AiContext(
    prompts: [new DeveloperPrompt('You assist a source code editor.')],
    options: ['model' => 'gpt-5-mini'],
);
$context->text('Initialize the editor context.');
$baseId = $context->getResponseId();

// Next HTTP request: rebuild the same configuration.
$context = new AiContext(
    prompts: [new DeveloperPrompt('You assist a source code editor.')],
    options: ['model' => 'gpt-5-mini'],
);
$context->resumeFromResponseId($baseId);
$suggestion = $context->text('Complete this expression: const value =');
$latestId = $context->getResponseId();
```

- Chat: return the latest response ID with each answer, resend with the next
  message. No transcript needs to be stored or resent.
- Independent suggestions: reuse the same base ID. Null starts a new root.
- Authorize IDs for the current user/scope; an ID is not an authorization
  token. Raw-ID resume clears checkpoints and queued sources, reuses
  developer history and does not validate the setup hash.
- Use export/import for checkpoints, setup validation and catalog fingerprint.
  Rebuild matching developer rules, tools and skills in either mode.
- Provider storage: OpenAI default (`store: true`), normally 30 days,
  subject to data retention settings and context limits. Storage ≠ caching.

[Example 16](examples/16-chat-resume-conversation.php) simulates the JSON
roundtrip. [Signed conversation IDs](docs/ai-context.md#signierte-conversation-ids-für-http-clients).

### Persistent developer rules and operation instructions

| Prompt | Transport | Lifetime |
|---|---|---|
| Prepared `DeveloperPrompt` | `input`, role developer | Once at root; retained in chained history |
| Later `DeveloperPrompt` | New developer message | Persistent rule update |
| `AiInstruction` | Top-level `instructions` | Current operation, resent each tool round; prepared instances apply each operation |
| `SystemPrompt` / `DefaultSystemPrompt` | Top-level `instructions` | Deprecated, operation-scoped |

```php
use Phore\AiHarness\PromptType\AiInstruction;
use Phore\AiHarness\PromptType\DeveloperPrompt;

$context = new AiContext(prompts: [
    new DeveloperPrompt('You assist a source code editor. Explain changes concisely.'),
]);
$first = $context->text('Explain HTTP caching.');
$second = $context->text([
    new AiInstruction('Use exactly one sentence for this answer.'),
    'Summarize that explanation.',
]);
$third = $context->text('Explain the trade-offs in more detail.');
```

`DeveloperPrompt`: cacheable persistent rules and field definitions.
`AiInstruction`: optional compact trusted dynamic values only (mode, policy,
output parameters), recommended max. 200–300 characters/request. Resent on
each tool round; uncached input on GPT-6.2+. Above 300 characters, warn the
developer/user about cost and latency; ask whether intentional or prefer a
cacheable `DeveloperPrompt`. No enforced character limit.

Use user/source prompts for tasks and data; load skills on demand. New roots
without explicit rules receive `DefaultDeveloperPrompt` once. Tool results
and skill bodies never become developer messages.

Keep initial developer messages, tools and their order stable. Output format
and reasoning changes can alter the provider prefix; the generic harness does
not translate these into model-specific `configuration_update` items.
Response chaining reduces HTTP payload repetition, not context or all input
charges. Cache hits remain provider-dependent.

**Migration:** replace durable `SystemPrompt` with `DeveloperPrompt`, temporary
guidance with `AiInstruction`. Start new conversations; v1 state cannot be
imported as v2. Rebuild identical setup before import.

[Conversation state](https://developers.openai.com/api/docs/guides/conversation-state),
[prefix stability](https://developers.openai.com/api/docs/guides/keep-prefix-unchanged),
[prompt caching](https://developers.openai.com/api/docs/guides/prompt-caching).

### Preferred: prompts from files

```php
use Phore\AiHarness\PromptType\PromptFile;

$context = new AiContext(prompts: [
    new PromptFile(__DIR__ . '/prompts/review.prompt.md'),
]);
$result = $context->text('Run the review.');
```

`PromptFile` defines the prompt; `FilePrompt` attaches source material.
Frontmatter supports `description`, ordered `extends`, `references`,
`requires_aliases`. Paths resolve relative to the declaring file.
Data prompts (`TextPrompt`, `FilePrompt`, `ImagePrompt`, `AudioPrompt`,
`StructPrompt`) default to `allowInstructions: false`; references require
explicit `allow_instructions: true` to supply instructions.
[Frontmatter format and resolved request](examples/frontmatter-prompt/README.md).

## Typed results and edits

### Simple typed decisions

```php
$tag = $context->choice('Which tag fits?', ['news', 'guide', 'review']);
$tags = $context->choices(null, ['news', 'guide', 'review'], min: 1, max: 2);
$ready = $context->yesNo('Is the draft ready?', allowNull: true);
$ranking = $context->rank('Rank by relevance.', ['news', 'guide', 'review']);
$score = $context->score('How well does the draft fit the audience?');
```

Null prompt uses the method's default. Choices accept lists or value =>
description maps; `choices()` also accepts `selected` in options.
`yesNo()` and `score()` allow explicit uncertainty with `allowNull: true`;
otherwise an undetermined result raises TaskErrorException.
[Example 03](examples/03-simple-types.php).

### Structured results

```php
final readonly class Article
{
    public function __construct(public string $title, public string $summary) {}
}

$article = $context->struct('Generate an article proposal.', Article::class);
$edited = $context->struct('Shorten only the title.', $article);
$articles = $context->structArray('Generate three proposals.', Article::class);
```

Class name = generation; object = JSON Patch. Original stays unchanged,
schema/hash/patch checks apply, no full-rewrite fallback. Prepared tools are
available; tools passed directly to an object-patch call are not supported.
DTO list may be empty. See [struct patches](docs/struct-patch.md) for
`addressing`, `expected_hash`, `dry_run`, `return_patch` and errors;
[example 06](examples/06-internet-search-struct.php) combines web search and DTOs.

### Targeted text and file edits

```php
$edited = $context->text('Correct spelling.', input: 'Welcome to our practce.');
$summary = $context->file(
    'Correct spelling in both files.',
    ['/path/to/intro.md', '/path/to/contact.md'],
);
```

A set string (including empty) is an edit target; null generates text.
`file()` takes paths to UTF-8 text files, not contents. Missing files can be created in
existing directories; unreadable files fail. `output_class` optionally
returns a typed operation report instead of a string.

Both edit types use exact search/replacement pairs against the original
snapshot. `search: null` is a full rewrite, the sole edit for that target.
A failed file remains unchanged; valid edits to other files can succeed.
No cross-file transaction. Partial errors: `FileEditException::$files`.
[Full edit contracts](docs/ai-context.md).

<a id="edit-text-and-return-a-separate-reply"></a>
<a id="edit-multiple-texts-and-return-a-structured-report"></a>
<a id="edit-multiple-texts-while-chatting"></a>

### Editable text inputs: edit and return a separate result

```php
use Phore\AiHarness\PromptType\EditableTextPrompt;

$draft = new EditableTextPrompt('Welcome to our practce.', alias: 'draft');
$message = phore_ai_text(['Correct draft and explain the change.', $draft]);
echo $message;                       // Explanation
echo $draft->getContent();           // Expected: Welcome to our practice.
echo $draft->getOriginalContent();   // Welcome to our practce.
```

For the edited string alone, use `phore_ai_text(..., ['input' => $string])`.
For independent edits and a separate reply, flag or DTO, use editable inputs
with `text()`, `do()` or `struct()`. Tools are registered automatically;
each target is identified by its unique alias. No filesystem access.

Multiple targets can be edited in one request. A DTO report can describe
completed and pending edits without duplicating text. The report is
model-generated; inspect `hasChanges()` and `getContent()` for actual
changes. Applied edits survive provider/structured-response failures.

Keep input objects for follow-ups. Prepare them on a context or pass
additional inputs in a running conversation's prompt array.
`setContent()` and `reset()` support application-managed undo.
Persist contents separately from response ID/state across PHP requests.
[Example 17](examples/17-text-edit-tool.php) shows chat, one-shot, boolean
and typed-report variants.

### Image generation

```php
$image = $context->image('Create a simple rocket icon.', [
    'size' => '1024x1024',
    'output_format' => 'png',
    'quality' => 'medium',
    'background' => 'transparent',
]);
$image->saveToFile('/path/to/rocket.png');
```

Returns ImageResultType; no automatic file write. An explicitly supplied
ImageGenerationTool keeps its own generation settings.

## Tools and callbacks

Prepare tools in `AiContext` or pass them in a one-shot prompt array.
Built-in tools: WebAccessTool, FileSearchTool, CodeInterpreterTool,
ImageGenerationTool, ComputerUseTool, McpTool, LocalShellTool, CallbackTool,
TaskErrorTool. TaskErrorTool stops work when required information is missing
or contradictory. [MCP configuration](examples/07-mcp-tool.php).

### Callbacks and `do()`

```php
use Phore\AiHarness\ToolType\CallbackTool;

$context = new AiContext(prompts: [
    new CallbackTool(
        static fn (string $customerId): array => ['customerId' => $customerId, 'status' => 'active'],
        name: 'load_customer',
    ),
]);
$context->do('Load customer C-1001 and retain the facts.', throw: true);
$status = $context->text('What is the customer status?');
```

<a id="multimodal-callback-results"></a>

PHP callable signature/PHPDoc supplies the schema. Callback return formats:

| Type | Tool result |
|---|---|
| String | Text, including Markdown or already encoded JSON |
| Array / DTO | JSON |
| AiImage / ImagePrompt | Visual input |
| MultiPrompt | Non-empty list of text, images or files |

`MultiPrompt` is a callback result, not a regular input. Set instructions
and optional alias per image; embedded data remains untrusted by default.
Images require a vision-capable model; function-tool audio output unsupported.
[Example 05](examples/05-callback-tool.php) accepts optional desktop/mobile
screenshots; [example 04](examples/04-do.php) shows a work step and follow-ups.

Only RecoverableToolException returns retryable tool feedback. Other
callback exceptions and argument decoding/validation/binding failures
propagate. `max_callback_rounds` limits the rounds per invocation.

### Toolsets

Implement AiToolSet to group related ToolType instances. Register through
`addToolSet()`; inspect using `hasToolSet()` and `getToolSet()`.
One instance per concrete class per context. The same instance can be shared;
context clones share those objects. Export does not serialize toolsets.
[Example 13](examples/13-tool-set.php).

### Final response text and tool return formats

`AiResponse::getOutputText()` selects final_answer assistant text, otherwise
legacy assistant text without a phase. Commentary, reasoning and tool items
are excluded; nonempty structured output takes precedence over output_text.
Raw response and stream events stay available. Check completion separately.

### Agent Skills

```php
$context = new AiContext();
$context->skills()->addDirectory(__DIR__ . '/.agents/skills');
echo $context->text('Use the relevant skill to complete this task.');
```

One mutable SkillCollection per context. Recursive discovery via
`addDirectory()`, single paths/wildcards via `add()`; unique skill names.
Alternatively register a SkillCollection via `addToolSet()`.
`initialLoad: true` in options loads the full SKILL.md once at root as
user context. Other bodies load on demand; references/assets are readable.
Catalog (name, description, policy) is a DeveloperPrompt at root; changes
append one replacement on the next call. Unchanged catalogs are not resent.

Generic tools: skill_list, skill_load, skill_list_references,
skill_read_reference, skill_list_assets, skill_read_asset, skill_list_scripts.
Reads are restricted to the corresponding skill directories.
Reference/asset pagination: offset 0, maxBytes 32768 by default (4–65536);
both required in strict tool schema. Follow nextOffset until null.
Response: path, encoding, content, offset, totalBytes, nextOffset.
Offsets count source bytes, UTF-8 boundaries preserved; decode each binary
page before concatenating. Whole file max. 1 MiB. SKILL.md is not paginated.
Direct `Skill::readFile($path)` returns full content by default; explicit
offset/maxBytes activates range reads (null maxBytes = remaining content).

**Execution disabled by default.** Enable only for trusted skills:

```php
$context->skills()->addDirectory(
    __DIR__ . '/trusted-skills',
    options: ['allowExec' => true, 'execTimeout' => 60],
);
```

skill_exec can run any executable under registered skills' bin/ and scripts/.
PHP-process permissions, **no sandbox**; no shell interpolation.
Returns exitCode, stdout, stderr; output limit 1 MiB. Positive execTimeout
in seconds (default 30); timeout terminates the process and throws
RuntimeException. Reference/asset access does not require execution.

Debug logs show skill names on catalog change and concise load/read/exec
events (status, relative path, exit code), not file contents, arguments or
stdout/stderr. Registry lookup returns the same collection; import requires
matching setup including skills. [Example 15](examples/15-skills.php).

### AI file system

```php
use Phore\AiHarness\FileSystem\AiFileSystem;
use Phore\AiHarness\FileSystem\FileSystemPolicy;

$context = new AiContext();
$fileSystem = new AiFileSystem(
    '/srv/website',
    context: $context,
    id: 'website',
    policy: new FileSystemPolicy(
        ignore: ['.git/*', 'vendor/*'],
        searchable: ['docs/*'],
        editable: ['docs/*'],
        creatable: ['docs/generated/*'],
        deletable: ['docs/generated/*'],
        movable: ['docs/drafts/*', 'docs/generated/*'],
    ),
);
$context->do('Correct spelling in docs/contact.md.', throw: true);
$changes = $fileSystem->getChangeSet();
```

- One optional root plus explicit files; multiple roots require separate
  instances/IDs. Without context the filesystem creates its own.
- Default policy: search/edit only. Explicit create/delete/move permissions;
  empty allowlist denies, '*' permits within boundary; ignore takes
  precedence. Moves require both paths and never overwrite.
- Files are discovered/read on demand and edited in place. Hooks validate
  mutations; failing after-hook rolls back the mutation.
- ChangeSet returns old/new contents, status and paths as FileChange DTOs;
  resetChangeSet starts a new tracking interval, not a new revision history.
- Revision history: MemoryRevisionStore by default; SqliteRevisionStore
  for persistence. Both retain content and existence.

[Filesystem API](docs/ai-filesystem.md), [example 14](examples/14-ai-file-system.php).

### Optional Browserless / Chromium tools

Optional driver and explicit toolset registration; no browser dependency in
the core. Bounded screenshots, DOM, CSS and console inspection.
[Browser README](src/Tools/Browser/README.md).

<a id="reasoning-options"></a>

## Runtime options

Constructor defaults can be overridden per call. AiOptions is an optional
typed equivalent to the options array.

| Option | Value / default |
|---|---|
| client | Configured client or default credentials |
| model | Provider model ID |
| reasoning | ['effort' => 'low']; null omits parameter; supported fields model-dependent |
| timeout / connect_timeout | Seconds |
| max_output_tokens | Positive integer; null/omitted = provider limit |
| max_callback_rounds | Positive integer, including correction rounds; null/omitted = unlimited |
| compaction_threshold | Absolute token count, optional |
| debug_log | false, true or LoggerInterface |

### Automatic context compaction

```php
use Phore\AiHarness\PhoreAi;

PhoreAi::setDefaultCompactionThreshold(100_000);
$context = new AiContext(options: ['compaction_threshold' => 150_000]);
$result = $context->text('Review the project.');
$result = $context->text('Continue the review.', options: ['compaction_threshold' => null]);
```

Precedence: per-call > context > global. Positive absolute token threshold;
null disables for the selected scope. Library default: disabled. Native
server-side compaction condenses history, not losslessly; choose below
model context limit with input/output headroom. Unsupported model or invalid
threshold causes provider error. Not a hard token/cost limit.
[Context options](docs/ai-context.md#optionen-modelle-und-provider-kontext),
[OpenAI compaction](https://developers.openai.com/api/docs/guides/compaction).

## Optional debug logging

```php
$context = new AiContext(options: ['debug_log' => true]);
$result = $context->text('Explain the status.');
```

False: no logging/non-streaming default. True: STDERR.
Custom LoggerInterface::log(LogEvent $event): void receives structured
events. Invalid values (including null) fail before request.
PhoreAi::withLogger() is immutable; null disables it.

With logger, text/structured requests and callback follow-ups stream; images
do not. Return values/STDOUT unaffected. Console: model-prefixed lines,
tool statuses/durations; warnings red unless NO_COLOR. Redacts tool arguments
and known credential patterns before custom loggers, results as byte counts,
no raw exception messages.

Only RecoverableToolException is retryable, irrespective of logging mode.
Round limit includes clarification/correction tools; exceeding it raises
CallbackRoundLimitException. Task, transport, auth, local PHP and serialization
errors are not retried. Follow-up instructions/tools/schemas stay intact.

Final RunStatistics (also preparation/hydration errors):
status, requests, tool_calls, errors, retries, tokens_in, tokens_out,
tokens_total, tokens_cached (reads), tokens_uncached, tokens_cache_write,
tokens_cache_write_30m, tokens_cache_write_12h, duration_total, duration_api,
duration_tools. Durations in monotonic seconds; missing usage null/n/a.
Input includes reads/writes; no double counting.

## Global usage and estimated cost

All OpenAiClient instances accumulate usage automatically, independent of
logging, including helper/facade calls, streaming, images, callback follow-ups
and AiRequestSpooler.

```php
phore_ai_text('First task');
phore_ai_text('Second task', ['model' => 'gpt-5-nano']);

$stats = get_ai_usage_stats();
print_r($stats); // Totals and models, keyed by response model.
```

| Field | Semantics |
|---|---|
| requests | Client attempts incl. setup failures; every tool follow-up is a request |
| errors | Failed attempts, HTTP errors, failed/incomplete/cancelled responses, stream callback aborts; once/request |
| pendingRequests | In-progress attempts |
| inputTokens | uncachedInputTokens + cachedInputTokens + cacheWriteTokens |
| cachedInputTokens | Billed cache reads |
| cacheWrite30mTokens / cacheWrite12hTokens | Reported TTL subsets |
| cacheHitRate | Total reads / total input; 0–1, null without input |
| outputTokens | Includes reasoning |
| missingUsageRequests | Requests without reported usage |
| unpricedRequests | Missing/blank model names |
| fallbackRequests | Unknown named models using fallback rates |
| knownCostUsd | Priced subtotal incl. fallbacks |
| totalCostUsd | Null if pending/missing usage or unknown prices prevent full estimate |

Local tool/hydration/spooler callback failures after successful API response
are not API errors. `get_last_ai_response()?->getUsage()` reports only the
last provider round, not the full operation. Response model takes precedence,
requested model is fallback. Model rows include pricingSource and
pricesPerMillionTokensUsd. Write rates replace regular input: 1.25× (30m or
missing TTL), 2.5× (12h); absent writes = 0 when input is reported.
Snapshot reads do not clear counters; process-local PHP runtime only
(PHP-FPM request, CLI or long-lived worker). Rollback/clone do not reset usage.
No network price lookup or automatic console output.

`Phore\AiHarness\Usage\CostEstimator` uses a price snapshot checked on 2026-11-25;
Prices for the current GPT-6 family were rechecked on 2026-12-01.
Sources: [OpenAI pricing](https://developers.openai.com/api/docs/pricing)
(including specialized model configurations, GPT-6.1 Terra and GPT-6 Luna),
[GPT-6.2 Astra](https://developers.openai.com/api/docs/models/gpt-6.2-astra),
[GPT-6.2 Sol](https://developers.openai.com/api/docs/models/gpt-6.2-sol),
[GPT-6.1 Terra](https://developers.openai.com/api/docs/models/gpt-6.1-terra),
[GPT-6 Luna](https://developers.openai.com/api/docs/models/gpt-6-luna),
[GPT-5.5](https://developers.openai.com/api/docs/models/gpt-5.5),
[GPT-5.5 Pro](https://developers.openai.com/api/docs/models/gpt-5.5-pro),
[GPT-5.4](https://developers.openai.com/api/docs/models/gpt-5.4),
[Mini](https://developers.openai.com/api/docs/models/gpt-5.4-mini),
[Nano](https://developers.openai.com/api/docs/models/gpt-5.4-nano),
[GPT-5.2](https://developers.openai.com/api/docs/models/gpt-5.2),
[GPT-4.1](https://developers.openai.com/api/docs/models/gpt-4.1) and
[GPT-5](https://developers.openai.com/api/docs/models/gpt-5).

| Model | Input USD/1M | Cached input USD/1M | Output USD/1M |
|---|---:|---:|---:|
| chat-latest | 5 | 0.5 | 30 |
| gpt-4.1 | 2 | 0.5 | 8 |
| gpt-5.2 | 1.75 | 0.175 | 14 |
| gpt-5.3-codex | 1.75 | 0.175 | 14 |
| gpt-5.4 | 2.5 | 0.25 | 15 |
| gpt-5.4-mini | 0.75 | 0.075 | 4.5 |
| gpt-5.4-nano | 0.2 | 0.02 | 1.25 |
| gpt-5.5 | 10 | 1 | 45 |
| gpt-5.5-pro | 30 | no discount | 180 |
| gpt-5.6-cyber | 12.5 | 1.25 | 75 |
| gpt-5.6-luna | 0.4 | 0.04 | 1.8 |
| gpt-5.6-sol | 8 | 0.8 | 30 |
| gpt-5.6-terra | 4 | 0.4 | 18 |
| gpt-6-cyber | 20 | 2 | 100 |
| gpt-6-rosalind | 10 | 1 | 50 |
| gpt-6-sol | 4 | 0.4 | 15 |
| gpt-6.1-terra | 2 | 0.1 | 7.5 |
| gpt-6.2-astra | 16 | 0.8 | 60 |
| gpt-6.2-sol | 4 | 0.2 | 15 |
| gpt-6.2-astra-law | 8 | 0.4 | 40 |
| gpt-6.2-astra-healthcare | 8 | 0.4 | 40 |
| gpt-6.2-sol-healthcare | 2 | 0.1 | 10 |
| gpt-6-astra | 20 | 2 | 75 |
| gpt-6.1-sol | 4 | 0.2 | 15 |
| gpt-6-luna | 0.2 | 0.02 | 0.75 |
| gpt-5 | 1.25 | 0.125 | 10 |
| gpt-5-mini | 0.25 | 0.025 | 2 |
| gpt-5-nano | 0.05 | 0.005 | 0.40 |

GPT-6.2 Astra/Sol, GPT-6 Astra/Sol/Luna, GPT-6.1 Sol/Terra, GPT-5.6
Sol/Terra/Luna and GPT-5.5 deliberately use their higher long-context standard
rates even for short requests. Other named entries use published standard rates.
These are budgeting estimates, not exact billing. For GPT-6.2 Astra/Sol,
GPT-6.1 Terra and GPT-6 Luna, OpenAI applies long-context rates to the entire
request when input exceeds 272,000 tokens (including cached input). Input and
cached input rates double; output rates increase by 50%. The estimator does
not switch rates at this threshold. The current flagship model IDs and
short-context Standard rates are:

| Model | Input USD/1M | Cached input USD/1M | Output USD/1M |
|---|---:|---:|---:|
| gpt-6.2-astra | 8 | 0.4 | 40 |
| gpt-6.2-sol | 2 | 0.1 | 10 |
| gpt-6.1-terra | 1 | 0.05 | 5 |
| gpt-6-luna | 0.1 | 0.01 | 0.5 |

Terra and Luna retain their existing model IDs; they are not named GPT-6.2.
The specialized GPT-6.2 Law and Healthcare entries use published Standard
promotional prices, available at least through 2026-12-31. Specialized models
may require additional provider access; promotional prices can change.
Fast and Ultrafast are not priced by the estimator. For GPT-6.2 Astra/Sol,
Ultrafast costs three times the corresponding Standard rate through 2027-02-28,
then six times that rate starting 2027-03-01 (Pacific time).

Resolution order: explicit model/override, dated snapshot, then case-insensitive
regex matching of complete name segments separated by `- _ . / :`.
Unknown `mini` models use the highest input/output rates among listed mini models
(currently 0.75 / 4.50); unknown `nano` models use 0.20 / 1.25.
Premium segments (`pro|max|ultra|opus|astra`) take precedence over mini/nano.
All other unknown names, including future higher model versions, use at least
40 / 180 USD per million input/output tokens: the component-wise upper envelope
of GPT-6 Astra long-context Fast input and GPT-5.5 Pro output.
Fallbacks assume **no cache discount** and can rise with higher custom rates;
lower overrides never reduce the built-in fallback floor. Exact overrides still win.
`pricingSource` is `exact`, `snapshot`, `mini-fallback`, `nano-fallback`,
`highest-fallback` or `unknown`; `exact` describes name matching, not invoice accuracy.

Pass overrides in USD per million tokens to price additional models or use
updated/custom rates; the resulting snapshot is recalculated from accumulated tokens:

```php
$estimator = new \Phore\AiHarness\Usage\CostEstimator([
    'my-model' => ['input' => 1.0, 'cachedInput' => 0.1, 'output' => 5.0],
]);
$stats = get_ai_usage_stats($estimator);
```

These are rough token-cost estimates, not invoices: hosted tool fees, separate
image/audio generation charges, storage, taxes, service tiers and long-context
surcharges beyond the conservative rates above are excluded. No network pricing lookup or automatic console output
takes place. Only counters are retained, not prompts or response history.

## Bind a context to a domain object

AiContextTrait exposes the high-level API with an ai_ prefix. Bind once
with ai_set_context(), prepare via ai_prepare(), or let the first call
create a context lazily. Cannot replace a bound context. Checkpoints, state,
response ID and content queries share that cursor.
[Example 09](examples/09-context-trait.php).

## AI content objects

```php
use Phore\AiHarness\Content\AiDocumentFactory;

$factory = new AiDocumentFactory();
$document = $factory->fromFile(
    '/path/to/lebenslauf.pdf',
    description: 'Applicant attachment.',
    id: 'cv',
    aliases: ['resume', 'application document'],
);
$isCv = $document->ai_yes_no('Is cv a CV?');
$text = $document->extractText();
```

Use AiDocument as the base abstraction; select AiText, AiMarkdown,
AiFrontMatter, AiCode, AiImage, AiAudio or AiVideo only for specialized APIs.
Factory fromFile resolves extensions; fromRaw accepts bytes plus type/MIME
or known filename. Explicit type wins. register() adds/overrides type
mappings. Markdown YAML frontmatter is detected automatically;
headerSchema accepts ClassSchema or PHP class name for guidance/validation.

Immutable unique ID (generated if omitted; explicit IDs unique per context),
nonunique aliases and optional instructions. IDs/aliases are trusted metadata.
Content remains data, not developer or operation instructions.

getContentById(): exact lookup without AI. queryContent(): AI selects
registered IDs; result set supports iteration, all(), first(), getById(),
query() (refines subset), getContext(), withContext(). withContext() clones
a supplied conversation branch and attaches content at the next request;
null creates a fresh context. AiImage::resizedToFit() uses GD when needed.

[Content API](docs/ai-content.md),
[factory](examples/10-ai-content.php),
[frontmatter](examples/11-front-matter.php),
[content queries](examples/12-content-query.php).
