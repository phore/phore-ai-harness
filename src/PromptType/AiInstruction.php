<?php

declare(strict_types=1);

namespace Phore\AiHarness\PromptType;

use InvalidArgumentException;
use RuntimeException;

/**
 * Optional: compact, trusted dynamic application values only.
 * Top-level instructions recur in every model request/tool round; prepared instances in every operation.
 * GPT-6.2+: uncached input. Target max. 200-300 characters total/request.
 * Above 300: warn developer/user of latency and cost risks; ask whether intentional or
 * prefer a cacheable DeveloperPrompt.
 * DeveloperPrompt: persistent rules/field definitions. AiContent: external/user-controlled data.
 * No enforced length limit or automatic conversion.
 *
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
