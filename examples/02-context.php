<?php

declare(strict_types=1);

use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\FilePrompt;
use Phore\AiHarness\ToolType\WebAccessTool;

require dirname(__DIR__) . '/vendor/autoload.php';

// Replace the illustrative file path.

// A: shared state via exact ai_context name.
phore_ai_do([
    'Prüfe die Aussagen der Datei mit aktuellen Quellen im Web.',
    FilePrompt::fromFile('/path/to/File.pdf'),
    new WebAccessTool(),
], throw: true, options: ['ai_context' => 'article-review']);

$correct = phore_ai_yes_no(
    'Stimmen die zentralen Aussagen des zuvor geprüften Artikels?',
    options: ['ai_context' => 'article-review'],
);

$summary = phore_ai_text(
    'Fasse notwendige Korrekturen kurz zusammen.',
    ['ai_context' => 'article-review'],
);

// A different name selects a new context.

// B: same workflow with AiContext (preferred).
$context = new AiContext(prompts: [
    FilePrompt::fromFile('/path/to/File.pdf'),
    new WebAccessTool(),
]);

$context->do('Prüfe die Aussagen der Datei mit aktuellen Quellen im Web.', throw: true);
$context->setCheckpoint('verified');

$correct = $context->yesNo('Stimmen die zentralen Aussagen des zuvor geprüften Artikels?');
$summary = $context->text('Fasse notwendige Korrekturen kurz zusammen.');

// Rollback restores the cursor, not file/tool side effects or cost.
$context->rollback('verified');
$alternative = $context->text('Nenne nur die drei wichtigsten Korrekturen.');

// Next HTTP request: rebuild identical prompts/tools before import.
$state = $context->exportState();

$resumed = new AiContext(prompts: [
    FilePrompt::fromFile('/path/to/File.pdf'),
    new WebAccessTool(),
]);
$resumed->importState($state);
$followUp = $resumed->text('Welche Korrektur ist am wichtigsten?');

var_dump($correct);
echo $summary . PHP_EOL . $alternative . PHP_EOL . $followUp . PHP_EOL;
