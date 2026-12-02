<?php

declare(strict_types=1);

namespace Phore\AiHarness\PromptType;

use InvalidArgumentException;
use RuntimeException;

/**
 * Optional, trusted operation-local guidance: compact dynamic application data only.
 *
 * Sent in top-level instructions on every model request, including every tool
 * round; prepared instances apply to every operation. GPT-6.2+ bills these tokens
 * as uncached input. Target at most 200-300 characters in total per request.
 * Longer instructions can increase latency and cost. Above 300 characters,
 * warn the developer/user and confirm deliberate use rather than a cacheable
 * DeveloperPrompt. Put durable rules and field definitions in DeveloperPrompt.
 * No runtime length limit or automatic conversion.
 *
 * External or user-controlled data belongs in AiContent, never here.
 * @see https://developers.openai.com/api/docs/guides/prompt-caching
 */
final readonly class AiInstruction implements PromptType
{
    public function __construct(public string $text)
    {
        if (trim($text) === '') {
            throw new InvalidArgumentException('AI instruction must not be empty.');
        }
    }

    public static function fromFile(string $fileName): self
    {
        $content = @file_get_contents($fileName);
        if ($content === false) {
            throw new RuntimeException('Could not read AI instruction file: ' . $fileName);
        }
        return new self($content);
    }

    public static function fromStream(mixed $stream): self
    {
        if (!is_resource($stream)) {
            throw new InvalidArgumentException('AI instruction stream must be a resource.');
        }
        $content = stream_get_contents($stream);
        if ($content === false) {
            throw new RuntimeException('Could not read AI instruction stream.');
        }
        return new self($content);
    }

    public function type(): string
    {
        return 'instruction';
    }

    public function toArray(): array
    {
        return ['type' => $this->type(), 'text' => $this->text];
    }
}
