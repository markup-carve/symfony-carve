<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Command;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\SymfonyCarve\SourcePositions;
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
        if ($lines === []) {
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
     * @return list<string>
     */
    private static function lines(ImportResult $result, string $path, string $source, bool $isHtml): array
    {
        $lines = [];
        $path = self::printable($path);
        $positions = null;
        foreach ($result->diagnostics as $diagnostic) {
            // A Markdown or Djot import also assesses the nodes it kept.
            if ($diagnostic->channel === Channel::ImportAssessment && $diagnostic->fidelity !== Fidelity::Dropped) {
                continue;
            }
            // Without a source line, a Markdown or Djot range points into the HTML the importer built.
            $offset = $isHtml || $diagnostic->sourceLine !== null ? $diagnostic->range?->startOffset : null;
            if ($offset !== null) {
                $positions ??= new SourcePositions($source);
            }
            $lines[] = sprintf(
                '%s%s: %s %s %s',
                $path,
                self::location($diagnostic->sourceLine, $offset, $positions),
                $diagnostic->severity->value,
                $diagnostic->code->value,
                self::printable($diagnostic->message),
            );
        }
        if ($result->suppressedDiagnostics > 0) {
            $lines[] = sprintf('%s: %d more not shown', $path, $result->suppressedDiagnostics);
        }

        return $lines;
    }

    private static function location(?int $sourceLine, ?int $offset, ?SourcePositions $positions): string
    {
        if ($offset !== null && $positions !== null) {
            [$line, $column] = $positions->at($offset);
            // Markdown also ends a line at a lone carriage return; then only its own line number is right.
            if ($sourceLine === null || $sourceLine === $line) {
                return sprintf(':%d:%d', $line, $column);
            }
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
