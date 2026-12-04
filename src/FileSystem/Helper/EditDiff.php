<?php

declare(strict_types=1);

namespace Phore\AiHarness\FileSystem\Helper;

use Generator;
use RuntimeException;

/** @internal Display diff of validated exact replacements, with four context lines. */
final class EditDiff
{
    /** @param list<array{int, int, string, int}> $ranges Validated original byte ranges. */
    public static function lines(string $original, string $updated, array $ranges): Generator
    {
        if ($original === $updated) {
            return;
        }

        $oldStarts = self::lineStarts($original);
        $newStarts = self::lineStarts($updated);
        $oldCount = count($oldStarts) - (int) (end($oldStarts) === strlen($original));
        $newCount = count($newStarts) - (int) (end($newStarts) === strlen($updated));

        // Original-Offsets auf den neuen Stand abbilden; gemeinsame Zeilen zusammenfassen.
        $delta = 0;
        $changes = [];
        foreach ($ranges as [$start, $end, $replacement]) {
            $newStart = $start + $delta;
            $newEnd = $newStart + strlen($replacement);
            $delta += strlen($replacement) - ($end - $start);
            if (substr($original, $start, $end - $start) === $replacement) {
                continue;
            }

            // Ein Edit direkt nach CR kann eine CRLF-Grenze erzeugen oder auflösen.
            $lookBehind = (int) ($start > 0 && $newStart > 0
                && ($original[$start - 1] === "\r" || $updated[$newStart - 1] === "\r"));
            $range = [
                self::lineAt($oldStarts, $start - $lookBehind),
                min($oldCount, self::lineAt($oldStarts, $end) + 1),
                self::lineAt($newStarts, $newStart - $lookBehind),
                min($newCount, self::lineAt($newStarts, $newEnd) + 1),
            ];
            $last = array_key_last($changes);
            if ($last !== null && ($range[0] < $changes[$last][1] || $range[2] < $changes[$last][3])) {
                $changes[$last][1] = max($changes[$last][1], $range[1]);
                $changes[$last][3] = max($changes[$last][3], $range[3]);
            } else {
                $changes[] = $range;
            }
        }

        // Unveränderte Randzeilen aus dem eigentlichen Änderungsbereich entfernen.
        $blocks = [];
        foreach ($changes as [$a, $b, $c, $d]) {
            while ($a < $b && $c < $d && self::line($original, $oldStarts, $a) === self::line($updated, $newStarts, $c)) {
                $a++;
                $c++;
            }
            while ($a < $b && $c < $d && self::line($original, $oldStarts, $b - 1) === self::line($updated, $newStarts, $d - 1)) {
                $b--;
                $d--;
            }
            if ($a < $b || $c < $d) {
                $blocks[] = [$a, $b, $c, $d];
            }
        }

        // Nur tatsächlich unveränderte Kontextzeilen anzeigen, nie benachbarte Änderungen.
        foreach ($blocks as $index => [$a, $b, $c, $d]) {
            $before = min(4, $a - ($blocks[$index - 1][1] ?? 0), $c - ($blocks[$index - 1][3] ?? 0));
            $after = min(4, ($blocks[$index + 1][0] ?? $oldCount) - $b, ($blocks[$index + 1][2] ?? $newCount) - $d);
            $oldLength = $b - $a + $before + $after;
            $newLength = $d - $c + $before + $after;
            $oldStart = $a - $before + (int) ($oldLength > 0);
            $newStart = $c - $before + (int) ($newLength > 0);
            yield "@@ -{$oldStart},{$oldLength} +{$newStart},{$newLength} @@\n";
            for ($i = $c - $before; $i < $c; $i++) {
                yield self::displayLine(' ', self::line($updated, $newStarts, $i));
            }
            for ($i = $a; $i < $b; $i++) {
                yield self::displayLine('-', self::line($original, $oldStarts, $i));
            }
            for ($i = $c; $i < $d; $i++) {
                yield self::displayLine('+', self::line($updated, $newStarts, $i));
            }
            for ($i = $d; $i < $d + $after; $i++) {
                yield self::displayLine(' ', self::line($updated, $newStarts, $i));
            }
        }
    }

    /** @return list<int> Byte offsets of line starts, including an empty final line. */
    private static function lineStarts(string $content): array
    {
        $parts = preg_split('/(\R)/u', $content, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            throw new RuntimeException('Cannot split UTF-8 edit diff into lines.');
        }
        $starts = [0];
        $offset = 0;
        for ($i = 1, $count = count($parts); $i < $count; $i += 2) {
            $offset += strlen($parts[$i - 1]) + strlen($parts[$i]);
            $starts[] = $offset;
        }
        return $starts;
    }

    private static function lineAt(array $starts, int $offset): int
    {
        $low = 0;
        $high = count($starts) - 1;
        while ($low < $high) {
            $middle = $low + intdiv($high - $low + 1, 2);
            if ($starts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        return $low;
    }

    private static function line(string $content, array $starts, int $index): string
    {
        return substr($content, $starts[$index], ($starts[$index + 1] ?? strlen($content)) - $starts[$index]);
    }

    private static function displayLine(string $prefix, string $line): string
    {
        if (str_ends_with($line, "\n")) {
            return $prefix . $line;
        }
        if (preg_match('/\R\z/u', $line, $ending) === 1) {
            return $prefix . substr($line, 0, -strlen($ending[0]))
                . "\n\\ Line ending bytes: " . strtoupper(bin2hex($ending[0])) . "\n";
        }
        return $prefix . $line . "\n\\ No newline at end of file\n";
    }
}
