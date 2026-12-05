<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Dto;

/** @internal Typed tool schema; decoded callback arguments remain arrays. */
final readonly class HistoryRequest
{
    /**
     * @param string $path Virtual file whose revisions should be listed.
     * @param int $limit Requested revisions; default 20.
     */
    public function __construct(
        public string $path,
        public int $limit,
    ) {
    }
}
