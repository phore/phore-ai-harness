<?php

declare(strict_types=1);

namespace Phore\AiHarness\Logging;

use Phore\AiHarness\Client\AiResponse;

/** @internal Mutable counters belong to one invocation, never to the facade. */
final class RunContext
{
    public int $requests = 0;
    public int $toolCalls = 0;
    public int $errors = 0;
    public int $retries = 0;
    public float $durationApi = 0;
    public float $durationTools = 0;
    public bool $retryPending = false;
    private ?int $latestInputTokens = null;
    private array $tokens = [
        'input_tokens' => null, 'output_tokens' => null, 'total_tokens' => null, 'cached_tokens' => null,
        'uncached_input_tokens' => null, 'cache_write_tokens' => null,
        'cache_write_30m_tokens' => null, 'cache_write_12h_tokens' => null,
    ];
    private readonly int $started;
    private readonly string $id;
    private bool $finished = false;
    private string $textBuffer = '';
    private \WeakMap $countedErrors;

    public function __construct(private readonly LoggerInterface $logger, private readonly string $model)
    {
        $this->started = hrtime(true);
        $this->id = bin2hex(random_bytes(8));
        $this->countedErrors = new \WeakMap();
    }

    public function emit(string $type, array $context = [], string $message = '', string $level = 'debug', ?RunStatistics $statistics = null): void
    {
        try {
            $this->logger->log(new LogEvent(
                Redactor::text($this->model), $type, $level, Redactor::text($message),
                Redactor::value($context), $statistics, $this->id,
            ));
        } catch (\Throwable) {
            // Diagnostic adapters must not change a result or mask the original exception.
        }
    }

    /** Buffer before redacting so a credential split across SSE chunks cannot escape. */
    public function text(string $delta): void
    {
        $this->textBuffer .= $delta;
        while (($end = strpos($this->textBuffer, "\n")) !== false) {
            $line = substr($this->textBuffer, 0, $end + 1);
            $this->textBuffer = substr($this->textBuffer, $end + 1);
            $this->emit('text_delta', message: $line);
        }
    }

    public function flushText(): void
    {
        if ($this->textBuffer !== '') {
            $line = $this->textBuffer;
            $this->textBuffer = '';
            $this->emit('text_delta', message: $line);
        }
        $this->emit('response_end');
    }

    /** Meldet den zuletzt gemessenen Kontext, bevor neue Tool-Ergebnisse gesendet werden. */
    public function logToolContext(string $tool): void
    {
        $this->emit('tool_context', ['tool' => $tool, 'input_tokens' => $this->latestInputTokens], level: 'info');
    }

    public function addResponse(AiResponse $response): void
    {
        $input = $response->body['usage']['input_tokens'] ?? null;
        $values = [
            'input_tokens' => $input,
            'output_tokens' => $response->body['usage']['output_tokens'] ?? null,
            'total_tokens' => $response->body['usage']['total_tokens'] ?? null,
            'cached_tokens' => $response->body['usage']['input_tokens_details']['cached_tokens'] ?? null,
        ];
        if (is_int($input) && $input >= 0) {
            $this->latestInputTokens = $input;
            $usage = $response->getUsage();
            $values += [
                'uncached_input_tokens' => $usage->uncachedInputTokens,
                'cache_write_tokens' => $usage->cacheWriteTokens,
                'cache_write_30m_tokens' => $usage->cacheWrite30mTokens,
                'cache_write_12h_tokens' => $usage->cacheWrite12hTokens,
            ];
        }
        foreach ($values as $key => $value) {
            if (is_int($value)) {
                if ($key === 'cached_tokens') {
                    $value = max(0, is_int($input) ? min($value, $input) : $value);
                }
                $this->tokens[$key] = ($this->tokens[$key] ?? 0) + $value;
            }
        }
    }

    public function error(\Throwable $error, array $context = [], string $message = 'Run failed; exception propagated.', bool $deduplicate = true): void
    {
        if ($deduplicate && isset($this->countedErrors[$error])) {
            return;
        }
        if ($deduplicate) {
            $this->countedErrors[$error] = true;
        }
        $this->errors++;
        // Exception messages may contain arbitrary credentials or full request bodies.
        $detail = sprintf('%s (%s, code %s, retries %d)', $message, $error::class, $error->getCode(), $this->retries);
        $this->emit('warning', [...$context, 'error_class' => $error::class, 'retry' => $this->retries], $detail, 'warning');
    }

    public function finish(string $status): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $this->flushText();
        $this->emit('stats', statistics: new RunStatistics(
            $status, $this->requests, $this->toolCalls, $this->errors, $this->retries,
            $this->tokens['input_tokens'], $this->tokens['output_tokens'], $this->tokens['total_tokens'],
            (hrtime(true) - $this->started) / 1e9, $this->durationApi, $this->durationTools,
            $this->tokens['cached_tokens'],
            $this->tokens['uncached_input_tokens'],
            $this->tokens['cache_write_tokens'],
            $this->tokens['cache_write_30m_tokens'],
            $this->tokens['cache_write_12h_tokens'],
        ));
    }
}
