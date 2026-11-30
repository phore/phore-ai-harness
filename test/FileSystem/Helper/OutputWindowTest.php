<?php

declare(strict_types=1);

use Phore\AiHarness\FileSystem\Helper\OutputWindow;
use Phore\AiHarness\Helper\Toolkit;
use PHPUnit\Framework\TestCase;

final class OutputWindowTest extends TestCase
{
    public function testJsonBytesMeasuresTheActualTransportEncoding(): void
    {
        $payload = ['content' => "ä/😀\n\"\\", 'next' => 23];

        self::assertSame(strlen(Toolkit::jsonEncode($payload)), OutputWindow::jsonBytes($payload));
        self::assertGreaterThan(strlen($payload['content']), OutputWindow::jsonBytes($payload));
    }

    public function testPrefixPreservesCompleteUtf8CharactersAtEveryByteBoundary(): void
    {
        $text = 'ä€😀z';
        $expected = ['', '', 'ä', 'ä', 'ä', 'ä€', 'ä€', 'ä€', 'ä€', 'ä€😀', $text, $text];

        foreach ($expected as $budget => $prefix) {
            self::assertSame($prefix, OutputWindow::prefix($text, $budget));
        }
        self::assertSame('', OutputWindow::prefix('', 0));
        self::assertSame('abc', OutputWindow::prefix('abcdef', 3));
    }

    public function testPrefixRejectsNegativeBudgets(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OutputWindow::prefix('text', -1);
    }

    public function testPrefixRejectsMalformedUtf8InsteadOfScanningBackwardForever(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OutputWindow::prefix("valid\xFFinvalid", 5);
    }

    public function testAroundKeepsMatchesAtTheBeginningMiddleAndEndVisible(): void
    {
        foreach ([
            ['needle' . str_repeat('x', 1000), 0],
            [str_repeat('x', 500) . 'needle' . str_repeat('y', 500), 500],
            [str_repeat('x', 1000) . 'needle', 1000],
        ] as [$text, $offset]) {
            $window = OutputWindow::around($text, $offset, 6, 80);

            self::assertStringContainsString('needle', $window['text']);
            self::assertLessThanOrEqual(80, strlen($window['text']));
            self::assertSame($window['text'], substr($text, $window['startByte'], $window['endByte'] - $window['startByte']));
            self::assertLessThanOrEqual($offset, $window['startByte']);
            self::assertGreaterThanOrEqual($offset + 6, $window['endByte']);
            self::assertTrue($window['truncated']);
        }
    }

    public function testAroundAlignsBothEdgesAndPreservesALateUnicodeMatch(): void
    {
        $text = str_repeat('😀', 1000) . 'ä€needle😀' . str_repeat('ß', 100);
        $needle = 'ä€needle😀';
        $offset = strpos($text, $needle);
        self::assertIsInt($offset);

        foreach ([strlen($needle), 20, 31, 50] as $budget) {
            $window = OutputWindow::around($text, $offset, strlen($needle), $budget);

            self::assertStringContainsString($needle, $window['text']);
            self::assertSame(1, preg_match('//u', $window['text']));
            self::assertSame(1, preg_match('//u', substr($text, 0, $window['startByte'])));
            self::assertSame(1, preg_match('//u', substr($text, 0, $window['endByte'])));
            self::assertLessThanOrEqual($budget, strlen($window['text']));
        }
    }

    public function testAroundBoundsLongMatchesAndHandlesEmptyWindows(): void
    {
        $window = OutputWindow::around('before' . str_repeat('n', 100) . 'after', 6, 100, 12);
        self::assertSame(str_repeat('n', 12), $window['text']);
        self::assertSame(6, $window['startByte']);
        self::assertTrue($window['truncated']);
        self::assertSame(
            ['text' => 'needle', 'startByte' => 0, 'endByte' => 6, 'truncated' => false],
            OutputWindow::around('needle', 0, 6, 50),
        );
        self::assertSame(
            ['text' => '', 'startByte' => 0, 'endByte' => 0, 'truncated' => false],
            OutputWindow::around('', 0, 0, 0),
        );
        self::assertSame(
            ['text' => '', 'startByte' => 2, 'endByte' => 2, 'truncated' => true],
            OutputWindow::around('äbc', 2, 1, 0),
        );
    }

    public function testAroundRejectsInvalidRangesAndSplitCodePoints(): void
    {
        foreach ([
            ['abc', -1, 1, 10],
            ['abc', 4, 0, 10],
            ['abc', 1, -1, 10],
            ['abc', 1, 3, 10],
            ['abc', 0, 1, -1],
            ['äbc', 1, 1, 10],
            ['äbc', 0, 1, 10],
            ["a\xFF", 0, 1, 10],
        ] as $arguments) {
            try {
                OutputWindow::around(...$arguments);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('output window', strtolower($error->getMessage()));
                continue;
            }
            self::fail('Expected invalid output window arguments to be rejected.');
        }
    }

    public function testFitPrefixReturnsACompleteFittingResultUnchanged(): void
    {
        $wrap = static fn (string $part): array => ['content' => $part, 'nextByte' => null];
        $expected = $wrap('ä/😀');

        self::assertSame($expected, OutputWindow::fitPrefix('ä/😀', OutputWindow::jsonBytes($expected), $wrap, 'docs/a.md'));
        self::assertSame($wrap(''), OutputWindow::fitPrefix('', 100, $wrap, 'docs/empty.md'));
    }

    public function testFitPrefixCountsEscapingAndContinuationMetadata(): void
    {
        $text = str_repeat("\"\\\n😀", 1000);
        $wrap = static fn (string $part): array => [
            'path' => 'docs/data.json',
            'content' => $part,
            'nextByte' => strlen($part) === strlen($text) ? null : strlen($part),
            'truncated' => strlen($part) < strlen($text),
        ];
        $page = OutputWindow::fitPrefix($text, 1024, $wrap, 'docs/data.json');

        self::assertNotSame('', $page['content']);
        self::assertStringStartsWith($page['content'], $text);
        self::assertSame(1, preg_match('//u', $page['content']));
        self::assertLessThanOrEqual(1024, OutputWindow::jsonBytes($page));
        self::assertSame(strlen($page['content']), $page['nextByte']);
        self::assertTrue($page['truncated']);
        self::assertSame($page, json_decode(Toolkit::jsonEncode($page), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testFitPrefixRejectsAnEnvelopeThatCannotFit(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AI filesystem output metadata for docs/long.json exceeds the 16-byte result limit.');

        OutputWindow::fitPrefix('text', 16, static fn (string $part): array => [
            'path' => str_repeat('x', 100),
            'content' => $part,
        ], 'docs/long.json');
    }

    public function testFitPrefixRejectsAnEmptyNonProgressingPage(): void
    {
        $wrap = static fn (string $part): array => ['content' => $part];
        $limit = OutputWindow::jsonBytes($wrap('')) + 1;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('one complete UTF-8 character');

        OutputWindow::fitPrefix('😀', $limit, $wrap, 'docs/emoji.md');
    }

    public function testFitPrefixRejectsNonPositiveBudgets(): void
    {
        $this->expectException(InvalidArgumentException::class);
        OutputWindow::fitPrefix('text', 0, static fn (string $part): array => ['content' => $part], 'docs/a.md');
    }
}
