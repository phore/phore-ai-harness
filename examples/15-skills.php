<?php

declare(strict_types=1);

use Phore\AiHarness\AiContext;
use Phore\AiHarness\Context\AiContextRegistry;
use Phore\AiHarness\Skill\SkillCollection;

require dirname(__DIR__) . '/vendor/autoload.php';

// Each skill needs SKILL.md with YAML name/description; replace the path.
$skillsDir = '/project/.agents/skills';

// 1. Developer catalog: names/descriptions + policy; loaded bodies: tool results.
// debug_log shows catalog and skill actions.
$context = new AiContext(options: ['debug_log' => true]);
$context->skills()->addDirectory($skillsDir);
$answer = $context->text('Use the appropriate skill to review my PHP code.');
print_r($context->skills()->list());

// 2. Alternative: preload body once at root as user context, not developer rules.
$skills = new SkillCollection();
$skills->add($skillsDir . '/coding-basis', options: ['initialLoad' => true]);
$skills->add($skillsDir . '/php-style');
$prepared = new AiContext();
$prepared->addToolSet($skills);
$review = $prepared->text('Review the coding conventions.');

// 3. Discovery via wildcard.
$fromPackages = new SkillCollection();
$fromPackages->add('/project/vendor/*/skills/*');
$packageContext = new AiContext();
$packageContext->addToolSet($fromPackages);

// 4. Exec opt-in: any bin/ or scripts/ program; PHP process rights, no sandbox.
// Register trusted skills only.
$executableContext = new AiContext();
$executableContext->skills()->addDirectory($skillsDir, options: [
    'allowExec' => true,
    'execTimeout' => 60, // The default is 30 seconds.
]);
$extracted = $executableContext->text('Use the PDF skill to extract the invoice.');

// 5. Named context: shared collection; send replacement catalog only on change.
// Across HTTP requests: export/import state with matching skill setup.
$named = AiContextRegistry::resolve(['ai_context' => 'skills-example']);
$named->skills()->add($skillsDir . '/coding-basis');
$named->text('Review the draft.');
$again = AiContextRegistry::get('skills-example');
$again->skills()->add($skillsDir . '/php-style');
$followUp = $again->text('Now check the PHP style as well.');

echo $answer . PHP_EOL . $review . PHP_EOL . $extracted . PHP_EOL . $followUp;
