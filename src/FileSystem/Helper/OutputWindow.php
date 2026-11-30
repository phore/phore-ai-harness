<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Helper;

use Closure;
use InvalidArgumentException;
use JsonException;
use Phore\AiHarness\Helper\Toolkit;
use RuntimeException;

/** @internal UTF-8 windows measured with the same JSON encoding as tool transport. */
final class OutputWindow
{
    /**
     * Measure the complete model-visible payload, including JSON escaping.
     *
     * @param array<mixed> $payload Structured filesystem result.
     * @return int Encoded UTF-8 byte count; does not change the payload.
     * @throws JsonException When the payload cannot be serialized.
     * @example $bytes = OutputWindow::jsonBytes(['content' => "a\nb"]);
     * @see Toolkit::jsonEncode()
     */
    public static function jsonBytes(array $payload): int
    {
        return strlen(Toolkit::jsonEncode($payload));
    }

    /**
     * Return the longest complete UTF-8 prefix within a raw byte limit.
     *
     * @param string $text Valid UTF-8 source text.
     * @param int $maxBytes Non-negative raw byte budget; zero returns an empty string.
     * @return string Source prefix without an inserted truncation marker.
     * @throws InvalidArgumentException For negative budgets or malformed UTF-8.
     * @example $text = OutputWindow::prefix('äbc', 3); // äb
     * @see around()
     */
    public static function prefix(string $text, int $maxBytes): string
    {
        if ($maxBytes < 0) {
            throw new InvalidArgumentException('Output window byte limit must not be negative: ' . $maxBytes);
        }
        self::assertUtf8($text);
        if (strlen($text) <= $maxBytes) {
            return $text;
        }

        $prefix = substr($text, 0, $maxBytes);
        while ($prefix !== '' && preg_match('//u', $prefix) !== 1) {
            $prefix = substr($prefix, 0, -1);
        }

        return $prefix;
    }

    /**
     * Select a bounded line window around an actual match, including late matches.
     *
     * A match that fits the budget remains fully visible. Longer matches are
     * represented by their leading window; the caller retains the full match
     * position and length. Positions are zero-based, endByte is exclusive, and
     * no ellipsis is inserted into source text.
     *
     * @param string $text Valid UTF-8 source line.
     * @param int $matchOffset Match start byte, on a UTF-8 boundary.
     * @param int $matchLength Match byte length, ending on a UTF-8 boundary.
     * @param int $maxBytes Non-negative raw byte budget.
     * @return array{text: string, startByte: int, endByte: int, truncated: bool}
     * @throws InvalidArgumentException For malformed UTF-8, invalid ranges or budgets.
     * @example $window = OutputWindow::around('prefix needle suffix', 7, 6, 12);
     * @see prefix()
     */
    public static function around(string $text, int $matchOffset, int $matchLength, int $maxBytes): array
    {
        self::assertUtf8($text);
        $length = strlen($text);
        if ($maxBytes < 0 || $matchOffset < 0 || $matchOffset > $length
            || $matchLength < 0 || $matchLength > $length - $matchOffset
            || !self::isBoundary($text, $matchOffset)
            || !self::isBoundary($text, $matchOffset + $matchLength)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid output window: match offset %d, match length %d, byte limit %d, source bytes %d.',
                $matchOffset,
                $matchLength,
                $maxBytes,
                $length,
            ));
        }
        if ($length <= $maxBytes) {
            return ['text' => $text, 'startByte' => 0, 'endByte' => $length, 'truncated' => false];
        }
        if ($maxBytes === 0) {
            return ['text' => '', 'startByte' => $matchOffset, 'endByte' => $matchOffset, 'truncated' => true];
        }

        // Freien Platz um den Treffer verteilen und das Fenster an Dateirändern verschieben.
        $context = max(0, $maxBytes - $matchLength);
        $start = min(max(0, $matchOffset - intdiv($context, 2)), $length - $maxBytes);
        while ($start < $length && !self::isBoundary($text, $start)) {
            $start++;
        }
        $window = self::prefix(substr($text, $start), $maxBytes);
        $end = $start + strlen($window);

        return [
            'text' => $window,
            'startByte' => $start,
            'endByte' => $end,
            'truncated' => $start > 0 || $end < $length,
        ];
    }

    /**
     * Fit a non-empty UTF-8 prefix into a complete serialized result.
     *
     * The pure wrapper builds the complete result, including continuation
     * metadata, for each candidate prefix. Its non-content metadata must stay
     * bounded as the prefix grows. A complete fitting result is returned
     * unchanged; otherwise binary search keeps a fitting prefix and never
     * returns a non-progressing empty page for non-empty input.
     *
     * @param string $text Valid UTF-8 source text for this requested page.
     * @param int $maxBytes Positive limit for the entire serialized result.
     * @param Closure(string): array $wrap Pure result builder; receives a source prefix.
     * @param string $resource Resource identifier included in budget errors.
     * @return array<mixed> Complete structured result within the byte budget.
     * @throws InvalidArgumentException For malformed UTF-8 or a non-positive budget.
     * @throws JsonException When a wrapped result cannot be serialized.
     * @throws RuntimeException When metadata or the first complete character cannot fit.
     * @example $page = OutputWindow::fitPrefix($text, 51200, fn ($part) => ['content' => $part], 'docs/index.md');
     * @see jsonBytes()
     */
    public static function fitPrefix(string $text, int $maxBytes, Closure $wrap, string $resource): array
    {
        if ($maxBytes < 1) {
            throw new InvalidArgumentException('Output window byte limit must be positive: ' . $maxBytes);
        }
        self::assertUtf8($text);
        $full = $wrap($text);
        if (self::jsonBytes($full) <= $maxBytes) {
            return $full;
        }

        // Metadaten zuerst prüfen, damit ein zu kleines Budget eindeutig fehlschlägt.
        $best = $wrap('');
        if (self::jsonBytes($best) > $maxBytes) {
            throw new RuntimeException(sprintf(
                'AI filesystem output metadata for %s exceeds the %d-byte result limit.',
                $resource,
                $maxBytes,
            ));
        }

        // Jede Kandidatenseite einschließlich Escaping und Fortsetzungsdaten messen.
        $low = 1;
        $high = min(strlen($text), $maxBytes);
        $bestBytes = 0;
        while ($low <= $high) {
            $middle = $low + intdiv($high - $low, 2);
            $prefix = self::prefix($text, $middle);
            $candidate = $wrap($prefix);
            if (self::jsonBytes($candidate) <= $maxBytes) {
                if (strlen($prefix) > $bestBytes) {
                    $best = $candidate;
                    $bestBytes = strlen($prefix);
                }
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }
        if ($text !== '' && $bestBytes === 0) {
            throw new RuntimeException(sprintf(
                'AI filesystem output for %s cannot include one complete UTF-8 character within the %d-byte result limit.',
                $resource,
                $maxBytes,
            ));
        }

        return $best;
    }

    private static function assertUtf8(string $text): void
    {
        if (preg_match('//u', $text) !== 1) {
            throw new InvalidArgumentException('Output window source text must be valid UTF-8.');
        }
    }

    private static function isBoundary(string $text, int $offset): bool
    {
        return $offset === strlen($text) || (ord($text[$offset]) & 0xc0) !== 0x80;
    }
}
