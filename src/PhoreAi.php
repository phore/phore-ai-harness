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
use Phore\AiHarness\PromptType\AiInstruction;
use Phore\AiHarness\Result\DoResultType;
use Phore\AiHarness\Result\ImageResultType;
use Phore\AiHarness\Result\TaskResultType;
use Phore\AiHarness\Task\TaskCompletion;
use Phore\AiHarness\Task\TaskCompletionException;
use Phore\AiHarness\ToolType\CallbackRoundLimitException;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\ImageGenerationTool;
use Phore\AiHarness\ToolType\RecoverableToolException;
use Phore\AiHarness\ToolType\ToolType;
use Phore\Schema\Generator\JsonSchema\JsonSchemaCompatibility;
use Phore\Schema\Generator\JsonSchema\JsonSchemaGeneratorOptions;
use Phore\Schema\Parser\SchemaParser;

final class PhoreAi
{
    /** @deprecated Use an explicit max_callback_rounds option instead; retained for source compatibility. */
    public const MAX_CALLBACK_ROUNDS = 5;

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

    public function __construct(OpenAiClient|string|null $client = null, private string $model = 'gpt-5-mini', private ?LoggerInterface $logger = null)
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

    /**
     * Clone the request facade with a conversation parent, or null for a root.
     * The response must belong to the configured provider/project. This does
     * not guarantee cached input and does not modify the original facade.
     *
     * @example $request = $ai->withPreviousResponseId($responseId);
     * @see AiContext
     */
    public function withPreviousResponseId(?string $responseId): self
    {
        return clone($this, ['previousResponseId' => $responseId, 'lastResponseId' => null]);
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
     * Execute a task until finish_task explicitly reports its outcome.
     * Text-only responses trigger up to three automatic continuations without
     * novel successful callbacks. The callback acknowledgement is completed
     * before returning a resumable response ID. Other run modes are unchanged.
     *
     * @param callable(): void|null $beforeRequest Cancellation/budget guard before requests and callbacks.
     * @return TaskResultType Model-reported completion, partial completion or blockage.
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
            if (isset($this->callbackToolsByName()[TaskCompletion::TOOL_NAME])) {
                throw new InvalidArgumentException('Reserved task callback tool name: ' . TaskCompletion::TOOL_NAME);
            }
            $completion = new TaskCompletion($beforeRequest);
            $this->runInternal($context, $completion);

            return $completion->result ?? throw new TaskCompletionException('Task ended without finish_task.');
        });
    }

    /**
     * Execute the configured task for its side effects and conversation state.
     *
     * The final model response is a structured success/failure report instead of
     * user-facing text. Tools and callback rounds behave exactly like run(). A
     * false result is a fachlicher Misserfolg of an otherwise valid task;
     * transport errors, task-contract errors and callback exceptions still
     * propagate unchanged.
     * A completed response cursor remains available when local report decoding
     * fails; an operation that fails before completion leaves no new cursor.
     *
     * When $throw is true, failures raise DoException. A custom class must extend
     * DoException and inherit its constructor unchanged so message, details and
     * diagnostic data can be populated predictably.
     *
     * @param bool|class-string<DoException> $throw Return false on task failure,
     *     throw DoException when true, or throw the supplied subclass.
     * @return bool True only when the model reports the requested task completed.
     * @throws DoException For a reported task failure when throwing is enabled.
     * @throws InvalidArgumentException For an invalid custom exception class.
     * @example $ok = $ai->with(new TextPrompt('Verify the source.', allowInstructions: true))->do();
     * @example $ai->with(new TextPrompt('Verify the source.', allowInstructions: true))->do(throw: true);
     * @see run()
     * @see DoResultType
     */
    public function do(bool|string $throw = false): bool
    {
        $this->lastResponseId = null;
        $exceptionClass = $this->resolveDoExceptionClass($throw);
        $instance = clone($this, [
            'prompts' => [
                ...$this->prompts,
                new AiInstruction(
                    'Execute the requested task completely. The final structured result reports whether the task itself succeeded. '
                    . 'Set success=true only when the requested work was completed. Set success=false for an ordinary fachlicher '
                    . 'Misserfolg after a valid attempt. Put a concise summary in message, substantial diagnostics or relevant text '
                    . 'excerpts in details, and optional short machine-readable diagnostic strings in data. Technical failures and '
                    . 'invalid or incomplete task contracts must still use the existing error mechanisms instead of being hidden as false.'
                ),
            ],
        ]);

        try {
            /** @var DoResultType $result */
            $result = $instance->runCasted(DoResultType::class);
        } finally {
            // Preserve completed provider state even when local decoding fails.
            $this->lastResponseId = $instance->lastResponseId;
        }

        if ($result->success) {
            return true;
        }
        if ($exceptionClass === null) {
            return false;
        }

        throw new $exceptionClass(
            $result->message,
            $result->details === '' ? null : $result->details,
            $result->data,
        );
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
        $tools = $completion === null ? $this->tools : [...$this->tools, $completion->tool];
        if ($tools !== []) {
            $request = $request->withTools(...$tools);
        }
        if ($completion !== null) {
            $request = $request
                ->withInstructions(Toolkit::appendInstructions($request->instructions, TaskCompletion::INSTRUCTIONS))
                ->withExtraBody(['parallel_tool_calls' => false]);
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
        if ($instance->tools !== []) {
            $request = $request->withTools(...$instance->tools);
        }

        $response = $instance->sendRequest($request, $context, false);
        $response = $instance->resolveCallbackToolCalls($request, $response, $context);
        $this->lastResponseId = $response->getId();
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
        if ($this->tools !== []) {
            $request = $request->withTools(...$this->tools);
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
        $callbackTools = $this->callbackToolsByName();
        if ($completion !== null) {
            $callbackTools[TaskCompletion::TOOL_NAME] = $completion->tool;
        }

        // Nur Callback-Runden zählen gegen das bestehende Callback-Limit.
        for ($iteration = 0; ;) {
            $completion?->checkActive();
            $completion?->logResponse($response, $context);
            if (!$this->hasCallbackCalls($response)) {
                if ($completion === null) {
                    return $response;
                }
                $responseId = $response->getId();
                if ($responseId === null || $responseId === '') {
                    throw new TaskCompletionException('Cannot continue unfinished task without a response ID.');
                }
                $nextRequest = $request->withFollowUp(
                    $completion->continuationInput($responseId, $context), $responseId,
                );
                $response = $this->sendRequest($nextRequest, $context, completion: $completion);
                continue;
            }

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

            // Instructions, Tools und Output-Schema muessen in jeder Runde erhalten bleiben.
            $nextRequest = $request->withFollowUp($outputs, $responseId);
            if ($context !== null && $context->retryPending) {
                $context->retries++;
                $context->retryPending = false;
            }
            if ($completion !== null && $completion->result !== null) {
                // Tool-Output bestätigen, damit previous_response_id keine offenen Calls enthält.
                // Nach dem akzeptierten Abschluss keine weiteren Seiteneffekte zulassen.
                $ack = $nextRequest->withExtraBody(['tool_choice' => 'none'])->withInstructions(
                    Toolkit::appendInstructions($request->instructions,
                        'finish_task has been accepted for this run. Return a short final answer; no further tools.'),
                );
                $response = $this->sendRequest($ack, $context, completion: $completion);
                if ($this->hasCallbackCalls($response) || $response->getId() === null || $response->getId() === '') {
                    throw new TaskCompletionException('Invalid acknowledgement of finish_task at ' . $responseId . '.');
                }
                $context?->emit('task_finish', [
                    'status' => $completion->result->status,
                    'blockers' => $completion->result->blockers,
                    'response_id' => $response->getId(),
                ], $completion->result->summary, 'info');
                return $response;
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

    /**
     * @return array<string, CallbackTool>
     */
    private function callbackToolsByName(): array
    {
        $callbackTools = [];
        foreach ($this->tools as $tool) {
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

        // Jeder validierte Aufruf erhaelt genau ein Ergebnis mit seiner eigenen call_id.
        $toolOutputs = [];
        foreach ($calls as $item) {
            $completion?->checkActive();
            if ($completion !== null && $item['name'] === TaskCompletion::TOOL_NAME && count($calls) !== 1) {
                // Andere Calls dieses Batches ausführen, aber den verfrühten Abschluss ablehnen.
                $error = $completion->rejectFinish('Call finish_task alone after all other tools have completed.');
                $context?->error($error, ['tool' => $item['name'], 'call_id' => $item['call_id']], 'Premature finish_task in a mixed callback batch.');
                $output = $this->recoverableToolOutput($error);
            } else {
                $output = $context === null
                    ? $this->invokeCallbackTool($callbackTools[$item['name']], $item['arguments'])
                    : $this->invokeLoggedCallback($callbackTools[$item['name']], $item['arguments'], $item['call_id'], $context);
            }
            $completion?->observeTool($item['name'], $item['arguments'], $output);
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
            $status = $result instanceof TaskResultType && $result->status !== 'completed'
                ? $result->status : 'ok';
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

        if ($context === null) {
            $response = $this->openAiClient->createResponse($request);
            $this->assertCompletedResponse($response);
            return $response;
        }
        // Image generation has no compatible text streaming contract.
        $stream = $stream && !$this->hasTool(ImageGenerationTool::class);
        $context->requests++;
        $context->emit('request_start', ['request' => $context->requests, 'stream' => $stream]);
        $started = hrtime(true);
        try {
            $response = $stream
                ? $this->openAiClient->streamResponse($request, static function (array $event) use ($context, $completion): void {
                    // Task-Modus meldet vollständige Zwischenantworten phasenbezogen, nicht doppelt als Delta.
                    if ($completion === null && ($event['type'] ?? null) === 'response.output_text.delta'
                        && is_string($event['delta'] ?? null)) {
                        $context->text($event['delta']);
                    }
                    $type = $event['type'] ?? null;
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
            $this->assertCompletedResponse($response);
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
            'skill_list_references' => 'skill_references_listed',
            'skill_read_reference' => 'skill_reference_read',
            'skill_list_assets' => 'skill_assets_listed',
            'skill_read_asset' => 'skill_asset_read',
            'skill_list_scripts' => 'skill_scripts_listed',
            'skill_exec' => 'skill_executed',
            default => null,
        };
        if ($skillEvent === null) {
            $context->emit('tool_start', [...$details, 'args' => Redactor::arguments($json)]);
        }
        $context->toolCalls++;
        $started = hrtime(true);
        $status = 'failed';
        try {
            try {
                $root = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
                if (!$root instanceof \stdClass) {
                    throw new InvalidArgumentException('Callback arguments must be a JSON object.');
                }
                $arguments = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                $result = call_user_func_array($tool->callback(), $arguments);
            } catch (RecoverableToolException $error) {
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

    /**
     * @param bool|class-string<DoException> $throw
     * @return class-string<DoException>|null
     */
    private function resolveDoExceptionClass(bool|string $throw): ?string
    {
        if ($throw === false) {
            return null;
        }
        if ($throw === true) {
            return DoException::class;
        }
        if (!is_a($throw, DoException::class, true)) {
            throw new InvalidArgumentException('Custom do exception must extend ' . DoException::class . '.');
        }

        return $throw;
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
