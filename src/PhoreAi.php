<?php

declare(strict_types=1);

namespace Phore\AiHarness;

use InvalidArgumentException;
use JsonException;
use Phore\AiHarness\Client\AiRequest;
use Phore\AiHarness\Client\AiResponse;
use Phore\AiHarness\Client\OpenAiClient;
use Phore\AiHarness\Client\OpenAI\OpenAiPromptTypeConverter;
use Phore\AiHarness\Client\OpenAI\OpenAiPromptToContentConverter;
use Phore\AiHarness\Content\AiImage;
use Phore\AiHarness\Helper\DataUrl;
use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\Keystore\Keystore;
use Phore\AiHarness\Logging\LoggerInterface;
use Phore\AiHarness\Logging\RunContext;
use Phore\AiHarness\Logging\Redactor;
use Phore\AiHarness\OutputFormat\FileOutput;
use Phore\AiHarness\OutputFormat\ImageOutput;
use Phore\AiHarness\OutputFormat\OutputFormat;
use Phore\AiHarness\OutputFormat\StructOutput;
use Phore\AiHarness\OutputFormat\StructPatchOutput;
use Phore\AiHarness\OutputFormat\TextOutput;
use Phore\AiHarness\PromptType\ImagePrompt;
use Phore\AiHarness\PromptType\MultiPrompt;
use Phore\AiHarness\PromptType\PromptType;
use Phore\AiHarness\Result\ImageResultType;
use Phore\AiHarness\Result\TaskResultType;
use Phore\AiHarness\Task\TaskCompletion;
use Phore\AiHarness\Task\TaskCompletionException;
use Phore\AiHarness\Task\TaskRuntime;
use Phore\AiHarness\ToolType\CallbackRoundLimitException;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\ImageGenerationTool;
use Phore\AiHarness\ToolType\RecoverableToolException;
use Phore\AiHarness\ToolType\TaskRuntimeTool;
use Phore\AiHarness\ToolType\ToolType;
use Phore\Schema\Generator\JsonSchema\JsonSchemaCompatibility;
use Phore\Schema\Generator\JsonSchema\JsonSchemaGeneratorOptions;
use Phore\Schema\Parser\SchemaParser;

final class PhoreAi
{
    /** @deprecated Use an explicit max_callback_rounds option instead; retained for source compatibility. */
    public const MAX_CALLBACK_ROUNDS = 5;

    private const MAX_OUTPUT_TOKEN_RETRIES = 2;

    private OpenAiClient $openAiClient;
    /** @var list<array{name:string, initialLoad:bool}> */
    private array $skillCatalog = [];
    private bool $announceSkillCatalog = true;

    /** @var array<string, mixed>|null */
    private ?array $reasoning = ['effort' => 'low'];
    private array $responseOptions = [];
    private ?int $maxCallbackRounds = null;
    private static ?int $defaultCompactionThreshold = null;
    private int|null|false $compactionThreshold = false;

    public function __construct(OpenAiClient|string|null $client = null, private string $model = 'gpt-5.4-mini', private ?LoggerInterface $logger = null)
    {
        $client ??= 'openai:';

        if ($client instanceof OpenAiClient) {
            $this->openAiClient = $client;
            return;
        }

        $this->openAiClient = $this->createClientFromDsn($client);
    }

    /**
     * Supply metadata for concise skill lifecycle logging.
     * Used by AiContext; it never adds instructions or tools itself.
     *
     * @param list<array{name:string, initialLoad:bool}> $skills
     * @param bool $announce Whether to emit the catalog and eager-load events.
     * @return self A new configured facade.
     * @example $ai = $ai->withSkillCatalog([['name' => 'pdf-tools', 'initialLoad' => false]]);
     * @see \Phore\AiHarness\Skill\SkillCollection::list()
     */
    public function withSkillCatalog(array $skills, bool $announce = true): self
    {
        return clone($this, ['skillCatalog' => $skills, 'announceSkillCatalog' => $announce]);
    }

    public function getOpenAiClient(): OpenAiClient
    {
        return $this->openAiClient;
    }

    public function withLogger(?LoggerInterface $logger): self
    {
        return clone($this, ['logger' => $logger]);
    }

    /**
     * Configures Responses API reasoning; null omits the parameter.
     *
     * @param array<string, mixed>|null $reasoning
     */
    public function withReasoning(?array $reasoning): self
    {
        return clone($this, ['reasoning' => $reasoning]);
    }

    /**
     * Configure an optional provider output-token limit.
     *
     * Null retains the provider's default output-token limit.
     *
     * @throws InvalidArgumentException For invalid token limits.
     * @example $ai = $ai->withResponseOptions(maxOutputTokens: 256);
     * @see AiOptions
     */
    public function withResponseOptions(
        ?int $maxOutputTokens = null,
    ): self {
        if ($maxOutputTokens !== null && $maxOutputTokens <= 0) {
            throw new InvalidArgumentException('max_output_tokens must be a positive integer.');
        }

        return clone($this, ['responseOptions' => array_filter([
            'max_output_tokens' => $maxOutputTokens,
        ], static fn (mixed $value): bool => $value !== null)]);
    }

    /**
     * Set a per-run callback round limit on a new facade; null is unlimited.
     * Each model response containing callback calls counts as one round,
     * including correction attempts. A final response after the last round
     * is allowed; further callbacks fail before execution.
     *
     * @param int|null $maxCallbackRounds Positive round limit or null.
     * @return self A configured clone; the original remains unchanged.
     * @throws InvalidArgumentException For a non-positive limit.
     * @example $ai = $ai->withMaxCallbackRounds(20);
     * @see AiOptions
     * @see CallbackRoundLimitException
     */
    public function withMaxCallbackRounds(?int $maxCallbackRounds): self
    {
        if ($maxCallbackRounds !== null && $maxCallbackRounds <= 0) {
            throw new InvalidArgumentException('max_callback_rounds must be a positive integer.');
        }

        return clone($this, ['maxCallbackRounds' => $maxCallbackRounds]);
    }

    /**
     * Set the process-local default auto-compaction threshold for subsequent AI
     * requests, including global helpers and contexts without an override.
     *
     * @param int|null $threshold Positive token threshold, or null to disable.
     * @throws InvalidArgumentException For a non-positive threshold.
     * @example PhoreAi::setDefaultCompactionThreshold(100_000);
     * @see withCompactionThreshold()
     */
    public static function setDefaultCompactionThreshold(?int $threshold): void
    {
        if ($threshold !== null && $threshold <= 0) {
            throw new InvalidArgumentException('compaction_threshold must be a positive integer or null.');
        }

        self::$defaultCompactionThreshold = $threshold;
    }

    /**
     * Configure provider-native auto-compaction on a new facade.
     *
     * @param int|null $threshold Positive token threshold, or null to disable even
     * when a process-local default is configured.
     * @return self A configured clone; the original remains unchanged.
     * @throws InvalidArgumentException For a non-positive threshold.
     * @example $ai = $ai->withCompactionThreshold(150_000);
     * @see AiOptions
     */
    public function withCompactionThreshold(?int $threshold): self
    {
        if ($threshold !== null && $threshold <= 0) {
            throw new InvalidArgumentException('compaction_threshold must be a positive integer or null.');
        }

        return clone($this, ['compactionThreshold' => $threshold]);
    }

    public function withModel(string $model): self
    {
        if ($model === '') {
            throw new InvalidArgumentException('Model must not be empty.');
        }

        return clone($this, [
            'model' => $model,
        ]);
    }

    private function createClientFromDsn(string $dsn): OpenAiClient
    {
        $prefix = 'openai:';
        if (!str_starts_with($dsn, $prefix)) {
            throw new InvalidArgumentException('Unsupported AI client DSN. Expected "openai:<apikey>".');
        }

        $apiKey = substr($dsn, strlen($prefix));
        if ($apiKey === '') {
            $apiKey = Keystore::instance()->getKey('open_ai');
        }

        return new OpenAiClient($apiKey);
    }


    /**
     * @var list<PromptType>
     */
    private array $prompts = [];

    /**
     * @var list<ToolType>
     */
    private array $tools = [];

    private ?OutputFormat $outputFormat = null;
    private ?string $previousResponseId = null;
    private ?string $lastResponseId = null;
    /** @var array<string, string>|null */
    private ?array $parentToolDefinitionHashes = null;
    /** @var array<string, string>|null */
    private ?array $lastToolDefinitionHashes = null;

    /**
     * Clone the request facade with a conversation parent, or null for a root.
     * The response must belong to the configured provider/project. This does
     * not guarantee cached input and does not modify the original facade.
     * Pass the matching tool definition hashes when the cursor state is known.
     *
     * @param array<string, string>|null $toolDefinitionHashes Known declarations at this cursor.
     * @example $request = $ai->withPreviousResponseId($responseId);
     * @see AiContext
     */
    public function withPreviousResponseId(?string $responseId, ?array $toolDefinitionHashes = null): self
    {
        return clone($this, [
            'previousResponseId' => $responseId,
            'lastResponseId' => null,
            'parentToolDefinitionHashes' => $responseId === null ? [] : $toolDefinitionHashes,
            'lastToolDefinitionHashes' => null,
        ]);
    }

    /**
     * Return the last completed callback loop's response ID for this facade.
     * Reset at each run; null means no resumable completion was produced.
     *
     * @example $responseId = $ai->getLastResponseId();
     * @see withPreviousResponseId()
     */
    public function getLastResponseId(): ?string
    {
        return $this->lastResponseId;
    }

    /**
     * @internal
     * @return array<string, string>|null
     */
    public function getLastToolDefinitionHashes(): ?array
    {
        return $this->lastResponseId === null ? null : $this->lastToolDefinitionHashes;
    }

    public function with(PromptType|ToolType ...$items): self
    {
        $prompts = [];
        $tools = [];

        foreach ($items as $item) {
            if ($item instanceof ToolType) {
                $tools[] = $item;
                continue;
            }

            $prompts[] = $item;
        }

        return clone($this, [
            'prompts' => $prompts,
            'tools' => $tools,
        ]);
    }

    public function withOutput(OutputFormat $outputFormat): self
    {
        return clone($this, [
            'outputFormat' => $outputFormat,
        ]);
    }

    /**
     * Sends the configured prompts to OpenAI and returns the response output text.
     *
     * @throws JsonException
     */
    public function run(): string
    {
        return $this->executeRun(fn (?RunContext $context) => $this->runInternal($context));
    }

    /**
     * Execute a task until a valid final response is returned.
     * Missing or invalid results trigger up to three automatic continuations without
     * novel successful callbacks. Ordered callback batches stop on reported errors.
     * The final response ID is resumable without a separate acknowledgement.
     * Other run modes are unchanged.
     *
     * @param callable(): void|null $beforeRequest Cancellation/budget guard before requests and callbacks.
     * @return TaskResultType Final response text.
     * @throws TaskCompletionException If the completion contract is not satisfied.
     * @throws InvalidArgumentException For a reserved tool name or separate output format.
     * @example $result = $ai->with(new TextPrompt('Update the site.', allowInstructions: true))->runTask();
     * @see AiContext::task()
     */
    public function runTask(?callable $beforeRequest = null): TaskResultType
    {
        return $this->executeRun(function (?RunContext $context) use ($beforeRequest): TaskResultType {
            if ($this->outputFormat !== null) {
                throw new InvalidArgumentException('runTask() returns a TaskResultType and cannot use a separate output format.');
            }
            $completion = new TaskCompletion($beforeRequest, $this->createTaskRuntime());
            if (isset($this->callbackToolsByName($completion)[TaskCompletion::TOOL_NAME])) {
                throw new InvalidArgumentException('Reserved task callback tool name: ' . TaskCompletion::TOOL_NAME);
            }
            $this->runInternal($context, $completion);

            return $completion->result ?? throw new TaskCompletionException('Task ended without a valid final result.');
        });
    }

    private function runInternal(?RunContext $context = null, ?TaskCompletion $completion = null): string
    {
        $request = (new OpenAiPromptTypeConverter())->toAiRequest(
            $this->model,
            $this->prompts,
            includeDefaultInstructions: $this->previousResponseId === null,
        );
        if ($this->previousResponseId !== null) {
            $request = $request->withFollowUp($request->input, $this->previousResponseId);
        }
        $tools = $this->requestTools($completion);
        if ($tools !== []) {
            $request = $request->withTools(...$tools);
        }
        if ($completion !== null) {
            $callbackTools = $this->callbackToolsByName($completion);
            $singleCallNames = array_keys(array_filter(
                $callbackTools,
                static fn (CallbackTool $tool): bool => $tool->singleCall,
            ));
            $canBatch = count($callbackTools) > count($singleCallNames);
            $batchInstructions = $canBatch
                ? 'Plan tool calls before executing them. '
                    . 'Batch independent tool calls, including repeated calls to the same tool, and related edits. '
                    . 'Use separate model rounds when arguments depend on previous results or a tool must be called alone. '
                    . 'PHP executes callbacks sequentially in the order returned; order calls according to their side effects. '
                    . 'After a reported error, remaining calls in the batch are skipped. '
                    . 'Inspect all results, preserve successful work and retry only what remains.'
                : 'Call one tool at a time.';
            $batchInstructions .= ' Edit one file per response by default; batch across files only for small changes.'
                . ' Keep writes within the output budget; split large edits across responses.';
            if ($canBatch && $singleCallNames !== []) {
                $batchInstructions .= ' Call these tools alone in a separate response: '
                    . implode(', ', $singleCallNames) . '.';
            }
            $request = $request
                ->withInstructions(Toolkit::appendInstructions(
                    $request->instructions, TaskCompletion::INSTRUCTIONS . ' ' . $batchInstructions,
                ))
                ->withOutputSchema(TaskCompletion::SCHEMA_NAME, TaskCompletion::SCHEMA)
                ->withExtraBody(['parallel_tool_calls' => $canBatch]);
        }
        $request = $this->applyOutputFormat($request, $this->outputFormat);

        $response = $this->sendRequest($request, $context, completion: $completion);
        $response = $this->resolveCallbackToolCalls($request, $response, $context, $completion);
        $this->lastResponseId = $response->getId();

        return $response->getOutputText();
    }

    public function runImage(string $contentType = 'image/png'): ImageResultType
    {
        return $this->executeRun(fn (?RunContext $context) => $this->runImageInternal($contentType, $context));
    }

    private function runImageInternal(string $contentType = 'image/png', ?RunContext $context = null): ImageResultType
    {
        $instance = $this;
        if (!$this->hasTool(ImageGenerationTool::class)) {
            $instance = clone($this, [
                'tools' => [...$this->tools, new ImageGenerationTool(output_format: DataUrl::openAiImageOutputFormatFromContentType($contentType))],
            ]);
        }

        $request = (new OpenAiPromptTypeConverter())->toAiRequest(
            $instance->model,
            $instance->prompts,
            includeDefaultInstructions: $this->previousResponseId === null,
        );
        if ($this->previousResponseId !== null) {
            $request = $request->withFollowUp($request->input, $this->previousResponseId);
        }
        $tools = $instance->requestTools();
        if ($tools !== []) {
            $request = $request->withTools(...$tools);
        }

        $response = $instance->sendRequest($request, $context, false);
        $response = $instance->resolveCallbackToolCalls($request, $response, $context);
        $this->lastResponseId = $response->getId();
        $this->lastToolDefinitionHashes = $instance->lastToolDefinitionHashes;
        return $instance->openAiClient->buildImageResponse($response, $contentType);
    }

    /**
     * Runs the prompt with OpenAI structured output and hydrates the JSON response into the requested class.
     *
     * @template T of object
     * @param class-string<T> $outputClass
     * @return T
     * @throws JsonException
     */
    public function runCasted(string $outputClass): object
    {
        return $this->executeRun(fn (?RunContext $context) => $this->runCastedInternal($outputClass, $context));
    }

    private function runCastedInternal(string $outputClass, ?RunContext $context = null): object
    {
        if (!class_exists($outputClass)) {
            throw new InvalidArgumentException('Output class does not exist: ' . $outputClass);
        }

        $outputFormat = new StructOutput(
            $outputClass,
            jsonSchemaOptions: new JsonSchemaGeneratorOptions(JsonSchemaCompatibility::OpenAiStructuredOutput),
        );

        $instance = clone($this, ['outputFormat' => $outputFormat]);
        $output = $instance->runInternal($context);
        $this->lastResponseId = $instance->lastResponseId;
        $this->lastToolDefinitionHashes = $instance->lastToolDefinitionHashes;
        $data = Toolkit::decodeJsonOutput($output);

        /** @var T $object */
        $object = (new SchemaParser())->parseClass($outputClass)->hydrate($data);
        return $object;
    }

    /**
     * Runs the prompt with OpenAI structured output and hydrates a list of objects into the requested class.
     *
     * OpenAI structured output requires an object as root schema, so the model returns
     * `{ "items": [...] }` and this method hydrates each item in that list.
     *
     * @template T of object
     * @param class-string<T> $outputClass
     * @return list<T>
     * @throws JsonException
     */
    public function runCastedArray(string $outputClass): array
    {
        return $this->executeRun(fn (?RunContext $context) => $this->runCastedArrayInternal($outputClass, $context));
    }

    private function runCastedArrayInternal(string $outputClass, ?RunContext $context = null): array
    {
        if (!class_exists($outputClass)) {
            throw new InvalidArgumentException('Output class does not exist: ' . $outputClass);
        }

        $schemaParser = new SchemaParser();
        $classSchema = $schemaParser->parseClass($outputClass);
        $itemSchema = $classSchema
            ->toJsonSchema(new JsonSchemaGeneratorOptions(JsonSchemaCompatibility::OpenAiStructuredOutput))
            ->toArray();

        $request = (new OpenAiPromptTypeConverter())->toAiRequest(
            $this->model,
            $this->prompts,
            includeDefaultInstructions: $this->previousResponseId === null,
        );
        if ($this->previousResponseId !== null) {
            $request = $request->withFollowUp($request->input, $this->previousResponseId);
        }
        $tools = $this->requestTools();
        if ($tools !== []) {
            $request = $request->withTools(...$tools);
        }

        $request = $request->withOutputSchema(
            substr(Toolkit::schemaName($outputClass) . 'List', 0, 64),
            [
                'type' => 'object',
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'items' => $itemSchema,
                    ],
                ],
                'required' => ['items'],
                'additionalProperties' => false,
            ],
            'Return the result as an object with an items array. Each item must match the requested PHP class schema.',
        );

        $response = $this->sendRequest($request, $context);
        $response = $this->resolveCallbackToolCalls($request, $response, $context);
        $this->lastResponseId = $response->getId();
        $data = Toolkit::decodeJsonOutputValue($response->getOutputText());
        $items = is_array($data) && array_is_list($data) ? $data : (is_array($data) ? ($data['items'] ?? null) : null);

        if (!is_array($items) || !array_is_list($items)) {
            throw new InvalidArgumentException('Expected structured array output as a list or as an object with list property "items".');
        }

        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Expected every structured array item to be an object.');
            }

            /** @var T $object */
            $object = $classSchema->hydrate($item);
            $result[] = $object;
        }

        return $result;
    }

    private function resolveCallbackToolCalls(
        AiRequest $request,
        AiResponse $response,
        ?RunContext $context = null,
        ?TaskCompletion $completion = null,
    ): AiResponse {
        $callbackTools = $this->callbackToolsByName($completion);

        // Nur Callback-Runden zählen gegen das bestehende Callback-Limit.
        for ($iteration = 0; ;) {
            $completion?->checkActive();
            if (!$this->hasCallbackCalls($response)) {
                if ($completion === null) {
                    return $response;
                }
                $responseId = $response->getId();
                if ($responseId === null || $responseId === '') {
                    throw new TaskCompletionException('Cannot complete or continue task without a response ID.');
                }
                // Ein valides Final ohne offene Calls ist unmittelbar fortsetzbar.
                if ($completion->acceptFinal($response)) {
                    $completion->logResponse($response, $context);
                    $context?->emit('task_finish', [
                        'response_id' => $responseId,
                    ], $completion->result->summary, 'info');
                    return $response;
                }
                $completion->logResponse($response, $context);
                $nextRequest = $request->withFollowUp(
                    $completion->continuationInput($responseId, $context), $responseId,
                );
                $response = $this->sendRequest($nextRequest, $context, completion: $completion);
                continue;
            }
            $completion?->logResponse($response, $context);

            if ($this->maxCallbackRounds !== null && $iteration >= $this->maxCallbackRounds) {
                $error = new CallbackRoundLimitException('Callback round limit (' . $this->maxCallbackRounds . ') reached with unresolved tool calls.');
                $context?->error($error, ['limit' => $this->maxCallbackRounds], 'Callback round limit reached; unresolved tool calls remain.');
                throw $error;
            }
            $iteration++;
            $responseId = $response->getId();
            if ($responseId === null || $responseId === '') {
                // Ohne Response-ID duerfen keine nicht fortsetzbaren Seiteneffekte starten.
                throw new \RuntimeException('Callback response is missing its response ID.');
            }
            $outputs = $this->callbackToolCallOutputs($response, $callbackTools, $context, $completion);
            if ($outputs === []) {
                throw new \RuntimeException('Callback response contains malformed tool calls.');
            }

            // Nach einem unzulässigen Batch bleibt der Task im sicheren Single-Call-Modus.
            if ($completion?->requiresSingleCallMode()) {
                $request = $request->withExtraBody(['parallel_tool_calls' => false]);
            }
            // Die aktive Konfiguration bleibt erhalten; sendRequest() überträgt nur neue Tool-Definitionen.
            $nextRequest = $request->withFollowUp($outputs, $responseId);
            if ($completion?->runtime !== null) {
                $nextRequest = $completion->runtime->afterCallbacks($nextRequest, $context);
            }
            if ($context !== null && $context->retryPending) {
                $context->retries++;
                $context->retryPending = false;
            }
            $response = $this->sendRequest($nextRequest, $context, completion: $completion);
        }
    }

    private function hasCallbackCalls(AiResponse $response): bool
    {
        foreach ($response->body['output'] ?? [] as $item) {
            if (is_array($item) && ($item['type'] ?? null) === 'function_call') {
                return true;
            }
        }
        return false;
    }

    private function createTaskRuntime(): ?TaskRuntime
    {
        $runtime = null;
        foreach ($this->tools as $tool) {
            if (!$tool instanceof TaskRuntimeTool) {
                continue;
            }
            if ($runtime !== null) {
                throw new InvalidArgumentException('Only one task runtime tool may control a task.');
            }
            $runtime = $tool->createRuntime();
        }

        return $runtime;
    }

    /** @return list<ToolType> */
    private function requestTools(?TaskCompletion $completion = null): array
    {
        $tools = [];
        $runtimeTool = $completion?->runtime?->getTool();
        foreach ($this->tools as $tool) {
            if ($tool instanceof TaskRuntimeTool) {
                // In anderen Run-Modi wird das Runtime-Tool nicht angeboten.
                if ($runtimeTool !== null) {
                    $tools[] = $runtimeTool;
                }
                continue;
            }
            if ($runtimeTool !== null && $tool instanceof CallbackTool
                && $tool->name() === $runtimeTool->name()) {
                throw new InvalidArgumentException('Duplicate task runtime callback tool: ' . $tool->name());
            }
            $tools[] = $tool;
        }

        return $tools;
    }

    /**
     * @return array<string, CallbackTool>
     */
    private function callbackToolsByName(?TaskCompletion $completion = null): array
    {
        $callbackTools = [];
        foreach ($this->requestTools($completion) as $tool) {
            if ($tool instanceof CallbackTool) {
                $callbackTools[$tool->name()] = $tool;
            }
        }

        return $callbackTools;
    }

    /**
     * @param array<string, CallbackTool> $callbackTools
     * @return list<array{type: string, call_id: string, output: string|list<array<string, mixed>>}>
     * @throws JsonException
     */
    private function callbackToolCallOutputs(
        AiResponse $response,
        array $callbackTools,
        ?RunContext $context = null,
        ?TaskCompletion $completion = null,
    ): array {
        $output = $response->body['output'] ?? null;
        if (!is_array($output)) {
            return [];
        }

        // Den gesamten Batch vor Seiteneffekten pruefen; keinen Function-Call verschlucken.
        $calls = [];
        $callIds = [];
        foreach ($output as $item) {
            if (!is_array($item) || ($item['type'] ?? null) !== 'function_call') {
                continue;
            }
            if (!isset($item['name'], $item['call_id'], $item['arguments'])
                || !is_string($item['name']) || trim($item['name']) === ''
                || !is_string($item['call_id']) || trim($item['call_id']) === ''
                || !is_string($item['arguments'])) {
                throw new \RuntimeException('Provider function call requires a non-empty name, call_id and JSON arguments string.');
            }
            if (!isset($callbackTools[$item['name']])) {
                throw new \RuntimeException('Unregistered callback tool ' . $item['name'] . ' for call_id ' . $item['call_id'] . '.');
            }
            if (isset($callIds[$item['call_id']])) {
                throw new \RuntimeException('Duplicate callback call_id ' . $item['call_id'] . ' for tool ' . $item['name'] . '.');
            }
            try {
                $arguments = json_decode($item['arguments'], false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new JsonException('Invalid JSON arguments for tool ' . $item['name'] . ', call_id ' . $item['call_id'] . '.', $error->getCode(), $error);
            }
            if (!$arguments instanceof \stdClass) {
                throw new InvalidArgumentException('Callback arguments must be a JSON object for tool ' . $item['name'] . ', call_id ' . $item['call_id'] . '.');
            }
            $callIds[$item['call_id']] = true;
            $calls[] = $item;
        }

        // Explizite Einzelaufrufe erzwingen, bevor ein Batch Seiteneffekte auslöst.
        if ($completion !== null && count($calls) > 1) {
            $allowed = !$completion->requiresSingleCallMode();
            foreach ($calls as $item) {
                $allowed = $allowed && !$callbackTools[$item['name']]->singleCall;
            }
            if (!$allowed) {
                $names = array_column($calls, 'name');
                $error = $completion->rejectBatch($names);
                if ($context !== null) {
                    $context->error($error, ['tools' => $names, 'call_ids' => array_column($calls, 'call_id')], deduplicate: false);
                    $context->retryPending = true;
                }
                $output = $this->recoverableToolOutput($error);
                return array_map(static fn (array $item): array => [
                    'type' => 'function_call_output',
                    'call_id' => $item['call_id'],
                    'output' => $output,
                ], $calls);
            }
        }

        // Die Reihenfolge gilt auch für Schreiboperationen; bei einem Fehler
        // die übrigen Call-IDs beantworten, ohne deren Callbacks auszuführen.
        $toolOutputs = [];
        $failedCall = null;
        foreach ($calls as $item) {
            $completion?->checkActive();
            if ($failedCall !== null) {
                $output = Toolkit::jsonEncode([
                    'ok' => false,
                    'status' => 'skipped',
                    'failed_call_id' => $failedCall['call_id'],
                    'failed_tool' => $failedCall['name'],
                    'instruction' => 'Not executed. Inspect the failed result and replan remaining calls.',
                ]);
                $context?->emit('tool_skipped', [
                    'tool' => $item['name'],
                    'call_id' => $item['call_id'],
                    'failed_call_id' => $failedCall['call_id'],
                ], 'Callback skipped after failure of ' . $failedCall['name'] . '.', 'warning');
            } else {
                $output = $context === null
                    ? $this->invokeCallbackTool($callbackTools[$item['name']], $item['arguments'])
                    : $this->invokeLoggedCallback($callbackTools[$item['name']], $item['arguments'], $item['call_id'], $context);
                if ($completion !== null && !$completion->recordToolOutcome($item['name'], $item['arguments'], $output)) {
                    $failedCall = $item;
                    $context?->emit('tool_result_error', [
                        'tool' => $item['name'],
                        'call_id' => $item['call_id'],
                    ], 'Callback returned a reported failure.', 'warning');
                }
            }
            $toolOutputs[] = [
                'type' => 'function_call_output',
                'call_id' => $item['call_id'],
                'output' => $output,
            ];
        }

        return $toolOutputs;
    }

    private function executeRun(callable $run): mixed
    {
        $this->lastResponseId = null;
        $this->lastToolDefinitionHashes = $this->previousResponseId === null ? [] : $this->parentToolDefinitionHashes;
        $context = $this->logger === null ? null : new RunContext($this->logger, $this->model);
        $status = 'failed';
        try {
            $context?->emit('run_start');
            if ($context !== null && $this->announceSkillCatalog && $this->skillCatalog !== []) {
                $names = array_column($this->skillCatalog, 'name');
                $context->emit('skills_available', ['count' => count($names), 'names' => $names]);
                foreach ($this->skillCatalog as $skill) {
                    if ($skill['initialLoad']) {
                        $context->emit('skill_loaded', ['skill' => $skill['name'], 'source' => 'initial']);
                    }
                }
            }
            $result = $run($context);
            $status = 'ok';
            return $result;
        } catch (\Throwable $error) {
            $context?->error($error);
            throw $error;
        } finally {
            $context?->finish($status);
        }
    }

    private function sendRequest(
        AiRequest $request,
        ?RunContext $context,
        bool $stream = true,
        ?TaskCompletion $completion = null,
    ): AiResponse {
        $completion?->checkActive();
        if ($completion?->runtime !== null) {
            $request = $completion->runtime->prepareRequest($request);
        }
        if ($this->reasoning !== null) {
            $request = $request->withExtraBody(['reasoning' => $this->reasoning]);
        }

        if ($this->responseOptions !== []) {
            $request = $request->withExtraBody($this->responseOptions);
        }

        $threshold = $this->compactionThreshold === false
            ? self::$defaultCompactionThreshold
            : $this->compactionThreshold;
        if ($threshold !== null) {
            $request = $request->withCompactionThreshold($threshold);
        }

        // Nur lokale Callbacks sind vor einem vollständigen Model-Result garantiert noch nicht ausgeführt.
        // Hosted Tools könnten bereits serverseitige Aktionen durchgeführt haben.
        $canRetryOutputLimit = $completion !== null && array_all(
            $request->tools ?? [],
            static fn (array $tool): bool => ($tool['type'] ?? null) === 'function',
        );

        // Der Ausgangsrequest behält alle aktiven Tools für Callback-Runden.
        [$request, $toolDefinitionHashes] = $request->withConversationTools($this->lastToolDefinitionHashes);

        $retryInstructions = null;
        for ($attempt = 0; ; $attempt++) {
            if ($attempt > 0) {
                $completion?->checkActive();
                if ($context !== null) {
                    $context->retries++;
                }
            }

            $response = $this->sendRequestOnce($request, $context, $stream, $completion, $canRetryOutputLimit);
            if (!$canRetryOutputLimit || !self::isOutputTokenLimit($response->body)) {
                $this->assertCompletedResponse($response);
                $this->lastToolDefinitionHashes = $toolDefinitionHashes;
                return $response;
            }

            // Auf demselben Parent und mit denselben Inputs erneut generieren; weder
            // abgeschnittene Argumente ausführen noch erfolgreiche Callbacks wiederholen.
            if ($attempt >= self::MAX_OUTPUT_TOKEN_RETRIES) {
                throw new TaskCompletionException(
                    'Task response ' . ($response->getId() ?? '(unknown ID)')
                    . ' hit max_output_tokens after ' . self::MAX_OUTPUT_TOKEN_RETRIES
                    . ' retries. No callbacks from the incomplete responses were executed.',
                );
            }

            $context?->error(
                new \RuntimeException('Provider response hit max_output_tokens.'),
                [
                    'reason' => 'max_output_tokens',
                    'response_id' => $response->getId(),
                    'attempt' => $attempt + 1,
                    'limit' => self::MAX_OUTPUT_TOKEN_RETRIES,
                ],
                'Output token limit reached; retrying the model request without executing incomplete calls.',
            );
            $retryInstructions ??= Toolkit::appendInstructions(
                $request->instructions,
                'The previous response hit the output token limit; none of its callbacks ran. '
                . 'Use a smaller next batch or a concise final response. Split large edits across responses.',
            );
            $request = $request->withInstructions($retryInstructions);
        }
    }

    private static function isOutputTokenLimit(array $body): bool
    {
        return ($body['status'] ?? null) === 'incomplete'
            && !isset($body['error'])
            && ($body['incomplete_details']['reason'] ?? null) === 'max_output_tokens';
    }

    private function sendRequestOnce(
        AiRequest $request,
        ?RunContext $context,
        bool $stream,
        ?TaskCompletion $completion,
        bool $canRetryOutputLimit,
    ): AiResponse {
        if ($context === null) {
            return $this->openAiClient->createResponse($request);
        }
        // Image generation has no compatible text streaming contract.
        $stream = $stream && !$this->hasTool(ImageGenerationTool::class);
        $context->requests++;
        $context->emit('request_start', ['request' => $context->requests, 'stream' => $stream]);
        $started = hrtime(true);
        try {
            $response = $stream
                ? $this->openAiClient->streamResponse($request, static function (array $event) use ($context, $completion, $canRetryOutputLimit): void {
                    // Task-Modus meldet vollständige Zwischenantworten phasenbezogen, nicht doppelt als Delta.
                    if ($completion === null && ($event['type'] ?? null) === 'response.output_text.delta'
                        && is_string($event['delta'] ?? null)) {
                        $context->text($event['delta']);
                    }
                    $type = $event['type'] ?? null;
                    if ($type === 'response.incomplete' && $canRetryOutputLimit
                        && is_array($event['response'] ?? null) && self::isOutputTokenLimit($event['response'])) {
                        // Terminalen Body inkl. Usage übernehmen; sendRequest entscheidet über den Retry.
                        return;
                    }
                    if (in_array($type, ['response.failed', 'response.incomplete', 'error'], true)) {
                        // Nur kurze Statuskennungen übernehmen, keine rohen API-Meldungen oder Request-Daten.
                        $details = [$type];
                        foreach ([
                            'code' => $event['response']['error']['code'] ?? $event['error']['code'] ?? $event['code'] ?? null,
                            'reason' => $event['response']['incomplete_details']['reason'] ?? null,
                        ] as $key => $value) {
                            if (is_string($value) && preg_match('/\A[a-zA-Z0-9_.-]{1,80}\z/', $value) === 1) {
                                $details[] = $key . '=' . $value;
                            }
                        }
                        $message = 'Streaming response did not complete successfully: ' . implode(', ', $details);
                        $context->emit('stream_failure', message: $message, level: 'warning');
                        throw new \RuntimeException($message);
                    }
                })
                : $this->openAiClient->createResponse($request);
            $context->addResponse($response);
            return $response;
        } finally {
            $context->durationApi += (hrtime(true) - $started) / 1e9;
            $context->flushText();
        }
    }

    private function assertCompletedResponse(AiResponse $response): void
    {
        // HTTP 200 allein reicht nicht: partielle Antworten duerfen keine Tools ausfuehren.
        $status = $response->body['status'] ?? null;
        if (isset($response->body['error']) || ($status !== null && $status !== 'completed')) {
            throw new \RuntimeException('Provider response did not complete successfully.');
        }
    }

    private function invokeLoggedCallback(CallbackTool $tool, string $json, string $callId, RunContext $context): string|array
    {
        $details = ['tool' => $tool->name(), 'call_id' => $callId];
        $skillEvent = match ($tool->name()) {
            'skill_list' => 'skills_listed',
            'skill_load' => 'skill_loaded',
            'skill_read' => 'skill_resources_read',
            'skill_exec' => 'skill_executed',
            default => null,
        };
        if ($skillEvent === null) {
            $context->emit('tool_start', [...$details, 'args' => Redactor::arguments($json)]);
        }
        $context->toolCalls++;
        $started = hrtime(true);
        $status = 'failed';
        $skillBatch = null;
        try {
            try {
                $root = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
                if (!$root instanceof \stdClass) {
                    throw new InvalidArgumentException('Callback arguments must be a JSON object.');
                }
                $arguments = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                $result = call_user_func_array($tool->callback(), $arguments);
            } catch (RecoverableToolException $error) {
                $skillBatch = $error->result;
                $context->error($error, $details, 'Recoverable tool error; correct the input or choose another approach.', deduplicate: false);
                $context->retryPending = true;
                return $this->recoverableToolOutput($error);
            }
            // Serialization failures are internal errors, not a reason to repeat a side effect.
            $output = $this->serializeCallbackResult($result);
            $status = 'ok';
            // Vor dem Senden nur Format und Größe loggen, auch bei Skill-Ausgaben.
            $isText = is_string($output);
            $format = $isText ? 'string' : 'content array (JSON)';
            $bytes = strlen($isText ? $output : Toolkit::jsonEncode($output));
            $context->emit(
                'tool_result',
                [...$details, 'bytes' => $bytes, 'format' => $format],
                sprintf('Tool %s: %s, %d Bytes', $tool->name(), $format, $bytes),
                $isText && $bytes > 10485760 ? 'warning' : 'info',
            );
            return $output;
        } catch (\Throwable $error) {
            $context->error($error, $details);
            throw $error;
        } finally {
            $duration = (hrtime(true) - $started) / 1e9;
            $context->durationTools += $duration;
            if ($skillEvent !== null) {
                $input = json_decode($json, true);
                $summary = [];
                if (is_array($input)) {
                    foreach (['skill', 'path', 'script'] as $key) {
                        if (isset($input[$key]) && is_string($input[$key])) {
                            $summary[$key] = $input[$key];
                        }
                    }
                }
                if ($skillEvent !== 'skill_executed') {
                    // Nur Ergebnis-Metadaten übernehmen, niemals Skill-/Resource-Inhalte.
                    $batch = $skillBatch ?? (isset($output) && is_string($output) ? json_decode($output, true) : null);
                    $entries = $batch['requests'] ?? $batch['skills'] ?? [];
                    $summary['entries'] = [];
                    if (is_array($entries)) {
                        foreach ($entries as $entry) {
                            if (!is_array($entry)) {
                                continue;
                            }
                            $metadata = [];
                            foreach (['index', 'skill', 'type', 'path', 'status'] as $key) {
                                if (isset($entry[$key]) && (is_string($entry[$key]) || is_int($entry[$key]))) {
                                    $metadata[$key] = $entry[$key];
                                }
                            }
                            $summary['entries'][] = $metadata;
                        }
                    }
                    $summary['count'] = count($summary['entries']);
                }
                if ($skillEvent === 'skill_executed' && isset($output) && is_string($output)) {
                    $result = json_decode($output, true);
                    if (is_array($result) && isset($result['exitCode']) && is_int($result['exitCode'])) {
                        $summary['exitCode'] = $result['exitCode'];
                        if ($result['exitCode'] !== 0) {
                            $status = 'failed';
                        }
                    }
                }
                $context->emit($skillEvent, [...$summary, 'status' => $status, 'duration' => $duration]);
            } else {
                $context->emit('tool_end', [...$details, 'status' => $status, 'duration' => $duration]);
            }
            // Auch fehlgeschlagene Callback-Aufrufe zeigen den zuletzt gemessenen Kontext.
            $context->logToolContext($tool->name());
        }
    }

    /**
     * @throws JsonException
     */
    private function invokeCallbackTool(CallbackTool $tool, string $argumentsJson): string|array
    {
        $decodedRoot = json_decode($argumentsJson, false, 512, JSON_THROW_ON_ERROR);
        if (!$decodedRoot instanceof \stdClass) {
            throw new InvalidArgumentException('Callback tool arguments must decode to a JSON object.');
        }

        $arguments = json_decode($argumentsJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($arguments)) {
            throw new InvalidArgumentException('Callback tool arguments must decode to a JSON object.');
        }

        try {
            $result = call_user_func_array($tool->callback(), $arguments);
        } catch (RecoverableToolException $exception) {
            return $this->recoverableToolOutput($exception);
        }

        return $this->serializeCallbackResult($result);
    }

    /** @return string|list<array<string, mixed>> */
    private function serializeCallbackResult(mixed $result): string|array
    {
        if ($result instanceof MultiPrompt) {
            // Nur von Function-Tool-Outputs unterstützte Content-Typen übertragen.
            $sections = (new OpenAiPromptToContentConverter())->convert($result->prompts);
            foreach ($sections as $section) {
                if (!in_array($section['type'], ['input_text', 'input_image', 'input_file'], true)) {
                    throw new InvalidArgumentException('Unsupported MultiPrompt tool output type: ' . $section['type']);
                }
            }

            return $sections;
        }
        if ($result instanceof AiImage || $result instanceof ImagePrompt) {
            return (new OpenAiPromptToContentConverter())->convert($result);
        }

        return is_string($result) ? $result : Toolkit::jsonEncode($result);
    }

    private function recoverableToolOutput(RecoverableToolException $exception): string
    {
        $output = [
            'ok' => false,
            'error' => [
                'type' => 'recoverable_tool_error',
                'message' => $exception->getMessage(),
                'retryable' => true,
            ],
            'instruction' => 'Correct the tool input or choose another approach, then continue.',
        ];
        if ($exception->result !== null) {
            $output['result'] = $exception->result;
        }
        return Toolkit::jsonEncode($output);
    }

    /**
     * @param class-string<ToolType> $class
     */
    private function hasTool(string $class): bool
    {
        foreach ($this->tools as $tool) {
            if ($tool instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function applyOutputFormat(AiRequest $request, ?OutputFormat $outputFormat): AiRequest
    {
        if ($outputFormat === null) {
            return $request;
        }

        if ($outputFormat instanceof TextOutput) {
            if ($outputFormat->description === null) {
                return $request;
            }

            return $request->withInstructions(Toolkit::appendInstructions(
                $request->instructions,
                'Expected text output: ' . $outputFormat->description,
            ));
        }

        if ($outputFormat instanceof StructPatchOutput) {
            return $request->withOutputSchema('StructPatch', $outputFormat->jsonSchema());
        }

        if ($outputFormat instanceof StructOutput) {
            return $request->withOutputSchema(
                Toolkit::schemaName($outputFormat->className()),
                $outputFormat->jsonSchema(),
                $outputFormat->description,
            );
        }

        if ($outputFormat instanceof FileOutput || $outputFormat instanceof ImageOutput) {
            return $request->withInstructions(Toolkit::appendInstructions(
                $request->instructions,
                'Return the result as ' . Toolkit::jsonEncode($outputFormat->toArray()) . '.',
            ));
        }

        throw new InvalidArgumentException('Unsupported OutputFormat: ' . $outputFormat::class);
    }

}
