<?php

declare(strict_types=1);

namespace Phore\AiHarness\Tools\Mailbox;

use InvalidArgumentException;
use Phore\AiHarness\ToolType\RecoverableToolException;

/**
 * Immutable application permissions and budgets for one mailbox agent run.
 *
 * Empty address constraints mean unrestricted addresses inside the explicitly
 * allowed folders. allowedRecipients is always an allowlist, including Cc/Bcc.
 * Create a separate policy/tool set for every contact; never let a model edit it.
 *
 * @see MailboxToolSet
 */
final readonly class MailboxPolicy
{
    public array $folders;
    public array $participantAddresses;
    public array $strictAllowedAddresses;
    public array $fromAddresses;
    public array $recipientAddresses;
    public array $allowedRecipients;
    public ?array $allowedMessageIds;

    /**
     * Configure fixed access constraints, not model-supplied search defaults.
     *
     * @param list<string> $folders Exact IMAP folder names.
     * @param list<string> $participantAddresses At least one From/To/Cc/Bcc must match.
     * @param list<string> $strictAllowedAddresses If nonempty, every From/To/Cc/Bcc must match.
     * @param list<string> $fromAddresses If nonempty, at least one From must match.
     * @param list<string> $recipientAddresses If nonempty, at least one To/Cc/Bcc must match.
     * @param list<string> $allowedRecipients Exact permitted compose recipients.
     * @param list<string>|null $allowedMessageIds null allows scoped IDs; [] denies every ID.
     * @param list<string> $operations Explicit search/open/extract/compose capabilities.
     * @param list<string> $excludeFlags Messages carrying any flag are unavailable.
     * @param int $maxOutputBytes Entire serialized tool response, including metadata.
     * @param int $maxReadBytes Maximum source work per ordinary tool call.
     * @param int $maxTotalReadBytes Total source work for this tool-set instance.
     * @param int $maxCalls Total tool/application calls for this instance.
     * @param int $maxSearchResults Maximum requested records per result page.
     * @param int $maxLines Maximum requested text lines; default reads use ten.
     * @param int $maxAttachmentBytes Maximum decoded bytes for one selected attachment.
     * @param int $maxComposeBytes Maximum serialized compose intent bytes.
     * @throws InvalidArgumentException For invalid addresses, operations or limits.
     * @example new MailboxPolicy(['INBOX', 'Sent'], participantAddresses: ['alex@example.org']);
     * @see MailboxToolSet::open()
     */
    public function __construct(
        array $folders,
        array $participantAddresses = [],
        array $strictAllowedAddresses = [],
        array $fromAddresses = [],
        array $recipientAddresses = [],
        array $allowedRecipients = [],
        ?array $allowedMessageIds = null,
        public array $operations = ['search', 'open', 'extract'],
        public array $excludeFlags = ['\\Draft', '\\Deleted'],
        public int $maxOutputBytes = 8192,
        public int $maxReadBytes = 262144,
        public int $maxTotalReadBytes = 20971520,
        public int $maxCalls = 100,
        public int $maxSearchResults = 50,
        public int $maxLines = 1000,
        public int $maxAttachmentBytes = 10000000,
        public int $maxComposeBytes = 65536,
    ) {
        $normalized = [];
        foreach ($folders as $folder) {
            if (!is_string($folder) || $folder === '' || preg_match('/[\r\n\x00]/', $folder)) {
                throw new InvalidArgumentException('Mailbox policy requires nonempty IMAP folder names.');
            }
            $normalized[] = strcasecmp($folder, 'INBOX') === 0 ? 'INBOX' : $folder;
        }
        if ($normalized === []) {
            throw new InvalidArgumentException('Mailbox policy requires at least one allowed folder.');
        }
        $this->folders = array_values(array_unique($normalized));
        $this->participantAddresses = self::addresses($participantAddresses);
        $this->strictAllowedAddresses = self::addresses($strictAllowedAddresses);
        $this->fromAddresses = self::addresses($fromAddresses);
        $this->recipientAddresses = self::addresses($recipientAddresses);
        $this->allowedRecipients = self::addresses($allowedRecipients);
        if ($allowedMessageIds !== null) {
            foreach ($allowedMessageIds as $id) {
                if (!is_string($id) || $id === '' || strlen($id) > 4096) {
                    throw new InvalidArgumentException('Mailbox policy contains an invalid message ID.');
                }
            }
        }
        $this->allowedMessageIds = $allowedMessageIds === null
            ? null : array_values(array_unique($allowedMessageIds));
        if (array_diff($operations, ['search', 'open', 'extract', 'compose']) !== []) {
            throw new InvalidArgumentException('Mailbox policy contains an unsupported operation.');
        }
        if ($allowedMessageIds !== null && in_array('search', $operations, true)) {
            throw new InvalidArgumentException('Message-ID-scoped mailbox policies must disable search.');
        }
        if ($maxOutputBytes < 1024 || $maxOutputBytes > 1048576
            || $maxReadBytes < 1024 || $maxReadBytes > 25000000 || $maxTotalReadBytes < 1024
            || $maxCalls < 1 || $maxSearchResults < 1 || $maxSearchResults > 100
            || $maxLines < 1 || $maxLines > 1000 || $maxAttachmentBytes < 1
            || $maxAttachmentBytes > 25000000 || $maxComposeBytes < 1) {
            throw new InvalidArgumentException('Mailbox policy contains an invalid byte, line or call limit.');
        }
    }

    /**
     * Normalize exact mailbox addresses; wildcards/display names are rejected.
     *
     * @param list<string> $addresses Address strings.
     * @return list<string> Unique lowercase addresses.
     * @throws InvalidArgumentException For malformed addresses.
     * @example MailboxPolicy::addresses(['Alex@example.org']);
     * @see assertHeaders()
     */
    public static function addresses(array $addresses): array
    {
        $result = [];
        foreach ($addresses as $address) {
            if (!is_string($address) || !filter_var(trim($address), FILTER_VALIDATE_EMAIL)
                || preg_match('/[\r\n\x00]/', $address)) {
                throw new InvalidArgumentException('Mailbox address must be an exact email address.');
            }
            $result[] = strtolower(trim($address));
        }
        return array_values(array_unique($result));
    }

    /**
     * Reject disallowed direct IDs before any mailbox lookup.
     *
     * @param string $id Opaque mailbox message ID.
     * @return void
     * @throws RecoverableToolException If the ID is outside the application scope.
     * @example $policy->assertMessageId($messageId);
     * @see assertHeaders()
     */
    public function assertMessageId(string $id): void
    {
        if ($id === '' || ($this->allowedMessageIds !== null
            && !in_array($id, $this->allowedMessageIds, true))) {
            throw new RecoverableToolException('Message ID is outside the configured mailbox policy.');
        }
    }

    /**
     * Authorize actual parsed headers before any body or attachment is read.
     *
     * @param array $headers Metadata returned by MailClient::inspect().
     * @param string $accountId Account bound to the tool set.
     * @return void
     * @throws RecoverableToolException For any scope mismatch.
     * @example $policy->assertHeaders($headers, $client->accountId());
     * @see MailboxToolSet::inspect()
     */
    public function assertHeaders(array $headers, string $accountId): void
    {
        $this->assertMessageId($headers['id'] ?? '');
        $from = self::addresses($headers['from'] ?? []);
        $recipients = self::addresses([
            ...($headers['to'] ?? []), ...($headers['cc'] ?? []), ...($headers['bcc'] ?? []),
        ]);
        $participants = array_values(array_unique([...$from, ...$recipients]));
        if (($headers['accountId'] ?? null) !== $accountId
            || !in_array($headers['folder'] ?? null, $this->folders, true)
            || array_intersect($headers['flags'] ?? [], $this->excludeFlags) !== []
            || ($this->fromAddresses !== [] && array_intersect($from, $this->fromAddresses) === [])
            || ($this->recipientAddresses !== []
                && array_intersect($recipients, $this->recipientAddresses) === [])
            || ($this->participantAddresses !== []
                && array_intersect($participants, $this->participantAddresses) === [])
            || ($this->strictAllowedAddresses !== []
                && array_diff($participants, $this->strictAllowedAddresses) !== [])) {
            throw new RecoverableToolException('Message headers are outside the configured mailbox policy.');
        }
    }

    /**
     * Add the fixed address scope to server-side structured searches.
     *
     * @return array Structured query combined with user filters through AND.
     * @example $query['scope'] = $policy->searchScope();
     * @see MailboxToolSet::search()
     */
    public function searchScope(): array
    {
        return array_filter([
            'from' => $this->fromAddresses,
            'recipients' => $this->recipientAddresses,
            'participants' => $this->participantAddresses,
        ], static fn (array $addresses): bool => $addresses !== []);
    }
}
