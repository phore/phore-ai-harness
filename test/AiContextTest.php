<?php

declare(strict_types=1);

namespace Phore\AiHarness\Test;

use Phore\AiHarness\AiContext;
use Phore\AiHarness\AiOptions;
use Phore\AiHarness\Client\AiRequestException;
use Phore\AiHarness\Client\OpenAiClient;
use Phore\AiHarness\Context\AiContextRegistry;
use Phore\AiHarness\Edit\FileEditException;
use Phore\AiHarness\Logging\ConsoleLogger;
use Phore\AiHarness\Logging\LogEvent;
use Phore\AiHarness\Logging\LoggerInterface;
use Phore\AiHarness\PhoreAi;
use Phore\AiHarness\PromptType\AiInstruction;
use Phore\AiHarness\PromptType\DefaultDeveloperPrompt;
use Phore\AiHarness\PromptType\DeveloperPrompt;
use Phore\AiHarness\PromptType\EditableTextPrompt;
use Phore\AiHarness\PromptType\TextPrompt;
use Phore\AiHarness\ResumeOptions;
use Phore\AiHarness\ResumeStateException;
use Phore\AiHarness\ToolType\CallbackRoundLimitException;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\TaskErrorException;
use Phore\AiHarness\ToolType\WebAccessTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final readonly class ContextValue
{
    public function __construct(public string $value)
    {
    }
}

final class ContextRecordingLogger implements LoggerInterface
{
    public array $events = [];

    public function log(LogEvent $event): void
    {
        $this->events[] = $event;
    }
}

final class AiContextTest extends TestCase
{
    private static $server;
    private static array $pipes = [];
    private static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is needed for the loopback fixture.');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            self::markTestSkipped('Loopback sockets unavailable.');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$baseUrl = 'http://' . $address;
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        self::$server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/context-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $nullDevice, 'a'], 2 => ['file', $nullDevice, 'a']],
            self::$pipes,
        );
        if (!is_resource(self::$server)) {
            self::fail('Cannot start context fixture.');
        }
        // Serverstart abwarten, ohne einen externen Dienst anzusprechen.
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.05);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(10000);
        }
        self::tearDownAfterClass();
        self::fail('Context fixture did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            foreach (self::$pipes as $pipe) {
                fclose($pipe);
            }
            proc_close(self::$server);
        }
    }

    protected function tearDown(): void
    {
        AiContextRegistry::clear();
    }

    private function client(string $scenario = 'normal'): OpenAiClient
    {
        return new OpenAiClient('fixture-key', baseUrl: self::$baseUrl . '/' . $scenario, timeout: 5);
    }

    private function context(string $scenario = 'normal', array $prompts = []): AiContext
    {
        return new AiContext(
            prompts: $prompts,
            options: new AiOptions(client: $this->client($scenario)),
        );
    }

    private function lastRequest(): array
    {
        return get_last_ai_response()->body['fixture_request'];
    }

    public function testEditableTextPromptsShareToolsAndRefreshOnFollowUp(): void
    {
        $intro = new EditableTextPrompt('Original introduction', alias: 'intro');
        $footer = new EditableTextPrompt('Original footer', alias: 'footer');
        $context = $this->context(prompts: [$intro, $footer]);

        self::assertSame('ready', $context->text('Read the current drafts.'));
        $request = $this->lastRequest();
        $names = array_column($request['tools'], 'name');
        self::assertSame(1, count(array_keys($names, 'text_edit_read', true)));
        self::assertSame(1, count(array_keys($names, 'text_edit_apply', true)));
        self::assertStringContainsString('Original introduction', json_encode($request['input']));
        self::assertStringContainsString('Original footer', json_encode($request['input']));
        $responseId = $context->getResponseId();

        $intro->setContent('Updated introduction');
        self::assertSame('ready', $context->text('Read the updated drafts.'));
        $request = $this->lastRequest();
        self::assertSame($responseId, $request['previous_response_id']);
        self::assertStringContainsString('Updated introduction', json_encode($request['input']));
        self::assertStringNotContainsString('Original introduction', json_encode($request['input']));
        self::assertStringContainsString('Original footer', json_encode($request['input']));
        self::assertNotContains('additional_tools', array_column($request['input'], 'type'));
        self::assertSame(1, count(array_keys(array_column($request['tool_choice']['tools'], 'name'), 'text_edit_apply', true)));
    }

    public function testRegistryResolvesNullNamesAndInstancesWithoutAProviderCall(): void
    {
        $context = new AiContext();
        self::assertSame($context, AiContextRegistry::resolve(['ai_context' => $context]));
        self::assertNotSame(AiContextRegistry::resolve(), AiContextRegistry::resolve());
        self::assertNotSame(AiContextRegistry::resolve(['ai_context' => null]), AiContextRegistry::resolve());
        $named = AiContextRegistry::resolve(['ai_context' => 'default']);
        self::assertSame($named, AiContextRegistry::resolve(['ai_context' => 'default']));
        self::assertSame($named, AiContextRegistry::get('default'));
        AiContextRegistry::forget('default');
        self::assertNull(AiContextRegistry::get('default'));
        self::assertNull($named->getResponseId());
    }

    public static function invalidSelectors(): iterable
    {
        yield [''];
        yield ['  '];
        yield [true];
        yield [42];
        yield [[]];
        yield [new \stdClass()];
    }

    #[DataProvider('invalidSelectors')]
    public function testInvalidRegistrySelectorsFailEarly(mixed $selection): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AiContextRegistry::resolve(['ai_context' => $selection]);
    }

    public function testLegacyFunctionsShareNamedOrObjectContextsAndStayIsolatedByDefault(): void
    {
        $options = ['ai_context' => 'job', 'client' => $this->client()];
        self::assertSame('ready', phore_ai_text('First', $options));
        $first = AiContextRegistry::get('job')->getResponseId();
        phore_ai_text('Second', ['ai_context' => 'job']);
        self::assertSame($first, $this->lastRequest()['previous_response_id']);
        $context = AiContextRegistry::get('job');
        $second = $context->getResponseId();
        phore_ai_struct('Third', ContextValue::class, ['ai_context' => $context]);
        self::assertSame($second, $this->lastRequest()['previous_response_id']);
        phore_ai_text('Isolated', ['client' => $this->client()]);
        self::assertArrayNotHasKey('previous_response_id', $this->lastRequest());
    }

    public function testTaskAdvancesTheSharedConversation(): void
    {
        $context = $this->context();

        self::assertSame('Task completed.', $context->task('Prepare the source.')->summary);
        $first = $context->getResponseId();
        self::assertNotNull($first);
        self::assertSame('TaskResultType', $this->lastRequest()['text']['format']['name']);
        self::assertArrayNotHasKey('previous_response_id', $this->lastRequest());
        self::assertStringContainsString('Prepare the source.', json_encode($this->lastRequest()['input']));

        self::assertSame('Task completed.', $context->task('Verify the source.')->summary);
        self::assertSame($first, $this->lastRequest()['previous_response_id']);
        $second = $context->getResponseId();
        self::assertNotSame($first, $second);

        // Recreate the context like a subsequent HTTP request in a consumer.
        $resumed = $this->context()->resumeFromResponseId($second);
        self::assertSame('ready', $resumed->text('Summarize the verified source.'));
        self::assertSame($second, $this->lastRequest()['previous_response_id']);
    }

    public function testCoreTaskReportsMissingEvidenceWithoutLosingConversation(): void
    {
        $ai = (new PhoreAi($this->client('task-question')))
            ->with(new TextPrompt('Verify source.', allowInstructions: true));

        $result = $ai->runTask();
        self::assertSame('Source verification failed: missing evidence.', $result->summary);
        self::assertNotNull($ai->getLastResponseId());
    }

    public function testTaskCanRunPreparedCallbackAndGlobalHelperKeepsTheCursor(): void
    {
        $questions = [];
        $context = $this->context('ask', [new CallbackTool(
            static function (string $question) use (&$questions): string {
                $questions[] = $question;
                return 'Use the prepared variant.';
            },
            'ask_user_question',
        )]);

        $result = phore_ai_task(
            'Ask once if needed and prepare the verified facts for the next step.',
            options: ['ai_context' => $context],
        );
        self::assertSame('Task completed.', $result->summary);
        self::assertCount(1, $questions);
        $prepared = $context->getResponseId();
        self::assertNotNull($prepared);

        $context->setCheckpoint('prepared');
        self::assertSame('ready', $context->text('Continue with the prepared facts.'));
        self::assertCount(2, $questions);
        self::assertNotSame($prepared, $context->getResponseId());
        $context->rollback('prepared');
        self::assertSame($prepared, $context->getResponseId());
    }

    public function testConfigurePreparedMutatesFreshContextAndPreservesRuntimeAndSigning(): void
    {
        $context = $this->context(prompts: [new WebAccessTool()]);
        $context->setSigningKey('fixture-token', ['site' => 1]);
        self::assertSame($context, $context->configurePrepared(
            new DeveloperPrompt('Project configuration'),
            ['model' => 'gpt-5.4-nano', 'reasoning' => ['effort' => 'medium']],
            [WebAccessTool::class],
        ));
        $context->text('Start.');
        $request = $this->lastRequest();
        self::assertSame('gpt-5.4-nano', $request['model']);
        self::assertSame('medium', $request['reasoning']['effort']);
        self::assertStringContainsString('Project configuration', json_encode($request));
        self::assertStringNotContainsString('web_search', json_encode($request['tools'] ?? []));
        self::assertStringStartsWith('aih1.response.', $context->getResponseId());
        $this->expectException(\LogicException::class);
        $context->configurePrepared('Late configuration');
    }

    public function testSignedResponseRoundTripKeepsRawProviderCursorInternal(): void
    {
        $secret = 'fixture/api-token!';
        $binding = ['user' => 17, 'site' => 'demo'];
        $context = $this->context()->setSigningKey($secret, $binding);
        self::assertNull($context->getResponseId());
        $context->text('Start.');
        $token = $context->getResponseId();
        self::assertNotNull($token);
        self::assertStringStartsWith('aih1.response.', $token);
        $context->setCheckpoint('start');
        $context->text('Continue.');
        $raw = $this->lastRequest()['previous_response_id'];
        self::assertNotSame($token, $raw);

        $resumed = $this->context()->setSigningKey($secret, $binding);
        $resumed->resumeFromResponseId($token)->text('Resume.');
        self::assertSame($raw, $this->lastRequest()['previous_response_id']);

        $context->rollback('start');
        $restored = $this->context()->setSigningKey($secret, $binding);
        $restored->importState($context->exportState())->rollback('start')->text('Restore.');
        self::assertSame($raw, $this->lastRequest()['previous_response_id']);
    }

    public function testExportAndImportStateRestoresCursorAndCheckpointsWithoutSerializingSetup(): void
    {
        $setup = ['Stable session prompt.', new WebAccessTool()];
        $context = $this->context(prompts: $setup);
        $context->text('Start.');
        $checkpointResponse = $context->getResponseId();
        self::assertNotNull($checkpointResponse);
        $context->setCheckpoint('prepared');
        $context->text('Continue.');
        $latestResponse = $context->getResponseId();

        $json = $context->exportState();
        $export = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $export['version']);
        self::assertSame('open_ai', $export['provider']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $export['setupHash']);
        self::assertNotEmpty($export['exportedAt']);
        self::assertSame($latestResponse, $export['state']['responseId']);
        self::assertNull($export['state']['skillCatalogHash']);
        self::assertSame(
            [['name' => 'prepared', 'responseId' => $checkpointResponse, 'skillCatalogHash' => null, 'toolDefinitionHashes' => []]],
            $export['state']['checkpoints'],
        );
        self::assertStringNotContainsString('Stable session prompt.', $json);
        self::assertArrayNotHasKey('prompts', $export);

        $restored = $this->context(prompts: ['Stable session prompt.', new WebAccessTool()]);
        self::assertSame($restored, $restored->importState($json));
        self::assertSame($latestResponse, $restored->getResponseId());
        $restored->rollback('prepared');
        self::assertSame($checkpointResponse, $restored->getResponseId());
    }

    public function testVersionOneStateRequiresAnExplicitNewConversation(): void
    {
        $context = $this->context();
        $context->text('Existing conversation.');
        $responseId = $context->getResponseId();
        $legacy = json_decode($context->exportState(), true, 512, JSON_THROW_ON_ERROR);
        $legacy['version'] = 1;
        unset($legacy['state']['skillCatalogHash']);
        $state = json_encode($legacy, JSON_THROW_ON_ERROR);

        try {
            $context->importState($state);
            self::fail('Version-one state cannot preserve developer rules and skill catalog state.');
        } catch (ResumeStateException $error) {
            self::assertStringContainsString('Unsupported AI context state version: 1', $error->getMessage());
            self::assertSame($responseId, $context->getResponseId());
        }

        $context->importState($state, new ResumeOptions(onMismatch: ResumeOptions::ON_MISMATCH_RESTART));
        self::assertNull($context->getResponseId());
        $context->text('Start a new conversation.');
        self::assertArrayNotHasKey('previous_response_id', $this->lastRequest());
        self::assertSame('developer', $this->lastRequest()['input'][0]['role']);
    }

    public function testImportStateRejectsChangedSetupAndProviderByDefault(): void
    {
        $state = (new AiContext(prompts: [new WebAccessTool()]))->exportState();

        try {
            (new AiContext(prompts: ['Changed setup.']))->importState($state);
            self::fail('Expected setup mismatch.');
        } catch (ResumeStateException $error) {
            self::assertStringContainsString('setup mismatch', $error->getMessage());
        }

        $decoded = json_decode($state, true, 512, JSON_THROW_ON_ERROR);
        $decoded['provider'] = 'other_provider';

        $this->expectException(ResumeStateException::class);
        $this->expectExceptionMessage('provider mismatch');
        (new AiContext(prompts: [new WebAccessTool()]))->importState(json_encode($decoded, JSON_THROW_ON_ERROR));
    }

    public function testImportStateCanRestartBlankOnMismatch(): void
    {
        $exported = (new AiContext(prompts: ['Original setup.']))->exportState();
        $context = $this->context(prompts: ['Changed setup.']);
        $context->text('Existing state.');
        $context->setCheckpoint('existing');
        self::assertNotNull($context->getResponseId());

        $result = $context->importState(
            $exported,
            new ResumeOptions(onMismatch: ResumeOptions::ON_MISMATCH_RESTART),
        );

        self::assertSame($context, $result);
        self::assertNull($context->getResponseId());

        $this->expectException(\LogicException::class);
        $context->rollback('existing');
    }

    public function testImportStateRejectsMalformedStateAndResumeOptionsValidateKeys(): void
    {
        try {
            (new AiContext())->importState('{broken');
            self::fail('Expected malformed state error.');
        } catch (ResumeStateException $error) {
            self::assertStringContainsString('Invalid AI context state JSON', $error->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        ResumeOptions::fromArray(['unknown' => true]);
    }


    public function testChoiceSupportsSimpleAndDescribedValuesDefaultPromptAndModelShortcut(): void
    {
        $context = $this->context();

        self::assertSame('news', $context->choice('Choose the best tag.', ['news', 'guide', 'review']));
        self::assertStringContainsString('Choose the best tag.', json_encode($this->lastRequest()['input']));

        self::assertSame(10, $context->choice(
            null,
            [10 => 'Urgent item', 20 => 'Normal item'],
            options: 'gpt-5.4-nano',
        ));
        $request = $this->lastRequest();
        self::assertSame('gpt-5.4-nano', $request['model']);
        self::assertStringContainsString(
            'Choose exactly one option that best matches the current context.',
            json_encode($request['input']),
        );
        self::assertStringContainsString('Urgent item', json_encode($request['input']));

        self::assertSame('news', $context->choice(
            null,
            ['news', 'guide', 'review'],
            options: ['selected' => 'guide'],
        ));
        self::assertStringContainsString('selected', json_encode($this->lastRequest()['input']));
        self::assertStringContainsString('guide', json_encode($this->lastRequest()['input']));
    }

    public function testChoicesUsesBoundsDescriptionsAndSelectedValues(): void
    {
        $context = $this->context();

        self::assertSame(
            ['news', 'review'],
            $context->choices(
                null,
                [
                    'news' => 'Current development',
                    'guide' => 'Instructional content',
                    'review' => 'Evaluation or comparison',
                ],
                min: 1,
                max: 2,
                options: ['selected' => ['guide']],
            ),
        );
        $request = $this->lastRequest();
        self::assertStringContainsString(
            'Choose between 1 and 2 options that best match the current context.',
            json_encode($request['input']),
        );
        self::assertStringContainsString('selected', json_encode($request['input']));
        self::assertStringContainsString('guide', json_encode($request['input']));

        self::assertSame(
            ['news', 'review'],
            $context->choices('Choose editorial tags.', ['news', 'guide', 'review'], min: 1, max: 2),
        );
        self::assertStringContainsString('Choose editorial tags.', json_encode($this->lastRequest()['input']));
    }

    public function testYesNoRankAndScoreReturnSimpleTypesAndUseDefaultPrompts(): void
    {
        $context = $this->context();

        self::assertTrue($context->yesNo('Is the draft ready?'));
        self::assertStringContainsString('Is the draft ready?', json_encode($this->lastRequest()['input']));

        $nullable = $this->context('simple-undetermined');
        self::assertNull($nullable->yesNo(null, allowNull: true));
        self::assertStringContainsString(
            'Answer the current question from the conversation with yes, no, or null when it cannot be decided reliably.',
            json_encode($this->lastRequest()['input']),
        );

        self::assertSame(
            ['review', 'news', 'guide'],
            $context->rank(null, ['news', 'guide', 'review']),
        );
        self::assertStringContainsString(
            'Rank all options from best match to worst match for the current context.',
            json_encode($this->lastRequest()['input']),
        );

        self::assertSame(0.75, $context->score(null));
        self::assertStringContainsString(
            'Score how well the current context matches the task on a scale from 0.0 to 1.0.',
            json_encode($this->lastRequest()['input']),
        );
    }


    public function testAllSimpleTypesSupportExplicitUndeterminedNullOrTaskError(): void
    {
        $nullable = $this->context('simple-undetermined');

        self::assertNull($nullable->choice(null, ['news', 'guide'], allowNull: true));
        self::assertNull($nullable->choices(null, ['news', 'guide'], max: 2, allowNull: true));
        self::assertNull($nullable->yesNo(null, allowNull: true));
        self::assertNull($nullable->rank(null, ['news', 'guide'], allowNull: true));
        self::assertNull($nullable->score(null, allowNull: true));

        $this->expectException(TaskErrorException::class);
        $this->expectExceptionMessage('Task cannot be completed');
        $this->context('simple-undetermined')->choice(null, ['news', 'guide']);
    }

    public function testSimpleTypeGlobalHelpersReuseNamedContext(): void
    {
        $options = [
            'ai_context' => 'simple-functions',
            'client' => $this->client(),
        ];

        self::assertSame('news', \phore_ai_choice('Choose one.', ['news', 'guide'], options: $options));
        $firstResponseId = AiContextRegistry::get('simple-functions')?->getResponseId();
        self::assertNotNull($firstResponseId);

        self::assertTrue(\phore_ai_yes_no('Is this still the same conversation?', options: [
            'ai_context' => 'simple-functions',
        ]));
        self::assertSame($firstResponseId, $this->lastRequest()['previous_response_id']);

        self::assertSame(
            ['news', 'review'],
            \phore_ai_choices(null, ['news', 'guide', 'review'], min: 1, max: 2, options: [
                'ai_context' => 'simple-functions',
            ]),
        );
        self::assertSame(
            ['review', 'news', 'guide'],
            \phore_ai_rank(null, ['news', 'guide', 'review'], options: [
                'ai_context' => 'simple-functions',
            ]),
        );
        self::assertSame(0.75, \phore_ai_score(null, options: [
            'ai_context' => 'simple-functions',
        ]));
    }

    public function testSimpleTypeValidationRejectsInvalidChoicesBoundsAndProviderResults(): void
    {
        foreach ([
            static fn (AiContext $context) => $context->choice(null, []),
            static fn (AiContext $context) => $context->choice(null, ['ok', true]),
            static fn (AiContext $context) => $context->choice(null, ['news' => 42]),
            static fn (AiContext $context) => $context->choice(null, ['news', 'news']),
            static fn (AiContext $context) => $context->choice('', ['news']),
            static fn (AiContext $context) => $context->choices(null, ['news', 'guide'], min: -1),
            static fn (AiContext $context) => $context->choices(null, ['news', 'guide'], min: 2, max: 1),
            static fn (AiContext $context) => $context->choices(null, ['news', 'guide'], max: 3),
            static fn (AiContext $context) => $context->choice(null, ['news', 'guide'], options: ['selected' => 'review']),
            static fn (AiContext $context) => $context->choices(null, ['news', 'guide'], options: ['selected' => 'news']),
        ] as $call) {
            try {
                $call($this->context());
                self::fail('Expected invalid simple type input.');
            } catch (\InvalidArgumentException) {
            }
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('choice index outside');
        $this->context('simple-invalid')->choice(null, ['news', 'guide']);
    }

    public function testEveryOperationAdvancesOneSharedConversationWithoutLeakingToolsOrSchema(): void
    {
        $context = $this->context();
        $context->text('Start');
        $parent = $context->getResponseId();
        self::assertSame('ready', $context->struct('Object', ContextValue::class)->value);
        self::assertSame($parent, $this->lastRequest()['previous_response_id']);
        $parent = $context->getResponseId();
        self::assertSame('ready', $context->structArray('List', ContextValue::class)[0]->value);
        self::assertSame($parent, $this->lastRequest()['previous_response_id']);
        $parent = $context->getResponseId();
        self::assertSame('fixture-image', $context->image('Image')->data);
        self::assertSame($parent, $this->lastRequest()['previous_response_id']);
        self::assertArrayNotHasKey('text', $this->lastRequest());
        $parent = $context->getResponseId();
        $context->text('Finish');
        self::assertSame($parent, $this->lastRequest()['previous_response_id']);
        self::assertArrayNotHasKey('tools', $this->lastRequest());
        self::assertArrayNotHasKey('text', $this->lastRequest());
    }

    public function testModelOverrideIsPerCallAndKeepsTheResponseParent(): void
    {
        $context = $this->context();
        $context->text('Start');
        $parent = $context->getResponseId();
        $context->text('Other model', options: ['model' => 'gpt-5.4-nano']);
        self::assertSame('gpt-5.4-nano', $this->lastRequest()['model']);
        self::assertSame($parent, $this->lastRequest()['previous_response_id']);
        $context->text('Default model');
        self::assertSame('gpt-6.2-sol', $this->lastRequest()['model']);

        // Ein nicht unterstütztes Modell darf keinen weiteren Request auslösen.
        $parent = $context->getResponseId();
        $before = get_ai_usage_stats()['requests'];
        try {
            $context->text('Unsupported model.', options: ['model' => 'gpt-5.3-codex']);
            self::fail('Expected unsupported model rejection.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('gpt-5.3-codex', $error->getMessage());
            self::assertStringContainsString('GPT-5.4 or newer', $error->getMessage());
        }
        self::assertSame($before, get_ai_usage_stats()['requests']);
        self::assertSame($parent, $context->getResponseId());
    }

    public function testCloneAndNamedAndAnonymousCheckpointsOnlyMoveTheCursor(): void
    {
        $context = $this->context();
        $context->setCheckpoint('empty');
        $context->text('Shared source');
        $shared = $context->getResponseId();
        $context->setCheckpoint('source');
        $fork = clone $context;
        $fork->text('Alternative');
        self::assertSame($shared, $context->getResponseId());
        self::assertNotSame($shared, $fork->getResponseId());
        $context->text('Main continuation');
        $context->setCheckpoint();
        $anonymous = $context->getResponseId();
        $context->text('Temporary continuation');
        $usageBeforeRollback = get_ai_usage_stats();
        $context->rollback();
        self::assertSame($anonymous, $context->getResponseId());
        self::assertSame($usageBeforeRollback, get_ai_usage_stats());
        $context->rollback('source')->text('New branch');
        self::assertSame($shared, $this->lastRequest()['previous_response_id']);
        $context->rollback('empty')->text('New root');
        self::assertArrayNotHasKey('previous_response_id', $this->lastRequest());
        // Checkpoints werden nicht konsumiert; der zuletzt gesetzte bleibt verfuegbar.
        $context->rollback();
        self::assertSame($anonymous, $context->getResponseId());
        $fork->setCheckpoint('fork-only');
        $this->expectException(\LogicException::class);
        $context->rollback('fork-only');
    }

    public function testRepeatedNamedCheckpointBecomesLatestAndMissingMarkerThrows(): void
    {
        $context = $this->context();
        $context->setCheckpoint('marker')->text('First');
        $first = $context->getResponseId();
        $context->setCheckpoint('marker')->text('Second');
        $context->rollback();
        self::assertSame($first, $context->getResponseId());
        $this->expectException(\LogicException::class);
        (new AiContext())->rollback();
    }

    public function testDeveloperRulesAndOperationInstructionsAcrossCallbacksAndResume(): void
    {
        $requests = [];
        $setup = [
            new DeveloperPrompt('Persistent application rule marker.'),
            new AiInstruction('Prepared operation rule marker.'),
            new CallbackTool(
                static function (string $question) use (&$requests): string {
                    $requests[] = get_last_ai_response()->body['fixture_request'];
                    return 'Use the approved variant.';
                },
                'ask_user_question',
            ),
        ];
        $context = $this->context('ask', $setup);
        $context->text(['First task.', new AiInstruction('Only the first operation marker.')]);
        self::assertSame('developer', $requests[0]['input'][0]['role']);
        self::assertSame('Persistent application rule marker.', $requests[0]['input'][0]['content'][0]['text']);
        self::assertSame("Prepared operation rule marker.\n\nOnly the first operation marker.", $requests[0]['instructions']);

        // Die Callback-Fortsetzung sendet nur das Ergebnis, aber dieselben lokalen Regeln.
        $followUp = $this->lastRequest();
        self::assertSame('function_call_output', $followUp['input'][0]['type']);
        self::assertSame('ask', $followUp['input'][0]['call_id']);
        self::assertSame($requests[0]['instructions'], $followUp['instructions']);
        self::assertStringNotContainsString('Persistent application rule marker.', json_encode($followUp));
        self::assertContains('ask_user_question', array_column($followUp['tool_choice']['tools'], 'name'));
        self::assertSame($requests[0]['tools'], $followUp['tools']);

        $context->struct('Second operation.', ContextValue::class);
        self::assertStringContainsString('Prepared operation rule marker.', $requests[1]['instructions']);
        self::assertStringNotContainsString('Only the first operation marker.', json_encode($requests[1]));
        self::assertStringNotContainsString('Persistent application rule marker.', json_encode($requests[1]));

        // Ein neu konfigurierter Consumer setzt mit passendem Setup dieselbe History fort.
        $responseId = $context->getResponseId();
        $resumed = $this->context('ask', $setup)->resumeFromResponseId($responseId);
        $resumed->text('Resumed operation.');
        self::assertSame($responseId, $requests[2]['previous_response_id']);
        self::assertSame('Prepared operation rule marker.', $requests[2]['instructions']);
        self::assertStringNotContainsString('Persistent application rule marker.', json_encode($requests[2]));
        self::assertStringNotContainsString('Only the first operation marker.', json_encode($requests[2]));
    }

    public function testDefaultDeveloperPromptIsNotRepeatedAfterCallbacksOrOnLaterOperations(): void
    {
        $requests = [];
        $context = $this->context('ask', [new CallbackTool(
            static function (string $question) use (&$requests): string {
                $requests[] = get_last_ai_response()->body['fixture_request'];
                return 'Proceed.';
            },
            'ask_user_question',
        )]);
        $context->text('First task.');
        self::assertSame('developer', $requests[0]['input'][0]['role']);
        self::assertSame(DefaultDeveloperPrompt::TEXT, $requests[0]['input'][0]['content'][0]['text']);
        self::assertArrayNotHasKey('instructions', $requests[0]);
        self::assertNotContains('developer', array_column($this->lastRequest()['input'], 'role'));
        self::assertArrayNotHasKey('instructions', $this->lastRequest());

        $context->text('Second task.');
        self::assertSame(['user'], array_column($requests[1]['input'], 'role'));
        self::assertArrayNotHasKey('instructions', $requests[1]);
    }

    public function testExplicitDeveloperUpdateIsAppendedOnlyAtItsOwnTurn(): void
    {
        $context = $this->context(prompts: [new DeveloperPrompt('Original application rules.')]);
        $context->text('Start.');
        $responseId = $context->getResponseId();
        $context->text([new DeveloperPrompt('Updated application rule.'), 'Continue.']);
        $updated = $this->lastRequest();
        self::assertSame($responseId, $updated['previous_response_id']);
        self::assertSame(['developer', 'user'], array_column($updated['input'], 'role'));
        self::assertSame('Updated application rule.', $updated['input'][0]['content'][0]['text']);
        self::assertStringNotContainsString('Original application rules.', json_encode($updated['input']));

        $context->text('Continue again.');
        self::assertSame(['user'], array_column($this->lastRequest()['input'], 'role'));
    }

    public function testSkillCatalogAndInitialBodiesFollowConversationStateAndCheckpoints(): void
    {
        $directory = sys_get_temp_dir() . '/context-skills-' . bin2hex(random_bytes(8));
        mkdir($directory . '/alpha', 0700, true);
        file_put_contents($directory . '/alpha/SKILL.md',
            "---\nname: alpha\ndescription: Alpha metadata\n---\n# Alpha body marker\n");
        try {
            $context = $this->context();
            $skills = $context->skills()->add($directory . '/alpha', ['initialLoad' => true]);
            $context->setCheckpoint('empty');
            $context->text('First task.');
            $first = $this->lastRequest();
            self::assertSame(['developer', 'user'], array_column($first['input'], 'role'));
            self::assertSame(['skill_list', 'skill_load', 'skill_read'], array_column($first['tools'], 'name'));
            self::assertStringContainsString('alpha: Alpha metadata', json_encode($first['input'][0]));
            self::assertStringNotContainsString('# Alpha body marker', json_encode($first['input'][0]));
            self::assertStringContainsString('# Alpha body marker', json_encode($first['input'][1]));
            self::assertSame(1, substr_count(json_encode($first['input']), '# Alpha body marker'));
            self::assertArrayNotHasKey('instructions', $first);
            self::assertSame(['skill_list', 'skill_load', 'skill_read'], array_column($first['tool_choice']['tools'], 'name'));
            $alphaState = json_decode($context->exportState(), true, 512, JSON_THROW_ON_ERROR);
            $alphaHash = $alphaState['state']['skillCatalogHash'];
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $alphaHash);
            $context->setCheckpoint('alpha');

            // Ohne Katalogaenderung bleiben nur der User-Turn und dieselben Tools uebrig.
            $context->text('Second task.');
            $second = $this->lastRequest();
            self::assertSame(['user'], array_column($second['input'], 'role'));
            self::assertStringNotContainsString('# Alpha body marker', json_encode($second));
            self::assertStringNotContainsString('alpha: Alpha metadata', json_encode($second['input']));
            self::assertSame($first['tool_choice'], $second['tool_choice']);
            self::assertSame($first['tools'], $second['tools']);

            mkdir($directory . '/beta', 0700);
            file_put_contents($directory . '/beta/SKILL.md',
                "---\nname: beta\ndescription: Beta metadata\n---\n# Beta body marker\n");
            $skills->add($directory . '/beta', ['initialLoad' => true, 'allowExec' => true]);
            $context->text('Use the extended catalog.');
            $updated = $this->lastRequest();
            self::assertSame(['developer', 'user'], array_column($updated['input'], 'role'));
            self::assertContains('skill_exec', array_column($updated['tools'], 'name'));
            self::assertCount(4, $updated['tools']);
            self::assertStringContainsString('alpha: Alpha metadata', json_encode($updated['input'][0]));
            self::assertStringContainsString('beta: Beta metadata', json_encode($updated['input'][0]));
            self::assertContains('skill_exec', array_column($updated['tool_choice']['tools'], 'name'));
            self::assertStringNotContainsString('# Alpha body marker', json_encode($updated));
            self::assertStringNotContainsString('# Beta body marker', json_encode($updated));
            self::assertContains('skill_load', array_column($updated['tool_choice']['tools'], 'name'));

            // Der Export traegt den aktuellen und den checkpoint-spezifischen Fingerprint.
            $state = $context->exportState();
            $decoded = json_decode($state, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(2, $decoded['version']);
            self::assertNotSame($alphaHash, $decoded['state']['skillCatalogHash']);
            self::assertSame(null, $decoded['state']['checkpoints'][0]['skillCatalogHash']);
            self::assertSame($alphaHash, $decoded['state']['checkpoints'][1]['skillCatalogHash']);
            $restored = $this->context()->addToolSet($skills)->importState($state);
            $restored->text('Continue restored state.');
            self::assertSame(['user'], array_column($this->lastRequest()['input'], 'role'));
            $restored->rollback('alpha')->text('Branch from the earlier catalog.');
            self::assertSame($updated['tools'], $this->lastRequest()['tools']);
            self::assertStringContainsString('beta: Beta metadata', json_encode($this->lastRequest()['input'][0]));
            self::assertStringNotContainsString('# Beta body marker', json_encode($this->lastRequest()));

            // Raw-Resume sendet wie jeder Request alle aktiven Tools, nicht den Katalog.
            $resumed = $this->context()->addToolSet($skills)->resumeFromResponseId($context->getResponseId());
            $resumed->text('Resume matching setup.');
            self::assertSame(['user'], array_column($this->lastRequest()['input'], 'role'));
            self::assertSame($updated['tools'], $this->lastRequest()['tools']);
            $fork = clone $context;
            $fork->text('Fork matching setup.');
            self::assertSame(['user'], array_column($this->lastRequest()['input'], 'role'));

            $context->rollback('empty')->text('Start another root.');
            $root = $this->lastRequest();
            self::assertArrayNotHasKey('previous_response_id', $root);
            self::assertSame(['developer', 'user'], array_column($root['input'], 'role'));
            self::assertSame($updated['tools'], $root['tools']);
            self::assertSame(1, substr_count(json_encode($root['input'][1]), '# Alpha body marker'));
            self::assertSame(1, substr_count(json_encode($root['input'][1]), '# Beta body marker'));
        } finally {
            foreach (['alpha', 'beta'] as $name) {
                if (is_dir($directory . '/' . $name)) {
                    unlink($directory . '/' . $name . '/SKILL.md');
                    rmdir($directory . '/' . $name);
                }
            }
            rmdir($directory);
        }
    }

    public function testContextContentLoadsOnceWhileToolsRemainAvailable(): void
    {
        $context = new AiContext(
            prompts: [
                new TextPrompt('Persistent briefing', alias: 'briefing'),
                new WebAccessTool(),
            ],
            options: new AiOptions(client: $this->client()),
        );

        $context->text('First task.');
        $first = $this->lastRequest();
        self::assertStringContainsString('Persistent briefing', json_encode($first['input']));
        self::assertContains('web_search_preview', array_column($first['tools'] ?? [], 'type'));

        $parent = $context->getResponseId();
        $context->text('Second task.');
        $second = $this->lastRequest();
        self::assertSame($parent, $second['previous_response_id']);
        self::assertStringNotContainsString('Persistent briefing', json_encode($second['input']));
        self::assertContains('web_search_preview', array_column($second['tools'] ?? [], 'type'));
    }

    public function testFunctionDefinitionsAreSentInEveryCallbackRoundAndOperation(): void
    {
        $requests = [];
        $context = new AiContext(
            prompts: [
                new CallbackTool(
                    static function (string $question) use (&$requests): string {
                        $requests[] = get_last_ai_response()->body['fixture_request'];
                        return 'Proceed.';
                    },
                    'ask_user_question',
                ),
                new WebAccessTool(),
            ],
            options: ['client' => $this->client('ask'), 'model' => 'gpt-6.2-sol'],
        );

        self::assertSame('ready', $context->text('First operation.'));
        $root = $requests[0];
        self::assertNotContains('additional_tools', array_column($root['input'], 'type'));
        self::assertSame(['ask_user_question'], array_column($root['tools'], 'name'));
        self::assertSame(['function', 'web_search_preview'], array_column($root['tools'], 'type'));

        $followUp = $this->lastRequest();
        self::assertSame(['function_call_output'], array_column($followUp['input'], 'type'));
        self::assertSame($root['tools'], $followUp['tools']);
        self::assertSame($root['tool_choice'], $followUp['tool_choice']);
        self::assertSame(['ask_user_question'], array_column($followUp['tool_choice']['tools'], 'name'));

        $parent = $context->getResponseId();
        self::assertSame('ready', $context->text('Second operation.'));
        self::assertCount(2, $requests);
        self::assertSame($parent, $requests[1]['previous_response_id']);
        self::assertNotContains('additional_tools', array_column($requests[1]['input'], 'type'));
        self::assertSame($root['tools'], $requests[1]['tools']);
        self::assertSame($root['tool_choice'], $requests[1]['tool_choice']);
        self::assertSame(['function_call_output'], array_column($this->lastRequest()['input'], 'type'));
        self::assertSame($root['tools'], $this->lastRequest()['tools']);
    }

    public function testToolDefinitionsFollowCheckpointImportAndOperationScope(): void
    {
        $stable = new CallbackTool(static fn (string $value): string => $value, 'stable');
        $initial = new CallbackTool(static fn (string $value): string => $value, 'temporary', 'Initial.');
        $changed = new CallbackTool(static fn (string $value): string => $value, 'temporary', 'Changed.');
        $options = ['client' => $this->client(), 'model' => 'gpt-6.2-sol'];
        $context = new AiContext(prompts: [$stable], options: $options);

        $context->setCheckpoint('empty')->text(['Start.', $initial]);
        $initialTools = $this->lastRequest()['tools'];
        self::assertSame(['stable', 'temporary'], array_column($initialTools, 'name'));
        $context->setCheckpoint('registered');

        $context->text('Only the prepared tool.');
        self::assertSame([$initialTools[0]], $this->lastRequest()['tools']);
        self::assertSame([['type' => 'function', 'name' => 'stable']], $this->lastRequest()['tool_choice']['tools']);

        $context->text(['Use the unchanged tool again.', $initial]);
        self::assertSame($initialTools, $this->lastRequest()['tools']);
        $context->text(['Use the revised tool.', $changed]);
        $changedTools = $this->lastRequest()['tools'];
        self::assertSame(['stable', 'temporary'], array_column($changedTools, 'name'));
        self::assertStringStartsWith('Changed.', $changedTools[1]['description']);
        self::assertSame($initialTools[0], $changedTools[0]);

        $restored = (new AiContext(prompts: [$stable], options: $options))->importState($context->exportState());
        $restored->text(['Resume updated tool.', $changed]);
        self::assertSame($changedTools, $this->lastRequest()['tools']);
        $restored->rollback('registered')->text(['Branch with revised tool.', $changed]);
        self::assertSame($changedTools, $this->lastRequest()['tools']);
        $restored->rollback('empty')->text('New root.');
        self::assertSame([$initialTools[0]], $this->lastRequest()['tools']);
        self::assertArrayNotHasKey('previous_response_id', $this->lastRequest());

        // Auch eine nackte Response-ID verwendet immer die aktuellen Definitionen.
        $resumed = (new AiContext(prompts: [$stable], options: $options))->resumeFromResponseId($context->getResponseId());
        $resumed->text('Resume without state.');
        self::assertSame([$initialTools[0]], $this->lastRequest()['tools']);
        self::assertSame([['type' => 'function', 'name' => 'stable']], $this->lastRequest()['tool_choice']['tools']);
        $resumed->text('Continue.');
        self::assertSame([$initialTools[0]], $this->lastRequest()['tools']);
    }

    public function testRemovedOperationToolsAreDisabledAndFailedRequestsDoNotAdvanceDefinitions(): void
    {
        $tool = new CallbackTool(static fn (string $value): string => $value, 'temporary');
        $context = new AiContext(options: ['client' => $this->client('request-failure'), 'model' => 'gpt-6.2-sol']);
        $context->text('Start without tools.');
        $parent = $context->getResponseId();
        try {
            $context->text(['fail-now', $tool]);
            self::fail('Expected request failure.');
        } catch (AiRequestException) {
            self::assertSame($parent, $context->getResponseId());
        }

        $context->text(['Register after failure.', $tool]);
        self::assertSame(['temporary'], array_column($this->lastRequest()['tools'], 'name'));
        $context->text('No tools now.');
        self::assertSame('none', $this->lastRequest()['tool_choice']);
        self::assertArrayNotHasKey('tools', $this->lastRequest());
        $context->text(['Reuse the declared tool.', $tool]);
        self::assertSame(['temporary'], array_column($this->lastRequest()['tools'], 'name'));
        self::assertNotContains('additional_tools', array_column($this->lastRequest()['input'], 'type'));
        self::assertSame([['type' => 'function', 'name' => 'temporary']], $this->lastRequest()['tool_choice']['tools']);
    }

    public function testContextToolsAreAvailableAcrossAllOperationsIncludingStructPatching(): void
    {
        $questions = [];
        $context = $this->context('ask', [new CallbackTool(
            static function (string $question) use (&$questions): string {
                $questions[] = $question;
                return 'Use the approved variant.';
            },
            'ask_user_question',
        )]);
        self::assertSame([], $questions);
        $context->text('Ask first.');
        self::assertSame('ONE TWO', $context->text('Ask, then edit.', 'one two'));
        $context->struct('Ask, then extract.', ContextValue::class);
        $context->structArray('Ask, then extract a list.', ContextValue::class);
        $original = new ContextValue('original');
        self::assertSame('updated', $context->struct('Ask, then update.', $original)->value);
        self::assertSame('original', $original->value);
        self::assertSame('fixture-image', $context->image('Ask, then generate.')->data);
        $file = tempnam(sys_get_temp_dir(), 'context-file-');
        try {
            file_put_contents($file, 'original');
            $context->setCheckpoint('before-file');
            $context->file('Ask, then edit.', $file, ['output_class' => ContextValue::class]);
            self::assertSame('updated', file_get_contents($file));
            self::assertSame('json_schema', $this->lastRequest()['text']['format']['type']);
            $fileResponse = $context->getResponseId();
            $context->text('Continue after file.');
            self::assertNotSame($fileResponse, $context->getResponseId());
            $context->rollback('before-file');
            self::assertSame('updated', file_get_contents($file));
        } finally {
            unlink($file);
        }
        self::assertCount(8, $questions);
    }

    public function testDuplicateContextCallbackToolNamesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AiContext(prompts: [
            new CallbackTool(static fn (): string => 'one', 'same_name'),
            new CallbackTool(static fn (): string => 'two', 'same_name'),
        ]);
    }

    public function testReservedContextCallbackCannotOverrideEditPrimitive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AiContext(prompts: [
            new CallbackTool(static fn (): string => 'no', 'write_files'),
        ]);
    }

    public function testReentrantUseOfSameContextIsRejectedWithoutStartingAnotherRequest(): void
    {
        $context = null;
        $callback = new CallbackTool(
            static function (string $question) use (&$context): string {
                return $context->text('Nested use must fail.');
            },
            'ask_user_question',
        );
        $context = new AiContext(
            prompts: [$callback],
            options: new AiOptions(client: $this->client('ask')),
        );

        $this->expectException(\LogicException::class);
        $context->text('Ask first.');
    }

    public function testTextEditingReturnsAssembledTextAndCanCorrectItsSearch(): void
    {
        $requests = [];
        $client = $this->client('text-retry')->withAfterCall(
            static function (string $request) use (&$requests): void {
                $requests[] = json_decode($request, true, flags: JSON_THROW_ON_ERROR);
            },
        );
        $context = new AiContext(options: ['client' => $client]);
        self::assertSame('ONE TWO', phore_ai_text('Correct both.', ['ai_context' => $context, 'input' => 'one two']));
        self::assertNotNull($context->getResponseId());
        self::assertStringNotContainsString('one two', json_encode($this->lastRequest()['input']));
        $schema = $requests[0]['tools'][0]['parameters'];
        self::assertSame($requests[0]['tools'], $this->lastRequest()['tools']);
        self::assertSame('array', $schema['properties']['edits']['type']);
        self::assertStringContainsString('"search"', json_encode($schema));
        self::assertStringContainsString('"replacement"', json_encode($schema));
        self::assertSame('new text', $this->context('rewrite')->text('Rewrite empty input.', ''));
        self::assertSame('ready', $this->context()->text('Generate.', null));
    }

    public function testConfiguredRoundLimitAlsoAppliesWithoutLogging(): void
    {
        $context = $this->context('text-limit');
        $before = get_ai_usage_stats()['requests'];
        try {
            $context->text('Edit.', 'one two', options: ['max_callback_rounds' => 5]);
            self::fail('Expected callback limit.');
        } catch (CallbackRoundLimitException) {
        }
        self::assertSame(6, get_ai_usage_stats()['requests'] - $before);
        self::assertNull($context->getResponseId());
    }

    public static function fileScenarios(): iterable
    {
        yield ['file-retry', false];
        yield ['file-limit', true];
        yield ['file-unresolved', true];
    }

    #[DataProvider('fileScenarios')]
    public function testFileCorrectionsKeepSuccessesAndExposeIncompleteOutcomes(string $scenario, bool $fails): void
    {
        $first = tempnam(sys_get_temp_dir(), 'context-first-');
        $second = tempnam(sys_get_temp_dir(), 'context-second-');
        file_put_contents($first, 'one');
        file_put_contents($second, 'repeat one; repeat two');
        try {
            try {
                phore_ai_edit_file('Edit both.', [$first, $second], options: [
                    'ai_context' => new AiContext(options: new AiOptions(client: $this->client($scenario), maxCallbackRounds: 5)),
                ]);
                self::assertFalse($fails, 'Expected incomplete edit exception.');
            } catch (FileEditException $error) {
                self::assertTrue($fails);
                self::assertSame('applied', $error->files[0]['status']);
                self::assertSame('failed', $error->files[1]['status']);
                if ($scenario === 'file-limit') {
                    self::assertInstanceOf(CallbackRoundLimitException::class, $error->getPrevious());
                }
            }
            self::assertSame('ONE', file_get_contents($first));
            self::assertSame($fails ? 'repeat one; repeat two' : 'repeat one; fixed two', file_get_contents($second));
        } finally {
            unlink($first);
            unlink($second);
        }
    }

    public function testCachedTokensAppearInLoggerAndGlobalUsageWithoutDoubleCounting(): void
    {
        $stream = fopen('php://memory', 'w+');
        $logger = new ConsoleLogger($stream);
        $before = get_ai_usage_stats();
        $this->context()->text('Generate.', options: ['debug_log' => $logger]);
        $after = get_ai_usage_stats();
        rewind($stream);
        self::assertStringContainsString('tokens_cached=1024', stream_get_contents($stream));
        fclose($stream);
        self::assertSame(1024, $after['cachedInputTokens'] - $before['cachedInputTokens']);
        self::assertSame(2080, $after['totalTokens'] - $before['totalTokens']);
        $recording = new ContextRecordingLogger();
        $this->context('text-retry')->text('Edit.', 'one two', ['debug_log' => $recording]);
        $stats = array_values(array_filter($recording->events, static fn (LogEvent $event): bool => $event->type === 'stats'))[0]->statistics;
        self::assertSame(3072, $stats->tokens_cached);
        self::assertSame(3, $stats->requests);
        self::assertSame(1, $stats->retries);
    }

    public function testMissingCacheUsageIsDifferentFromAReportedZero(): void
    {
        foreach (['missing-cache' => null, 'zero-cache' => 0] as $scenario => $expected) {
            $logger = new ContextRecordingLogger();
            $this->context($scenario)->text('Generate.', options: ['debug_log' => $logger]);
            $stats = array_values(array_filter($logger->events, static fn (LogEvent $event): bool => $event->type === 'stats'))[0]->statistics;
            self::assertSame($expected, $stats->tokens_cached);
        }
    }

    public function testFailedRequestDoesNotOverwriteTheLastCompletedCursor(): void
    {
        $context = $this->context('request-failure');
        $context->text('Success.');
        $parent = $context->getResponseId();
        try {
            $context->text('fail-now');
            self::fail('Expected fixture failure.');
        } catch (AiRequestException) {
        }
        self::assertSame($parent, $context->getResponseId());
        $context->text('Continue.');
        self::assertSame($parent, $this->lastRequest()['previous_response_id']);
    }

    public function testIncompleteResponsesNeverExecuteCallbacksOrAdvanceTheCursor(): void
    {
        foreach ([false, new ContextRecordingLogger()] as $logger) {
            $called = 0;
            $context = $this->context('response-failure', [new CallbackTool(
                static function (string $question) use (&$called): string {
                    $called++;
                    return 'not reached';
                },
                'ask_user_question',
            )]);
            $context->text('Success.');
            $parent = $context->getResponseId();
            try {
                $context->text('fail-now', options: ['debug_log' => $logger]);
                self::fail('Expected incomplete response error.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('did not complete', $error->getMessage());
            }
            self::assertSame(0, $called);
            self::assertSame($parent, $context->getResponseId());
        }
    }

    public function testLegacyParameterNamesAndCleanContextMethodsRemainStable(): void
    {
        $signatures = [
            'phore_ai_text' => ['prompts', 'options'],
            'phore_ai_task' => ['prompts', 'options', 'beforeRequest'],
            'phore_ai_image' => ['prompts', 'options'],
            'phore_ai_struct' => ['prompts', 'className', 'options'],
            'phore_ai_struct_array' => ['prompts', 'className', 'options'],
            'phore_ai_edit_struct' => ['prompts', 'target', 'options'],
            'phore_ai_edit_file' => ['prompts', 'filenames', 'className', 'options'],
        ];
        foreach ($signatures as $function => $names) {
            self::assertSame($names, array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionFunction($function))->getParameters()));
        }
        self::assertFalse(method_exists(AiContext::class, 'editText'));
        self::assertFalse(method_exists(AiContext::class, 'editFile'));
        self::assertFalse(method_exists(AiContext::class, 'editStruct'));
        self::assertSame(['prompts', 'input', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'text'))->getParameters()));
        self::assertSame(['prompts', 'options', 'beforeRequest'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'task'))->getParameters()));
        self::assertSame(['prompt', 'choices', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'choice'))->getParameters()));
        self::assertSame(['prompt', 'choices', 'min', 'max', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'choices'))->getParameters()));
        self::assertSame(['prompt', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'yesNo'))->getParameters()));
        self::assertSame(['prompt', 'choices', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'rank'))->getParameters()));
        self::assertSame(['prompt', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'score'))->getParameters()));

        self::assertSame(['prompt', 'choices', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionFunction('phore_ai_choice'))->getParameters()));
        self::assertSame(['prompt', 'choices', 'min', 'max', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionFunction('phore_ai_choices'))->getParameters()));
        self::assertSame(['prompt', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionFunction('phore_ai_yes_no'))->getParameters()));
        self::assertSame(['prompt', 'choices', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionFunction('phore_ai_rank'))->getParameters()));
        self::assertSame(['prompt', 'allowNull', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionFunction('phore_ai_score'))->getParameters()));
        self::assertSame([], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'exportState'))->getParameters()));
        self::assertSame(['state', 'options'], array_map(static fn (\ReflectionParameter $parameter): string => $parameter->name, (new \ReflectionMethod(AiContext::class, 'importState'))->getParameters()));
    }
}
