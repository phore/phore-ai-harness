<?php

declare(strict_types=1);

namespace Phore\AiHarness\PromptType;

/**
 * Legacy explicit request-local batch instructions.
 *
 * @deprecated Automatic defaults use DefaultDeveloperPrompt at conversation start.
 *
 * This prompt is always an instruction source. It also tells the model to honor
 * the per-content source policy rendered from each PromptType's
 * allowInstructions flag.
 */
final readonly class DefaultSystemPrompt implements PromptType
{
    public const TEXT = DefaultDeveloperPrompt::TEXT;

    public function __construct(
        public string $text = self::TEXT,
    ) {
    }

    public function type(): string
    {
        return 'system';
    }

    /**
     * @return array{type: string, text: string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type(),
            'text' => $this->text,
        ];
    }
}
