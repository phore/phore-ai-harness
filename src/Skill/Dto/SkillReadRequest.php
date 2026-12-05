<?php

declare(strict_types=1);

namespace Phore\AiHarness\Skill\Dto;

/** @internal Tool schema for one resource page. */
final readonly class SkillReadRequest
{
    /**
     * @param string $skill Exact skill name.
     * @param string $path Skill-relative references/ or assets/ path.
     * @param int $offset Source byte offset; start at 0, then use nextOffset.
     * @param int $maxBytes Source byte limit from 4 to 65536; use 32768 by default.
     */
    public function __construct(
        public string $skill,
        public string $path,
        public int $offset,
        public int $maxBytes,
    ) {
    }
}
