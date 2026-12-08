<?php

declare(strict_types=1);

use Phore\AiHarness\AiContext;
use Phore\AiHarness\Client\AiRequest;
use Phore\AiHarness\Client\AiResponse;
use Phore\AiHarness\Client\OpenAiClient;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\CodeInterpreterTool;
use Phore\AiHarness\ToolType\WebAccessTool;
use PHPUnit\Framework\TestCase;

function aiRequestTestCallbackTool(string $query): string
{
    return $query;
}

final class AiRequestTest extends TestCase
{
    public function testFollowUpPreservesSettingsWithoutMutatingOriginal(): void
    {
        $request = new AiRequest(
            model: 'gpt-5-mini',
            input: 'Original prompt',
            instructions: 'Keep the required format',
            maxOutputTokens: 123,
            temperature: 0.2,
            text: ['format' => ['type' => 'json_object']],
            metadata: ['tenant' => 'test'],
            previousResponseId: 'response-original',
            tools: [['type' => 'function', 'name' => 'sample']],
            toolChoice: 'auto',
            parallelToolCalls: false,
            stream: true,
            extraBody: ['reasoning' => ['effort' => 'low']],
        );
        $originalProperties = get_object_vars($request);
        $originalPayload = $request->toArray();
        $outputs = [['type' => 'function_call_output', 'call_id' => 'call-1', 'output' => '7']];

        $followUp = $request->withFollowUp($outputs, 'response-next');

        self::assertNotSame($request, $followUp);
        self::assertSame($originalProperties, get_object_vars($request));
        self::assertSame($originalPayload, $request->toArray());
        self::assertSame(array_replace($originalProperties, [
            'input' => $outputs, 'previousResponseId' => 'response-next',
        ]), get_object_vars($followUp));
        self::assertSame(array_replace($originalPayload, [
            'input' => $outputs, 'previous_response_id' => 'response-next',
        ]), $followUp->toArray());
    }

    public function testSerializesResponsesApiPayload(): void
    {
        $request = new AiRequest(
            model: 'gpt-5-mini',
            input: 'Hello',
            instructions: 'Answer shortly',
            maxOutputTokens: 123,
            temperature: 0.2,
            metadata: ['tenant' => 'test'],
        );

        self::assertSame([
            'model' => 'gpt-5-mini',
            'input' => 'Hello',
            'instructions' => 'Answer shortly',
            'max_output_tokens' => 123,
            'metadata' => ['tenant' => 'test'],
            'stream' => false,
        ], $request->toArray(false));
    }

    public function testExtraBodyCanAddResponsesApiFields(): void
    {
        $request = AiRequest::text('gpt-5-mini', 'Hello')
            ->withExtraBody(['reasoning' => ['effort' => 'low']]);

        self::assertSame('low', $request->toArray()['reasoning']['effort']);
    }

    public function testCanSetOutputSchema(): void
    {
        $request = AiRequest::text('gpt-5-mini', 'Hello')
            ->withOutputSchema(
                'AnswerDto',
                [
                    'type' => 'object',
                    'properties' => [
                        'answer' => ['type' => 'string'],
                    ],
                    'required' => ['answer'],
                    'additionalProperties' => false,
                ],
                'Structured answer.',
            );

        self::assertSame([
            'type' => 'json_schema',
            'name' => 'AnswerDto',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'answer' => ['type' => 'string'],
                ],
                'required' => ['answer'],
                'additionalProperties' => false,
            ],
            'strict' => true,
            'description' => 'Structured answer.',
        ], $request->toArray()['text']['format']);
    }

    public function testRejectsEmptyOutputSchemaName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Output schema name must not be empty');

        AiRequest::text('gpt-5-mini', 'Hello')->withOutputSchema('', ['type' => 'object']);
    }

    public function testSerializesToolsFromConstructor(): void
    {
        $request = new AiRequest(
            model: 'gpt-5-mini',
            input: 'Find docs',
            tools: [
                ['type' => 'web_search_preview'],
            ],
        );

        self::assertSame([
            ['type' => 'web_search_preview'],
        ], $request->toArray()['tools']);
    }

    public function testCanSetToolsFromToolTypes(): void
    {
        $request = AiRequest::text('gpt-5-mini', 'Find docs')->withTools(
            new WebAccessTool(),
            new CodeInterpreterTool(['container' => ['type' => 'auto']]),
        );

        self::assertSame([
            ['type' => 'web_search_preview'],
            ['type' => 'code_interpreter', 'container' => ['type' => 'auto']],
        ], $request->toArray()['tools']);
    }

    public function testCanSetCallbackToolFromToolTypes(): void
    {
        $request = AiRequest::text('gpt-5-mini', 'Search')->withTools(
            new CallbackTool('aiRequestTestCallbackTool', name: 'search_local'),
        );

        self::assertSame('function', $request->toArray()['tools'][0]['type']);
        self::assertSame('search_local', $request->toArray()['tools'][0]['name']);
        self::assertSame('string', $request->toArray()['tools'][0]['parameters']['properties']['query']['type']);
    }

    public function testConversationToolSelectorsResolveAgainstCurrentDefinitions(): void
    {
        $request = new AiRequest(
            model: 'gpt-6.2-sol',
            input: 'Call get_document.',
            toolChoice: 'required',
        )->withTools(
            new CallbackTool('aiRequestTestCallbackTool', name: 'get_document'),
            new WebAccessTool(),
        );

        [$root, $known] = $request->withConversationTools(null);
        $rootBody = $root->toArray();
        self::assertSame($request->tools, $rootBody['tools']);
        self::assertSame($request->input, $rootBody['input']);
        self::assertSame([
            'type' => 'allowed_tools',
            'mode' => 'required',
            'tools' => [
                ['type' => 'function', 'name' => 'get_document'],
                ['type' => 'web_search_preview'],
            ],
        ], $rootBody['tool_choice']);

        $outputs = [['type' => 'function_call_output', 'call_id' => 'call_1', 'output' => 'fixture']];
        [$followUp, $nextKnown] = $request->withFollowUp($outputs, 'resp_1')->withConversationTools($known);
        self::assertSame($rootBody['tools'], $followUp->tools);
        self::assertSame($rootBody['tool_choice'], $followUp->toolChoice);
        self::assertSame($outputs, $followUp->input);
        self::assertSame('resp_1', $followUp->previousResponseId);
        self::assertSame($known, $nextKnown);

        [$disabled] = (new AiRequest(
            model: 'gpt-6.2-sol',
            input: 'Continue without tools.',
            previousResponseId: 'resp_2',
        ))->withConversationTools($known);
        self::assertSame('none', $disabled->toolChoice);
        self::assertNull($disabled->tools);
    }

    public function testLiveConversationToolsRoundTrip(): void
    {
        if (getenv('PHORE_AI_LIVE_TESTS') !== '1') {
            self::markTestSkipped('Set PHORE_AI_LIVE_TESTS=1 and OPENAI_API_KEY to call the real Responses API.');
        }
        $apiKey = getenv('OPENAI_API_KEY');
        self::assertIsString($apiKey);
        self::assertNotSame('', trim($apiKey));

        $requests = [];
        $responseIds = [];
        $client = (new OpenAiClient($apiKey, timeout: 60))->withAfterCall(
            static function (string $request, AiResponse $response) use (&$requests, &$responseIds): void {
                $requests[] = json_decode($request, true, flags: JSON_THROW_ON_ERROR);
                $responseIds[] = $response->getId();
            },
        );
        $value = 'document-' . bin2hex(random_bytes(8));
        $calls = [];
        $context = new AiContext(
            prompts: [new CallbackTool(
                static function (string $id) use (&$calls, $value): string {
                    $calls[] = $id;
                    return $value;
                },
                name: 'get_document',
                description: 'Return the stored value of the requested synthetic document.',
            )],
            options: ['client' => $client, 'model' => 'gpt-6.2-sol', 'max_callback_rounds' => 2],
        );
        $answer = $context->text(
            'Call get_document exactly once with id "fixture". Then output only its returned string.',
        );

        self::assertSame(['fixture'], $calls);
        self::assertSame($value, trim($answer));
        self::assertCount(2, $requests);
        foreach ($requests as $request) {
            self::assertSame(['get_document'], array_column($request['tools'], 'name'));
            self::assertSame([['type' => 'function', 'name' => 'get_document']], $request['tool_choice']['tools']);
            self::assertNotContains('additional_tools', array_column($request['input'], 'type'));
        }
        self::assertSame($requests[0]['tools'], $requests[1]['tools']);
        self::assertNotEmpty($responseIds[0]);
        self::assertSame($responseIds[0], $requests[1]['previous_response_id']);
        self::assertSame(['function_call_output'], array_column($requests[1]['input'], 'type'));
        self::assertStringContainsString($value, json_encode($requests[1]['input']));
    }
}
