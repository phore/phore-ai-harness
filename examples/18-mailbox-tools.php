<?php

declare(strict_types=1);

use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\Tools\Mailbox\MailboxPolicy;
use Phore\AiHarness\Tools\Mailbox\MailboxToolSet;
use Phore\MailClient\MailClient;

require dirname(__DIR__) . '/vendor/autoload.php';

// Install optional phore/mail-client and supply the application's IMAP settings.
$mailbox = new MailboxToolSet(
    client: static function (): MailClient {
        $passwordFile = '/run/secrets/mailbox-password';
        $password = @file_get_contents($passwordFile);
        if ($password === false) {
            throw new RuntimeException('Cannot read mailbox password file: ' . $passwordFile);
        }
        return MailClient::connect(
            host: 'imap.example.org',
            username: 'office@example.org',
            password: rtrim($password, "\r\n"),
            from: 'office@example.org',
            mode: MailClient::MODE_MANUAL,
        );
    },
    policy: new MailboxPolicy(
        folders: ['INBOX', 'Sent'],
        participantAddresses: ['alex@example.org'],
        strictAllowedAddresses: ['office@example.org', 'alex@example.org'],
        operations: ['search', 'open'],
    ),
);

// Filtered search pages can be empty before all source UID ranges are inspected.
$cursor = '';
do {
    $matches = $mailbox->search(folder: 'INBOX', cursor: $cursor, limit: 5);
    $cursor = $matches['nextCursor'] ?? '';
} while ($matches['messages'] === [] && $matches['hasMore']);

if ($matches['messages'] === []) {
    echo "No permitted correspondence found.\n";
    return;
}

$messageId = $matches['messages'][0]['id'];
$page = $mailbox->open($messageId);
echo Toolkit::jsonEncode($page, pretty: true) . "\n";
// Result: message metadata, up to ten lines, hasMore, nextCursor, stopReason.

if ($page['hasMore']) {
    // Explicit continuation retains quotes and resumes inside a long line.
    $next = $mailbox->open($messageId, cursor: $page['nextCursor']);
    echo Toolkit::jsonEncode($next, pretty: true) . "\n";
}

// An AI application registers this same scoped instance:
// $context->addToolSet($mailbox);
