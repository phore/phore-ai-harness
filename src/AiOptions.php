<?php

declare(strict_types=1);

namespace Phore\AiHarness;

use InvalidArgumentException;
use Phore\AiHarness\Client\OpenAiClient;
use Phore\AiHarness\Logging\LoggerInterface;

/**
 * Typed defaults shared by AI context operations.
 *
 * The object represents only common provider/runtime options. Operation-specific
 * settings such as input, output_class or image options remain per-call arrays.
 *
 * @see AiContext
 * @see Helper\Toolkit::createAi()
 */
final readonly class AiOptions
{
    public const KEYS = [
        'client',
        'model',
        'reasoning',
        'timeout',
        'connect_timeout',
        'debug_log',
        'max_output_tokens',
        'max_callback_rounds',
        'compaction_threshold',
    ];

    public ?int $compactionThreshold;
    private bool $hasCompactionThreshold;

    /**
     * @param array<string, mixed>|null $reasoning Responses API reasoning config.
     * @param int|null $maxCallbackRounds Positive limit per operation, or null for unlimited callback rounds.
     * @param int|null|false $compactionThreshold Positive token threshold, null to disable, false to inherit.
     * @throws InvalidArgumentException For non-positive timeout or limit values.
     * @example $options = new AiOptions(model: 'gpt-5.4-mini', debugLog: true);
     * @see fromArray()
     */
    public function __construct(
        public OpenAiClient|string|null $client = null,
        public ?string $model = null,
        public ?array $reasoning = ['effort' => 'low'],
        public ?int $timeout = null,
        public ?int $connectTimeout = null,
        public bool|LoggerInterface $debugLog = false,
        public ?int $maxOutputTokens = null,
        public ?int $maxCallbackRounds = null,
        int|null|false $compactionThreshold = false,
    ) {
        $this->hasCompactionThreshold = $compactionThreshold !== false;
        $this->compactionThreshold = $compactionThreshold === false ? null : $compactionThreshold;
        if ($this->compactionThreshold !== null && $this->compactionThreshold <= 0) {
            throw new InvalidArgumentException('compaction_threshold must be a positive integer or null.');
        }
        if ($maxOutputTokens !== null && $maxOutputTokens <= 0) {
            throw new InvalidArgumentException('max_output_tokens must be a positive integer.');
        }
        if ($maxCallbackRounds !== null && $maxCallbackRounds <= 0) {
            throw new InvalidArgumentException('max_callback_rounds must be a positive integer.');
        }
        if ($timeout !== null && $timeout <= 0) {
            throw new InvalidArgumentException('timeout must be a positive integer.');
        }
        if ($connectTimeout !== null && $connectTimeout <= 0) {
            throw new InvalidArgumentException('connect_timeout must be a positive integer.');
        }
    }

    /**
     * Normalize an options array or pass an existing instance through unchanged.
     *
     * Unknown keys fail immediately so misspelled context defaults cannot be
     * silently ignored. Array keys use the existing helper API names.
     *
     * @param array<string, mixed>|self $options
     * @throws InvalidArgumentException For unknown keys or invalid value types.
     * @example $options = AiOptions::fromArray(['model' => 'gpt-5.4-mini']);
     * @example $same = AiOptions::fromArray($options);
     * @see toArray()
     */
    public static function fromArray(array|self $options): self
    {
        if ($options instanceof self) {
            return $options;
        }

        $unknown = array_values(array_diff(array_keys($options), self::KEYS));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown AI option(s): ' . implode(', ', $unknown));
        }

        $client = $options['client'] ?? null;
        if (!$client instanceof OpenAiClient && !is_string($client) && $client !== null) {
            throw new InvalidArgumentException('client must be an OpenAiClient, DSN string or null.');
        }

        $model = $options['model'] ?? null;
        if ($model !== null && !is_string($model)) {
            throw new InvalidArgumentException('model must be a string or null.');
        }

        $reasoning = array_key_exists('reasoning', $options)
            ? $options['reasoning']
            : ['effort' => 'low'];
        if ($reasoning !== null && !is_array($reasoning)) {
            throw new InvalidArgumentException('reasoning must be an array or null.');
        }

        $timeout = $options['timeout'] ?? null;
        if ($timeout !== null && !is_int($timeout)) {
            throw new InvalidArgumentException('timeout must be an integer or null.');
        }

        $connectTimeout = $options['connect_timeout'] ?? null;
        if ($connectTimeout !== null && !is_int($connectTimeout)) {
            throw new InvalidArgumentException('connect_timeout must be an integer or null.');
        }

        $debugLog = $options['debug_log'] ?? false;
        if (!is_bool($debugLog) && !$debugLog instanceof LoggerInterface) {
            throw new InvalidArgumentException('debug_log must be a boolean or LoggerInterface.');
        }

        $maxOutputTokens = $options['max_output_tokens'] ?? null;
        if ($maxOutputTokens !== null && !is_int($maxOutputTokens)) {
            throw new InvalidArgumentException('max_output_tokens must be an integer or null.');
        }

        $maxCallbackRounds = $options['max_callback_rounds'] ?? null;
        if ($maxCallbackRounds !== null && !is_int($maxCallbackRounds)) {
            throw new InvalidArgumentException('max_callback_rounds must be an integer or null.');
        }

        $compactionThreshold = false;
        if (array_key_exists('compaction_threshold', $options)) {
            $compactionThreshold = $options['compaction_threshold'];
            if ($compactionThreshold !== null && !is_int($compactionThreshold)) {
                throw new InvalidArgumentException('compaction_threshold must be an integer or null.');
            }
        }

        return new self(
            client: $client,
            model: $model,
            reasoning: $reasoning,
            timeout: $timeout,
            connectTimeout: $connectTimeout,
            debugLog: $debugLog,
            maxOutputTokens: $maxOutputTokens,
            maxCallbackRounds: $maxCallbackRounds,
            compactionThreshold: $compactionThreshold,
        );
    }

    /**
     * Convert to the existing common helper option names.
     *
     * @return array{client: OpenAiClient|string|null, model: ?string, reasoning: array<string, mixed>|null, timeout: ?int, connect_timeout: ?int, debug_log: bool|LoggerInterface, max_output_tokens: ?int, max_callback_rounds: ?int, compaction_threshold?: ?int}
     * @example $array = $options->toArray();
     * @see fromArray()
     */
    public function toArray(): array
    {
        return [
            'client' => $this->client,
            'model' => $this->model,
            'reasoning' => $this->reasoning,
            'timeout' => $this->timeout,
            'connect_timeout' => $this->connectTimeout,
            'debug_log' => $this->debugLog,
            'max_output_tokens' => $this->maxOutputTokens,
            'max_callback_rounds' => $this->maxCallbackRounds,
            ...($this->hasCompactionThreshold ? ['compaction_threshold' => $this->compactionThreshold] : []),
        ];
    }
}
