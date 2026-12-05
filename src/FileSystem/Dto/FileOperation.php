<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Dto;

/** @internal Typed tool schema; decoded callback arguments remain arrays. */
final readonly class FileOperation
{
    /**
     * @param string $operation create_file, delete_file, move_file, create_directory, delete_directory or move_directory.
     * @param string $path Source or creation path relative to the filesystem root.
     * @param string|null $targetPath Destination for move_file or move_directory; otherwise null.
     * @param string|null $content UTF-8 file content for create_file (including empty text); otherwise null.
     */
    public function __construct(
        public string $operation,
        public string $path,
        public ?string $targetPath,
        public ?string $content,
    ) {
    }
}
