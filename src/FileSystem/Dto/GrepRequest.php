<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Dto;

/** @internal Typed tool schema; decoded callback arguments remain arrays. */
final readonly class GrepRequest
{
    /**
     * @param string $query Literal UTF-8 search text.
     * @param string $path Virtual path; empty for the root.
     * @param int $before Preceding context lines; default 0.
     * @param int $after Following context lines; default 0.
     * @param int $offset Start at 0; continue with nextOffset.
     * @param int $limit Requested matching lines; default 20, capped by policy.
     * @param string $glob Empty for all allowed files; otherwise a basename or rooted glob.
     */
    public function __construct(
        public string $query,
        public string $path,
        public int $before,
        public int $after,
        public int $offset,
        public int $limit,
        public string $glob,
    ) {
    }
}
