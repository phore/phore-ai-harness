<?php

declare(strict_types=1);

use Phore\AiHarness\AiContext;
use Phore\AiHarness\PromptType\ImagePrompt;

require dirname(__DIR__) . '/vendor/autoload.php';

$context = new AiContext(
    prompts: ['Kontext: Ein Fachartikel für Praxisinhaber wird klassifiziert.'],
    options: ['model' => 'gpt-5-mini'],
);

$tag = $context->choice('Welcher Tag passt am besten?', ['news', 'guide', 'review']);
// Example: 'guide'

// null prompt: select using the current context and option descriptions.
$tag = $context->choice(
    null,
    [
        'news' => 'Aktuelle Nachricht oder neue Entwicklung.',
        'guide' => 'Konkrete Anleitung oder Vorgehensweise.',
        'review' => 'Bewertung oder Vergleich.',
    ],
    options: ['model' => 'gpt-5-mini'],
);
// Example: 'guide'

$priority = $context->choice(
    'Welche Priorität passt?',
    [
        10 => 'Blockiert einen laufenden Prozess und muss sofort bearbeitet werden.',
        20 => 'Normale Bearbeitung ohne akuten Blocker.',
    ],
);
// Example: 20

$tags = $context->choices(
    'Welche Tags passen?',
    ['news', 'guide', 'review'],
    min: 1,
    max: 2,
    options: ['selected' => ['guide']],
);
// Example: ['guide', 'review']

// Default prompt includes min/max.
$tags = $context->choices(null, ['news', 'guide', 'review'], min: 0, max: 2);
// Example: ['guide']

$ready = $context->yesNo('Ist der Artikel anhand des bisherigen Kontexts veröffentlichungsreif?');
// Example: true

$maybeReady = $context->yesNo(
    'Ist die Quellenlage vollständig genug?',
    allowNull: true,
);
// bool; null if context is insufficient

$ranking = $context->rank(
    'Sortiere die Tags nach Relevanz.',
    ['news', 'guide', 'review'],
);
// Example: ['guide', 'news', 'review']

$score = $context->score('Wie gut passt der Artikel zur Zielgruppe?');
// Example: 0.82

$maybeScore = $context->score(
    'Wie sicher ist die Aussage zur noch nicht genannten Zielregion?',
    allowNull: true,
);
// null if context is insufficient

// An undetermined result with allowNull=false throws TaskErrorException.

// Optional image context: pass a screenshot path as CLI argument 1.
if (isset($argv[1])) {
    $imageContext = new AiContext(
        prompts: [ImagePrompt::fromFile($argv[1])],
        options: ['model' => 'gpt-5-mini'],
    );

    $hasForm = $imageContext->yesNo('Ist auf dem Screenshot ein Formular sichtbar?', allowNull: true);
    // bool or null

    $pageType = $imageContext->choice(
        'Welche Art Seite ist am ehesten zu sehen?',
        ['homepage', 'contact', 'article', 'unknown'],
    );
    // Example: 'contact'

    $visualScore = $imageContext->score(
        'Wie klar ist die visuelle Hierarchie der Seite?',
        allowNull: true,
    );
    // Example: 0.74; null if undetermined
}
