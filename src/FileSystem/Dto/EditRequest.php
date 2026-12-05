<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Dto;

/** @internal Typed tool schema; decoded callback arguments remain arrays. */
final readonly class EditRequest
{
    /** @var \Phore\AiHarness\Edit\TextReplacement[] */
    public array $edits;

    /**
     * @param string $path Editable virtual file.
     * @param \Phore\AiHarness\Edit\TextReplacement[] $edits Exact replacements against this entry's original file content.
     */
    public function __construct(
        public string $path,
        array $edits,
    ) {
        $this->edits = $edits;
    }
}
