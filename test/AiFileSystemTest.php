<?php

declare(strict_types=1);

namespace Phore\AiHarness\Test;

use PDO;
use Phore\AiHarness\AiContext;
use Phore\AiHarness\FileSystem\AiFileSystem;
use Phore\AiHarness\FileSystem\AiFileSystemToolSet;
use Phore\AiHarness\FileSystem\FileOperationContext;
use Phore\AiHarness\FileSystem\FileSystemPolicy;
use Phore\AiHarness\FileSystem\SqliteRevisionStore;
use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\ToolType\RecoverableToolException;
use PHPUnit\Framework\TestCase;

final class AiFileSystemTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phore-ai-fs-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/docs', 0777, true);
        mkdir($this->root . '/vendor', 0777, true);
        file_put_contents($this->root . '/docs/a.md', "# Title\nneedle alpha\nlast\n");
        file_put_contents($this->root . '/docs/b.txt', "beta\nneedle beta\n");
        file_put_contents($this->root . '/vendor/ignored.txt', "needle ignored\n");
        file_put_contents($this->root . '/binary.bin', "abc\0def");
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testCreateAndEditWithStrictErrorHandlerPreserveExistingPermissions(): void
    {
        $fs = new AiFileSystem($this->root, policy: new FileSystemPolicy(creatable: ['docs/*']));
        chmod($this->root . '/docs/a.md', 0640);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            // Match hosts that also convert warnings suppressed with @ into exceptions.
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $fs->create('docs/new.md', "New file\n");
            $fs->edit('docs/a.md', [['search' => 'Title', 'replacement' => 'Changed']]);
        } finally {
            restore_error_handler();
        }
        self::assertSame("New file\n", file_get_contents($this->root . '/docs/new.md'));
        self::assertStringContainsString('Changed', file_get_contents($this->root . '/docs/a.md'));
        clearstatcache(true, $this->root . '/docs/a.md');
        self::assertSame(0640, fileperms($this->root . '/docs/a.md') & 0777);
        self::assertSame([], glob($this->root . '/docs/.phore-ai-fs-*'));
    }

    public function testOptionalCreationMaskDoesNotChangeProcessMaskOrExistingPermissions(): void
    {
        $processMask = umask();
        foreach ([0000 => 0777, 0027 => 0750] as $mask => $permissions) {
            $path = 'docs/mask-' . $mask . '.md';
            $fs = new AiFileSystem(
                $this->root,
                policy: new FileSystemPolicy(creatable: ['docs/*']),
                umask: $mask,
            );
            $fs->create($path, 'New');
            clearstatcache(true, $this->root . '/' . $path);
            self::assertSame($permissions, fileperms($this->root . '/' . $path) & 0777);
            self::assertSame($processMask, umask());
            chmod($this->root . '/' . $path, 0640);
            clearstatcache(true, $this->root . '/' . $path);
            $fs->edit($path, [['search' => 'New', 'replacement' => 'Edited']]);
            clearstatcache(true, $this->root . '/' . $path);
            self::assertSame(0640, fileperms($this->root . '/' . $path) & 0777);
        }
    }

    public function testInvalidCreationMaskIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AiFileSystem($this->root, umask: 01000);
    }

    public function testDirectoryOperationsTrackMovedFilesAndRespectMask(): void
    {
        $fs = new AiFileSystem($this->root, id: 'batch', policy: new FileSystemPolicy(
            creatable: ['*'], deletable: ['*'], movable: ['*'],
        ), umask: 0000);
        $tools = $fs->getContext()->getToolSet(AiFileSystemToolSet::class);
        $created = $tools->fileOperations('batch', [
            ['operation' => 'create_directory', 'path' => 'docs/new'],
        ]);
        self::assertTrue($created['ok']);
        self::assertSame('created', $created['operations'][0]['status']);
        self::assertSame(0777, fileperms($this->root . '/docs/new') & 0777);
        file_put_contents($this->root . '/docs/new/page.md', 'Page');

        try {
            $tools->fileOperations('batch', [
                ['operation' => 'move_directory', 'path' => 'docs/new', 'targetPath' => 'docs/renamed'],
                ['operation' => 'delete_directory', 'path' => 'docs/renamed'],
                ['operation' => 'move_file', 'path' => 'docs/renamed/page.md', 'targetPath' => 'docs/renamed/moved.md'],
                ['operation' => 'create_file', 'path' => 'docs/renamed/empty.md', 'content' => ''],
            ]);
            self::fail('Expected a recoverable partial batch failure.');
        } catch (RecoverableToolException $error) {
            $results = $error->result['operations'];
            self::assertSame([0, 1, 2, 3], array_column($results, 'index'));
            self::assertSame(['moved', 'failed', 'moved', 'created'], array_column($results, 'status'));
            self::assertSame('delete_directory', $results[1]['operation']);
            self::assertSame('docs/renamed', $results[1]['path']);
            self::assertStringContainsString('not empty', $results[1]['error']);
        }
        self::assertDirectoryDoesNotExist($this->root . '/docs/new');
        self::assertSame('Page', file_get_contents($this->root . '/docs/renamed/moved.md'));
        self::assertSame('', file_get_contents($this->root . '/docs/renamed/empty.md'));
        self::assertSame('docs/new/page.md', $fs->getChangeSet()[0]->oldPath);

        $deleted = $tools->fileOperations('batch', [
            ['operation' => 'delete_file', 'path' => 'docs/renamed/moved.md'],
            ['operation' => 'delete_file', 'path' => 'docs/renamed/empty.md'],
            ['operation' => 'delete_directory', 'path' => 'docs/renamed'],
        ]);
        self::assertTrue($deleted['ok']);
        self::assertSame(['deleted', 'deleted', 'deleted'], array_column($deleted['operations'], 'status'));
        self::assertDirectoryDoesNotExist($this->root . '/docs/renamed');
    }

    public function testDirectoryMoveRejectsProtectedDescendantsBeforeMutation(): void
    {
        $fs = new AiFileSystem($this->root, policy: new FileSystemPolicy(
            movable: ['*'], writeIgnore: ['docs/a.md'],
        ));
        try {
            $fs->moveDirectory('docs', 'renamed');
            self::fail('Expected protected descendant rejection');
        } catch (\RuntimeException) {
            self::assertFileExists($this->root . '/docs/a.md');
            self::assertDirectoryDoesNotExist($this->root . '/renamed');
            self::assertSame([], $fs->getChangeSet());
        }
    }

    public function testDirectoryDeletionNeverRecurses(): void
    {
        $fs = new AiFileSystem($this->root, policy: new FileSystemPolicy(deletable: ['*']));
        $this->expectException(\RuntimeException::class);
        $fs->deleteDirectory('docs');
    }

    public function testReadHooksReportOnlySuccessfulExplicitReadsAndGrep(): void
    {
        $fs = new AiFileSystem($this->root, id: 'activity', policy: new FileSystemPolicy(ignore: ['vendor']));
        $events = [];
        $fs->onRead(static function (FileOperationContext $event) use (&$events): void {
            $events[] = [$event->fileSystemId, $event->operation, $event->path, $event->beforeContent, $event->afterContent];
        });
        $fs->read('docs/a.md', 2, 1);
        $fs->grep('needle', 'docs');
        $result = $fs->edit('docs/a.md', [['search' => 'Title', 'replacement' => 'Changed']]);
        self::assertTrue($result['verified']);
        self::assertFalse($result['diffTruncated']);
        self::assertSame(hash('sha256', "# Changed\nneedle alpha\nlast\n"), $result['contentHash']);
        self::assertSame("@@ -1,3 +1,3 @@\n-# Title\n+# Changed\n needle alpha\n last\n", $result['diff']);
        $result = $fs->edit('docs/a.md', [
            ['search' => 'Changed', 'replacement' => "Updated\nmore"],
            ['search' => 'last', 'replacement' => 'end'],
        ]);
        self::assertTrue($result['verified']);
        self::assertSame(
            "@@ -1,2 +1,3 @@\n-# Changed\n+# Updated\n+more\n needle alpha\n"
            . "@@ -2,2 +3,2 @@\n needle alpha\n-last\n+end\n",
            $result['diff'],
        );
        try {
            $fs->read('vendor/ignored.txt');
            self::fail('Expected denied read.');
        } catch (\RuntimeException) {
        }
        self::assertSame(['activity', 'read', 'docs/a.md', null, null], $events[0]);
        self::assertCount(3, $events);
        $paths = array_column(array_slice($events, 1), 2);
        sort($paths);
        self::assertSame(['docs/a.md', 'docs/b.txt'], $paths);
        self::assertCount(1, $fs->getChangeSet());
    }

    public function testContextReusesOneFilesystemToolSetForSeveralFilesystems(): void
    {
        $context = new AiContext();
        $first = new AiFileSystem(context: $context, id: 'first');
        $second = new AiFileSystem(context: $context, id: 'second');

        $toolSet = $context->getToolSet(AiFileSystemToolSet::class);
        self::assertInstanceOf(AiFileSystemToolSet::class, $toolSet);
        self::assertSame($first, $toolSet->getFileSystem('first'));
        self::assertSame($second, $toolSet->getFileSystem('second'));
        self::assertCount(2, $toolSet->listFileSystems());
    }

    public function testFilesystemCreatesOwnContextWhenNoneIsSupplied(): void
    {
        $fileSystem = new AiFileSystem($this->root, id: 'standalone');
        $context = $fileSystem->getContext();

        self::assertInstanceOf(AiContext::class, $context);

        $toolSet = $context->getToolSet(AiFileSystemToolSet::class);
        self::assertInstanceOf(AiFileSystemToolSet::class, $toolSet);
        self::assertSame($fileSystem, $toolSet->getFileSystem('standalone'));
    }

    public function testRootCanBePassedToConstructorOrAddedLaterButOnlyOnce(): void
    {
        $context = new AiContext();
        $fileSystem = new AiFileSystem($this->root, context: $context, id: 'constructor-root');
        self::assertSame('needle alpha', $fileSystem->read('docs/a.md', 2, 1)['content']);

        try {
            $fileSystem->addRoot($this->root);
            self::fail('Expected a second root to be rejected.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('already configured', $error->getMessage());
        }

        $later = new AiFileSystem(context: $context, id: 'later-root');
        $later->addRoot($this->root);
        self::assertSame('needle beta', $later->read('docs/b.txt', 2, 1)['content']);
    }

    public function testExplicitFilesUseBasenameAndWorkWithoutRoot(): void
    {
        $context = new AiContext();
        $fileSystem = new AiFileSystem(context: $context, id: 'files-only');
        $fileSystem->addFile($this->root . '/docs/a.md');

        self::assertSame('needle alpha', $fileSystem->read('a.md', 2, 1)['content']);
        self::assertSame(
            'applied',
            $fileSystem->edit('a.md', [['search' => 'needle alpha', 'replacement' => 'changed']])['status'],
        );
        self::assertCount(2, $fileSystem->history('a.md')['revisions']);

        try {
            $fileSystem->create('new.md', "# New\n");
            self::fail('Expected create without a root to fail.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('root is not configured', $error->getMessage());
        }

        try {
            $fileSystem->delete('a.md');
            self::fail('Expected explicit files to be non-deletable.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('cannot be deleted', $error->getMessage());
        }

        mkdir($this->root . '/other');
        file_put_contents($this->root . '/other/a.md', "duplicate\n");
        $this->expectException(\RuntimeException::class);
        $fileSystem->addFile($this->root . '/other/a.md');
    }

    public function testFilesystemToolSchemasExposeRoutingAndEditShape(): void
    {
        $context = new AiContext();
        new AiFileSystem(context: $context, id: 'project');

        $toolSet = $context->getToolSet(AiFileSystemToolSet::class);
        self::assertInstanceOf(AiFileSystemToolSet::class, $toolSet);

        $schemas = [];
        foreach ($toolSet->getTools() as $tool) {
            $schemas[$tool->name()] = $tool->toArray()['parameters'];
        }

        self::assertArrayHasKey('filesystem_list_systems', $schemas);
        self::assertCount(8, $schemas);
        self::assertArrayHasKey('filesystem_operations', $schemas);
        foreach (['create', 'delete', 'move', 'create_directory', 'delete_directory', 'move_directory'] as $name) {
            self::assertArrayNotHasKey('filesystem_' . $name, $schemas);
        }
        $batchSchema = $schemas['filesystem_operations']['properties'];
        self::assertArrayHasKey('fileSystemId', $batchSchema);
        self::assertSame('array', $batchSchema['operations']['type']);
        $operationSchema = json_encode($batchSchema['operations'], JSON_THROW_ON_ERROR);
        foreach (['operation', 'path', 'targetPath', 'content'] as $field) {
            self::assertStringContainsString('"' . $field . '"', $operationSchema);
        }
        foreach (['list', 'grep', 'read', 'edit', 'history', 'restore'] as $name) {
            $parameters = $schemas['filesystem_' . $name];
            self::assertSame(['fileSystemId', 'requests'], array_keys($parameters['properties']));
            self::assertSame('array', $parameters['properties']['requests']['type']);
            self::assertContains('requests', $parameters['required']);
            self::assertStringContainsString('"path"', json_encode($parameters['properties']['requests'], JSON_THROW_ON_ERROR));
        }

        $editSchema = json_encode($schemas['filesystem_edit'], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"search"', $editSchema);
        self::assertStringContainsString('"replacement"', $editSchema);
    }

    public function testListSearchReadAndPolicyStayInsideRoot(): void
    {
        $context = new AiContext();
        $fileSystem = new AiFileSystem(
            $this->root,
            context: $context,
            id: 'project',
            policy: new FileSystemPolicy(
                ignore: ['vendor/*'],
                editable: ['docs/*'],
                maxListLimit: 10,
            ),
        );

        $page = $fileSystem->list('docs', recursive: true, limit: 1);
        self::assertCount(1, $page['items']);
        self::assertSame(1, $page['nextOffset']);
        self::assertCount(1, $fileSystem->list('docs', true, 1, 10)['items']);

        $matches = $fileSystem->grep('needle');
        self::assertCount(2, $matches['matches']);
        self::assertStringNotContainsString('vendor', json_encode($matches, JSON_THROW_ON_ERROR));
        self::assertSame('needle alpha', $fileSystem->read('docs/a.md', 2, 1)['content']);

        $tools = $context->getToolSet(AiFileSystemToolSet::class);
        $listed = $tools->listBatch('project', [
            ['path' => 'docs', 'limit' => 1],
            ['path' => 'docs', 'offset' => 1, 'limit' => 1],
        ]);
        self::assertTrue($listed['ok']);
        self::assertSame(1, $listed['requests'][0]['nextOffset']);
        self::assertCount(1, $listed['requests'][1]['items']);

        $searched = $tools->grepBatch('project', [
            ['query' => 'needle', 'glob' => '*.md'],
            ['query' => 'needle', 'glob' => '*.txt'],
        ]);
        self::assertCount(1, $searched['requests'][0]['matches']);
        self::assertCount(1, $searched['requests'][1]['matches']);

        try {
            $tools->readBatch('project', [
                ['path' => 'docs/a.md', 'startLine' => 2, 'lineCount' => 1],
                ['path' => '../outside.txt'],
                ['path' => 'docs/a.md', 'startLine' => '2'],
                ['path' => 'docs/b.txt', 'startLine' => 2, 'lineCount' => 1],
            ]);
            self::fail('Expected recoverable read failures.');
        } catch (RecoverableToolException $error) {
            $results = $error->result['requests'];
            self::assertSame([0, 1, 2, 3], array_column($results, 'index'));
            self::assertSame(['ok', 'failed', 'failed', 'ok'], array_column($results, 'status'));
            self::assertSame('needle alpha', $results[0]['content']);
            self::assertSame('../outside.txt', $results[1]['path']);
            self::assertStringContainsString('startLine', $results[2]['error']);
            self::assertSame('needle beta', $results[3]['content']);
        }

        $this->expectException(\InvalidArgumentException::class);
        $fileSystem->read('../outside.txt');
    }

    public function testPolicyCanPreventEditsAndBinaryFilesCannotBeEdited(): void
    {
        $context = new AiContext();
        $readonly = new AiFileSystem(
            $this->root,
            context: $context,
            id: 'readonly',
            policy: new FileSystemPolicy(editable: []),
        );

        try {
            $readonly->edit('docs/a.md', [['search' => 'Title', 'replacement' => 'Changed']]);
            self::fail('Expected policy-protected edit to fail.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('not editable', $error->getMessage());
        }

        $writeOnly = new AiFileSystem($this->root, context: $context, id: 'write-only',
            policy: new FileSystemPolicy(searchable: [], editable: ['docs/a.md']));
        $result = $writeOnly->edit('docs/a.md', [['search' => 'Title', 'replacement' => 'Changed']]);
        self::assertTrue($result['verified']);
        self::assertNull($result['diff']);
        self::assertNull($result['contentHash']);

        $binary = new AiFileSystem(context: $context, id: 'binary');
        $binary->addFile($this->root . '/binary.bin');

        $this->expectException(\RuntimeException::class);
        $binary->edit('binary.bin', [['search' => 'abc', 'replacement' => 'ABC']]);
    }

    public function testExplicitPolicyAndMemoryHistorySupportFullLifecycle(): void
    {
        $context = new AiContext();
        $fileSystem = new AiFileSystem(
            $this->root,
            context: $context,
            id: 'lifecycle',
            policy: new FileSystemPolicy(creatable: ['docs/*'], deletable: ['docs/*'], maxOutputBytes: 1024),
        );

        $events = [];
        $fileSystem
            ->onBeforeCreate(function (FileOperationContext $event) use (&$events): void {
                $events[] = 'before-create:' . $event->path;
            })
            ->onAfterCreate(function (FileOperationContext $event) use (&$events): void {
                $events[] = 'after-create:' . $event->path;
            })
            ->onBeforeDelete(function (FileOperationContext $event) use (&$events): void {
                $events[] = 'before-delete:' . $event->path;
            })
            ->onAfterDelete(function (FileOperationContext $event) use (&$events): void {
                $events[] = 'after-delete:' . $event->path;
            })
            ->onAfterEdit(function (FileOperationContext $event): void {
                if (str_contains($event->afterContent ?? '', 'INVALID')) {
                    throw new \RuntimeException('Validation failed.');
                }
            });

        $path = 'docs/generated.txt';
        $fileSystem->create($path, "created\n");
        $createHistory = $fileSystem->history($path)['revisions'];
        self::assertFalse($createHistory[1]['exists']);
        $fileSystem->restore($path, $createHistory[1]['id']);
        self::assertFileDoesNotExist($this->root . '/docs/generated.txt');

        $fileSystem->create($path, "created\n");
        $fileSystem->delete($path);
        $existingRevision = current(array_filter(
            $fileSystem->history($path)['revisions'],
            static fn (array $revision): bool => $revision['exists'],
        ));
        self::assertIsArray($existingRevision);
        $fileSystem->restore($path, $existingRevision['id']);

        $toolSet = $context->getToolSet(AiFileSystemToolSet::class);
        self::assertInstanceOf(AiFileSystemToolSet::class, $toolSet);

        try {
            $toolSet->editFile('lifecycle', $path, [[
                'search' => 'created',
                'replacement' => 'INVALID',
            ]]);
            self::fail('Expected after-edit validation to fail.');
        } catch (RecoverableToolException $error) {
            self::assertSame('Validation failed.', $error->getMessage());
        }
        self::assertSame("created\n", file_get_contents($this->root . '/docs/generated.txt'));

        $rewritten = "rewritten\n" . str_repeat('ä', 800);
        $result = $toolSet->editFile('lifecycle', $path, [[
            'search' => null,
            'replacement' => $rewritten,
        ]]);
        self::assertSame('applied', $result['status']);
        self::assertTrue($result['verified']);
        self::assertTrue($result['diffTruncated']);
        self::assertStringContainsString('-created', $result['diff']);
        self::assertSame(hash('sha256', $rewritten), $result['contentHash']);
        self::assertLessThanOrEqual(1024, strlen(Toolkit::jsonEncode($result)));
        self::assertSame($rewritten, file_get_contents($this->root . '/docs/generated.txt'));
        self::assertCount(6, $events);

        try {
            $toolSet->editBatch('lifecycle', [
                ['path' => 'docs/a.md', 'edits' => [['search' => 'Title', 'replacement' => 'Updated']]],
                ['path' => 'docs/b.txt', 'edits' => [['search' => 'missing text', 'replacement' => 'wrong']]],
                ['path' => 'docs/b.txt', 'edits' => [['search' => 'needle beta', 'replacement' => 'needle changed']]],
            ]);
            self::fail('Expected a recoverable edit failure.');
        } catch (RecoverableToolException $error) {
            $results = $error->result['requests'];
            self::assertSame(['applied', 'failed', 'applied'], array_column($results, 'status'));
            self::assertTrue($results[0]['verified']);
            self::assertTrue($results[2]['verified']);
            self::assertStringContainsString('not found', $results[1]['error']);
        }
        self::assertStringContainsString('Updated', file_get_contents($this->root . '/docs/a.md'));
        self::assertStringContainsString('needle changed', file_get_contents($this->root . '/docs/b.txt'));

        $history = $toolSet->historyBatch('lifecycle', [
            ['path' => 'docs/a.md'],
            ['path' => 'docs/b.txt'],
        ]);
        self::assertTrue($history['ok']);
        $firstRevision = $history['requests'][0]['revisions'][1]['id'];
        $secondRevision = $history['requests'][1]['revisions'][1]['id'];

        try {
            $toolSet->restoreBatch('lifecycle', [
                ['path' => 'docs/a.md', 'revisionId' => $firstRevision],
                ['path' => 'docs/b.txt', 'revisionId' => -1],
                ['path' => 'docs/b.txt', 'revisionId' => $secondRevision],
            ]);
            self::fail('Expected a recoverable restore failure.');
        } catch (RecoverableToolException $error) {
            $results = $error->result['requests'];
            self::assertSame(['ok', 'failed', 'ok'], array_column($results, 'status'));
            self::assertSame($firstRevision, $results[0]['restoredRevisionId']);
            self::assertSame($secondRevision, $results[2]['restoredRevisionId']);
        }
        self::assertSame("# Title\nneedle alpha\nlast\n", file_get_contents($this->root . '/docs/a.md'));
        self::assertSame("beta\nneedle beta\n", file_get_contents($this->root . '/docs/b.txt'));
    }

    public function testChangeSetTracksNetChangesAndReset(): void
    {
        $fs = new AiFileSystem(
            $this->root,
            id: 'changes',
            policy: new FileSystemPolicy(creatable: ['*'], deletable: ['*'], movable: ['*']),
        );

        $fs->edit('docs/a.md', [['search' => 'Title', 'replacement' => 'Updated']]);
        $fs->move('docs/a.md', 'docs/moved.md');
        $fs->edit('docs/moved.md', [['search' => 'Updated', 'replacement' => 'Final']]);
        $fs->create('docs/temporary.md', '');
        $fs->delete('docs/temporary.md');
        $fs->create('docs/new.md', '');
        $fs->delete('docs/b.txt');

        $changes = json_decode(json_encode($fs->getChangeSet(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            [
                'path' => 'docs/moved.md',
                'status' => 'moved',
                'oldPath' => 'docs/a.md',
                'oldContent' => "# Title\nneedle alpha\nlast\n",
                'newContent' => "# Final\nneedle alpha\nlast\n",
            ],
            [
                'path' => 'docs/new.md',
                'status' => 'created',
                'oldPath' => null,
                'oldContent' => null,
                'newContent' => '',
            ],
            [
                'path' => 'docs/b.txt',
                'status' => 'deleted',
                'oldPath' => null,
                'oldContent' => "beta\nneedle beta\n",
                'newContent' => null,
            ],
        ], $changes);

        $fs->resetChangeSet();
        self::assertSame([], $fs->getChangeSet());
        self::assertNotEmpty($fs->history('docs/moved.md')['revisions']);

        $fs->onAfterEdit(static function (): void {
            throw new \RuntimeException('Reject change');
        });
        try {
            $fs->edit('docs/moved.md', [['search' => 'Final', 'replacement' => 'Rejected']]);
            self::fail('Expected edit to roll back.');
        } catch (\RuntimeException $error) {
            self::assertSame('Reject change', $error->getMessage());
        }
        self::assertSame([], $fs->getChangeSet());
    }

    public function testRecursiveAndLiteralWritePolicies(): void
    {
        $policy = new FileSystemPolicy(
            ignore: ['.git'],
            editable: ['docs/**/*.md'],
            creatable: ['**'],
            deletable: ['**'],
            movable: ['**'],
            writeIgnore: ['node_modules'],
        );
        self::assertTrue($policy->isEditable('docs/a.md'));
        self::assertTrue($policy->isEditable('docs/deep/a.md'));
        self::assertFalse($policy->isEditable('other/docs/a.md'));
        self::assertTrue($policy->isSearchable('docs/node_modules/a.md'));
        self::assertFalse($policy->isEditable('docs/node_modules/a.md'));
        self::assertFalse($policy->isCreatable('node_modules/new.md'));
        self::assertFalse($policy->isDeletable('nested/node_modules/a.md'));
        self::assertFalse($policy->isMovable('docs/a.md', 'node_modules/a.md'));
        self::assertFalse($policy->isMovable('node_modules/a.md', 'docs/a.md'));
        self::assertFalse($policy->isSearchable('nested/.git/config'));

        $literal = new FileSystemPolicy(editable: ['a[1].md'], literalWritePaths: true);
        self::assertTrue($literal->isEditable('a[1].md'));
        self::assertFalse($literal->isEditable('nested/a[1].md'));
        self::assertFalse($literal->isEditable('a1.md'));
    }

    public function testSymlinkAliasesCannotBypassWriteOrIgnorePolicy(): void
    {
        mkdir($this->root . '/node_modules');
        file_put_contents($this->root . '/node_modules/locked.md', 'original');
        $alias = $this->root . '/docs/alias.md';
        if (!@symlink($this->root . '/node_modules/locked.md', $alias)) {
            self::markTestSkipped('Symlinks are unavailable.');
        }
        try {
            $fs = new AiFileSystem($this->root, policy: new FileSystemPolicy(
                ignore: ['vendor'],
                writeIgnore: ['node_modules'],
            ));
            foreach (['docs/alias.md', 'node_modules/locked.md'] as $path) {
                try {
                    $fs->edit($path, [['search' => 'original', 'replacement' => 'changed']]);
                    self::fail('Protected file must not be editable.');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString($path, $error->getMessage());
                }
            }
            self::assertSame('original', file_get_contents($this->root . '/node_modules/locked.md'));
            self::assertSame('original', $fs->read('node_modules/locked.md')['content']);
            $this->expectException(\RuntimeException::class);
            $fs->list('vendor');
        } finally {
            unlink($alias);
        }
    }

    public function testChangeObserverSeesPersistedOperationsAndRestore(): void
    {
        $fs = new AiFileSystem($this->root, policy: new FileSystemPolicy(
            creatable: ['*'], deletable: ['*'], movable: ['*'],
        ));
        $events = [];
        $fs->onChange(static function (FileOperationContext $event) use (&$events): void {
            if ($event->afterContent !== null) {
                self::assertSame($event->afterContent, file_get_contents($event->targetRealPath ?? $event->realPath));
            } else {
                self::assertFileDoesNotExist($event->realPath);
            }
            $events[] = $event->operation;
        });
        $created = $fs->create('docs/new.md', 'new');
        $edit = $fs->edit('docs/new.md', [['search' => 'new', 'replacement' => 'edited']]);
        $unchanged = $fs->edit('docs/new.md', [['search' => 'edited', 'replacement' => 'edited']]);
        self::assertSame('unchanged', $unchanged['status']);
        self::assertTrue($unchanged['verified']);
        self::assertSame('', $unchanged['diff']);
        $fs->restore('docs/new.md', $edit['revisionId']);
        $fs->restore('docs/new.md', $created['revisionId']);
        $fs->move('docs/new.md', 'docs/moved.md');
        $fs->delete('docs/moved.md');
        self::assertSame(['create', 'edit', 'restore', 'move', 'delete'], $events);
    }

    public function testSqliteRevisionStorePersistsAcrossInstances(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is not available.');
        }

        $database = $this->root . '/history.sqlite';
        $context = new AiContext();
        $fileSystem = new AiFileSystem(
            $this->root,
            context: $context,
            id: 'persistent',
            revisionStore: new SqliteRevisionStore($database),
        );
        $fileSystem->edit('docs/a.md', [[
            'search' => 'needle alpha',
            'replacement' => 'needle changed',
        ]]);

        $nextSession = new AiFileSystem(
            $this->root,
            context: new AiContext(),
            id: 'persistent',
            revisionStore: new SqliteRevisionStore($database),
        );
        $history = $nextSession->history('docs/a.md');
        self::assertCount(2, $history['revisions']);

        $nextSession->restore('docs/a.md', $history['revisions'][1]['id']);
        self::assertSame(
            "# Title\nneedle alpha\nlast\n",
            file_get_contents($this->root . '/docs/a.md'),
        );
    }

    public function testOutputPolicyDefaultsAndRejectsUnusableBudgets(): void
    {
        $policy = new FileSystemPolicy();
        self::assertSame(51200, $policy->maxOutputBytes);
        self::assertSame(500, $policy->maxSearchLineBytes);

        foreach ([
            ['maxOutputBytes' => 1023],
            ['maxSearchLineBytes' => 3],
        ] as $arguments) {
            try {
                new FileSystemPolicy(...$arguments);
                self::fail('Expected an unusable output budget to be rejected.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testSearchReturnsOneMatchingLineWithoutDefaultContext(): void
    {
        file_put_contents($this->root . '/docs/matches.md', "before\nneedle first needle second\nafter");
        $fs = new AiFileSystem($this->root);

        $page = $fs->grep('needle', 'docs/matches.md', limit: 1);
        self::assertCount(1, $page['matches']);
        $match = $page['matches'][0];
        self::assertSame(2, $match['line']);
        self::assertSame(2, $match['excerptStartLine']);
        self::assertSame('needle first needle second', $match['excerpt']);
        self::assertSame(0, $match['matchByteOffset']);
        self::assertSame(strlen('needle'), $match['matchByteLength']);
        self::assertFalse($match['excerptTruncated']);
        self::assertSame([], $match['clippedLines']);
        self::assertFalse($page['hasMore']);
        self::assertFalse($page['truncated']);
        self::assertNull($page['truncatedBy']);
        self::assertNull($page['nextOffset']);
        self::assertTrue($page['scanComplete']);
        self::assertSame(0, $page['skippedFiles']);
    }

    public function testSearchKeepsLateMatchesInBoundedUtf8Windows(): void
    {
        $needle = 'cdn.leuffen.de';
        $prefix = str_repeat('ä', 500000);
        $source = $prefix . $needle . str_repeat('界', 100);
        file_put_contents($this->root . '/docs/bundle.min.js', $source);
        $policy = new FileSystemPolicy(maxOutputBytes: 2048);
        $fs = new AiFileSystem($this->root, policy: $policy);

        $page = $fs->grep($needle, 'docs/bundle.min.js');
        self::assertCount(1, $page['matches']);
        $match = $page['matches'][0];
        self::assertSame(strlen($prefix), $match['matchByteOffset']);
        self::assertSame(strlen($needle), $match['matchByteLength']);
        self::assertStringContainsString($needle, $match['excerpt']);
        self::assertSame(1, preg_match('//u', $match['excerpt']));
        self::assertTrue($match['excerptTruncated']);
        self::assertCount(1, $match['clippedLines']);
        $clip = $match['clippedLines'][0];
        self::assertSame(1, $clip['line']);
        self::assertSame(strlen($source), $clip['totalBytes']);
        self::assertLessThanOrEqual(strlen($prefix), $clip['startByte']);
        self::assertGreaterThanOrEqual(strlen($prefix . $needle), $clip['endByte']);
        self::assertLessThanOrEqual($policy->maxSearchLineBytes, $clip['endByte'] - $clip['startByte']);
        self::assertLessThanOrEqual($policy->maxOutputBytes, strlen(Toolkit::jsonEncode($page)));
        self::assertFalse($page['hasMore']);
        self::assertFalse($page['truncated']);
    }

    public function testSearchPaginationHonorsEncodedByteBudgetWithoutLosingMatches(): void
    {
        $lines = [];
        for ($index = 0; $index < 12; $index++) {
            $lines[] = 'needle ' . str_repeat('"\\', 150) . ' ' . $index;
        }
        file_put_contents($this->root . '/docs/budget.md', implode("\n", $lines));
        $policy = new FileSystemPolicy(maxOutputBytes: 2048);
        $fs = new AiFileSystem($this->root, policy: $policy);
        $offset = 0;
        $foundLines = [];
        $pages = 0;

        do {
            $page = $fs->grep('needle', 'docs/budget.md', offset: $offset, limit: 20);
            self::assertLessThanOrEqual($policy->maxOutputBytes, strlen(Toolkit::jsonEncode($page)));
            self::assertNotEmpty($page['matches']);
            foreach ($page['matches'] as $match) {
                $foundLines[] = $match['line'];
            }
            if ($page['hasMore']) {
                self::assertTrue($page['truncated']);
                self::assertSame('bytes', $page['truncatedBy']);
                self::assertSame($offset + count($page['matches']), $page['nextOffset']);
                self::assertFalse($page['scanComplete']);
            } else {
                self::assertNull($page['nextOffset']);
                self::assertTrue($page['scanComplete']);
            }
            $offset = $page['nextOffset'];
            $pages++;
            self::assertLessThanOrEqual(12, $pages, 'Every page must advance the search.');
        } while ($offset !== null);

        self::assertGreaterThan(1, $pages);
        self::assertSame(range(1, 12), $foundLines);
    }

    public function testSearchGlobNarrowsSourcesWithoutChangingReadPermissions(): void
    {
        mkdir($this->root . '/docs/deep');
        file_put_contents($this->root . '/docs/deep/c.md', 'needle nested');
        $fs = new AiFileSystem($this->root, policy: new FileSystemPolicy(
            ignore: ['vendor'],
            searchable: ['docs/**'],
        ));

        $markdown = $fs->grep('needle', glob: '*.md');
        self::assertSame(
            ['docs/a.md', 'docs/deep/c.md'],
            array_column($markdown['matches'], 'path'),
        );
        $text = $fs->grep('needle', glob: 'docs/**/*.txt');
        self::assertSame(['docs/b.txt'], array_column($text['matches'], 'path'));
        self::assertSame("beta\nneedle beta\n", $fs->read('docs/b.txt')['content']);
        self::assertSame([], $fs->grep('needle', glob: 'vendor/**')['matches']);
    }

    public function testSearchReportsUnreadableOversizedFilesWithoutPartialScanning(): void
    {
        file_put_contents($this->root . '/docs/too-large.map', 'needle ' . str_repeat('x', 128));
        $fs = new AiFileSystem($this->root, policy: new FileSystemPolicy(maxReadBytes: 64));

        $page = $fs->grep('missing', 'docs');
        self::assertSame([], $page['matches']);
        self::assertSame(1, $page['skippedFiles']);
        self::assertFalse($page['scanComplete']);
        self::assertFalse($page['hasMore']);
        self::assertNull($page['nextOffset']);

        $oversized = $fs->grep('needle', 'docs/too-large.map');
        self::assertSame([], $oversized['matches']);
        self::assertSame(1, $oversized['skippedFiles']);
        self::assertFalse($oversized['scanComplete']);
    }

    public function testSearchRejectsAnOversizedFirstRecordInsteadOfRepeatingAnEmptyPage(): void
    {
        $lines = array_fill(0, 41, str_repeat('x', 500));
        $lines[20] = 'needle ' . str_repeat('x', 493);
        file_put_contents($this->root . '/docs/context.md', implode("\n", $lines));
        $fs = new AiFileSystem($this->root, policy: new FileSystemPolicy(maxOutputBytes: 1024));

        $this->expectException(\RuntimeException::class);
        $fs->grep('needle', 'docs/context.md', before: 20, after: 20);
    }

    public function testListPaginationHonorsEncodedByteBudgetAndAdvances(): void
    {
        mkdir($this->root . '/listing');
        $expected = [];
        for ($index = 0; $index < 12; $index++) {
            $path = 'listing/' . str_repeat('f', 160) . '-' . $index . '.txt';
            file_put_contents($this->root . '/' . $path, '');
            $expected[] = $path;
        }
        sort($expected);
        $policy = new FileSystemPolicy(maxOutputBytes: 1024);
        $fs = new AiFileSystem($this->root, policy: $policy);
        $offset = 0;
        $found = [];
        $pages = 0;

        do {
            $page = $fs->list('listing', offset: $offset, limit: 100);
            self::assertLessThanOrEqual($policy->maxOutputBytes, strlen(Toolkit::jsonEncode($page)));
            self::assertNotEmpty($page['items']);
            $found = [...$found, ...array_column($page['items'], 'path')];
            if ($page['hasMore']) {
                self::assertSame('bytes', $page['truncatedBy']);
                self::assertTrue($page['truncated']);
                self::assertSame($offset + count($page['items']), $page['nextOffset']);
            } else {
                self::assertNull($page['nextOffset']);
            }
            $offset = $page['nextOffset'];
            $pages++;
            self::assertLessThanOrEqual(12, $pages, 'Every list page must advance.');
        } while ($offset !== null);

        self::assertGreaterThan(1, $pages);
        self::assertSame($expected, $found);
    }

    public function testReadLongLinePagesReassembleUtf8WithoutExceedingEncodedBudget(): void
    {
        $source = str_repeat('ä"\\🙂', 1000);
        file_put_contents($this->root . '/docs/long.md', $source);
        $policy = new FileSystemPolicy(maxOutputBytes: 1024);
        $fs = new AiFileSystem($this->root, policy: $policy);
        $startLine = 1;
        $startByte = 0;
        $reassembled = '';
        $pages = 0;

        do {
            $page = $fs->read('docs/long.md', $startLine, 1, $startByte);
            self::assertLessThanOrEqual($policy->maxOutputBytes, strlen(Toolkit::jsonEncode($page)));
            self::assertSame(hash('sha256', $source), $page['contentHash']);
            self::assertSame($startByte, $page['startByte']);
            self::assertSame(1, preg_match('//u', $page['content']));
            self::assertNotSame('', $page['content']);
            $reassembled .= $page['content'];
            if ($page['hasMore']) {
                self::assertTrue($page['truncated']);
                self::assertSame('bytes', $page['truncatedBy']);
                self::assertSame(1, $page['nextStartLine']);
                self::assertGreaterThan($startByte, $page['nextStartByte']);
            } else {
                self::assertNull($page['nextStartLine']);
                self::assertNull($page['nextStartByte']);
            }
            $startLine = $page['nextStartLine'];
            $startByte = $page['nextStartByte'];
            $pages++;
            self::assertLessThan(100, $pages, 'Every read page must advance.');
        } while ($startLine !== null);

        self::assertGreaterThan(1, $pages);
        self::assertSame($source, $reassembled);
    }

    public function testReadLineWindowsResumeAndKeepExistingNewlineNormalization(): void
    {
        $source = "alpha\r\nbeta\rgamma\nδelta";
        file_put_contents($this->root . '/docs/windows.md', $source);
        $fs = new AiFileSystem($this->root);

        $first = $fs->read('docs/windows.md', 1, 2);
        self::assertSame("alpha\nbeta", $first['content']);
        self::assertSame(1, $first['startLine']);
        self::assertSame(2, $first['endLine']);
        self::assertSame(4, $first['totalLines']);
        self::assertTrue($first['hasMore']);
        self::assertSame(3, $first['nextStartLine']);
        self::assertSame(0, $first['nextStartByte']);
        self::assertSame(hash('sha256', $source), $first['contentHash']);

        $second = $fs->read('docs/windows.md', $first['nextStartLine'], 2, $first['nextStartByte']);
        self::assertSame("gamma\nδelta", $second['content']);
        self::assertFalse($second['hasMore']);
        self::assertNull($second['nextStartLine']);
        self::assertNull($second['nextStartByte']);
        self::assertSame('needle alpha', $fs->read('docs/a.md', 2, 1)['content']);

        $result = $fs->edit('docs/windows.md', [['search' => 'gamma', 'replacement' => "\ngamma"]]);
        self::assertTrue($result['verified']);
        self::assertStringContainsString("-beta\n\\ Line ending bytes: 0D\n+beta\r\n", $result['diff']);
        self::assertSame(hash('sha256', "alpha\r\nbeta\r\ngamma\nδelta"), $result['contentHash']);
    }

    public function testReadRejectsOffsetsInsideUtf8Characters(): void
    {
        file_put_contents($this->root . '/docs/offset.md', 'ähello');
        $fs = new AiFileSystem($this->root);
        self::assertSame('hello', $fs->read('docs/offset.md', 1, 1, 2)['content']);

        $this->expectException(\InvalidArgumentException::class);
        $fs->read('docs/offset.md', 1, 1, 1);
    }

    public function testFilesystemToolSchemasExposeRequiredWindowAndGlobParameters(): void
    {
        $context = new AiContext();
        new AiFileSystem(context: $context, id: 'bounded');
        $schemas = [];
        foreach ($context->getToolSet(AiFileSystemToolSet::class)->getTools() as $tool) {
            $schemas[$tool->name()] = $tool->toArray()['parameters'];
        }

        $grepSchema = json_encode($schemas['filesystem_grep']['properties']['requests'], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"glob"', $grepSchema);
        $readSchema = json_encode($schemas['filesystem_read']['properties']['requests'], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"startByte"', $readSchema);
    }
}
