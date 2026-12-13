<?php

declare(strict_types=1);

namespace Phore\AiHarness\Test\Tools;

use Phore\AiHarness\AiContext;
use Phore\AiHarness\Tools\CardDav\CardDavPolicy;
use Phore\AiHarness\Tools\CardDav\CardDavToolSet;
use Phore\AiHarness\ToolType\RecoverableToolException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CardDavToolSetTest extends TestCase
{
    public function testLazyReadersAndProjectedFieldsPreserveStagedContactData(): void
    {
        $calls = 0;
        $record = [
            'uid' => 'contact-1', 'name' => 'Anna', 'emailAddresses' => ['Anna@Example.org'],
            'status' => 'new', 'PHOTO' => 'private binary data', 'X_PRIVATE' => 'hidden',
        ];
        $reader = static function (string $value) use (&$calls, &$record): array {
            ++$calls;
            return $record;
        };
        $tools = new CardDavToolSet($reader, $reader, new CardDavPolicy(
            allowedUids: ['contact-1'],
            allowedEmails: ['anna@example.org'],
            fields: ['name', 'emailAddresses', 'status'],
        ));
        (new AiContext())->addToolSet($tools);
        self::assertSame(0, $calls);
        self::assertSame(['carddav_search', 'carddav_read'], array_map(
            static fn ($tool) => $tool->name(),
            $tools->getTools(),
        ));

        self::assertSame(['contacts' => [[
            'uid' => 'contact-1', 'name' => 'Anna', 'emailAddresses' => ['anna@example.org'],
            'status' => 'new',
        ]]], ($tools->getTools()[0]->callback())('ANNA@example.org'));

        $record['status'] = 'ready';
        self::assertSame(
            ['contact' => ['uid' => 'contact-1', 'status' => 'ready']],
            $tools->read('contact-1', ['status']),
        );
        self::assertSame(2, $calls);
    }

    public function testTextualUidsRemainExactAndMayContainSpaces(): void
    {
        $uid = 'legacy contact 1';
        $reader = static fn (string $value): array => [
            'uid' => $value, 'emailAddresses' => ['anna@example.org'],
        ];
        $tools = new CardDavToolSet($reader, $reader, new CardDavPolicy(allowedUids: [$uid]));

        self::assertSame(
            ['contact' => ['uid' => $uid, 'emailAddresses' => ['anna@example.org']]],
            $tools->read($uid),
        );
    }

    public function testDeniedLookupsAndFieldsNeverInvokeTheReader(): void
    {
        $calls = 0;
        $reader = static function (string $value) use (&$calls): ?array {
            ++$calls;
            return null;
        };
        $tools = new CardDavToolSet($reader, $reader, new CardDavPolicy(
            allowedUids: ['contact-1'],
            allowedEmails: ['anna@example.org'],
        ));
        foreach ([
            static fn () => $tools->search('other@example.org'),
            static fn () => $tools->read('other-contact'),
            static fn () => $tools->read('contact-1', ['PHOTO']),
        ] as $denied) {
            try {
                $denied();
                self::fail('The denied lookup must not reach the reader.');
            } catch (RecoverableToolException) {
                self::assertSame(0, $calls);
            }
        }

        $closed = new CardDavToolSet($reader, $reader, new CardDavPolicy(allowedUids: []));
        try {
            $closed->search('anna@example.org');
            self::fail('An empty allowlist denies every lookup.');
        } catch (RecoverableToolException) {
            self::assertSame(0, $calls);
        }
    }

    public function testReaderCannotReturnAContactOutsideThePolicy(): void
    {
        $reader = static fn (string $value): array => [
            'uid' => 'foreign-contact',
            'name' => 'Confidential',
            'emailAddresses' => ['anna@example.org'],
        ];
        $tools = new CardDavToolSet($reader, $reader, new CardDavPolicy(
            allowedUids: ['contact-1'],
            allowedEmails: ['anna@example.org'],
        ));

        $this->expectException(RecoverableToolException::class);
        $this->expectExceptionMessage('outside the configured contact scope');
        $tools->search('anna@example.org');
    }

    public function testReaderCannotSubstituteTheRequestedIdentity(): void
    {
        $reader = static fn (string $value): array => [
            'uid' => 'another-contact', 'emailAddresses' => ['other@example.org'],
        ];
        $tools = new CardDavToolSet($reader, $reader);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match the query');
        $tools->search('anna@example.org');
    }

    public function testOversizedResponseCanBeRetriedWithFewerFields(): void
    {
        $reader = static fn (string $value): array => [
            'uid' => 'contact-1', 'name' => 'Anna', 'emailAddresses' => ['anna@example.org'],
            'notes' => str_repeat('ä', 300),
        ];
        $tools = new CardDavToolSet($reader, $reader, new CardDavPolicy(
            fields: ['name', 'notes'],
            maxOutputBytes: 256,
        ));
        try {
            $tools->read('contact-1');
            self::fail('Escaped JSON bytes must obey the output limit.');
        } catch (RecoverableToolException $exception) {
            self::assertStringContainsString('request fewer fields', $exception->getMessage());
        }
        self::assertSame(
            ['contact' => ['uid' => 'contact-1', 'name' => 'Anna']],
            $tools->read('contact-1', ['name']),
        );
    }

    public function testCallsAndOutputAreBudgetedAcrossTheRun(): void
    {
        $reader = static fn (string $value): array => [
            'uid' => 'contact-1', 'name' => str_repeat('a', 180), 'emailAddresses' => [],
        ];
        $tools = new CardDavToolSet($reader, $reader, new CardDavPolicy(
            fields: ['name'],
            maxOutputBytes: 256,
            maxTotalOutputBytes: 256,
        ));
        $tools->read('contact-1');
        try {
            $tools->read('contact-1');
            self::fail('The total output budget must span multiple calls.');
        } catch (RuntimeException $exception) {
            self::assertSame('CardDAV tool response budget exhausted for this run.', $exception->getMessage());
        }

        $limited = new CardDavToolSet($reader, $reader, new CardDavPolicy(maxCalls: 1));
        $limited->read('contact-1', ['name']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('call budget exhausted');
        $limited->read('contact-1', ['name']);
    }
}
