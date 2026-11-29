<?php

declare(strict_types=1);

use Phore\AiHarness\AiContext;
use Phore\AiHarness\Context\AiContextRegistry;
use Phore\AiHarness\Skill\SkillCollection;

require dirname(__DIR__) . '/vendor/autoload.php';

// Replace this illustrative path with your own skill directory. Each skill
// contains SKILL.md with YAML frontmatter (name and description).
$skillsDir = '/project/.agents/skills';

// 1. The initial developer catalog contains names/descriptions and the skill
// policy. Bodies loaded through skill_load remain tool results, not developer rules.
// Optional debug_log reports the concise skill list and subsequent skill actions.
$context = new AiContext(options: ['debug_log' => true]);
$context->skills()->addDirectory($skillsDir);
$answer = $context->text('Use the appropriate skill to review my PHP code.');
print_r($context->skills()->list());

// 2. Independent alternative: preload one skill body as user context at the root.
// initialLoad does not resend the body on follow-ups or promote its authority.
$skills = new SkillCollection();
$skills->add($skillsDir . '/coding-basis', options: ['initialLoad' => true]);
$skills->add($skillsDir . '/php-style');
$prepared = new AiContext();
$prepared->addToolSet($skills);
$review = $prepared->text('Review the coding conventions.');

// 3. A separate collection may discover skills through glob patterns.
$fromPackages = new SkillCollection();
$fromPackages->add('/project/vendor/*/skills/*');
$packageContext = new AiContext();
$packageContext->addToolSet($fromPackages);

// 4. Executables are disabled by default. This alternative context explicitly
// allows any script inside bin/ and scripts/ of every discovered skill.
$executableContext = new AiContext();
$executableContext->skills()->addDirectory($skillsDir, options: [
    'allowExec' => true,
    'execTimeout' => 60, // The default is 30 seconds.
]);
$extracted = $executableContext->text('Use the PDF skill to extract the invoice.');

// 5. The same collection is accessible later from a named context.
// A changed catalog is appended once as a replacement on the next call.
// Unchanged catalogs are not appended again. Use exportState()/importState()
// across HTTP requests when the catalog changed, rebuilding the current skills.
$named = AiContextRegistry::resolve(['ai_context' => 'skills-example']);
$named->skills()->add($skillsDir . '/coding-basis');
$named->text('Review the draft.');
$again = AiContextRegistry::get('skills-example');
$again->skills()->add($skillsDir . '/php-style');
$followUp = $again->text('Now check the PHP style as well.');

echo $answer . PHP_EOL . $review . PHP_EOL . $extracted . PHP_EOL . $followUp;
