# AI File System

`AiFileSystem` exposes one optional directory root plus explicitly added real
files to an `AiContext`. The model sees relative paths and one shared set of
filesystem tools instead of the host filesystem.

## Typical flow

The root is the first constructor argument. If no context is supplied, the
filesystem creates its own `AiContext`; pass `context:` only when it should
share an existing conversation.

```php
$fileSystem = new AiFileSystem(
    '/srv/backend',
    id: 'backend',
    description: 'PHP application code and project documentation.',
    policy: new FileSystemPolicy(
        ignore: ['vendor/*', 'node_modules/*', '.git/*'],
        editable: ['src/*', 'docs/*'],
        creatable: ['docs/*'],
        deletable: ['docs/generated/*'],
        movable: ['docs/drafts/*', 'docs/generated/*'],
    ),
);

$fileSystem->addFile('/srv/shared/architecture.md');
```

The generated context is available through `getContext()`. The root can
instead be added later with `addRoot('/srv/backend')`. Each
filesystem accepts at most one root. Multiple roots are modeled as multiple
`AiFileSystem` instances with different IDs. Paths below the root are relative,
for example `src/Service.php`, with no additional root alias.

`addFile()` exposes one real file under its basename. There is no file alias and
no virtual/in-memory file API. Duplicate basenames are rejected. A file already
inside the configured root cannot be added again because it is already reachable
through its relative root path.

Without a root, explicit files can still be listed, searched, read, edited and
restored without changing their existence. Create, delete and move require a
configured root.

## Policy

There are no permission flags on `addRoot()` or `addFile()`. Omitting the
policy allows search and edit within the safe filesystem boundary. Create,
delete and move are denied by default, including when a policy is omitted.

A supplied policy is the single path-level restriction layer:

```php
$policy = new FileSystemPolicy(
    ignore: ['vendor/*', '.git/*'],
    searchable: ['*'],
    editable: ['src/*', 'docs/*'],
    creatable: ['docs/generated/*'],
    deletable: ['docs/generated/*'],
    movable: ['docs/drafts/*', 'docs/generated/*'],
);
```

Empty allowlists deny their operation; `['*']` explicitly permits all paths.
Move requires both paths to match `movable`, independently of `creatable` and
`deletable`. The destination must not exist; its parent must already exist on
the same filesystem. Ignored paths and their descendants take precedence. `writeIgnore` excludes
paths and descendants from every mutation while preserving read access. A `**`
path segment matches zero or more segments; patterns containing `/` are rooted,
while single-segment patterns match basenames. Set `literalWritePaths: true`
when mutation allowlists contain exact filenames rather than glob patterns.
`maxListLimit` and `maxSearchResults` cap record counts. `maxReadBytes`
limits each source file (default 1 MiB); it is independent of the output budget.

## Bounded discovery and reading

Search, read and directory-list results have independent count and byte limits.
The byte budget includes each request's JSON result, paths, escaping and
continuation metadata. Model arguments cannot increase the host policy limits
per request. A batch contains all requested results; its total output can grow
with the number of entries.

| Setting | Default | Applies to |
| --- | ---: | --- |
| `FileSystemPolicy::maxOutputBytes` | 51,200 bytes (50 KiB) | Each `list`, `grep`, `read` and `edit` result before batch metadata |
| `FileSystemPolicy::maxSearchLineBytes` | 500 bytes | Each displayed match/context line |
| `grep` `before` / `after` | 0 / 0 | Optional context, each capped at 20 lines |
| `grep` `limit` / `maxSearchResults` | 20 / 100 | Matching lines per page |
| `read` `lineCount` | 200 | Requested lines, capped at 1,000 |

`maxOutputBytes` must be at least 1,024 and `maxSearchLineBytes` at least 4.
Existing positional PHP calls and result keys remain supported. The intentional
default change is that `grep` no longer includes two context lines on each side;
pass `before: 2, after: 2` when that context is useful.

### Find relevant source files

Using the filesystem from the typical flow above, narrow a content search to
Markdown before reading the relevant locations:

```php
$page = $fileSystem->grep('cdn.leuffen.de', 'docs', glob: '*.md');
foreach ($page['matches'] as $match) {
    echo $match['path'] . ':' . $match['line'] . ' ' . $match['excerpt'] . "\n";
}
```

`glob: ''` searches all policy-permitted files. A glob without `/` matches
basenames at any depth; a glob containing `/` is relative to the filesystem
root, for example `docs/**/*.md`. It only narrows search: it neither changes
read/write permissions nor silently excludes generated files. Applications can
choose task-specific source filters without denying targeted reads of assets.

Each matching line produces one result, focused on its first literal occurrence.
Long lines are clipped around that occurrence rather than at their beginning.
`matchByteOffset` is zero-based within the matching line; `matchByteLength` is
the full literal length. `excerptTruncated` and `clippedLines` identify shortened
display lines, with half-open `startByte` / `endByte` positions and `totalBytes`.
No ellipses are inserted into file text. A literal longer than the line budget
has a bounded preview while its full position and length remain available.

`offset` / `nextOffset` count matching lines, including lines with multiple
occurrences. Continue the same query and glob with `nextOffset` while `hasMore`
is true. `truncatedBy` is `results` or `bytes` when another result could not be
included; exactly reaching the count limit without another match is complete.
Excerpt clipping is reported separately from result-page truncation.

`skippedFiles` counts allowed files that could not be scanned as readable UTF-8
within `maxReadBytes`. `scanComplete` is false after such a skip or an early
pagination stop. An empty result with `scanComplete: false` is not proof that
every allowed file was searched. An individual record too large for the output
budget raises an error with an instruction to narrow the window; it never
returns an empty page with an unchanged continuation offset.

### Read a bounded window and continue

A normal read still uses one-based line positions. Use the returned coordinates
for the next page, including when the first line itself exceeds the byte budget:

```php
$window = $fileSystem->read('docs/index.md', startLine: 1, lineCount: 80);
if ($window['hasMore']) {
    $next = $fileSystem->read(
        'docs/index.md',
        startLine: $window['nextStartLine'],
        lineCount: 80,
        startByte: $window['nextStartByte'],
    );
}
```

`startByte` defaults to zero and addresses a UTF-8 byte boundary inside
`startLine`, never a byte offset in the original whole file. Invalid boundaries
are rejected. `nextStartLine` and `nextStartByte` are null at EOF. A byte-limited
page can end inside a line; the next page resumes without repeating its bytes.
A line-limited page resumes on the following line with byte position zero.

`content` contains only source text. Line separators are normalized to LF as
before; separate line-window pages do not insert a joining newline between
their content strings. `truncatedBy` distinguishes `bytes` from `lines`.
`contentHash` is SHA-256 of the original file bytes. Each call reads the current
file, not a retained snapshot: compare hashes and restart a read after a change.
The same live-file limitation applies to listing and matching-line offsets.

The strict model tool schemas require explicit `glob` and `startByte` values
in each request; use `""` and `0` for their defaults. PHP callers may omit
these trailing arguments.

### Reference approach

The combined count/byte limits and zero default search context follow the
[Pi Coding Agent tools](https://github.com/earendil-works/pi/tree/11296003c0d6dd81051badd80d300834651c5050/packages/coding-agent/src/core/tools).
Pi truncates result text to 50 KiB before appending notices, and grep lines
to 500 UTF-16 code units. This implementation measures UTF-8 bytes and the
entire JSON result instead, keeps late matches visible, and provides byte-window
continuation without a shell. Explicit overlapping context windows remain
separate per match; the zero-context default avoids that duplication.
No ripgrep, fd or new runtime dependency is required.

## Tool batches

All path-based model tools accept one `fileSystemId` and an ordered array.
`filesystem_list_systems` already returns all registered filesystems and
needs no batch parameter. Group requests whose inputs are known in advance.
For edits, default to one file per response; batch across files only for
small changes.

| Tool | Fields of each `requests` entry (defaults) |
| --- | --- |
| `filesystem_list` | `path` (""), `recursive` (false), `offset` (0), `limit` (50) |
| `filesystem_grep` | `query`, `path` (""), `before` (0), `after` (0), `offset` (0), `limit` (20), `glob` ("") |
| `filesystem_read` | `path`, `startLine` (1), `lineCount` (200), `startByte` (0) |
| `filesystem_edit` | `path`, `edits` (array of search/replacement pairs) |
| `filesystem_history` | `path`, `limit` (20) |
| `filesystem_restore` | `path`, `revisionId` |

Strict model tool schemas require every listed field. The batch array must
be non-empty. For example, one `filesystem_read` call can read two files:

```json
{
    "fileSystemId": "backend",
    "requests": [
        {"path": "docs/index.md", "startLine": 1, "lineCount": 80, "startByte": 0},
        {"path": "docs/contact.md", "startLine": 1, "lineCount": 80, "startByte": 0}
    ]
}
```

The response contains `ok` and an ordered `requests` array. Each entry
contains its zero-based `index`, `path`, `status` and the original result
fields (including pagination, diff and revision metadata where applicable).
An entry with a recoverable error has `status: "failed"` and `error`.
Later entries still run. If any entry failed, recoverable tool feedback
returns every outcome under `result.requests`. Fatal errors still abort.
Successful mutations remain applied, and later requests observe their effects.
Check failed entries before retrying; do not resend successful mutations.

`filesystem_operations` uses the analogous `operations` array described
below. The direct PHP methods on `AiFileSystem` and the single-request
methods on `AiFileSystemToolSet` retain their signatures and return values.

## Tools and edits

The shared `AiFileSystemToolSet` provides list, grep, read, edit, history,
restore and batched basic file operations. Editing is file-type agnostic. Every
non-null `search` must be an exact unique match in the original content.
`search=null` means a full rewrite and must be the only edit in that call.

Successful edits return `verified: true` after comparing the persisted file
bytes with the intended result. Readable files also return `contentHash`
(SHA-256 of the verified bytes) and a display `diff` with up to four context
lines on each side of the changed ranges. `diffTruncated` indicates clipping
within `maxOutputBytes`, not incomplete verification. For non-searchable files,
`diff` and `contentHash` are null. Do not reread solely to verify an edit; read
only when more source context is needed. The internal readback does not emit a
read hook. A failed readback is reported as an error; do not blindly retry an
edit whose write may already have succeeded.

Create, edit, delete and move support optional before/after hooks. A failing after-hook
rolls the filesystem state back before propagating the error. Runtime validation
errors routed through the toolset become recoverable tool feedback, so the model
can correct the mutation and retry. Move hooks receive source and destination
in `path`/`realPath` and `targetPath`/`targetRealPath` respectively.

```php
$result = $fileSystem->getContext()->task(
    'Move docs/drafts/contact.md to docs/generated/contact.md.',
);
echo $result->status . ': ' . $result->summary;
// Direct API equivalent (alternative to the AI call):
// $fileSystem->move('docs/drafts/contact.md', 'docs/generated/contact.md');
```

The source is removed and the destination contains the original text.

`onChange()` observes successful create, edit, delete, move and restore
operations after the file and revision have been recorded. Unchanged or
rolled-back operations do not emit events. An observer exception does not
roll back the persisted file; handle notification failures separately.

## Batch basic file operations

`filesystem_operations` replaces the six individual create, delete and move
tools for files and directories. Group known mutations in one ordered
`operations` array for one `fileSystemId`. Each entry observes changes from
previous entries, including directories created earlier in the batch.

```json
{
    "fileSystemId": "backend",
    "operations": [
        {
            "operation": "create_directory",
            "path": "docs/generated",
            "targetPath": null,
            "content": null
        },
        {
            "operation": "move_file",
            "path": "docs/drafts/contact.md",
            "targetPath": "docs/generated/contact.md",
            "content": null
        }
    ]
}
```

Allowed operations: `create_file`, `delete_file`, `move_file`,
`create_directory`, `delete_directory` and `move_directory`.
For strict tool calls, send `targetPath` and `content` as null unless required
by the operation. Only moves require a destination; only file creation
requires content. PHP callers can omit unused fields.

Results contain one outcome per operation in input order with a zero-based
`index`, the operation, path and status. A recoverable failure adds an error
message and does not skip later operations. After processing the entire list,
a batch with failures returns recoverable tool feedback with every outcome.
Successful operations remain applied; inspect failed operations before
retrying only those still needed, since an observer may fail after persistence.
Unexpected fatal errors still abort the run. The batch is not a transaction.

The existing direct PHP methods and all policies, hooks, revisions and
change tracking remain unchanged.

## Directories

The directory entries call `createDirectory()`, `deleteDirectory()` and
`moveDirectory()`. Parents must already exist. Creation uses `0777` masked by the
process umask, or the explicitly configured constructor `umask`. The process
umask is never changed. Deletion accepts empty directories only.

Directory operations use the corresponding `creatable`, `deletable` and
`movable` allowlists. Literal filename policies never allow directory operations.
A move validates the directory and every descendant at both paths before any
mutation. Symlinks, protected paths, existing targets, moves into the source,
non-text files and paths outside the root are rejected. Existing permissions
are preserved. File move hooks, revision history, change tracking and change
notifications apply to every moved file. A failing after-move hook rolls the
whole directory back. Empty-directory operations do not produce file revisions
or file change events; Git does not track empty directories.

## Export a change set

Attach the filesystem to an existing context with prepared prompts and data.
The constructor registers its tools in that context; no filesystem prompt or
additional AI call is needed to export the results.

```php
$context = new AiContext(prompts: [
    new SystemPrompt('Maintain the website using the project settings.'),
    new StructPrompt(['language' => 'de'], alias: 'settings'),
]);
$fileSystem = new AiFileSystem('/srv/website', context: $context, id: 'website');

$fileSystem->resetChangeSet();
$result = $context->task('Update the contact page headline.');
echo $result->status . ': ' . $result->summary;

$changes = $fileSystem->getChangeSet(); // list<FileChange>
echo json_encode($changes, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
```

Example result (assuming the model changed the headline):

```json
[
    {
        "path": "pages/contact.md",
        "status": "modified",
        "oldPath": null,
        "oldContent": "# Contact",
        "newContent": "# Kontakt"
    }
]
```

Each `FileChange` DTO has a relative path, status (`created`, `modified`,
`deleted` or `moved`), original path for moves, and full old/new contents.
Null content indicates a missing file; an empty string is an existing empty
file. Repeated edits and moves retain the first state and final state.
Create-then-delete and changes reverted to their starting state are omitted.
A move followed by an edit remains a move. A moved file subsequently deleted
is reported as a deletion of its original path. Successful restores are
included; rejected operations and successfully rolled-back hooks are not.

Tracking begins at construction and is instance-local, independent of the
revision store. It is not a filesystem scan and does not detect external
writes. Reset clears only the change set. Reading it is non-destructive.
Only export or forward file contents to authorized consumers.

## Revision history

Revision history is active by default through `MemoryRevisionStore`. It keeps
restorable states for the lifetime of the current process without setup.

For history that must survive later processes or sessions, inject
`SqliteRevisionStore`:

```php
$fileSystem = new AiFileSystem(
    '/srv/backend',
    id: 'backend',
    revisionStore: new SqliteRevisionStore('/var/lib/app/ai-history.sqlite'),
);
```

Both stores record content and existence state. A created file can therefore be
restored to "missing" only with delete permission, and a deleted root file can
be recreated only with create permission. Restoring content of an existing
file requires edit permission. Move records revisions for both paths; restoring
each path independently still requires the corresponding permissions.

Revision history is independent of `AiContext::rollback()`, which only moves
the conversation cursor.

## Safety boundaries

Model tool calls never receive arbitrary host paths. Path traversal is rejected,
root symlinks are not traversed (including aliases inside the root), reads are
bounded, mutations accept
UTF-8 text only, and writes use snapshot checks plus atomic replacement.
