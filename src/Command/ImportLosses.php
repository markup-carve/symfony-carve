<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Command;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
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
            $stream = fopen('php://stderr', 'wb');
            $output = $stream === false ? $output : new StreamOutput($stream, $output->getVerbosity());
        }
        $output->writeln($lines, OutputInterface::OUTPUT_RAW);
    }

    /**
     * @return list<string>
     */
    private static function lines(ImportResult $result, string $path, string $source, bool $isHtml): array
    {
        $lines = [];
        $positions = new SourcePositions($source);
        foreach ($result->diagnostics as $diagnostic) {
            // A Markdown or Djot import also assesses the nodes it kept.
            if ($diagnostic->channel === Channel::ImportAssessment && $diagnostic->fidelity !== Fidelity::Dropped) {
                continue;
            }
            $lines[] = sprintf(
                '%s%s: %s %s %s',
                $path,
                self::location($diagnostic, $positions, $isHtml),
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

    private static function location(Diagnostic $diagnostic, SourcePositions $positions, bool $isHtml): string
    {
        $sourceLine = $diagnostic->sourceLine;
        // Without a source line, a Markdown or Djot range points into the HTML the importer built.
        if ($diagnostic->range !== null && ($isHtml || $sourceLine !== null)) {
            [$line, $column] = $positions->at($diagnostic->range->startOffset);
            // Markdown also ends a line at a lone carriage return; then only its own line number is right.
            if ($sourceLine === null || $sourceLine === $line) {
                return sprintf(':%d:%d', $line, $column);
            }
        }

        return $sourceLine === null ? '' : ':' . $sourceLine;
    }

    private static function printable(string $message): string
    {
        return (string)preg_replace_callback(
            '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/',
            static fn (array $match): string => '\\x' . strtoupper(bin2hex($match[0])),
            $message,
        );
    }
}
