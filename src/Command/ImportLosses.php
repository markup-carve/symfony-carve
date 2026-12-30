<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Command;

use Generator;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Import\ImportResult;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * Prints what an import could not keep, one line per loss as `carve import` prints it.
 *
 * @internal
 */
final class ImportLosses
{
    /**
     * @var int The bytes counted at a time, so a long line is not copied whole.
     */
    private const PIECE = 65536;

    /**
     * @param \Symfony\Component\Console\Output\OutputInterface $output The output of the command.
     * @param \MarkupCarve\Carve\Import\ImportResult $result
     * @param string $path
     * @param string $source
     * @param bool $isHtml Whether the source is HTML.
     * @param bool $printsDocument Whether the command prints the converted document to `$output`.
     */
    public static function write(
        OutputInterface $output,
        ImportResult $result,
        string $path,
        string $source,
        bool $isHtml,
        bool $printsDocument,
    ): void {
        $lines = self::lines($result, $path, $source, $isHtml);
        if (!$lines->valid()) {
            return;
        }
        if ($output instanceof ConsoleOutputInterface) {
            $output = $output->getErrorOutput();
        } elseif ($printsDocument) {
            // A buffer has no error output, and the losses must not end up inside the document.
            $stream = @fopen('php://stderr', 'wb');
            if ($stream === false) {
                return;
            }
            $output = new StreamOutput($stream, $output->getVerbosity());
        }
        $output->writeln($lines, OutputInterface::OUTPUT_RAW);
    }

    /**
     * Yields each line on its own: the engine limits the number of render losses, but not of dropped assessments.
     *
     * @return \Generator<int, string>
     */
    private static function lines(ImportResult $result, string $path, string $source, bool $isHtml): Generator
    {
        $offsets = [];
        foreach ($result->diagnostics as $diagnostic) {
            if ($diagnostic->range === null || !self::isLoss($diagnostic)) {
                continue;
            }
            $offset = self::offset($diagnostic, $isHtml);
            if ($offset !== null) {
                $offsets[] = $offset;
            }
        }
        $positions = self::positions($source, $offsets);

        $path = self::printable($path);
        foreach ($result->diagnostics as $diagnostic) {
            if (!self::isLoss($diagnostic)) {
                continue;
            }
            $offset = self::offset($diagnostic, $isHtml);

            yield sprintf(
                '%s%s: %s %s %s',
                $path,
                self::location($diagnostic->sourceLine, $offset === null ? null : $positions[$offset]),
                $diagnostic->severity->value,
                $diagnostic->code->value,
                self::printable($diagnostic->message),
            );
        }
        if ($result->suppressedDiagnostics > 0) {
            yield sprintf('%s: %d more not shown', $path, $result->suppressedDiagnostics);
        }
    }

    /**
     * A Markdown or Djot import also assesses the nodes it kept.
     */
    private static function isLoss(Diagnostic $diagnostic): bool
    {
        return $diagnostic->channel !== Channel::ImportAssessment || $diagnostic->fidelity === Fidelity::Dropped;
    }

    /**
     * Without a source line, a Markdown or Djot range points into the HTML the importer built.
     */
    private static function offset(Diagnostic $diagnostic, bool $isHtml): ?int
    {
        return $isHtml || $diagnostic->sourceLine !== null ? $diagnostic->range?->startOffset : null;
    }

    /**
     * Reads the source once, however many losses there are, and keeps no entry per line.
     *
     * @param list<int> $offsets
     * @param string $source
     *
     * @return array<int, array{int, int}> The line and the column in characters by offset, as `carve import` counts them.
     */
    private static function positions(string $source, array $offsets): array
    {
        sort($offsets);
        $length = strlen($source);
        $positions = [];
        $at = 0;
        $line = 1;
        $column = 1;
        foreach ($offsets as $offset) {
            $end = max($at, min($offset, $length));
            $breaks = substr_count($source, "\n", $at, $end - $at);
            if ($breaks > 0) {
                $line += $breaks;
                $column = 1;
                $at = (int)strrpos($source, "\n", $end - $length - 1) + 1;
            } elseif ($at === 0 && $end >= 3 && str_starts_with($source, "\xEF\xBB\xBF")) {
                $at = 3;
            }
            $column += self::characters($source, $at, $end);
            $at = $end;
            $positions[$offset] = [$line, $column];
        }

        return $positions;
    }

    /**
     * Counts ill-formed bytes as the engine does, whatever substitute character the application has set.
     */
    private static function characters(string $source, int $from, int $to): int
    {
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        // symfony/polyfill-mbstring keeps 'none' and drops ill-formed bytes.
        $substitutes = mb_substitute_character() === 0xFFFD;
        $count = 0;
        while ($from < $to) {
            $end = min($from + self::PIECE, $to);
            if ($end < $to) {
                $end = self::characterStart($source, $end);
            }
            $piece = substr($source, $from, $end - $from);
            $count += $substitutes ? mb_strlen(mb_scrub($piece, 'UTF-8'), 'UTF-8') : self::length($piece);
            $from = $end;
        }
        mb_substitute_character($previous);

        return $count;
    }

    /**
     * Counts a part of one line without `mb_scrub()`.
     */
    private static function length(string $text): int
    {
        if (preg_match('//u', $text) === 1) {
            // `mb_strlen()` of the polyfill takes seconds for a long line.
            return strlen($text) - (int)preg_match_all('/[\x80-\xBF]/', $text);
        }

        // The prefix keeps the engine from skipping a BOM here.
        return Carve::positionOf('x' . $text, strlen($text) + 1)->column - 2;
    }

    /**
     * The start of the character `$offset` lies in, or `$offset` itself inside a longer run of stray continuation bytes.
     */
    private static function characterStart(string $source, int $offset): int
    {
        for ($start = $offset; $start >= $offset - 3; $start--) {
            if ((ord($source[$start]) & 0xC0) !== 0x80) {
                return $start;
            }
        }

        return $offset;
    }

    /**
     * @param int|null $sourceLine
     * @param array{int, int}|null $position
     */
    private static function location(?int $sourceLine, ?array $position): string
    {
        // Markdown also ends a line at a lone carriage return; then only its own line number is right.
        if ($position !== null && ($sourceLine === null || $sourceLine === $position[0])) {
            return sprintf(':%d:%d', ...$position);
        }

        return $sourceLine === null ? '' : ':' . $sourceLine;
    }

    private static function printable(string $text): string
    {
        return (string)preg_replace_callback(
            '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/',
            static fn (array $match): string => '\\x' . strtoupper(bin2hex($match[0])),
            $text,
        );
    }
}
