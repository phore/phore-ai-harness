<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Dto;

/** @internal Typed tool schema; decoded callback arguments remain arrays. */
final readonly class RestoreRequest
{
    /**
     * @param string $path Virtual file to restore.
     * @param int $revisionId Saved revision ID for this file.
     */
    public function __construct(
        public string $path,
        public int $revisionId,
    ) {
    }
}
