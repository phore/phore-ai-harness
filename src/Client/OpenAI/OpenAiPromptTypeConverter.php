<?php

declare(strict_types=1);

namespace Phore\AiHarness\Client\OpenAI;

use InvalidArgumentException;
use JsonException;
use Phore\AiHarness\Client\AiRequest;
use Phore\AiHarness\Content\AiImage;
use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\PromptType\AiInstruction;
use Phore\AiHarness\PromptType\DefaultSystemPrompt;
use Phore\AiHarness\PromptType\DefaultDeveloperPrompt;
use Phore\AiHarness\PromptType\DeveloperPrompt;
use Phore\AiHarness\PromptType\ImagePrompt;
use Phore\AiHarness\PromptType\MultiPrompt;
use Phore\AiHarness\PromptType\PromptType;
use Phore\AiHarness\PromptType\SystemPrompt;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\ToolType;
use Phore\Schema\Generator\JsonSchema\JsonClassSchemaGenerator;
use Phore\Schema\Generator\JsonSchema\JsonSchemaCompatibility;
use Phore\Schema\Generator\JsonSchema\JsonSchemaGeneratorOptions;
use Phore\Schema\Parser\SchemaParser;
use Phore\Schema\Schema\FunctionParameterSchema;
use Phore\Schema\Schema\FunctionReturnSchema;
use Phore\Schema\Schema\Type\ClassReferenceSchemaType;
use Phore\Schema\Schema\Type\PrimitiveSchemaType;
use Phore\Schema\Schema\Type\SchemaType;
use Phore\Schema\Schema\Type\UnionSchemaType;

/**
 * Converts generic PromptType value objects into OpenAI Responses API fields.
 */
final readonly class OpenAiPromptTypeConverter
{
    public function __construct(
        private OpenAiPromptToContentConverter $contentConverter = new OpenAiPromptToContentConverter(),
    ) {
    }

    /**
     * Converts one or more PromptTypes to AiRequest constructor fields.
     *
     * DeveloperPrompt instances become persistent developer input messages.
     * AiInstruction and legacy SystemPrompt use request-local `instructions`.
     * Source prompts become a user message; they are never promoted to rules.
     * Disable the default when continuing an existing provider conversation.
     *
     * @param PromptType|iterable<PromptType> $prompts
     * @param bool $includeDefaultInstructions Add fallback rules only for a new root.
     * @return array{input: string|array<int, array{role: string, content: array<int, array<string, mixed>>}>, instructions?: string}
     * @throws JsonException
     * @throws InvalidArgumentException For unsupported or untrusted instruction types.
     * @example $payload = $converter->convert([new DeveloperPrompt('Answer briefly.'), new TextPrompt('Hello')]);
     * @see https://developers.openai.com/api/docs/guides/conversation-state
     */
    public function convert(PromptType|iterable $prompts, bool $includeDefaultInstructions = true): array
    {
        $instructions = [];
        $developerMessages = [];
        $contentPrompts = [];

        foreach ($this->normalizePrompts($prompts) as $prompt) {
            if ($prompt instanceof DeveloperPrompt || $prompt instanceof DefaultDeveloperPrompt) {
                $developerMessages[] = [
                    'role' => 'developer',
                    'content' => [['type' => 'input_text', 'text' => $prompt->text]],
                ];
                continue;
            }
            if ($prompt instanceof SystemPrompt || $prompt instanceof DefaultSystemPrompt || $prompt instanceof AiInstruction) {
                $instructions[] = $prompt->text;
                continue;
            }

            if (in_array($prompt->type(), ['system', 'developer', 'instruction'], true)) {
                throw new InvalidArgumentException(
                    'Only explicit DeveloperPrompt, AiInstruction and legacy SystemPrompt types may provide application instructions.'
                );
            }

            $contentPrompts[] = $prompt;
        }

        // Der Default wird nur am Anfang angelegt, nicht erneut bei Fortsetzungen.
        if ($instructions === [] && $developerMessages === [] && $includeDefaultInstructions) {
            $developerMessages[] = [
                'role' => 'developer',
                'content' => [['type' => 'input_text', 'text' => DefaultDeveloperPrompt::TEXT]],
            ];
        }

        $content = $this->contentConverter->convert($contentPrompts);
        $input = $developerMessages;
        if ($content !== []) {
            $input[] = ['role' => 'user', 'content' => $content];
        }
        $payload = ['input' => $input === [] ? '' : $input];

        if ($instructions !== []) {
            $payload['instructions'] = implode("\n\n", $instructions);
        }

        return $payload;
    }

    /**
     * Creates an AiRequest from PromptTypes.
     *
     * @param PromptType|iterable<PromptType> $prompts
     * @param string $model Provider model name.
     * @param bool $includeDefaultInstructions False when using previous_response_id.
     * @return AiRequest A request value object; no network request is made.
     * @throws JsonException
     * @throws InvalidArgumentException For invalid prompt types.
     * @example $request = $converter->toAiRequest('gpt-5-mini', new TextPrompt('Hello'));
     * @see convert()
     */
    public function toAiRequest(string $model, PromptType|iterable $prompts, bool $includeDefaultInstructions = true): AiRequest
    {
        $payload = $this->convert($prompts, $includeDefaultInstructions);

        return new AiRequest(
            model: $model,
            input: $payload['input'],
            instructions: $payload['instructions'] ?? null,
        );
    }

    /**
     * Renders a non-system PromptType as plain text for compatibility.
     *
     * @throws JsonException
     */
    public function convertPromptToText(PromptType $prompt): string
    {
        return $this->contentConverter->convertPromptToText($prompt);
    }

    /**
     * Converts ToolType instances to OpenAI Responses API tool definitions.
     *
     * @return array<string, mixed>
     */
    public function convertTool(ToolType $tool): array
    {
        if ($tool instanceof CallbackTool) {
            return $this->convertCallbackTool($tool);
        }

        return $tool->toArray('open_ai');
    }

    /**
     * Converts a PHP callback into an OpenAI user function tool definition.
     *
     * phore/schema parses the callable signature and PHPDoc. Parameter schemas become the
     * OpenAI function `parameters` JSON Schema. Return descriptions reflect the callback
     * transport: strings remain text, supported multimodal values become content blocks,
     * and ordinary structured values include their JSON schema.
     * OpenAI function tools do not have a dedicated return schema field.
     *
     * This only describes the callback; it does not execute it or send a request.
     * PHPDoc return details are retained, including notes about JSON already in text.
     *
     * @param CallbackTool $tool Callback signature and documentation to describe.
     * @return array<string, mixed>
     * @throws JsonException If a structured return schema cannot be encoded.
     * @example $definition = $converter->convertCallbackTool(new CallbackTool($loader, name: 'load_reference'));
     * @see \Phore\AiHarness\PhoreAi::with()
     */
    public function convertCallbackTool(CallbackTool $tool): array
    {
        $functionSchema = (new SchemaParser())->parseCallable($tool->callback());
        $description = $tool->description ?? $functionSchema->description;
        $description = trim($description);
        if ($description === '') {
            $description = 'PHP callback function.';
        }

        $returnDescription = $this->formatReturnDescription($functionSchema->return);
        if ($returnDescription !== '') {
            $description .= "\n\n" . $returnDescription;
        }

        return [
            'type' => 'function',
            'name' => $tool->name(),
            'description' => $description,
            'parameters' => $this->functionParametersToJsonSchema($functionSchema->parameters, $tool->strict),
            'strict' => $tool->strict,
        ];
    }

    /**
     * @param list<FunctionParameterSchema> $parameters
     * @return array<string, mixed>
     */
    private function functionParametersToJsonSchema(array $parameters, bool $strict): array
    {
        $properties = [];
        $required = [];

        foreach ($parameters as $parameter) {
            $property = $this->schemaTypeToJsonSchema($parameter->type);
            if ($parameter->description !== '') {
                $property['description'] = $parameter->description;
            }

            $properties[$parameter->name] = $property;

            if ($strict || (!$parameter->hasDefaultValue && !$parameter->allowsNull)) {
                $required[] = $parameter->name;
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? (object) [] : $properties,
            'additionalProperties' => false,
        ];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    private function formatReturnDescription(FunctionReturnSchema $return): string
    {
        if ($return->isVoid) {
            return 'Returns: void.';
        }

        if ($return->type instanceof ClassReferenceSchemaType && $return->type->className === MultiPrompt::class) {
            $description = 'Returns ordered multimodal content (text, images or files), not JSON.';
        } elseif ($return->type instanceof ClassReferenceSchemaType && in_array($return->type->className, [AiImage::class, ImagePrompt::class], true)) {
            $description = 'Returns image content with accompanying text, not JSON.';
        } elseif ($return->type instanceof PrimitiveSchemaType && $return->type->getKind() === PrimitiveSchemaType::STRING) {
            $description = 'Returns text.';
        } else {
            $jsonSchema = $this->schemaTypeToJsonSchema($return->type);
            // Bei Unions beschreibt das Schema den Typ, nicht ein JSON-Encoding von Strings.
            $description = $this->containsStringType($return->type)
                ? 'Return type schema: ' . Toolkit::jsonEncode($jsonSchema) . '. String values are returned as text.'
                : 'Returns JSON matching this schema: ' . Toolkit::jsonEncode($jsonSchema);
        }

        if ($return->description !== '') {
            $description .= ' ' . $return->description;
        }

        return $description;
    }

    private function containsStringType(SchemaType $type): bool
    {
        if ($type instanceof PrimitiveSchemaType) {
            return $type->getKind() === PrimitiveSchemaType::STRING;
        }
        if ($type instanceof UnionSchemaType) {
            foreach ($type->types as $member) {
                if ($this->containsStringType($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function schemaTypeToJsonSchema(SchemaType $type): array
    {
        return (new JsonClassSchemaGenerator())
            ->generate($type, new JsonSchemaGeneratorOptions(JsonSchemaCompatibility::OpenAiStructuredOutput))
            ->toArray();
    }

    /**
     * @param PromptType|iterable<PromptType> $prompts
     * @return iterable<PromptType>
     */
    private function normalizePrompts(PromptType|iterable $prompts): iterable
    {
        if ($prompts instanceof PromptType) {
            yield $prompts;
            return;
        }

        foreach ($prompts as $prompt) {
            if (!$prompt instanceof PromptType) {
                throw new InvalidArgumentException('Expected only PromptType instances.');
            }

            yield $prompt;
        }
    }
}
