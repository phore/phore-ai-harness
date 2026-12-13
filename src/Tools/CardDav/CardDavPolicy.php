<?php

declare(strict_types=1);

namespace Phore\AiHarness\Tools\CardDav;

use InvalidArgumentException;

/**
 * Immutable contact visibility and per-run budgets supplied by the application.
 *
 * Null allowlists leave that dimension unrestricted; empty lists deny all contacts.
 * Create a separate tool set for each scope/run. Model arguments only narrow fields.
 *
 * @see CardDavToolSet
 */
final readonly class CardDavPolicy
{
    /** @var list<string>|null */
    public ?array $allowedUids;

    /** @var list<string>|null */
    public ?array $allowedEmails;

    /** @var non-empty-list<string> */
    public array $fields;

    /**
     * Configure exact lookup permissions without reading an address book.
     *
     * UID is always returned. PHOTO and raw X-properties are not supported;
     * applications may expose selected custom DTO fields by their explicit names.
     *
     * @param list<string>|null $allowedUids Exact, case-sensitive contact UIDs.
     * @param list<string>|null $allowedEmails Known contact addresses, case-insensitive.
     * @param list<string> $fields Public record keys visible to the model.
     * @param int $maxOutputBytes Maximum JSON bytes in one successful response.
     * @param int $maxCalls Maximum tool invocations, including denied requests.
     * @param int $maxTotalOutputBytes Maximum successful response bytes per run.
     * @throws InvalidArgumentException For malformed allowlists, fields or budgets.
     * @example new CardDavPolicy(allowedUids: [$uid], allowedEmails: [$email])
     * @see CardDavToolSet::read()
     */
    public function __construct(
        ?array $allowedUids = null,
        ?array $allowedEmails = null,
        array $fields = ['uid', 'name', 'emailAddresses', 'organization'],
        public int $maxOutputBytes = 8192,
        public int $maxCalls = 32,
        public int $maxTotalOutputBytes = 65536,
    ) {
        if ($maxOutputBytes < 256 || $maxCalls < 1 || $maxTotalOutputBytes < $maxOutputBytes) {
            throw new InvalidArgumentException('Invalid CardDAV tool response or run budget.');
        }

        // Konfigurationsfehler vor jedem Reader-Aufruf erkennen.
        if (($allowedUids !== null && !array_is_list($allowedUids))
            || ($allowedEmails !== null && !array_is_list($allowedEmails))
            || !array_is_list($fields)) {
            throw new InvalidArgumentException('CardDAV allowlists and fields must be lists.');
        }
        foreach ($allowedUids ?? [] as $uid) {
            if (!is_string($uid) || trim($uid) === '' || strlen($uid) > 2048
                || preg_match('/[\x00-\x1f\x7f]/', $uid)) {
                throw new InvalidArgumentException('CardDAV allowedUids contains an invalid UID.');
            }
        }
        $this->allowedUids = $allowedUids === null ? null : array_values(array_unique($allowedUids));

        $emails = [];
        foreach ($allowedEmails ?? [] as $email) {
            if (!is_string($email) || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('CardDAV allowedEmails contains an invalid address.');
            }
            $emails[] = strtolower(trim($email));
        }
        $this->allowedEmails = $allowedEmails === null ? null : array_values(array_unique($emails));

        foreach ($fields as $field) {
            if (!is_string($field) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $field)
                || strcasecmp($field, 'photo') === 0 || preg_match('/^x_/i', $field)) {
                throw new InvalidArgumentException('CardDAV fields contains an unsupported public field.');
            }
        }
        $this->fields = array_values(array_unique(['uid', ...$fields]));
    }
}
