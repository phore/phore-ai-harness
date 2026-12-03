<?php

declare(strict_types=1);

use Phore\AiHarness\AiContext;
use Phore\AiHarness\ToolType\CallbackTool;

require dirname(__DIR__) . '/vendor/autoload.php';

$context = new AiContext(prompts: [
    'Du analysierst Supportfälle. Trenne beobachtete Fakten klar von Vermutungen.',
    new CallbackTool(
        static function (string $caseId): array {
            return [
                'caseId' => $caseId,
                'customer' => 'Example GmbH',
                'message' => 'Seit dem letzten Deployment liefert der Checkout sporadisch HTTP 500.',
                'deployAt' => '2026-10-03T08:15:00Z',
            ];
        },
        name: 'load_case',
        description: 'Load the current support case from the application backend.',
    ),
]);

// Use task() for multi-step tool work. Intermediate text does not end the run.
// A validated final result reports completed, partial or blocked; missing completion raises an exception.
$result = $context->task(
    'Lade CASE-42, werte die Fakten aus und prüfe mögliche Ursachen. '
    . 'Kennzeichne fehlende Belege und schließe alle unabhängigen Prüfschritte ab.',
    options: ['debug_log' => true],
);
echo $result->status . ': ' . $result->summary . PHP_EOL;
foreach ($result->blockers as $blocker) {
    echo 'Open: ' . $blocker . PHP_EOL;
}

// A later request can use the completed conversation state.
if ($result->status === 'completed') {

    $cause = $context->text('Was ist nach aktuellem Stand die wahrscheinlichste Ursache?');
    $urgent = $context->yesNo('Muss der Fall anhand der vorliegenden Informationen sofort eskaliert werden?');
    $nextStep = $context->text('Welchen nächsten technischen Prüfschritt würdest du durchführen?');

    echo $cause . PHP_EOL . $nextStep . PHP_EOL;
    var_dump($urgent);
}
