<?php

declare(strict_types=1);

use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\DeveloperPrompt;

require dirname(__DIR__) . '/vendor/autoload.php';

// First request: return answer + response ID.
$context = new AiContext(prompts: [
    new DeveloperPrompt('You are a concise conversational assistant.'),
]);
$responseJson = json_encode([
    'text' => $context->text('My name is Alex.'),
    'responseId' => $context->getResponseId(),
], JSON_THROW_ON_ERROR);
echo $responseJson . PHP_EOL;

// Frontend: next message + received ID.
$response = json_decode($responseJson, true, flags: JSON_THROW_ON_ERROR);
$requestJson = json_encode([
    'message' => 'What is my name?',
    'responseId' => $response['responseId'],
], JSON_THROW_ON_ERROR);

// Next request: rebuild setup; authorize incoming ID in production.
// Raw-ID resume skips setup validation. Use export/import for checkpoints/catalog changes.
$request = json_decode($requestJson, true, flags: JSON_THROW_ON_ERROR);
$context = new AiContext(prompts: [
    new DeveloperPrompt('You are a concise conversational assistant.'),
]);
$context->resumeFromResponseId($request['responseId']);

echo json_encode([
    'text' => $context->text($request['message']), // Expected: Alex.
    'responseId' => $context->getResponseId(), // Next turn's ID.
], JSON_THROW_ON_ERROR) . PHP_EOL;
