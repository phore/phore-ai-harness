<?php

declare(strict_types=1);

namespace Phore\AiHarness\Helper;

use InvalidArgumentException;
use JsonException;
use Phore\AiHarness\Logging\ConsoleLogger;
use Phore\AiHarness\Logging\LoggerInterface;
use Phore\AiHarness\Client\OpenAiClient;
use Phore\AiHarness\PhoreAi;
use Phore\AiHarness\PromptType\PromptType;
use Phore\AiHarness\PromptType\TextPrompt;
use Phore\AiHarness\ToolType\ToolType;
use ReflectionClass;
use RuntimeException;

final class Toolkit
{
    private function __construct()
    {
    }

    /**
     * Encodes data as JSON using the project's default flags.
     *
     * @throws JsonException
     */
    public static function jsonEncode(mixed $data, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($data, $flags);
    }

    /**
     * Decodes any JSON value from raw model output.
     *
     * Markdown fenced JSON blocks are accepted and stripped before decoding.
     *
     * @throws JsonException
     */
    public static function decodeJsonOutputValue(string $output): mixed
    {
        $json = trim($output);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $json, $matches) === 1) {
            $json = trim($matches[1]);
        }

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Decodes a JSON object from raw model output.
     *
     * Markdown fenced JSON blocks are accepted and stripped before decoding.
     *
     * @return array<string, mixed>
     * @throws JsonException
     */
    public static function decodeJsonOutput(string $output): array
    {
        $decoded = self::decodeJsonOutputValue($output);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException('Expected JSON object output for casting.');
        }

        return $decoded;
    }

    public static function appendInstructions(?string $instructions, string $addition): string
    {
        if ($instructions === null || $instructions === '') {
            return $addition;
        }

        return $instructions . "\n\n" . $addition;
    }

    /**
     * Creates an OpenAI-compatible schema name from a class name.
     *
     * @param class-string $className
     */
    public static function schemaName(string $className): string
    {
        $shortName = (new ReflectionClass($className))->getShortName();
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '_', $shortName) ?: 'response';

        return substr($name, 0, 64);
    }

    /**
     * Creates a configured `PhoreAi` facade from common function options.
     *
     * @param array{client?: OpenAiClient|string|null, model?: string, reasoning?: array<string, mixed>|null, timeout?: int, connect_timeout?: int, debug_log?: bool|LoggerInterface, max_output_tokens?: ?int, max_callback_rounds?: ?int, compaction_threshold?: ?int} $options
     */
    public static function createAi(array $options = []): PhoreAi
    {
        $reasoning = array_key_exists('reasoning', $options) ? $options['reasoning'] : ['effort' => 'low'];
        if ($reasoning !== null && !is_array($reasoning)) {
            throw new InvalidArgumentException('reasoning must be an array or null.');
        }
        $debugLog = array_key_exists('debug_log', $options) ? $options['debug_log'] : false;
        if (!is_bool($debugLog) && !$debugLog instanceof LoggerInterface) {
            throw new InvalidArgumentException('debug_log must be a boolean or LoggerInterface.');
        }
        $logger = $debugLog === true ? new ConsoleLogger() : ($debugLog === false ? null : $debugLog);
        $client = $options['client'] ?? null;

        if (!$client instanceof OpenAiClient && (isset($options['timeout']) || isset($options['connect_timeout']))) {
            $client = self::createOpenAiClientWithTimeouts(
                is_string($client) ? $client : null,
                $options['timeout'] ?? OpenAiClient::DEFAULT_TIMEOUT,
                $options['connect_timeout'] ?? OpenAiClient::DEFAULT_CONNECT_TIMEOUT,
            );
        }

        $ai = (new PhoreAi($client, logger: $logger))->withReasoning($reasoning);

        if (isset($options['model'])) {
            $ai = $ai->withModel($options['model']);
        }

        $maxCallbackRounds = $options['max_callback_rounds'] ?? null;
        if ($maxCallbackRounds !== null && !is_int($maxCallbackRounds)) {
            throw new InvalidArgumentException('max_callback_rounds must be an integer or null.');
        }

        if (array_key_exists('compaction_threshold', $options)) {
            $threshold = $options['compaction_threshold'];
            if ($threshold !== null && !is_int($threshold)) {
                throw new InvalidArgumentException('compaction_threshold must be an integer or null.');
            }
            $ai = $ai->withCompactionThreshold($threshold);
        }

        return $ai->withResponseOptions(
            $options['max_output_tokens'] ?? null,
        )->withMaxCallbackRounds($maxCallbackRounds);
    }

    private static function createOpenAiClientWithTimeouts(?string $dsn, int $timeout, int $connectTimeout): OpenAiClient
    {
        if ($dsn === null) {
            return new OpenAiClient(timeout: $timeout, connectTimeout: $connectTimeout);
        }

        $prefix = 'openai:';
        if (!str_starts_with($dsn, $prefix)) {
            throw new InvalidArgumentException('Unsupported AI client DSN. Expected "openai:<apikey>".');
        }

        return new OpenAiClient(
            apiKey: substr($dsn, strlen($prefix)),
            timeout: $timeout,
            connectTimeout: $connectTimeout,
        );
    }

    /**
     * Normalizes strings, prompt instances and tool instances to values accepted by `PhoreAi::with()`.
     *
     * Plain strings are the convenience form for an explicit task instruction and
     * are therefore converted to instruction-enabled TextPrompt instances. Explicit
     * TextPrompt objects keep their safer default allowInstructions=false unless
     * the caller opts in.
     *
     * @param string|PromptType|ToolType|array<int, string|PromptType|ToolType> $prompts
     * @return list<PromptType|ToolType>
     */
    public static function normalizePromptItems(string|PromptType|ToolType|array $prompts): array
    {
        $items = is_array($prompts) ? $prompts : [$prompts];
        $normalized = [];

        foreach ($items as $item) {
            if (is_string($item)) {
                $normalized[] = new TextPrompt($item, allowInstructions: true);
                continue;
            }

            if ($item instanceof PromptType || $item instanceof ToolType) {
                $normalized[] = $item;
                continue;
            }

            throw new InvalidArgumentException('Expected string, PromptType or ToolType.');
        }

        return $normalized;
    }

    /**
     * Checks whether a normalized item list already contains a tool of the requested class.
     *
     * @param list<PromptType|ToolType> $items
     * @param class-string<ToolType> $className
     */
    public static function hasTool(array $items, string $className): bool
    {
        foreach ($items as $item) {
            if ($item instanceof $className) {
                return true;
            }
        }

        return false;
    }

    /**
     * Maps an OpenAI image output format option to a content type.
     */
    public static function contentTypeFromImageOutputFormat(string $outputFormat): string
    {
        return match ($outputFormat) {
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'image/png',
        };
    }
}
