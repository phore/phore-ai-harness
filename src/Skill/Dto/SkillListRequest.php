<?php

declare(strict_types=1);

namespace Phore\AiHarness\Skill\Dto;

/** @internal Tool schema for one catalog or resource-list request. */
final readonly class SkillListRequest
{
    /**
     * @param string|null $skill Exact skill name, or null for type=skills.
     * @param string $type One of skills, references, assets or scripts.
     */
    public function __construct(
        public ?string $skill,
        public string $type,
    ) {
    }
}
