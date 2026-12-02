<?php

declare(strict_types=1);

use Phore\AiHarness\PromptType\FilePrompt;

require dirname(__DIR__) . '/vendor/autoload.php';

// Available options; omit unused settings.
echo phore_ai_text('Schreibe ein vierzeiliges Gedicht über einen verregneten Herbstmorgen.', [
    'client' => null,
    'model' => 'gpt-5-mini',
    'reasoning' => ['effort' => 'medium'],
    'timeout' => 120,
    'connect_timeout' => 10,
    'debug_log' => true,
]);

// File input (replace the example path).
$summary = phore_ai_text([
    'Fasse die wichtigsten Aussagen der Datei in drei Punkten zusammen.',
    FilePrompt::fromFile('/path/to/File.pdf'),
]);

// Independent typed decisions.
$isRelevant = phore_ai_yes_no('Ist der Text für einen technischen Review relevant?');
$category = phore_ai_choice('Welche Kategorie passt?', ['news', 'guide', 'review']);

echo $summary . PHP_EOL;
var_dump($isRelevant, $category);

