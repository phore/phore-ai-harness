<?php

declare(strict_types=1);

namespace Phore\AiHarness\Tools\ContextRewind;

use Phore\AiHarness\ToolType\AiToolSet;

/**
 * Opt into model-controlled context rewinds during task() only.
 *
 * The tool set contains immutable configuration; checkpoints and limits are
 * scoped to each task invocation. Other run modes do not expose the tool.
 */
final readonly class ContextRewindToolSet implements AiToolSet
{
    private ContextRewindTool $tool;

    /**
     * @param int|null $maxRewinds Positive maximum per task, or null for unlimited rewinds.
     * @throws \InvalidArgumentException If a non-null maxRewinds is not positive.
     * @example $context->addToolSet(new ContextRewindToolSet(maxRewinds: 5));
     * @see \Phore\AiHarness\AiContext::task()
     */
    public function __construct(?int $maxRewinds = null)
    {
        $this->tool = new ContextRewindTool($maxRewinds);
    }

    /** @return list<ContextRewindTool> */
    public function getTools(): array
    {
        return [$this->tool];
    }
}
