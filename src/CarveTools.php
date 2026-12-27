<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve;

use InvalidArgumentException;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options;
use Throwable;

final class CarveTools
{
    /**
     * @var array<string>
     */
    public const IMPORT_FORMATS = ['markdown', 'gfm', 'html', 'djot'];

    private readonly LintRules $lintRules;

    /**
     * @param array<array-key, \MarkupCarve\Carve\Option\RuleState|string|bool|int|float|null> $lintRules Rule id to `'on'` or `'off'` (`carve.lint.rules`).
     */
    public function __construct(array $lintRules = [])
    {
        $this->lintRules = LintRules::from($lintRules);
    }

    public function format(string $source, bool $alignTables = false): string
    {
        return Carve::format($source, new Options(alignTables: $alignTables));
    }

    public function isFormatted(string $source, bool $alignTables = false): bool
    {
        return $this->format($source, $alignTables) === $source;
    }

    /**
     * @param string $source
     * @param string|null $includeRoot
     * @param string|null $sourcePath
     * @param array<array-key, \MarkupCarve\Carve\Option\RuleState|string|bool|int|float|null> $rules Rule states over `carve.lint.rules`.
     *
     * @throws \InvalidArgumentException
     *
     * @return list<\MarkupCarve\SymfonyCarve\LintFinding>
     */
    public function lint(string $source, ?string $includeRoot = null, ?string $sourcePath = null, array $rules = []): array
    {
        $lintRules = $this->lintRules->with(LintRules::from($rules));
        if ($includeRoot === null) {
            return $this->findings(Carve::lint($source, $lintRules->options()), $source);
        }
        try {
            $resolver = FileResolver::forRoot($includeRoot);
            $root = rtrim((string)realpath($includeRoot), '/');
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Carve include root: ' . $exception->getMessage(), 0, $exception);
        }

        // The resolver names files relative to the root, so a cycle back to an absolute entry path would go unseen.
        $path = $sourcePath !== null && str_starts_with($sourcePath, '/') ? (realpath($sourcePath) ?: $sourcePath) : $sourcePath;
        $entry = $path !== null && str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;

        return $this->findings(Carve::lint($source, $lintRules->options(new Includes($resolver, $entry))), $source, $root);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param string|null $root
     * @param string $source
     *
     * @return list<\MarkupCarve\SymfonyCarve\LintFinding>
     */
    private function findings(array $diagnostics, string $source, ?string $root = null): array
    {
        $result = [];
        $positions = [];
        foreach ($diagnostics as $diagnostic) {
            $file = $diagnostic->file;
            $positions[$file ?? ''] ??= new SourcePositions($file === null ? $source : (string)@file_get_contents((string)$root . '/' . $file));
            [$line, $column] = $positions[$file ?? '']->at($diagnostic->range->startOffset ?? 0);
            $result[] = new LintFinding($diagnostic->code->value, $diagnostic->message, $file, $line, $column);
        }

        return $result;
    }

    /**
     * Reads GitHub Flavored Markdown, as the 0.1 importer did; the engine's `markdown` format is CommonMark only.
     */
    public function fromMarkdown(string $source): string
    {
        return Carve::importDocument($source, host: new PhpImport(ImportFormat::Gfm))->source;
    }

    public function fromHtml(string $source): string
    {
        return Carve::importDocument($source, host: new PhpImport(ImportFormat::Html))->source;
    }

    public function fromDjot(string $source): string
    {
        return Carve::importDocument($source, host: new PhpImport(ImportFormat::Djot))->source;
    }

    public function import(string $source, string $from): string
    {
        return match ($from) {
            'markdown', 'gfm' => $this->fromMarkdown($source),
            'html' => $this->fromHtml($source),
            'djot' => $this->fromDjot($source),
            default => throw new InvalidArgumentException(sprintf('Unknown import format "%s". Use %s.', $from, implode(', ', self::IMPORT_FORMATS))),
        };
    }
}
