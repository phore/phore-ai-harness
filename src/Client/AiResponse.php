<?php

declare(strict_types=1);

namespace Phore\AiHarness\Client;

use Phore\AiHarness\Result\UsageInfoType;

/**
 * Value object for a response returned by the OpenAI Responses API.
 */
final class AiResponse
{
    public static ?self $last = null;

    /**
     * @param array<string, list<string>> $headers
     * @param array<string, mixed> $body
     * @param array<int, array<string, mixed>> $streamEvents
     */
    public function __construct(
        public readonly int $statusCode,
        public readonly array $headers,
        public readonly array $body,
        public readonly string $rawBody,
        public readonly array $streamEvents = [],
    ) {
    }

    /**
     * @param array<string, list<string>> $headers
     */
    public static function fromJson(int $statusCode, array $headers, string $rawBody): self
    {
        $body = [];
        if ($rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $body = $decoded;
            }
        }

        return new self($statusCode, $headers, $body, $rawBody);
    }

    public function getId(): ?string
    {
        return isset($this->body['id']) && is_string($this->body['id']) ? $this->body['id'] : null;
    }

    public function getStatus(): ?string
    {
        return isset($this->body['status']) && is_string($this->body['status']) ? $this->body['status'] : null;
    }

    public function isCompleted(): bool
    {
        return $this->getStatus() === 'completed';
    }

    public function getHeader(string $name): ?string
    {
        $key = strtolower($name);
        return isset($this->headers[$key]) ? implode(', ', $this->headers[$key]) : null;
    }

    public function getUsage(): UsageInfoType
    {
        return UsageInfoType::fromResponseBody($this->body);
    }

    /**
     * Return final assistant text without intermediate commentary.
     *
     * A non-empty output array is authoritative, even when a convenience
     * output_text field contains an aggregate. Explicit final_answer messages
     * take precedence over legacy messages without a phase. If no final_answer
     * exists, only phase-less assistant messages are used. Missing roles are
     * accepted for legacy responses; other roles and non-output_text content
     * are excluded. Matching text blocks retain their original order.
     *
     * Commentary-only and tool-only turns return an empty string. The legacy
     * convenience field is used only without a non-empty output array. The
     * original body and streamEvents remain available unchanged for progress
     * rendering and conversation handling. This method does not check response
     * or message status; use isCompleted() separately to check response completion.
     *
     * @return string Final assistant text, legacy assistant text, or an empty string.
     * @example $answer = $response->getOutputText();
     * @see isCompleted()
     * @see https://developers.openai.com/api/docs/guides/deployment-checklist
     */
    public function getOutputText(): string
    {
        // Das Aggregat darf die Phasentrennung einer strukturierten Antwort nicht umgehen.
        $output = $this->body['output'] ?? null;
        if (!is_array($output) || $output === []) {
            return is_string($this->body['output_text'] ?? null) ? $this->body['output_text'] : '';
        }

        $finalText = '';
        $legacyText = '';
        $hasFinalAnswer = false;
        foreach ($output as $item) {
            if (
                !is_array($item)
                || ($item['type'] ?? null) !== 'message'
                || ($item['role'] ?? 'assistant') !== 'assistant'
            ) {
                continue;
            }
            $phase = $item['phase'] ?? null;
            if ($phase !== null && $phase !== 'final_answer') {
                continue;
            }
            // Auch ein leeres Final darf nicht durch aelteren Text ersetzt werden.
            if ($phase === 'final_answer') {
                $hasFinalAnswer = true;
            }
            $content = $item['content'] ?? null;
            if (!is_array($content)) {
                continue;
            }
            foreach ($content as $contentItem) {
                if (
                    !is_array($contentItem)
                    || ($contentItem['type'] ?? null) !== 'output_text'
                    || !is_string($contentItem['text'] ?? null)
                ) {
                    continue;
                }
                if ($phase === 'final_answer') {
                    $finalText .= $contentItem['text'];
                } else {
                    $legacyText .= $contentItem['text'];
                }
            }
        }

        return $hasFinalAnswer ? $finalText : $legacyText;
    }

    public function getErrorMessage(): ?string
    {
        $error = $this->body['error'] ?? null;
        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            return $error['message'];
        }
        if (isset($this->body['message']) && is_string($this->body['message'])) {
            return $this->body['message'];
        }

        return null;
    }
}
