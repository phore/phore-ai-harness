<?php

declare(strict_types=1);

namespace Phore\AiHarness\Task;

use RuntimeException;

/** The model did not satisfy the explicit task completion contract. */
final class TaskCompletionException extends RuntimeException
{
}
