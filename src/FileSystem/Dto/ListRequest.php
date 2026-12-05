<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Dto;

/** @internal Typed tool schema; decoded callback arguments remain arrays. */
final readonly class ListRequest
{
    /**
     * @param string $path Virtual path; empty for the root (default).
     * @param bool $recursive List descendants recursively; default false.
     * @param int $offset Start at 0; continue with nextOffset.
     * @param int $limit Requested entries; default 50, capped by policy.
     */
    public function __construct(
        public string $path,
        public bool $recursive,
        public int $offset,
        public int $limit,
    ) {
    }
}
