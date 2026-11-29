<?php

declare(strict_types=1);

namespace Phore\AiHarness\PromptType;

use InvalidArgumentException;
use RuntimeException;

/**
 * Trusted developer guidance limited to the current operation.
 *
 * Sent through top-level instructions on every tool round of that operation.
 * Prepared AiInstruction instances are reapplied to every AiContext operation.
 * Use DeveloperPrompt for rules that should persist in the provider history.
 *
 * External or user-controlled data belongs in AiContent, never here.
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
