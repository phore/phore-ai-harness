<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Dto;

/** @internal Typed tool schema; decoded callback arguments remain arrays. */
final readonly class ReadRequest
{
    /**
     * @param string $path Searchable virtual file.
     * @param int $startLine One-based first line; default 1.
     * @param int $lineCount Requested lines; default 200, capped by policy.
     * @param int $startByte Zero-based byte position inside startLine; default 0.
     */
    public function __construct(
        public string $path,
        public int $startLine,
        public int $lineCount,
        public int $startByte,
    ) {
    }
}
