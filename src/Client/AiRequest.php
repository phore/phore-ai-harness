<?php

declare(strict_types=1);

namespace Phore\AiHarness\Client;

use InvalidArgumentException;
use Phore\AiHarness\Client\OpenAI\OpenAiPromptTypeConverter;
use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\ToolType\ToolType;

/**
 * Value object for an OpenAI Responses API request.
 *
 * The endpoint is intentionally not configurable; OpenAiClient always sends
 * this payload to POST /v1/responses.
 */
final class AiRequest
{
    public static ?self $last = null;

    /**
     * @param string|array<mixed> $input
     * @param array<string, mixed>|null $text
     * @param array<string, mixed>|null $metadata
     * @param array<int, array<string, mixed>>|null $tools
     * @param string|array<string, mixed>|null $toolChoice
     * @param array<string, mixed> $extraBody Additional Responses API fields.
     */
    public function __construct(
        public readonly string $model,
        public readonly string|array $input,
        public readonly ?string $instructions = null,
        public readonly ?int $maxOutputTokens = null,
        public readonly ?float $temperature = null,
        public readonly ?array $text = null,
        public readonly ?array $metadata = null,
        public readonly ?string $previousResponseId = null,
        public readonly ?array $tools = null,
        public readonly string|array|null $toolChoice = null,
        public readonly ?bool $parallelToolCalls = null,
        public readonly ?bool $stream = null,
        public readonly array $extraBody = [],
    ) {
    }

    public static function text(string $model, string|array $input): self
    {
        return new self(model: $model, input: $input);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?bool $stream = null): array
    {
        $body = [
            'model' => $this->model,
            'input' => $this->input,
        ];

        $this->addIfNotNull($body, 'instructions', $this->instructions);
        $this->addIfNotNull($body, 'max_output_tokens', $this->maxOutputTokens);
        $this->addIfNotNull($body, 'text', $this->text);
        $this->addIfNotNull($body, 'metadata', $this->metadata);
        $this->addIfNotNull($body, 'previous_response_id', $this->previousResponseId);
        $this->addIfNotNull($body, 'tools', $this->tools);
        $this->addIfNotNull($body, 'tool_choice', $this->toolChoice);
        $this->addIfNotNull($body, 'parallel_tool_calls', $this->parallelToolCalls);

        if ($stream !== null) {
            $body['stream'] = $stream;
        } elseif ($this->stream !== null) {
            $body['stream'] = $this->stream;
        }

        return array_replace_recursive($body, $this->extraBody);
    }

    /**
     * Replace the input and parent cursor; null starts a new root.
     * @param string|array<mixed> $input
     */
    public function withFollowUp(string|array $input, ?string $previousResponseId): self
    {
        return clone($this, [
            'input' => $input,
            'previousResponseId' => $previousResponseId,
        ]);
    }

    public function withInstructions(string $instructions): self
    {
        return clone($this, [
            'instructions' => $instructions,
        ]);
    }

    /**
     * Configures OpenAI structured output for this request.
     *
     * @param array<string, mixed> $jsonSchema
     */
    public function withOutputSchema(string $name, array $jsonSchema, ?string $description = null, bool $strict = true): self
    {
        if ($name === '') {
            throw new InvalidArgumentException('Output schema name must not be empty.');
        }

        $format = [
            'type' => 'json_schema',
            'name' => $name,
            'schema' => $jsonSchema,
            'strict' => $strict,
        ];

        if ($description !== null) {
            $format['description'] = $description;
        }

        return clone($this, [
            'text' => array_replace_recursive($this->text ?? [], ['format' => $format]),
        ]);
    }

    public function withExtraBody(array $extraBody): self
    {
        return clone($this, [
            'extraBody' => array_replace_recursive($this->extraBody, $extraBody),
        ]);
    }

    /**
     * Enable native OpenAI server-side compaction for this request.
     * The provider manages conversation history and validates model support.
     *
     * @param int $threshold Positive rendered-token trigger.
     * @return self New request with the compaction configuration.
     * @throws InvalidArgumentException For a non-positive threshold.
     * @example $request = $request->withCompactionThreshold(100_000);
     * @see https://developers.openai.com/api/docs/guides/compaction
     */
    public function withCompactionThreshold(int $threshold): self
    {
        if ($threshold <= 0) {
            throw new InvalidArgumentException('compaction_threshold must be a positive integer.');
        }

        return clone($this, [
            'extraBody' => array_replace($this->extraBody, [
                'context_management' => [
                    ['type' => 'compaction', 'compact_threshold' => $threshold],
                ],
            ]),
        ]);
    }

    public function withTools(ToolType ...$tools): self
    {
        $converter = new OpenAiPromptTypeConverter();

        return clone($this, [
            'tools' => array_map(static fn (ToolType $tool): array => $converter->convertTool($tool), $tools),
        ]);
    }

    /**
     * Build the wire request with current tool declarations and permitted names.
     * Each allowed_tools selector resolves against the request-level tools array.
     * Keep the source request unchanged for subsequent callback rounds.
     *
     * @internal
     * @param array<string, string>|null $known Definition hashes at the parent
     *     cursor; null means that its tool history is unknown.
     *     Fingerprints never replace request-level tool declarations.
     * @return array{self, array<string, string>|null}
     * @throws InvalidArgumentException For unsupported models; GPT-5.4 or newer is required.
     * @see https://developers.openai.com/api/docs/guides/function-calling
     * @see https://developers.openai.com/api/docs/guides/keep-prefix-unchanged
     */
    public function withConversationTools(?array $known): array
    {
        $known = $this->previousResponseId === null ? [] : $known;
        $supported = preg_match('/\Agpt-(\d+)(?:\.(\d+))?(?:-|\z)/', $this->model, $version) === 1
            && ((int) $version[1] >= 6 || ((int) $version[1] === 5 && (int) ($version[2] ?? 0) >= 4));

        if (!$supported) {
            throw new InvalidArgumentException(
                'Unsupported model "' . $this->model . '" for conversation requests; GPT-5.4 or newer is required.',
            );
        }

        $registered = $known ?? [];
        $allowed = [];

        // Selektoren und vollständige Definitionen stammen aus derselben
        // aktiven Tool-Liste. Die Fingerprints bleiben Teil des Cursor-State.
        foreach ($this->tools ?? [] as $tool) {
            $type = $tool['type'];
            $selector = ['type' => $type];
            if (in_array($type, ['function', 'custom'], true)) {
                $selector['name'] = $tool['name'];
            } elseif ($type === 'mcp') {
                $selector['server_label'] = $tool['server_label'];
            }
            $allowed[Toolkit::jsonEncode($selector)] = $selector;

            if ($type === 'function') {
                $registered['function:' . $tool['name']] = hash('sha256', Toolkit::jsonEncode($tool));
            }
        }

        if ($known === [] && $registered === []) {
            return [$this, $known];
        }

        // Auch bei einem unbekannten Parent oder deaktivierten früheren
        // Tools die Auswahl explizit auf die aktuelle Liste begrenzen.

        $choice = $this->toolChoice;
        if ($choice === null || $choice === 'auto' || $choice === 'required') {
            $choice = $allowed === [] ? 'none' : [
                'type' => 'allowed_tools',
                'mode' => $choice ?? 'auto',
                'tools' => array_values($allowed),
            ];
        }

        return [
            clone($this, ['toolChoice' => $choice]),
            $registered === [] ? $known : $registered,
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function addIfNotNull(array &$body, string $key, mixed $value): void
    {
        if ($value !== null) {
            $body[$key] = $value;
        }
    }
}
