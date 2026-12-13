# Mailbox tools

Provide an agent with scoped, paginated mailbox access. The application chooses
folders, address constraints, operations and budgets. Messages remain in IMAP;
the tool set keeps only bounded continuation state for the current run.

## Read one contact's correspondence

The consuming application installs `phore/mail-client` with the paginated API.
While its change is under review, use `dev-feat/scoped-mailbox-access`; after
merging that PR, use the corresponding published version or `dev-main`.
The harness does not install or connect optional integrations automatically.

```php
use Phore\AiHarness\AiContext;
use Phore\AiHarness\Tools\Mailbox\MailboxPolicy;
use Phore\AiHarness\Tools\Mailbox\MailboxToolSet;

// $client is the application's Phore\MailClient\MailClient connection.
// These exact addresses come from the verified contact and mailbox configuration.
$policy = new MailboxPolicy(
    folders: ['INBOX', 'Sent'],
    participantAddresses: ['alex@example.org'],
    strictAllowedAddresses: ['office@example.org', 'alex@example.org'],
    operations: ['search', 'open'],
);
$mailbox = new MailboxToolSet($client, $policy);
$context = new AiContext();
$context->addToolSet($mailbox);
```

The complete connection/search/read example is
[18-mailbox-tools.php](../../../examples/18-mailbox-tools.php).
Applications can also pass a `Closure` returning `MailClient`; it is evaluated
only when the first authorized read needs the connection. `getTools()` does not
perform I/O. Use a separate instance for each contact/run. Cloned AI contexts
share the same tool instance and therefore the same policy and budgets.

## Tools and application methods

| Tool | Result |
|---|---|
| `mailbox_search` | Header metadata, `hasMore`, `nextCursor`; never bodies |
| `mailbox_open` | `message`, `content`, `hasMore`, `nextCursor`, `stopReason` |
| `mailbox_extract_attachment` | Selected attachment stored by the application; resource descriptor |
| `mailbox_compose` | Validated new/reply/forward intent passed to an application writer |

The public `inspect($messageId)` method performs the same scoped header check
without reading a body. It is intended for deterministic application checks,
not registered as an additional model tool. `isFullyRead($messageId)` becomes
true only after a complete contiguous body chain was successfully returned in
this instance. It reports delivered pages, not model understanding; use it to
reject conclusions based only on a partial preview.

## Scope rules

| Policy | Meaning |
|---|---|
| `folders` | Explicit allowlist of exact IMAP folder names |
| `participantAddresses` | At least one From/To/Cc/Bcc address must match |
| `strictAllowedAddresses` | Every From/To/Cc/Bcc address must belong to this list |
| `fromAddresses` | Additional sender constraint |
| `recipientAddresses` | Additional To/Cc/Bcc constraint |
| `allowedRecipients` | Exact compose allowlist, including Cc/Bcc and resolved Reply-To |
| `allowedMessageIds` | `null`: normal scope; list: only those IDs; `[]`: no messages |
| `operations` | Explicit `search`, `open`, `extract`, `compose` capabilities |
| `excludeFlags` | Defaults to `\Draft` and `\Deleted` |

Address lists contain exact email addresses, not wildcards or display names.
Within one list, any match suffices; different constraints combine through AND.
An empty read constraint means unrestricted addresses inside allowed folders.
An empty `allowedRecipients` permits no composition to any recipient.

Use `participantAddresses` for correspondence in either direction. Combining
`fromAddresses` and `recipientAddresses` requires both constraints to match.
`strictAllowedAddresses` distinguishes a contact participating in a group mail
from correspondence involving only the contact and the application's mailbox.
Only Bcc addresses present in the stored message can be evaluated.

Search combines fixed policy with model filters on the server and checks parsed
headers again. Opening a direct ID, extracting an attachment and composing a
reply also recheck actual headers. IDs and cursors do not grant permission.

For an unresolved contact, expose only the triggering message:

```php
$policy = new MailboxPolicy(
    folders: ['INBOX'],
    allowedMessageIds: [$sourceId],
    operations: ['open'],
);
```

Policies with `allowedMessageIds` must disable search. The ID allowlist is
checked before connecting or inspecting a different message.

## Complete body, bounded pages

`mailbox_open` returns up to ten lines by default. It preserves quotes,
forwarded text, signatures and inline replies in their existing order. It does
not guess which text is newly authored. Text/Plain is preferred; HTML-only
messages use the MailClient's text representation. Attachments are listed as
metadata and remain unloaded until explicitly selected.

| Limit | Default |
|---|---:|
| Complete serialized tool response | 8 KiB |
| Ordinary call source/decoding work | 256 KiB |
| Total source/decoding work per instance | 20 MiB |
| Calls per instance | 100 |
| Search records per page | Requested 20; maximum 50 |
| Body lines per page | Requested 10; maximum 1,000 |
| Decoded selected attachment | 10,000,000 bytes |
| Serialized compose intent | 64 KiB |

The response byte limit includes metadata and JSON escaping. A long line may
continue in the next page; UTF-8 characters are kept intact. Content that did
not fit the output stays in bounded cursor state. Header metadata that cannot
fit produces an explicit error, never silently missing addresses.

Continue using `nextCursor` and the same message/search filters. Cursors are
single-use, instance-local and bound to the query; callers may change only page
size. An empty search page can still have more results because filtering or a
bounded source scan has not reached the end. Body `stopReason: read_budget`
indicates source-work exhaustion for that page, not end of message. A hard run
budget raises an explicit error. No total line count requires a full-body scan.

Read operations do not set Seen. A first-page preview is not proof that the
rest of the message contains no relevant information. Workflows requiring
complete evidence must consume the relevant pages or report an incomplete
check. Bounds apply to source work and model output separately. Attachment
extraction has its own file limit and shares the total run budget. Failed
source calls conservatively consume their reserved budget.

## Extract into an application resource

Enable `extract` and supply `storeAttachment`. The callback receives the stream
and `{messageId, id, filename, mediaType, size}`. It must consume the stream
synchronously; the tool closes it afterwards. Return a small descriptor such
as `['resourceId' => $storedId]`. The tool returns
`{messageId, attachmentId, resource: <descriptor>}`.

Use an application-owned resource namespace or ObjectStore. Treat filenames as
labels, not destination paths. The tool does not write arbitrary paths or put
binary data in the model context. Text/PDF extraction and resource pagination
remain explicit application capabilities. A forwarded email attached as
`message/rfc822` follows the same selected-attachment path.

## Stage composition explicitly

The application enables `compose`, sets `allowedRecipients`, and supplies its
writer. In this example the writer only collects intents for later review:

```php
$intents = [];
$mailbox = new MailboxToolSet(
    $client,
    new MailboxPolicy(
        ['INBOX', 'Sent'],
        participantAddresses: ['alex@example.org'],
        allowedRecipients: ['alex@example.org'],
        operations: ['search', 'open', 'compose'],
    ),
    compose: static function (array $intent) use (&$intents): array {
        $intents[] = $intent;
        return ['status' => 'staged'];
    },
);
$mailbox->compose('new', 'Hallo Alex.', 'Unterlagen', ['alex@example.org']);
// $intents[0] contains kind, sourceId, to, cc, bcc, subject, body, artifactIds.
```

For replies, omit `to`; the tool resolves actual Reply-To or From and checks
it against `allowedRecipients`. Forward/new recipients are explicit. The writer
must preserve these resolved recipients, validate artifact IDs against its own
resource scope and implement its stated staging/saving behavior. No SMTP send,
source flags, automatic quoting or attachment materialization occurs in this
tool. Mail Automation uses the writer to stage work for its existing guarded
execution; dry-run, approval and delivery-journal logic remain in that layer.
