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
    private const BATCH_INSTRUCTIONS = ' Group known requests in one ordered requests array. Each entry is processed in order with its own limits. Recoverable errors are returned per entry; later entries still run.';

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
                [$this, 'listBatch'],
                'filesystem_list',
                'List files or directories for multiple requests in one AI filesystem with bounded pagination. Use path="" for the root, never ".". Follow nextOffset for each request.'
                    . self::BATCH_INSTRUCTIONS,
            ),
            new CallbackTool(
                [$this, 'grepBatch'],
                'filesystem_grep',
                'Search literal text for multiple requests with bounded, match-centered UTF-8 excerpts. Use before=0 and after=0 unless context is needed; glob="" means all allowed files. Follow nextOffset; inspect excerptTruncated and scanComplete per request.'
                    . self::BATCH_INSTRUCTIONS,
            ),
            new CallbackTool(
                [$this, 'readBatch'],
                'filesystem_read',
                'Read UTF-8 line windows from multiple files or locations. For each request, start with startByte=0 and follow nextStartLine and nextStartByte when hasMore is true. startByte is a zero-based byte position inside startLine, never an original-file offset. Only content is file text; check contentHash when continuing.'
                    . self::BATCH_INSTRUCTIONS,
            ),
            new CallbackTool(
                [$this, 'editBatch'],
                'filesystem_edit',
                'Apply exact replacements or one full rewrite per editable UTF-8 file. Group all edits for each file in one request. Each entry uses the file state at that entry. Successful edits are verified automatically against saved bytes. Use the bounded diff and verified flag; do not reread solely to confirm a successful edit. diffTruncated limits the displayed diff, not verification.'
                    . self::BATCH_INSTRUCTIONS . ' Successful mutations remain applied; inspect failed requests before retrying only those still needed.',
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
                [$this, 'historyBatch'],
                'filesystem_history',
                'List saved revisions for multiple files from the default memory or injected store.'
                    . self::BATCH_INSTRUCTIONS,
            ),
            new CallbackTool(
                [$this, 'restoreBatch'],
                'filesystem_restore',
                'Restore saved revisions for multiple files when the resulting edit, create or delete is permitted.'
                    . self::BATCH_INSTRUCTIONS . ' Successful mutations remain applied; inspect failed requests before retrying only those still needed.',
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

    /**
     * List multiple directory pages.
     * @param string $fileSystemId Registered filesystem ID.
     * @param \Phore\AiHarness\FileSystem\Dto\ListRequest[] $requests Non-empty ordered list of requests.
     * @return array<string, mixed> Indexed results in input order.
     * @throws RecoverableToolException After all requests are attempted if any recoverable error occurs.
     * @example $tools->listBatch('backend', [['path' => 'docs'], ['path' => 'src']]);
     * @see listFiles()
     */
    public function listBatch(string $fileSystemId, array $requests): array
    {
        return $this->executeBatch(
            $requests,
            function (array $request) use ($fileSystemId): array {
                $arguments = $this->normalizeBatchRequest($request, [], ['path' => '', 'recursive' => false, 'offset' => 0, 'limit' => 50]);
                return $this->listFiles($fileSystemId, ...$arguments);
            },
        );
    }

    /**
     * Search several literal queries or paths.
     * @param string $fileSystemId Registered filesystem ID.
     * @param \Phore\AiHarness\FileSystem\Dto\GrepRequest[] $requests Non-empty ordered list of requests.
     * @return array<string, mixed> Indexed results in input order.
     * @throws RecoverableToolException After all requests are attempted if any recoverable error occurs.
     * @example $tools->grepBatch('backend', [['query' => 'needle', 'path' => 'docs']]);
     * @see grep()
     */
    public function grepBatch(string $fileSystemId, array $requests): array
    {
        return $this->executeBatch(
            $requests,
            function (array $request) use ($fileSystemId): array {
                $arguments = $this->normalizeBatchRequest(
                    $request,
                    ['query' => 'string'],
                    ['path' => '', 'before' => 0, 'after' => 0, 'offset' => 0, 'limit' => 20, 'glob' => ''],
                );
                return $this->grep($fileSystemId, ...$arguments);
            },
        );
    }

    /**
     * Read several independent file windows.
     * @param string $fileSystemId Registered filesystem ID.
     * @param \Phore\AiHarness\FileSystem\Dto\ReadRequest[] $requests Non-empty ordered list of requests.
     * @return array<string, mixed> Indexed results in input order.
     * @throws RecoverableToolException After all requests are attempted if any recoverable error occurs.
     * @example $tools->readBatch('backend', [['path' => 'docs/index.md'], ['path' => 'docs/contact.md']]);
     * @see readFile()
     */
    public function readBatch(string $fileSystemId, array $requests): array
    {
        return $this->executeBatch(
            $requests,
            function (array $request) use ($fileSystemId): array {
                $arguments = $this->normalizeBatchRequest($request, ['path' => 'string'], ['startLine' => 1, 'lineCount' => 200, 'startByte' => 0]);
                return $this->readFile($fileSystemId, ...$arguments);
            },
        );
    }

    /**
     * Apply edits to multiple files in order.
     * @param string $fileSystemId Registered filesystem ID.
     * @param \Phore\AiHarness\FileSystem\Dto\EditRequest[] $requests Non-empty ordered list of requests.
     * @return array<string, mixed> Indexed results in input order.
     * @throws RecoverableToolException After all requests are attempted if any recoverable error occurs.
     * @example $tools->editBatch('backend', [['path' => 'docs/a.md', 'edits' => [['search' => 'Old', 'replacement' => 'New']]]]);
     * @see editFile()
     */
    public function editBatch(string $fileSystemId, array $requests): array
    {
        return $this->executeBatch(
            $requests,
            function (array $request) use ($fileSystemId): array {
                $arguments = $this->normalizeBatchRequest($request, ['path' => 'string', 'edits' => 'array']);
                return $this->editFile($fileSystemId, ...$arguments);
            },
            mutates: true,
        );
    }

    /**
     * List revision history for multiple files.
     * @param string $fileSystemId Registered filesystem ID.
     * @param \Phore\AiHarness\FileSystem\Dto\HistoryRequest[] $requests Non-empty ordered list of requests.
     * @return array<string, mixed> Indexed results in input order.
     * @throws RecoverableToolException After all requests are attempted if any recoverable error occurs.
     * @example $tools->historyBatch('backend', [['path' => 'docs/a.md'], ['path' => 'docs/b.md']]);
     * @see history()
     */
    public function historyBatch(string $fileSystemId, array $requests): array
    {
        return $this->executeBatch(
            $requests,
            function (array $request) use ($fileSystemId): array {
                $arguments = $this->normalizeBatchRequest($request, ['path' => 'string'], ['limit' => 20]);
                return $this->history($fileSystemId, ...$arguments);
            },
        );
    }

    /**
     * Restore multiple file revisions in order.
     * @param string $fileSystemId Registered filesystem ID.
     * @param \Phore\AiHarness\FileSystem\Dto\RestoreRequest[] $requests Non-empty ordered list of requests.
     * @return array<string, mixed> Indexed results in input order.
     * @throws RecoverableToolException After all requests are attempted if any recoverable error occurs.
     * @example $tools->restoreBatch('backend', [['path' => 'docs/a.md', 'revisionId' => 12]]);
     * @see restore()
     */
    public function restoreBatch(string $fileSystemId, array $requests): array
    {
        return $this->executeBatch(
            $requests,
            function (array $request) use ($fileSystemId): array {
                $arguments = $this->normalizeBatchRequest($request, ['path' => 'string', 'revisionId' => 'integer']);
                return $this->restore($fileSystemId, ...$arguments);
            },
            mutates: true,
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
        return $this->executeBatch(
            $operations,
            function (array $operation) use ($fileSystemId): array {
                $action = $operation['operation'] ?? null;
                $path = $operation['path'] ?? null;
                $targetPath = $operation['targetPath'] ?? null;
                $content = $operation['content'] ?? null;

                if (!is_string($action) || !is_string($path)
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

                return match ($action) {
                    'create_file' => $this->createFile($fileSystemId, $path, $content),
                    'delete_file' => $this->deleteFile($fileSystemId, $path),
                    'move_file' => $this->moveFile($fileSystemId, $path, $targetPath),
                    'create_directory' => $this->createDirectory($fileSystemId, $path),
                    'delete_directory' => $this->deleteDirectory($fileSystemId, $path),
                    'move_directory' => $this->moveDirectory($fileSystemId, $path, $targetPath),
                    default => throw new RecoverableToolException('Unknown filesystem operation: ' . $action),
                };
            },
            key: 'operations',
            mutates: true,
        );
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

    /**
     * Validate decoded callback arguments without coercion; omitted PHP arguments
     * retain the existing single-request defaults.
     *
     * @param array<string, mixed> $required Field names and gettype() type names.
     * @param array<string, mixed> $defaults Optional fields with their default values.
     */
    private function normalizeBatchRequest(array $request, array $required, array $defaults = []): array
    {
        $types = $required + array_map('gettype', $defaults);
        $unknown = array_diff_key($request, $types);
        if ($unknown !== []) {
            throw new RecoverableToolException('Unexpected request fields: ' . implode(', ', array_keys($unknown)));
        }

        $request += $defaults;
        foreach ($types as $field => $type) {
            if (!array_key_exists($field, $request) || gettype($request[$field]) !== $type) {
                throw new RecoverableToolException('Request field ' . $field . ' must be of type ' . $type . '.');
            }
        }

        return $request;
    }

    /**
     * Process ordered requests through the same recovery boundary as single calls.
     * Each result keeps the original response fields and continuation metadata.
     */
    private function executeBatch(
        array $requests,
        callable $execute,
        string $key = 'requests',
        bool $mutates = false,
    ): array {
        if (!array_is_list($requests) || $requests === []) {
            throw new RecoverableToolException($key . ' must be a non-empty list.');
        }

        $results = [];
        $hasFailures = false;
        foreach ($requests as $index => $request) {
            $entry = ['index' => $index];
            $path = is_array($request) ? ($request['path'] ?? null) : null;
            if ($key === 'operations') {
                $action = is_array($request) ? ($request['operation'] ?? null) : null;
                $entry['operation'] = is_string($action) ? $action : null;
            }

            // Jeder Eintrag wird unabhängig validiert und gegen den aktuellen Stand ausgeführt.
            try {
                if (!is_array($request)) {
                    throw new RecoverableToolException('Each request must be an object.');
                }
                $results[] = $entry + $execute($request) + ['path' => $path ?? '', 'status' => 'ok'];
            } catch (RecoverableToolException $error) {
                $hasFailures = true;
                $failure = $entry + ['path' => is_string($path) ? $path : null];
                if ($key === 'operations') {
                    $targetPath = is_array($request) ? ($request['targetPath'] ?? null) : null;
                    $failure['targetPath'] = is_string($targetPath) ? $targetPath : null;
                }
                $results[] = $failure + ['status' => 'failed', 'error' => $error->getMessage()];
            }
        }

        // Erst nach dem letzten Eintrag den aggregierten Fehler an das Modell melden.
        if ($hasFailures) {
            $message = 'All ' . $key . ' were attempted in order. ';
            if ($mutates) {
                $message .= 'Successful mutations are already applied. Check the current state before retrying failures. ';
            }
            throw new RecoverableToolException(
                $message . 'Retry only failed entries still needed.',
                result: [$key => $results],
            );
        }

        return ['ok' => true, $key => $results];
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
