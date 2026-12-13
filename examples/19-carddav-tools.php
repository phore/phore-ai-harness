<?php

declare(strict_types=1);

use MStilkerich\CardDavClient\Account;
use MStilkerich\CardDavClient\AddressbookCollection;
use MStilkerich\CardDavClient\Config;
use Phore\AiHarness\AiContext;
use Phore\AiHarness\Tools\CardDav\CardDavPolicy;
use Phore\AiHarness\Tools\CardDav\CardDavToolSet;

require __DIR__ . '/../vendor/autoload.php';

// Install mstilkerich/carddavclient:^1.6 in the consuming application.
// php examples/19-carddav-tools.php 'https://user@dav.example.org/contacts/' password-file anna@example.org
[$script, $url, $passwordFile, $email] = array_pad($argv, 4, '');
if ($url === '' || $passwordFile === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    throw new InvalidArgumentException('Usage: 19-carddav-tools.php HTTPS-URL password-file email');
}
$parts = parse_url($url);
if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
    || empty($parts['host']) || empty($parts['user'])
    || isset($parts['pass'])
    || isset($parts['query']) || isset($parts['fragment'])) {
    throw new InvalidArgumentException('Use an HTTPS collection URL with username and no password/query.');
}
$username = rawurldecode($parts['user']);
if (preg_match('/[\x00-\x1f\x7f]/', $username)) {
    throw new InvalidArgumentException('CardDAV username contains control characters.');
}
$endpoint = 'https://' . $parts['host']
    . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '/');
$endpoint = rtrim($endpoint, '/') . '/';

$book = null;
$lookup = static function (string $property, string $value) use (
    &$book, $endpoint, $username, $passwordFile,
): ?array {
    if ($book === null) {
        if (!class_exists(AddressbookCollection::class)) {
            throw new RuntimeException('CardDAV integration requires mstilkerich/carddavclient:^1.6.');
        }
        if (!is_file($passwordFile) || !is_readable($passwordFile)) {
            throw new RuntimeException('Cannot read CardDAV password file: ' . $passwordFile);
        }
        $contents = file_get_contents($passwordFile);
        if ($contents === false || ($password = rtrim($contents, "\r\n")) === '') {
            throw new RuntimeException('CardDAV password file is unreadable or empty: ' . $passwordFile);
        }
        Config::init();
        $book = new AddressbookCollection($endpoint, new Account($endpoint, [
            'username' => $username,
            'password' => $password,
        ]));
    }

    // Exakter REPORT mit Property-Projektion; niemals das gesamte Adressbuch laden.
    $rows = $book->query(
        [$property => '/' . $value . '/='],
        ['UID', 'FN', 'EMAIL', 'ORG'],
        limit: 2,
    );
    if (count($rows) > 1) {
        throw new RuntimeException('CardDAV lookup is ambiguous: multiple contacts matched.');
    }
    if ($rows === []) {
        return null;
    }
    $card = reset($rows)['vcard'];
    return [
        'uid' => (string) $card->UID,
        'name' => (string) $card->FN,
        'emailAddresses' => array_values(array_map(
            static fn ($property): string => (string) $property,
            $card->select('EMAIL'),
        )),
        'organization' => (string) $card->ORG,
    ];
};

$tools = new CardDavToolSet(
    findByEmail: static fn (string $email): ?array => $lookup('EMAIL', $email),
    findById: static fn (string $uid): ?array => $lookup('UID', $uid),
    policy: new CardDavPolicy(allowedEmails: [$email]),
);
$context = (new AiContext())->addToolSet($tools);

// Derselbe öffentliche Zugriff steht dem Agenten als carddav_search zur Verfügung.
// Ergebnis: {"contacts":[{"uid":"...","name":"Anna","emailAddresses":["anna@example.org"]}]}
echo json_encode($tools->search($email, ['name', 'emailAddresses']), JSON_THROW_ON_ERROR) . "\n";
