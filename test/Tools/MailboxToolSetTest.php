<?php

declare(strict_types=1);

namespace Phore\AiHarness\Test\Tools;

use Phore\AiHarness\Helper\Toolkit;
use Phore\AiHarness\Tools\Mailbox\MailboxPolicy;
use Phore\AiHarness\Tools\Mailbox\MailboxToolSet;
use Phore\AiHarness\ToolType\RecoverableToolException;
use Phore\MailClient\Internal\PagedTransport;
use Phore\MailClient\Internal\Reference;
use Phore\MailClient\MailClient;
use PHPUnit\Framework\TestCase;

final class MailboxToolSetTest extends TestCase
{
    public function testUnknownContactCannotOpenAnotherIdOrConnect(): void
    {
        $connections = 0;
        $mailbox = new MailboxToolSet(
            static function () use (&$connections): never {
                $connections++;
                throw new \LogicException('A denied ID must not connect.');
            },
            new MailboxPolicy(
                ['INBOX'], allowedMessageIds: ['trigger'], operations: ['open'],
            ),
        );
        self::assertSame(['mailbox_open'], array_map(
            static fn ($tool) => $tool->name(), $mailbox->getTools(),
        ));
        try {
            $mailbox->open('another-message');
            self::fail('Opening another message must fail.');
        } catch (RecoverableToolException $error) {
            self::assertStringContainsString('policy', $error->getMessage());
        }
        self::assertSame(0, $connections);
    }

    public function testContactScopeAllowsBothDirectionsButRejectsAdditionalPeople(): void
    {
        $policy = new MailboxPolicy(
            ['INBOX', 'Sent'],
            participantAddresses: ['alex@example.org'],
            strictAllowedAddresses: ['office@example.org', 'alex@example.org'],
        );
        $incoming = [
            'id' => 'incoming', 'accountId' => 'account', 'folder' => 'INBOX',
            'from' => ['alex@example.org'], 'to' => ['office@example.org'], 'flags' => [],
        ];
        $outgoing = [
            'id' => 'outgoing', 'accountId' => 'account', 'folder' => 'Sent',
            'from' => ['office@example.org'], 'to' => [], 'bcc' => ['alex@example.org'],
            'flags' => [],
        ];
        $policy->assertHeaders($incoming, 'account');
        $policy->assertHeaders($outgoing, 'account');
        self::assertSame(['participants' => ['alex@example.org']], $policy->searchScope());

        $incoming['cc'] = ['unrelated@example.org'];
        $this->expectException(RecoverableToolException::class);
        $policy->assertHeaders($incoming, 'account');
    }

    public function testComposeChecksCcAndBccAndUsesOneRunBudget(): void
    {
        $intents = [];
        $mailbox = new MailboxToolSet(
            static fn () => throw new \LogicException('A new staged message needs no mailbox read.'),
            new MailboxPolicy(
                ['INBOX'], allowedRecipients: ['alex@example.org'],
                operations: ['compose'], maxCalls: 4,
            ),
            compose: static function (array $intent) use (&$intents): array {
                $intents[] = $intent;
                return ['status' => 'staged'];
            },
        );
        foreach (['cc', 'bcc'] as $field) {
            $args = [
                'kind' => 'new', 'body' => 'Hallo Alex.', 'subject' => 'Unterlagen',
                'to' => ['alex@example.org'], $field => ['outsider@example.org'],
            ];
            try {
                $mailbox->compose(...$args);
                self::fail('Every recipient must be authorized.');
            } catch (RecoverableToolException $error) {
                self::assertStringContainsString('recipients', $error->getMessage());
            }
        }
        self::assertSame([], $intents);
        self::assertSame(['status' => 'staged'], $mailbox->compose(
            'new', 'Hallo Alex.', 'Unterlagen', ['alex@example.org'],
        ));
        self::assertCount(1, $intents);
        self::assertSame(['alex@example.org'], $intents[0]['to']);
        $mailbox->compose('new', 'Noch eine Nachricht.', 'Unterlagen', ['alex@example.org']);
        $this->expectException(RecoverableToolException::class);
        $this->expectExceptionMessage('call budget');
        $mailbox->compose('new', 'Zu viele Aufrufe.', 'Unterlagen', ['alex@example.org']);
    }

    public function testDirectOpenChecksHeadersBeforeReadingAnyBodyPart(): void
    {
        if (!interface_exists(PagedTransport::class)) {
            self::markTestSkipped('Optional phore/mail-client paginated integration is not installed.');
        }
        $transport = $this->createMock(PagedTransport::class);
        $transport->method('select')->willReturn(['uidvalidity' => 12, 'uidnext' => 2]);
        $transport->method('metadata')->willReturn([
            'UID' => 1, 'FLAGS' => [], 'RFC822.SIZE' => 500,
            'BODYSTRUCTURE' => ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, '8BIT', 5, 1],
        ]);
        $transport->method('part')->willReturn(
            "From: outsider@example.org\r\nTo: office@example.org\r\nSubject: Other contact\r\n"
            . "Message-ID: <outside@example.org>\r\n",
        );
        $transport->expects(self::never())->method('readPart');
        $client = new MailClient($transport, 'account', from: 'office@example.org');
        $mailbox = new MailboxToolSet(
            $client,
            new MailboxPolicy(['INBOX'], participantAddresses: ['alex@example.org']),
        );
        $this->expectException(RecoverableToolException::class);
        $mailbox->open((new Reference('account', 'INBOX', 12, 1))->encode());
    }

    public function testBodyPagesKeepAllQuotesUtf8AndRespectEntireJsonBudget(): void
    {
        if (!interface_exists(PagedTransport::class)) {
            self::markTestSkipped('Optional phore/mail-client paginated integration is not installed.');
        }
        $body = "> Können Sie am Montag anfangen?\nJa, ab 10 Uhr.\n"
            . str_repeat("ä🙂\\\"", 900) . "\n"
            . str_repeat(">> Alte Frage\n> Alte Antwort\nNeue Ergänzung\n", 8);
        $transport = $this->createMock(PagedTransport::class);
        $transport->method('select')->willReturn(['uidvalidity' => 12, 'uidnext' => 2]);
        $transport->method('metadata')->willReturn([
            'UID' => 1, 'FLAGS' => [], 'RFC822.SIZE' => strlen($body) + 200,
            'BODYSTRUCTURE' => [
                'TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, '8BIT', strlen($body), 27,
            ],
        ]);
        $transport->method('part')->willReturn(
            "From: alex@example.org\r\nTo: office@example.org\r\nSubject: Unterlagen\r\n"
            . "Message-ID: <request@example.org>\r\n",
        );
        $transport->method('readPart')->willReturnCallback(
            static fn (int $uid, string $part, int $offset, int $length): string
                => substr($body, $offset, $length),
        );
        $client = new MailClient($transport, 'account', from: 'office@example.org');
        $mailbox = new MailboxToolSet(
            $client,
            new MailboxPolicy(
                ['INBOX'], participantAddresses: ['alex@example.org'], maxOutputBytes: 2048,
            ),
        );
        $id = (new Reference('account', 'INBOX', 12, 1))->encode();
        self::assertFalse($mailbox->isFullyRead($id));
        $cursor = '';
        $received = '';
        $firstCursor = null;
        $count = 0;
        do {
            $page = $mailbox->open($id, $cursor);
            self::assertLessThanOrEqual(2048, strlen(Toolkit::jsonEncode($page)));
            self::assertSame(1, preg_match('//u', $page['content']));
            $received .= $page['content'];
            $cursor = $page['nextCursor'] ?? '';
            $firstCursor ??= $page['nextCursor'];
            self::assertLessThan(80, ++$count, 'Pagination must make progress.');
        } while ($page['hasMore']);
        self::assertGreaterThan(1, $count);
        self::assertSame($body, $received);
        self::assertTrue($mailbox->isFullyRead($id));
        self::assertNull($page['nextCursor']);

        $this->expectException(RecoverableToolException::class);
        $this->expectExceptionMessage('cursor');
        $mailbox->open($id, $firstCursor);
    }

    public function testSearchBuffersHeadersAndBindsCursorToTheExactQuery(): void
    {
        if (!interface_exists(PagedTransport::class)) {
            self::markTestSkipped('Optional phore/mail-client paginated integration is not installed.');
        }
        $transport = $this->createMock(PagedTransport::class);
        $transport->method('select')->willReturn(['uidvalidity' => 12, 'uidnext' => 3]);
        $transport->method('search')->willReturn([1, 2]);
        $transport->method('metadata')->willReturnCallback(static fn (int $uid): array => [
            'UID' => $uid, 'FLAGS' => [], 'RFC822.SIZE' => 1500,
            'BODYSTRUCTURE' => ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, '8BIT', 5, 1],
        ]);
        $transport->method('part')->willReturnCallback(static fn (int $uid): string
            => "From: alex@example.org\r\nTo: office@example.org\r\nSubject: "
                . str_repeat('x', 900) . "\r\nMessage-ID: <request" . $uid . "@example.org>\r\n");
        $transport->expects(self::never())->method('readPart');
        $client = new MailClient($transport, 'account', from: 'office@example.org');
        $mailbox = new MailboxToolSet(
            $client,
            new MailboxPolicy(
                ['INBOX'], participantAddresses: ['alex@example.org'], maxOutputBytes: 2048,
            ),
        );
        $first = $mailbox->search(limit: 2);
        self::assertCount(1, $first['messages']);
        self::assertTrue($first['hasMore']);
        self::assertLessThanOrEqual(2048, strlen(Toolkit::jsonEncode($first)));
        try {
            $mailbox->search(subject: 'another query', cursor: $first['nextCursor'], limit: 2);
            self::fail('Changing the query must not widen a cursor.');
        } catch (RecoverableToolException $error) {
            self::assertStringContainsString('cursor', $error->getMessage());
        }
        $second = $mailbox->search(cursor: $first['nextCursor'], limit: 2);
        self::assertCount(1, $second['messages']);
        self::assertNotSame($first['messages'][0]['id'], $second['messages'][0]['id']);
        self::assertFalse($second['hasMore']);
    }

    public function testReplyToCannotEscapeTheComposeRecipientPolicy(): void
    {
        if (!interface_exists(PagedTransport::class)) {
            self::markTestSkipped('Optional phore/mail-client paginated integration is not installed.');
        }
        $transport = $this->createMock(PagedTransport::class);
        $transport->method('select')->willReturn(['uidvalidity' => 12, 'uidnext' => 2]);
        $transport->method('metadata')->willReturn([
            'UID' => 1, 'FLAGS' => [], 'RFC822.SIZE' => 500,
            'BODYSTRUCTURE' => ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, '8BIT', 5, 1],
        ]);
        $transport->method('part')->willReturn(
            "From: alex@example.org\r\nTo: office@example.org\r\n"
            . "Reply-To: outsider@example.org\r\nSubject: Unterlagen\r\n",
        );
        $transport->expects(self::never())->method('readPart');
        $mailbox = new MailboxToolSet(
            new MailClient($transport, 'account', from: 'office@example.org'),
            new MailboxPolicy(
                ['INBOX'], participantAddresses: ['alex@example.org'],
                allowedRecipients: ['alex@example.org'], operations: ['compose'],
            ),
            compose: static fn () => throw new \LogicException('Denied reply must not reach writer.'),
        );
        $this->expectException(RecoverableToolException::class);
        $this->expectExceptionMessage('recipients');
        $mailbox->compose(
            'reply', 'Danke.', sourceId: (new Reference('account', 'INBOX', 12, 1))->encode(),
        );
    }

    public function testToolSchemasExposeBoundedReadAndExplicitComposeParameters(): void
    {
        $mailbox = new MailboxToolSet(
            static fn () => throw new \LogicException('Describing tools must not connect.'),
            new MailboxPolicy(['INBOX'], operations: ['search', 'open', 'extract', 'compose']),
            storeAttachment: static fn () => ['resourceId' => 'example'],
            compose: static fn () => ['status' => 'staged'],
        );
        $definitions = [];
        foreach ($mailbox->getTools() as $tool) {
            $definitions[$tool->name()] = $tool->toArray();
        }
        self::assertSame('function', $definitions['mailbox_open']['type']);
        self::assertArrayHasKey('lineCount', $definitions['mailbox_open']['parameters']['properties']);
        self::assertArrayHasKey('cursor', $definitions['mailbox_open']['parameters']['properties']);
        self::assertArrayHasKey('sourceId', $definitions['mailbox_compose']['parameters']['properties']);
        self::assertArrayNotHasKey('scope', $definitions['mailbox_search']['parameters']['properties']);
    }
}
