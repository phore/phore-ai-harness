<?php

declare(strict_types=1);

namespace Phore\AiHarness\PromptType;

use RuntimeException;

/**
 * Trusted application rules retained in the provider conversation.
 *
 * Prepared DeveloperPrompt instances are sent once when AiContext starts a
 * root. A DeveloperPrompt supplied to a later operation appends a persistent
 * rule update. Use AiInstruction for guidance limited to one operation.
 * Never put user-controlled documents or loaded skill bodies in this type.
 *
 * @see AiInstruction
 * @see https://developers.openai.com/api/docs/guides/conversation-state
 */
final readonly class DeveloperPrompt implements PromptType
{
    /**
     * Define persistent application instructions without making an API call.
     *
     * @param string $text Application-controlled rules for this conversation.
     * @example new DeveloperPrompt('You assist a website editor. Never commit.');
     * @see \Phore\AiHarness\AiContext::__construct()
     */
    public function __construct(public string $text)
    {
    }

    /**
     * Read a trusted application instruction file as persistent rules.
     *
     * @param string $fileName Local path controlled by the application.
     * @return self Instructions containing the complete file contents.
     * @throws RuntimeException If the file cannot be read, including its path.
     * @example $rules = DeveloperPrompt::fromFile('/app/prompts/editor.md');
     * @see TextPrompt::fromFile()
     */
    public static function fromFile(string $fileName): self
    {
        $content = @file_get_contents($fileName);
        if ($content === false) {
            throw new RuntimeException('Could not read developer prompt file: ' . $fileName);
        }

        return new self($content);
    }

    /**
     * Identify this trusted persistent instruction type.
     *
     * @return string The developer prompt type.
     * @example assert($rules->type() === 'developer');
     * @see PromptType::type()
     */
    public function type(): string
    {
        return 'developer';
    }

    /**
     * Describe this prompt for context fingerprints, without sending it.
     *
     * @return array{type: string, text: string} Type and original rule text.
     * @example $configuration = $rules->toArray();
     * @see \Phore\AiHarness\Client\OpenAI\OpenAiPromptTypeConverter::convert()
     */
    public function toArray(): array
    {
        return ['type' => $this->type(), 'text' => $this->text];
    }
}
