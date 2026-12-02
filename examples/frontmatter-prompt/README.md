# Frontmatter prompt files

`PromptFile` defines a reusable prompt; `FilePrompt` attaches a source file.

## Usage

```php
use Phore\AiHarness\PromptType\PromptFile;

$prompt = new PromptFile(__DIR__ . '/prompts/review.prompt.md');
$result = phore_ai_text($prompt);
```

Markdown body = prompt text. YAML frontmatter:

```markdown
---
description: Review an existing PHP change.
extends:
  - path: php.prompt.md
requires_aliases:
  - baseRules
  - projectRules
---

Review the supplied change and report only actionable findings.
```

| Key | Purpose |
|---|---|
| description | Metadata only at top level |
| extends | Inherit prompt bodies |
| references | Attach source files as FilePrompt |
| requires_aliases | Require aliases before sending the request |

`extends` and `references` accept a path string, mapping or ordered list.
Mappings: `path` (required), `alias`, `description` (handling instructions).
References are untrusted by default; `allow_instructions: true` explicitly
permits instructions from that reference. Unknown keys fail validation.

Relative paths resolve against the declaring file at each inheritance level:

- `prompts/review.prompt.md` → `php.prompt.md`
- `prompts/php.prompt.md` → `shared/base.prompt.md`
- `prompts/shared/base.prompt.md` → `../../references/project-rules.md`

## Resolution order

Resolve parents recursively, left to right, then the child. Emit each
canonical prompt file once at its first resolved position.
Generated preamble:

```text
Main prompt: review.prompt.md
Prompt inheritance: base.prompt.md -> php.prompt.md -> review.prompt.md
```

The main prompt is the most specific layer. References remain available in
derived prompts. [Resolved input](resolved-agent-input.md) shows the ordered
input_text/input_file segments and alias metadata.

## Required aliases

`requires_aliases`: string or ordered list; inherited requirements remain
active. Validate against all aliases in the resolved request:

- External TextPrompt, FilePrompt, ImagePrompt, AudioPrompt, StructPrompt.
- Aliased extends/references, including inherited layers.

External alias example:

```php
use Phore\AiHarness\PromptType\PromptFile;
use Phore\AiHarness\PromptType\StructPrompt;

$result = phore_ai_text([
    new StructPrompt($customerData, alias: 'customerContext'),
    new PromptFile(__DIR__ . '/prompts/review.prompt.md'),
]);
```

If a prompt requires customerContext, omitting that input fails before send.

## Errors

- Missing/unreadable prompt, extends target or reference; error names missing
  path and declaring prompt.
- Invalid YAML, missing valid frontmatter in an inherited prompt, unknown
  keys or invalid field/include types.
- Inheritance cycle; error includes involved files.
- Required alias missing from resolved request.
