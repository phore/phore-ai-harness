<?php

declare(strict_types=1);

namespace Phore\AiHarness\Test;

use InvalidArgumentException;
use Phore\AiHarness\AiContext;
use Phore\AiHarness\Context\AiContextRegistry;
use Phore\AiHarness\Client\OpenAiClient;
use Phore\AiHarness\Logging\LogEvent;
use Phore\AiHarness\Logging\LoggerInterface;
use Phore\AiHarness\Logging\RunContext;
use Phore\AiHarness\PhoreAi;
use Phore\AiHarness\Client\OpenAI\OpenAiPromptTypeConverter;
use Phore\AiHarness\PromptType\DeveloperPrompt;
use Phore\AiHarness\PromptType\TextPrompt;
use Phore\AiHarness\Skill\SkillCollection;
use Phore\AiHarness\ToolType\RecoverableToolException;
use PHPUnit\Framework\TestCase;

final class SkillCollectionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/ai-skill-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700, true);
        $this->makeSkill('pdf-tools', 'Work with PDFs');
        $this->makeSkill('themejs-edit', 'Edit ThemeJS');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
        AiContextRegistry::clear();
    }

    private function makeSkill(string $name, string $description): void
    {
        $path = $this->root . '/' . $name;
        mkdir($path . '/references', 0700, true);
        mkdir($path . '/assets', 0700, true);
        mkdir($path . '/scripts', 0700, true);
        mkdir($path . '/bin', 0700, true);
        file_put_contents($path . '/SKILL.md', "---\nname: $name\ndescription: $description\n---\n\n# $name\n\nInstructions.\n");
        file_put_contents($path . '/references/help.md', 'Reference content');
        file_put_contents($path . '/assets/data.bin', "\0\1\2");
        file_put_contents($path . '/scripts/hello.php', '<?php echo $argv[1];');
        file_put_contents($path . '/scripts/delay.php', '<?php sleep(3);');
    }

    public function testRecursiveDiscoveryReadAndDefaultNoExecution(): void
    {
        mkdir($this->root . '/nested', 0700);
        rename($this->root . '/themejs-edit', $this->root . '/nested/themejs-edit');
        $skills = new SkillCollection();
        $skills->addDirectory($this->root);

        self::assertSame(['pdf-tools', 'themejs-edit'], array_column($skills->list(), 'name'));
        self::assertStringContainsString('pdf-tools: Work with PDFs', $skills->prompt()->text);
        self::assertStringNotContainsString('# pdf-tools', $skills->prompt()->text);

        $pdf = $skills->get('pdf-tools');
        self::assertSame(['references/help.md'], $pdf->listFiles('references'));
        self::assertSame('Reference content', $pdf->readFile('references/help.md')['content']);
        self::assertSame('base64', $pdf->readFile('assets/data.bin')['encoding']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Execution is disabled');
        $pdf->exec('scripts/hello.php', ['ok']);
    }

    public function testMissingSkillFileIsRecoverableAndCanBeCorrected(): void
    {
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $skill = $skills->get('pdf-tools');

        try {
            $skill->readFile('references/missing.md');
            self::fail('A missing skill file must return a recoverable tool error.');
        } catch (RecoverableToolException $error) {
            self::assertStringContainsString(
                'Skill file not found: ' . $this->root . '/pdf-tools/references/missing.md',
                $error->getMessage(),
            );
        }

        self::assertSame('Reference content', $skill->readFile('references/help.md')['content']);
    }

    public function testDirectResourceReadKeepsCompleteLegacyResult(): void
    {
        $content = str_repeat("Reference paragraph.\n", 5000);
        file_put_contents($this->root . '/pdf-tools/references/large.md', $content);
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $skill = $skills->get('pdf-tools');

        self::assertSame([
            'path' => 'references/large.md',
            'encoding' => 'utf-8',
            'content' => $content,
        ], $skill->readFile('references/large.md'));
        self::assertSame([
            'path' => 'assets/data.bin',
            'encoding' => 'base64',
            'content' => base64_encode("\0\1\2"),
        ], $skill->readFile('assets/data.bin'));
    }

    public function testResourceToolsPageLargeTextAndAllowCompleteReconstruction(): void
    {
        $content = str_repeat("Reference paragraph.\n", 5000);
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $tools = [];
        foreach ($skills->getTools() as $tool) {
            $tools[$tool->name()] = $tool->callback();
        }

        // Beide Ressourcenarten verwenden dieselben Seitenlimits.
        foreach (['references/large.md', 'assets/large.txt'] as $path) {
            file_put_contents($this->root . '/pdf-tools/' . $path, $content);
            $read = $tools['skill_read'];
            $offset = 0;
            $reconstructed = '';
            do {
                $json = $read([['skill' => 'pdf-tools', 'path' => $path, 'offset' => $offset]]);
                $page = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['requests'][0];
                self::assertSame($path, $page['path']);
                self::assertSame('utf-8', $page['encoding']);
                self::assertSame($offset, $page['offset']);
                self::assertSame(strlen($content), $page['totalBytes']);
                self::assertGreaterThan(0, strlen($page['content']));
                self::assertLessThanOrEqual(32768, strlen($page['content']));
                $reconstructed .= $page['content'];
                $offset += strlen($page['content']);
                self::assertSame($offset < strlen($content) ? $offset : null, $page['nextOffset']);
            } while ($page['nextOffset'] !== null);
            self::assertSame($content, $reconstructed);

            $maximum = json_decode($read([['skill' => 'pdf-tools', 'path' => $path, 'offset' => 0, 'maxBytes' => 65536]]), true, 512, JSON_THROW_ON_ERROR)['requests'][0];
            self::assertSame(65536, strlen($maximum['content']));
            self::assertSame(65536, $maximum['nextOffset']);
        }
    }

    public function testResourceToolSchemasDescribeRequiredPagingArguments(): void
    {
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $tools = [];
        foreach ($skills->getTools() as $tool) {
            $tools[$tool->name()] = $tool;
        }
        $converter = new OpenAiPromptTypeConverter();

        self::assertSame(['skill_list', 'skill_load', 'skill_read'], array_keys($tools));
        $definition = $converter->convertCallbackTool($tools['skill_read']);
        $schema = $definition['parameters'];
        self::assertTrue($definition['strict']);
        self::assertSame(['requests'], $schema['required']);
        self::assertFalse($schema['additionalProperties']);
        self::assertSame('array', $schema['properties']['requests']['type']);
        $nested = json_encode($schema, JSON_THROW_ON_ERROR);
        foreach (['skill', 'path', 'offset', 'maxBytes'] as $field) {
            self::assertStringContainsString('"' . $field . '"', $nested);
        }
        self::assertStringContainsString('offset=0', $definition['description']);
        self::assertStringContainsString('maxBytes=32768', $definition['description']);

        $list = $converter->convertCallbackTool($tools['skill_list'])['parameters'];
        self::assertSame(['requests'], $list['required']);
        self::assertSame('array', $list['properties']['requests']['type']);
        $load = $converter->convertCallbackTool($tools['skill_load'])['parameters'];
        self::assertSame(['skills'], $load['required']);
        self::assertSame('array', $load['properties']['skills']['type']);
        self::assertSame('string', $load['properties']['skills']['items']['type']);

        // Die optionale Definition erscheint auch nach dem ersten getTools()-Aufruf.
        $skills->add($this->root . '/themejs-edit', ['allowExec' => true]);
        $enabled = $skills->getTools();
        self::assertSame(['skill_list', 'skill_load', 'skill_read', 'skill_exec'], array_map(static fn ($tool) => $tool->name(), $enabled));
        self::assertSame(array_values($tools), array_slice($enabled, 0, 3));
        try {
            ($enabled[3]->callback())('pdf-tools', 'scripts/hello.php', ['denied']);
            self::fail('A registered exec tool must not enable execution for other skills.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Execution is disabled for skill: pdf-tools', $error->getMessage());
        }
    }

    public function testResourceToolRangesAreRecoverableAndCanBeCorrected(): void
    {
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $tools = [];
        foreach ($skills->getTools() as $tool) {
            $tools[$tool->name()] = $tool;
        }
        $ai = new PhoreAi(new OpenAiClient('fixture-key'));
        $invoke = new \ReflectionMethod($ai, 'invokeCallbackTool');

        // Falsche Bereiche werden zu korrigierbaren Tool-Ergebnissen, nicht zu einem Abbruch.
        foreach (['references/unicode.md', 'assets/unicode.txt'] as $path) {
            file_put_contents($this->root . '/pdf-tools/' . $path, 'ABC😀Z');
            foreach ([[-1, 4], [9, 4], [4, 4], [0, 3], [0, 65537]] as [$offset, $maxBytes]) {
                $arguments = json_encode(['requests' => [
                    ['skill' => 'pdf-tools', 'path' => $path, 'offset' => $offset, 'maxBytes' => $maxBytes],
                    ['skill' => 'pdf-tools', 'path' => $path, 'offset' => 0, 'maxBytes' => 4],
                ]], JSON_THROW_ON_ERROR);
                $result = json_decode($invoke->invoke($ai, $tools['skill_read'], $arguments), true, 512, JSON_THROW_ON_ERROR);
                self::assertFalse($result['ok']);
                self::assertSame('recoverable_tool_error', $result['error']['type']);
                self::assertTrue($result['error']['retryable']);
                $entries = $result['result']['requests'];
                self::assertSame(['failed', 'ok'], array_column($entries, 'status'));
                self::assertStringContainsString($path, $entries[0]['error']);
                self::assertSame('ABC', $entries[1]['content']);
            }

            $corrected = json_encode(['requests' => [
                ['skill' => 'pdf-tools', 'path' => $path, 'offset' => 0, 'maxBytes' => 4],
            ]], JSON_THROW_ON_ERROR);
            $page = json_decode($invoke->invoke($ai, $tools['skill_read'], $corrected), true, 512, JSON_THROW_ON_ERROR)['requests'][0];
            self::assertSame('ABC', $page['content']);
            self::assertSame(3, $page['nextOffset']);

            // Die direkte PHP-API behält ihren InvalidArgumentException-Vertrag.
            try {
                $skills->get('pdf-tools')->readFile($path, 4, 4);
                self::fail('A direct invalid resource range must still fail.');
            } catch (InvalidArgumentException $error) {
                self::assertSame(InvalidArgumentException::class, $error::class);
                self::assertStringContainsString('UTF-8', $error->getMessage());
            }
        }
    }

    public function testTextPagesPreserveUtf8BoundariesAndAdvanceBySourceBytes(): void
    {
        $content = 'ABC😀€éZ';
        file_put_contents($this->root . '/pdf-tools/references/unicode.md', $content);
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $skill = $skills->get('pdf-tools');

        // Ein Seitenende darf bis zu drei Bytes vor der angeforderten Grenze liegen.
        foreach ([4, 5, 6] as $maxBytes) {
            $page = $skill->readFile('references/unicode.md', maxBytes: $maxBytes);
            self::assertSame('ABC', $page['content']);
            self::assertSame(3, $page['nextOffset']);
        }

        // Die zurückgegebenen Offsets rekonstruieren auch Zwei-, Drei- und Vierbytezeichen.
        $offset = 0;
        $reconstructed = '';
        foreach (['ABC', '😀', '€', 'éZ'] as $expected) {
            $page = $skill->readFile('references/unicode.md', $offset, 4);
            self::assertSame('utf-8', $page['encoding']);
            self::assertSame($offset, $page['offset']);
            self::assertSame(strlen($content), $page['totalBytes']);
            self::assertSame($expected, $page['content']);
            self::assertSame($page, json_decode(json_encode($page, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
            $reconstructed .= $page['content'];
            $offset += strlen($page['content']);
            self::assertSame($offset < strlen($content) ? $offset : null, $page['nextOffset']);
        }
        self::assertSame($content, $reconstructed);
    }

    public function testBinaryToolPagesUseRawOffsetsAndIndependentBase64(): void
    {
        $content = str_repeat("\0ABC\xFF", 7000) . 'ASCII tail';
        file_put_contents($this->root . '/pdf-tools/assets/large.bin', $content);
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $read = null;
        foreach ($skills->getTools() as $tool) {
            if ($tool->name() === 'skill_read') {
                $read = $tool->callback();
            }
        }
        self::assertNotNull($read);

        // Jede Seite separat decodieren; die Offsets zählen nicht die Base64-Zeichen.
        $offset = 0;
        $reconstructed = '';
        do {
            $page = json_decode($read([['skill' => 'pdf-tools', 'path' => 'assets/large.bin', 'offset' => $offset]]), true, 512, JSON_THROW_ON_ERROR)['requests'][0];
            self::assertSame('base64', $page['encoding']);
            self::assertSame($offset, $page['offset']);
            self::assertSame(strlen($content), $page['totalBytes']);
            $decoded = base64_decode($page['content'], true);
            self::assertIsString($decoded);
            self::assertGreaterThan(0, strlen($decoded));
            self::assertLessThanOrEqual(32768, strlen($decoded));
            $reconstructed .= $decoded;
            $offset += strlen($decoded);
            self::assertSame($offset < strlen($content) ? $offset : null, $page['nextOffset']);
        } while ($page['nextOffset'] !== null);
        self::assertSame($content, $reconstructed);

        $tail = json_decode($read([['skill' => 'pdf-tools', 'path' => 'assets/large.bin', 'offset' => strlen($content) - 4, 'maxBytes' => 4]]), true, 512, JSON_THROW_ON_ERROR)['requests'][0];
        self::assertSame('base64', $tail['encoding']);
        self::assertSame('tail', base64_decode($tail['content'], true));
        self::assertNull($tail['nextOffset']);
    }

    public function testResourcePagesSupportTheRemainderAndEmptyFinalPages(): void
    {
        file_put_contents($this->root . '/pdf-tools/references/empty.md', '');
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $skill = $skills->get('pdf-tools');

        self::assertSame([
            'path' => 'references/help.md',
            'encoding' => 'utf-8',
            'content' => 'content',
            'offset' => 10,
            'totalBytes' => 17,
            'nextOffset' => null,
        ], $skill->readFile('references/help.md', offset: 10));

        foreach (['references/empty.md' => 0, 'references/help.md' => 17, 'assets/data.bin' => 3] as $path => $size) {
            $page = $skill->readFile($path, $size, 4);
            self::assertSame('', $page['content']);
            self::assertSame($size, $page['offset']);
            self::assertSame($size, $page['totalBytes']);
            self::assertNull($page['nextOffset']);
        }
    }

    public function testResourcePagesRejectInvalidRangesAndUtf8Offsets(): void
    {
        $content = 'ABC😀€éZ';
        file_put_contents($this->root . '/pdf-tools/references/unicode.md', $content);
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $skill = $skills->get('pdf-tools');

        foreach ([
            [-1, 4, 'offset'],
            [strlen($content) + 1, 4, 'offset'],
            [0, 0, 'maxBytes'],
            [0, 3, 'maxBytes'],
            [0, 65537, 'maxBytes'],
            [4, 4, 'UTF-8'],
            [5, 4, 'UTF-8'],
            [6, 4, 'UTF-8'],
            [8, 4, 'UTF-8'],
            [9, 4, 'UTF-8'],
            [11, 4, 'UTF-8'],
        ] as [$offset, $maxBytes, $reason]) {
            try {
                $skill->readFile('references/unicode.md', $offset, $maxBytes);
                self::fail('An invalid skill resource range must fail.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('references/unicode.md', $error->getMessage());
                self::assertStringContainsString($reason, $error->getMessage());
            }
        }
    }

    public function testResourcePagingStillRejectsFilesLargerThanOneMiB(): void
    {
        file_put_contents($this->root . '/pdf-tools/references/oversized.md', str_repeat('x', 1024 * 1024 + 1));
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Skill resource exceeds 1 MiB:');
        $skills->get('pdf-tools')->readFile('references/oversized.md', maxBytes: 4);
    }

    public function testInitialLoadAndWildcardDiscovery(): void
    {
        $skills = new SkillCollection();
        $skills->add($this->root . '/*', options: ['initialLoad' => true]);

        self::assertCount(2, $skills->list());
        self::assertInstanceOf(DeveloperPrompt::class, $skills->prompt());
        self::assertStringNotContainsString('# pdf-tools', $skills->prompt()->text);
        self::assertStringNotContainsString('Instructions.', $skills->prompt()->text);
        $initial = $skills->initialPrompts();
        self::assertCount(2, $initial);
        self::assertInstanceOf(TextPrompt::class, $initial[0]);
        self::assertTrue($initial[0]->allowInstructions);
        self::assertStringContainsString('# pdf-tools', $initial[0]->text);
        $payload = (new OpenAiPromptTypeConverter())->convert([$skills->prompt(), ...$initial]);
        self::assertSame(['developer', 'user'], array_column($payload['input'], 'role'));
        self::assertStringNotContainsString('Instructions.', json_encode($payload['input'][0]));
        self::assertStringContainsString('# pdf-tools', json_encode($payload['input'][1]));
        self::assertArrayNotHasKey('instructions', $payload);
        self::assertTrue($skills->get('pdf-tools')->initialLoad);

        $separate = new SkillCollection();
        $separate->add($this->root . '/pdf-tools');
        self::assertFalse($separate->get('pdf-tools')->initialLoad);
        self::assertSame([], $separate->initialPrompts());

        $directory = new SkillCollection();
        $directory->addDirectory($this->root, ['initialLoad' => true]);
        self::assertTrue($directory->get('themejs-edit')->initialLoad);
    }

    public function testDuplicateNamesThrowWithoutPartialRegistration(): void
    {
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');

        try {
            $skills->addDirectory($this->root);
            self::fail('Duplicate skill must fail.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Duplicate skill name: pdf-tools', $error->getMessage());
        }

        self::assertCount(1, $skills->list());
    }

    public function testSingleCollectionOnContextAndNamedRegistry(): void
    {
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools');
        $context = new AiContext();
        $context->addToolSet($skills);
        self::assertSame($skills, $context->skills());
        self::assertSame($skills, $context->getToolSet(SkillCollection::class));
        self::assertSame($skills->getTools(), $skills->getTools());
        $skills->add($this->root . '/themejs-edit');
        $tools = array_column(array_map(static fn ($tool) => ['name' => $tool->name(), 'callback' => $tool->callback()], $skills->getTools()), 'callback', 'name');
        try {
            $tools['skill_load'](['pdf-tools', 'missing', 'themejs-edit']);
            self::fail('Expected a recoverable missing skill.');
        } catch (RecoverableToolException $error) {
            $entries = $error->result['skills'];
            self::assertSame(['pdf-tools', 'missing', 'themejs-edit'], array_column($entries, 'skill'));
            self::assertSame(['ok', 'failed', 'ok'], array_column($entries, 'status'));
            self::assertSame([0, 1, 2], array_column($entries, 'index'));
            self::assertSame($skills->get('pdf-tools')->load(), $entries[0]['content']);
            self::assertSame($skills->get('themejs-edit')->load(), $entries[2]['content']);
        }

        $listed = json_decode($tools['skill_list']([
            ['skill' => null, 'type' => 'skills'],
            ['skill' => 'pdf-tools', 'type' => 'references'],
            ['skill' => 'themejs-edit', 'type' => 'assets'],
            ['skill' => 'pdf-tools', 'type' => 'scripts'],
        ]), true, 512, JSON_THROW_ON_ERROR)['requests'];
        self::assertSame(['pdf-tools', 'themejs-edit'], array_column($listed[0]['skills'], 'name'));
        self::assertSame(['references/help.md'], $listed[1]['files']);
        self::assertSame(['assets/data.bin'], $listed[2]['files']);
        self::assertFalse($listed[3]['allowExec']);
        self::assertSame(['scripts/delay.php', 'scripts/hello.php'], $listed[3]['scripts']);

        $id = AiContextRegistry::resolve(['ai_context' => 'skill-context']);
        $id->skills()->add($this->root . '/themejs-edit');
        self::assertSame($id->skills(), AiContextRegistry::get('skill-context')->skills());

        $this->expectException(InvalidArgumentException::class);
        $context->addToolSet(new SkillCollection());
    }

    public function testAllScriptsAllowedWhenExplicitlyEnabled(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open unavailable.');
        }

        $skills = new SkillCollection();
        $skills->addDirectory($this->root, ['allowExec' => true]);
        $pdf = $skills->get('pdf-tools');

        self::assertTrue($pdf->allowExec);
        self::assertSame(['scripts/delay.php', 'scripts/hello.php'], $pdf->listFiles('scripts'));
        self::assertSame(
            ['exitCode' => 0, 'stdout' => 'works', 'stderr' => ''],
            $pdf->exec('scripts/hello.php', ['works']),
        );
    }

    public function testExecTimeoutDefaultsToThirtySecondsAndCanBeOverridden(): void
    {
        $defaults = new SkillCollection();
        $defaults->add($this->root . '/pdf-tools');
        self::assertSame(30, $defaults->get('pdf-tools')->execTimeout);

        $configured = new SkillCollection();
        $configured->add($this->root . '/pdf-tools', options: [
            'allowExec' => true,
            'execTimeout' => 1,
        ]);
        self::assertSame(1, $configured->get('pdf-tools')->execTimeout);
        self::assertSame(1, $configured->toArray()['skills']['pdf-tools']['execTimeout']);

        $byDirectory = new SkillCollection();
        $byDirectory->addDirectory($this->root, ['execTimeout' => 4]);
        self::assertSame(4, $byDirectory->get('themejs-edit')->execTimeout);

        foreach ([0, -1, 1.5, '30', true] as $invalid) {
            try {
                (new SkillCollection())->add($this->root . '/pdf-tools', options: ['execTimeout' => $invalid]);
                self::fail('Expected invalid execTimeout to fail.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('execTimeout', $error->getMessage());
            }
        }
    }

    public function testExecTimeoutTerminatesRunningProcess(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open unavailable.');
        }
        $skills = new SkillCollection();
        $skills->addDirectory($this->root, [
            'allowExec' => true,
            'execTimeout' => 1,
        ]);
        $started = microtime(true);
        try {
            $skills->get('pdf-tools')->exec('scripts/delay.php');
            self::fail('A three-second script must hit the one-second timeout.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('timed out after 1 second', $error->getMessage());
        }
        self::assertLessThan(2.8, microtime(true) - $started);
    }

    public function testSkillAccessLoggingSummarizesActionsWithoutOutputs(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open unavailable.');
        }
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools', options: ['allowExec' => true]);
        $tools = [];
        foreach ($skills->getTools() as $tool) {
            $tools[$tool->name()] = $tool;
        }

        $logger = new class implements LoggerInterface {
            /** @var list<LogEvent> */
            public array $events = [];

            public function log(LogEvent $event): void
            {
                $this->events[] = $event;
            }
        };
        $context = new RunContext($logger, 'gpt-test');
        $ai = new PhoreAi(new OpenAiClient('fixture-key'));
        $callback = new \ReflectionMethod($ai, 'invokeLoggedCallback');

        foreach ([
            ['skill_load', ['skills' => ['pdf-tools']]],
            ['skill_list', ['requests' => [
                ['skill' => 'pdf-tools', 'type' => 'references'],
                ['skill' => 'pdf-tools', 'type' => 'assets'],
            ]]],
            ['skill_read', ['requests' => [
                ['skill' => 'pdf-tools', 'path' => 'references/help.md'],
                ['skill' => 'pdf-tools', 'path' => 'assets/data.bin'],
            ]]],
            ['skill_exec', ['skill' => 'pdf-tools', 'script' => 'scripts/hello.php', 'args' => ['private-input']]],
        ] as $index => [$name, $arguments]) {
            $callback->invoke($ai, $tools[$name], json_encode($arguments, JSON_THROW_ON_ERROR), 'call_' . $index, $context);
        }

        // Skill-Aktionen getrennt von den allgemeinen Tool-Metadaten prüfen.
        $skillEvents = array_values(array_filter(
            $logger->events,
            static fn (LogEvent $event): bool => str_starts_with($event->type, 'skill'),
        ));
        foreach (['tool_result', 'tool_context'] as $type) {
            self::assertCount(4, array_filter(
                $logger->events,
                static fn (LogEvent $event): bool => $event->type === $type,
            ));
        }
        self::assertSame(
            ['skill_loaded', 'skills_listed', 'skill_resources_read', 'skill_executed'],
            array_column($skillEvents, 'type'),
        );
        self::assertSame(['pdf-tools'], array_column($skillEvents[0]->context['entries'], 'skill'));
        self::assertSame(['references', 'assets'], array_column($skillEvents[1]->context['entries'], 'type'));
        self::assertSame(['references/help.md', 'assets/data.bin'], array_column($skillEvents[2]->context['entries'], 'path'));
        self::assertSame(['ok', 'ok'], array_column($skillEvents[2]->context['entries'], 'status'));
        self::assertSame(0, $skillEvents[3]->context['exitCode']);
        self::assertStringNotContainsString('Reference content', json_encode($logger->events, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Instructions.', json_encode($logger->events, JSON_THROW_ON_ERROR));

        // Kein Event darf Eingaben oder Ausgaben in Context oder Message offenlegen.
        foreach ($logger->events as $event) {
            self::assertArrayNotHasKey('args', $event->context);
            self::assertArrayNotHasKey('stdout', $event->context);
            self::assertArrayNotHasKey('content', $event->context);
        }
        self::assertStringNotContainsString('private-input', json_encode(
            $logger->events,
            JSON_THROW_ON_ERROR,
        ));
    }

    public function testCannotReadOrExecuteOutsideSkillSubdirectories(): void
    {
        $skills = new SkillCollection();
        $skills->add($this->root . '/pdf-tools', options: ['allowExec' => true]);
        $pdf = $skills->get('pdf-tools');

        foreach (['../../themejs-edit/SKILL.md', 'SKILL.md', 'scripts/hello.php'] as $path) {
            try {
                $pdf->readFile($path);
                self::fail('Must deny reading outside references/assets: ' . $path);
            } catch (InvalidArgumentException | \RuntimeException) {
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $pdf->exec('references/help.md');
    }
}
