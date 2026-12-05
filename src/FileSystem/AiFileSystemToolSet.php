<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem;

use InvalidArgumentException;
use LogicException;
use Phore\AiHarness\ToolType\AiToolSet;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\RecoverableToolException;
use RuntimeException;

final class AiFileSystemToolSet implements AiToolSet
{
    /** @var array<string, AiFileSystem> */
    private array $fileSystems = [];

    /** @var list<CallbackTool> */
    private array $tools;

    public function __construct()
    {
        $this->tools = [
            new CallbackTool(
                [$this, 'listFileSystems'],
                'filesystem_list_systems',
                'List AI filesystems with IDs, descriptions, root status and explicit files.',
            ),
            new CallbackTool(
                [$this, 'listFiles'],
                'filesystem_list',
                'List files or directories in one AI filesystem with bounded pagination. To list the filesystem root, omit path or pass an empty string. Do not use "." as the path.',
            ),
            new CallbackTool(
                [$this, 'grep'],
                'filesystem_grep',
                'Search literal text with bounded, match-centered UTF-8 excerpts. Use before=0 and after=0 unless context is needed; glob="" means all allowed files, "*.md" narrows to Markdown. Limits apply to matching lines, displayed line bytes and total JSON bytes. Follow nextOffset; inspect excerptTruncated and scanComplete.',
            ),
            new CallbackTool(
                [$this, 'readFile'],
                'filesystem_read',
                'Read a UTF-8 line window within the host output-byte budget. Start with startByte=0; follow nextStartLine and nextStartByte when hasMore is true. startByte is a zero-based byte position inside startLine, never an original-file offset. Only content is file text; check contentHash when continuing.',
            ),
            new CallbackTool(
                [$this, 'editFile'],
                'filesystem_edit',
                'Apply exact replacements or one full rewrite to an editable UTF-8 text file. '
                    . 'Successful edits are verified automatically against the saved bytes. '
                    . 'Use the returned bounded diff and verified flag; do not reread solely to confirm a successful edit. '
                    . 'diffTruncated limits the displayed diff, not verification. Read only if additional source context is needed.',
            ),
            new CallbackTool(
                [$this, 'fileOperations'],
                'filesystem_operations',
                'Batch basic file and directory mutations in one filesystem. '
                    . 'Group known operations in one ordered list; each runs against the state left by earlier operations. '
                    . 'Operations: create_file, delete_file, move_file, create_directory, delete_directory, move_directory. '
                    . 'Use targetPath only for moves and content only for create_file; otherwise pass null. '
                    . 'Existing policies apply: no overwrites, symlinks or recursive deletion; parents must exist. '
                    . 'Recoverable errors are reported per operation, and remaining operations still run. '
                    . 'Inspect failures before retrying only the operations still needed.',
            ),
            new CallbackTool(
                [$this, 'history'],
                'filesystem_history',
                'List saved revisions for one file from the default memory or injected store.',
            ),
            new CallbackTool(
                [$this, 'restore'],
                'filesystem_restore',
                'Restore a saved revision when the resulting edit, create or delete is permitted.',
            ),
        ];
    }

    /**
     * Return the stable callback tools contributed by this set.
     *
     * @return list<CallbackTool>
     * @example $context->addToolSet(new AiFileSystemToolSet());
     * @see AiToolSet
     */
    public function getTools(): array
    {
        return $this->tools;
    }

    /**
     * Register one filesystem routing target by its stable ID.
     *
     * @return $this
     * @throws InvalidArgumentException When another filesystem already uses the ID.
     * @example $toolSet->addFileSystem($fileSystem);
     * @see AiFileSystem::__construct()
     */
    public function addFileSystem(AiFileSystem $fileSystem): self
    {
        if (isset($this->fileSystems[$fileSystem->id])) {
            if ($this->fileSystems[$fileSystem->id] === $fileSystem) {
                return $this;
            }
            throw new InvalidArgumentException('Duplicate AI filesystem ID: ' . $fileSystem->id);
        }

        $this->fileSystems[$fileSystem->id] = $fileSystem;

        return $this;
    }

    public function getFileSystem(string $id): ?AiFileSystem
    {
        return $this->fileSystems[$id] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function listFileSystems(): array
    {
        return array_map(
            static fn (AiFileSystem $fileSystem): array => $fileSystem->describe(),
            array_values($this->fileSystems),
        );
    }

    /** @return array<string, mixed> */
    public function listFiles(
        string $fileSystemId,
        string $path = '',
        bool $recursive = false,
        int $offset = 0,
        int $limit = 50,
    ): array {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->list(
                $path,
                $recursive,
                $offset,
                $limit,
            ),
            __FUNCTION__, $path,
        );
    }

    /**
     * Search allowed files with bounded excerpts and matching-line pagination.
     *
     * @param string $fileSystemId Registered filesystem ID.
     * @param string $query Literal UTF-8 search text.
     * @param string $path Virtual path; empty for the root.
     * @param int $before Use 0 unless preceding context is needed.
     * @param int $after Use 0 unless following context is needed.
     * @param int $offset Start at 0; continue with nextOffset.
     * @param int $limit Requested matching lines; host policy caps it.
     * @param string $glob Use an empty string for all allowed files or a basename/rooted glob.
     * @return array<string, mixed> Bounded matches and completeness metadata.
     * @throws RecoverableToolException If the filesystem or arguments are invalid.
     * @example $tools->grep('site', 'cdn.leuffen.de', 'docs', glob: '*.md');
     * @see AiFileSystem::grep()
     */
    public function grep(
        string $fileSystemId,
        string $query,
        string $path = '',
        int $before = 0,
        int $after = 0,
        int $offset = 0,
        int $limit = 20,
        string $glob = '',
    ): array {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->grep(
                $query,
                $path,
                $before,
                $after,
                $offset,
                $limit,
                $glob,
            ),
            __FUNCTION__, $path,
        );
    }

    /**
     * Read bounded content, including byte windows inside an unusually long line.
     *
     * @param string $fileSystemId Registered filesystem ID.
     * @param string $path Searchable virtual file.
     * @param int $startLine One-based first line.
     * @param int $lineCount Maximum requested lines, capped by the filesystem.
     * @param int $startByte Use 0 initially; continue with nextStartByte on nextStartLine.
     * @return array<string, mixed> File text, hash, positions and continuation metadata.
     * @throws RecoverableToolException If the filesystem, file or byte boundary is invalid.
     * @example $tools->readFile('site', 'docs/index.md', 1, 50, 0);
     * @see AiFileSystem::read()
     */
    public function readFile(
        string $fileSystemId,
        string $path,
        int $startLine = 1,
        int $lineCount = 200,
        int $startByte = 0,
    ): array {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->read(
                $path,
                $startLine,
                $lineCount,
                $startByte,
            ),
            __FUNCTION__, $path,
        );
    }

    /**
     * @param \Phore\AiHarness\Edit\TextReplacement[] $edits Exact edits against the original file content.
     * @return array<string, mixed>
     */
    public function editFile(string $fileSystemId, string $path, array $edits): array
    {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->edit($path, $edits),
            __FUNCTION__, $path,
        );
    }

    /**
     * Execute ordered file and directory operations through the existing routed mutation methods.
     *
     * Each operation observes the state left by previous operations. Successful operations
     * are not rolled back when another operation fails. Recoverable errors are collected
     * before reporting the batch outcome; unexpected fatal errors still abort.
     *
     * @param string $fileSystemId Registered filesystem ID.
     * @param \Phore\AiHarness\FileSystem\Dto\FileOperation[] $operations Non-empty ordered list of operations.
     * @return array<string, mixed> Indexed outcomes in input order.
     * @throws RecoverableToolException After all operations have been attempted if any recoverable error occurred.
     * @example $tools->fileOperations('backend', [['operation' => 'delete_file', 'path' => 'docs/obsolete.md']]);
     * @see AiFileSystem::move()
     */
    public function fileOperations(string $fileSystemId, array $operations): array
    {
        if (!array_is_list($operations) || $operations === []) {
            throw new RecoverableToolException('operations must be a non-empty list.');
        }

        $results = [];
        $hasFailures = false;
        foreach ($operations as $index => $operation) {
            $action = is_array($operation) ? ($operation['operation'] ?? null) : null;
            $path = is_array($operation) ? ($operation['path'] ?? null) : null;
            $targetPath = is_array($operation) ? ($operation['targetPath'] ?? null) : null;
            $content = is_array($operation) ? ($operation['content'] ?? null) : null;
            $entry = ['index' => $index, 'operation' => is_string($action) ? $action : null];

            // Validierung und Ausführung bleiben pro Operation isoliert.
            try {
                if (!is_array($operation) || !is_string($action) || !is_string($path)
                    || array_diff(array_keys($operation), ['operation', 'path', 'targetPath', 'content']) !== []
                    || ($targetPath !== null && !is_string($targetPath))
                    || ($content !== null && !is_string($content))
                ) {
                    throw new RecoverableToolException('Expected operation and path strings, with nullable targetPath and content strings.');
                }
                if (in_array($action, ['move_file', 'move_directory'], true) !== ($targetPath !== null)) {
                    throw new RecoverableToolException('targetPath is required for moves and must be null for other operations.');
                }
                if (($action === 'create_file') !== ($content !== null)) {
                    throw new RecoverableToolException('content is required for create_file and must be null for other operations.');
                }

                $result = match ($action) {
                    'create_file' => $this->createFile($fileSystemId, $path, $content),
                    'delete_file' => $this->deleteFile($fileSystemId, $path),
                    'move_file' => $this->moveFile($fileSystemId, $path, $targetPath),
                    'create_directory' => $this->createDirectory($fileSystemId, $path),
                    'delete_directory' => $this->deleteDirectory($fileSystemId, $path),
                    'move_directory' => $this->moveDirectory($fileSystemId, $path, $targetPath),
                    default => throw new RecoverableToolException('Unknown filesystem operation: ' . $action),
                };
                $results[] = $entry + $result;
            } catch (RecoverableToolException $error) {
                $hasFailures = true;
                $results[] = $entry + [
                    'path' => is_string($path) ? $path : null,
                    'targetPath' => is_string($targetPath) ? $targetPath : null,
                    'status' => 'failed',
                    'error' => $error->getMessage(),
                ];
            }
        }

        // Erst nach dem letzten Eintrag den aggregierten Fehler an das Modell melden.
        if ($hasFailures) {
            throw new RecoverableToolException(
                'All operations were attempted in order. Successful operations are already applied. '
                    . 'Check the current state of failed operations before retrying only those still needed.',
                result: ['operations' => $results],
            );
        }

        return ['ok' => true, 'operations' => $results];
    }

    /**
     * Create a UTF-8 text file through the routed filesystem.
     *
     * Creation requires both a configured root and the policy
     * allowlist. Hook validation failures are surfaced as recoverable tool errors.
     *
     * @return array<string, mixed>
     * @example $toolSet->createFile('backend', 'app/docs/generated.md', "# Generated\n");
     * @see AiFileSystem::create()
     */
    public function createFile(string $fileSystemId, string $path, string $content): array
    {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->create($path, $content),
            __FUNCTION__, $path,
        );
    }

    /**
     * Delete one explicitly permitted text file through the routed filesystem.
     *
     * @return array<string, mixed>
     * @example $toolSet->deleteFile('backend', 'app/docs/generated/old.md');
     * @see AiFileSystem::delete()
     */
    public function deleteFile(string $fileSystemId, string $path): array
    {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->delete($path),
            __FUNCTION__, $path,
        );
    }

    /**
     * Move a file through the routed filesystem.
     *
     * @return array<string, mixed>
     * @example $toolSet->moveFile('backend', 'drafts/a.md', 'pages/a.md');
     * @see AiFileSystem::move()
     */
    public function moveFile(string $fileSystemId, string $path, string $targetPath): array
    {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->move($path, $targetPath),
            __FUNCTION__, $path, $targetPath,
        );
    }

    public function createDirectory(string $fileSystemId, string $path): array
    {
        return $this->call($fileSystemId, static fn (AiFileSystem $fs): array => $fs->createDirectory($path), __FUNCTION__, $path);
    }

    public function deleteDirectory(string $fileSystemId, string $path): array
    {
        return $this->call($fileSystemId, static fn (AiFileSystem $fs): array => $fs->deleteDirectory($path), __FUNCTION__, $path);
    }

    public function moveDirectory(string $fileSystemId, string $path, string $targetPath): array
    {
        return $this->call($fileSystemId, static fn (AiFileSystem $fs): array => $fs->moveDirectory($path, $targetPath), __FUNCTION__, $path, $targetPath);
    }

    /** @return array<string, mixed> */
    public function history(string $fileSystemId, string $path, int $limit = 20): array
    {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->history($path, $limit),
             __FUNCTION__, $path,
        );
    }

    /** @return array<string, mixed> */
    public function restore(string $fileSystemId, string $path, int $revisionId): array
    {
        return $this->call(
            $fileSystemId,
            static fn (AiFileSystem $fileSystem): array => $fileSystem->restore($path, $revisionId),
             __FUNCTION__, $path,
        );
    }

    private function call(string $fileSystemId, callable $callback, string $operation, string $path, ?string $targetPath = null): array
    {
        $fileSystem = $this->fileSystems[$fileSystemId] ?? null;
        if ($fileSystem === null) {
            throw new RecoverableToolException('Unknown AI filesystem ID: ' . $fileSystemId);
        }

        // Der Router erfasst Operation und Pfad, aber keine Dateiinhalte oder Suchbegriffe.
        $label = sprintf('Filesystem %s: %s %s', $fileSystemId, $operation, $path === '' ? '.' : $path);
        if ($targetPath !== null) {
            $label .= ' -> ' . $targetPath;
        }
        try {
            $result = $callback($fileSystem);
        } catch (\Throwable $error) {
            $fileSystem->logger?->log(new \Phore\AiHarness\Logging\LogEvent('', 'filesystem', 'warning', $label . ' failed (' . $error::class . ')'));
            if ($error instanceof InvalidArgumentException || $error instanceof LogicException || $error instanceof RuntimeException) {
                throw new RecoverableToolException($error->getMessage(), previous: $error);
            }
            throw $error;
        }
        $level = in_array($operation, ['listFiles', 'grep', 'readFile', 'history'], true) ? 'info' : 'notice';
        $fileSystem->logger?->log(new \Phore\AiHarness\Logging\LogEvent('', 'filesystem', $level, $label));
        return $result;
    }
}
