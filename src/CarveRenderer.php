<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve;

use Closure;
use Composer\InstalledVersions;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak as HardBreakNode;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak as SoftBreakNode;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveException;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Include\IncludeDependency;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Output\WriterRegistry;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\SymfonyCarve\Extension\ExtensionFactory;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;
use ValueError;

final class CarveRenderer
{
    /**
     * @var string
     */
    public const OUTSIDE_ROOT = '[outside-root]';

    /**
     * @var array<string, string>
     */
    public const OPTIONS = [
        'raw_html' => 'rawHtml',
        'url_policy' => 'urlPolicy',
        'profile' => 'profile',
        'preset' => 'profile',
        'mode' => 'mode',
        'sections' => 'sections',
        'heading_ids' => 'headingIds',
        'source_lines' => 'sourceLines',
        'smart_typography' => 'smartTypography',
        'soft_break_mode' => 'softBreak',
        'renderers' => 'renderers',
        'roundtrip' => 'roundtrip',
        'id_prefix' => 'idPrefix',
    ];

    /**
     * C2-N-061: the include warnings one report lists; the others are counted.
     *
     * @var int
     */
    private const MAX_INCLUDE_WARNINGS = 100;

    private readonly ?IncludeResolver $includeResolver;

    private readonly ?string $includeRootReal;

    private readonly ?CacheInterface $activeCache;

    private readonly string $cacheSignature;

    /**
     * @var array<string, mixed>
     */
    private readonly array $arguments;

    /**
     * The definitions registered with the typed engine.
     *
     * @var list<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private readonly array $engineDefinitions;

    /**
     * The ordered render-view transforms.
     *
     * @var list<\MarkupCarve\Carve\Extension\DocumentTransform>
     */
    private readonly array $engineTransforms;

    private readonly Renderers $engineRenderers;

    private readonly int $engineHeadingShift;

    /**
     * @param bool $rawHtml
     * @param array<string, mixed> $urlPolicy
     * @param string|null $profile
     * @param string|null $includeRoot
     * @param \Psr\Log\LoggerInterface|null $logger
     * @param string $mode
     * @param bool $sections
     * @param string $headingIds
     * @param array<string, string> $symbols
     * @param bool $sourceLines
     * @param bool $smartTypography
     * @param array<string, string> $labels
     * @param array<mixed> $extensions
     * @param array<string> $diagrams
     * @param \MarkupCarve\Carve\Output\WriterRegistry|null $writers
     * @param \Symfony\Contracts\Cache\CacheInterface|null $cache
     * @param int|null $cacheTtl
     * @param string $cachePrefix
     * @param string|null $cacheVersion
     * @param string $softBreak
     * @param array<string, mixed> $renderers
     * @param bool $roundtrip Emit the carriers HTML import reads back, such as frontmatter in a `<template>`.
     * @param string $idPrefix Text before every id in the HTML and every link to one, so several texts can share a page.
     */
    public function __construct(
        private readonly bool $rawHtml = false,
        private readonly array $urlPolicy = [],
        private readonly ?string $profile = 'full',
        private readonly ?string $includeRoot = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly string $mode = 'interactive',
        private readonly bool $sections = true,
        private readonly string $headingIds = 'keep-case',
        private readonly array $symbols = [],
        private readonly bool $sourceLines = false,
        private readonly bool $smartTypography = true,
        private readonly array $labels = [],
        private readonly array $extensions = [],
        private readonly array $diagrams = [],
        private readonly ?WriterRegistry $writers = null,
        private readonly ?CacheInterface $cache = null,
        private readonly ?int $cacheTtl = null,
        private readonly string $cachePrefix = 'carve',
        private readonly ?string $cacheVersion = null,
        private readonly string $softBreak = 'newline',
        private readonly array $renderers = [],
        private readonly bool $roundtrip = false,
        private readonly string $idPrefix = '',
    ) {
        $this->arguments = get_defined_vars();
        if (preg_match('/[{}()\/\\\\@:]/', $cachePrefix) === 1) {
            throw new InvalidArgumentException('carve.cache.prefix contains a reserved character.');
        }
        if ($includeRoot === null) {
            $this->includeResolver = null;
            $this->includeRootReal = null;
        } else {
            try {
                $this->includeResolver = FileResolver::forRoot($includeRoot);
            } catch (Throwable $exception) {
                throw new InvalidArgumentException('carve.include_root: ' . $exception->getMessage(), 0, $exception);
            }
            $this->includeRootReal = rtrim((string)realpath($includeRoot), DIRECTORY_SEPARATOR);
        }
        foreach ($diagrams as $name) {
            if (!in_array($name, ExtensionFactory::TYPES, true)) {
                throw new InvalidArgumentException('Unknown Carve diagram: ' . $name);
            }
        }
        $diagramNames = $diagrams;
        $definitions = (new ExtensionFactory())->createAll(array_merge((new RendererVariantOptions($extensions, $renderers))->extensions(), $diagramNames));
        $standardRenderers = [];
        $headingShift = 0;
        foreach ($extensions as $extension) {
            $type = is_string($extension) || $extension instanceof Name ? $extension : (is_array($extension) ? ($extension['type'] ?? null) : null);
            if ($type instanceof Name) {
                $type = $type->value;
            }
            if ($type === 'table_of_contents') {
                $standardRenderers['carve.toc'] = 'standard';
            } elseif ($type === 'toc_placement') {
                $standardRenderers['carve.tocPlacement'] = 'standard';
            } elseif ($type === 'heading_levels' || $type === 'heading_level_shift') {
                $offset = is_array($extension) ? (int)($extension['offset'] ?? 1) : 1;
                $headingShift = min(5, $headingShift + max(0, min($offset, 5)));
            }
        }
        [$engineDefinitions, $engineTransforms] = self::orderedExtensions($definitions);
        $this->engineDefinitions = array_values($engineDefinitions);
        $this->engineTransforms = array_values($engineTransforms);
        $this->engineHeadingShift = $headingShift;
        $registeredRenderers = [];
        foreach (array_replace($standardRenderers, $renderers) as $name => $renderer) {
            if (is_array($renderer) && RendererVariantOptions::isVariant($name, $renderer)) {
                continue;
            }
            if ($renderer === 'standard') {
                $registeredRenderers[$name] = new StandardRenderer();
            } elseif ($renderer instanceof Closure) {
                $registeredRenderers[$name] = new TrustedRawRenderer(static function ($node, $host) use ($renderer): OutputNode {
                    $output = $renderer($node, $host);

                    return $output instanceof OutputNode ? $output : new Raw((string)$output);
                });
            } elseif ($renderer instanceof NodeRenderer) {
                $registeredRenderers[$name] = $renderer;
            } else {
                throw new InvalidArgumentException('Unsupported Carve renderer for ' . $name . '.');
            }
        }
        $this->engineRenderers = new Renderers($registeredRenderers);
        // Validate every value now, including those not used by a particular call.
        try {
            $this->renderEngine('', $this->options());
        } catch (CarveException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
        $cacheable = true;
        try {
            $extensionState = serialize([$extensions, $writers, $renderers]);
        } catch (Throwable) {
            $extensionState = self::identity([$extensions, $writers, $renderers, $this->engineDefinitions, $this->engineTransforms]);
            $cacheable = $cacheVersion !== null;
        }
        $this->activeCache = $cacheable ? $cache : null;
        $this->cacheSignature = hash('xxh3', serialize([
            Carve::class, InstalledVersions::getReference('markup-carve/carve-php'),
            InstalledVersions::isInstalled('markup-carve/symfony-carve') ? InstalledVersions::getReference('markup-carve/symfony-carve') : null,
            $rawHtml, $urlPolicy, $profile, $includeRoot, $mode, $sections,
            $headingIds, $symbols, $sourceLines, $smartTypography, $softBreak, $labels, $diagrams, $extensionState, $cacheVersion,
            $roundtrip, $idPrefix,
        ]));
    }

    /**
     * What a cache key can tell about a value that holds a closure: every part that serializes, and the class name of
     * the rest, which `cache.version` covers.
     */
    private static function identity(mixed $value): mixed
    {
        try {
            return serialize($value);
        } catch (Throwable) {
        }
        if (is_array($value)) {
            return array_map(self::identity(...), $value);
        }
        if ($value instanceof ExtensionDefinition || $value instanceof DocumentTransform) {
            return [$value::class, array_map(self::identity(...), get_object_vars($value))];
        }

        return is_object($value) ? $value::class : get_debug_type($value);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): self
    {
        if ($options === []) {
            return $this;
        }
        $arguments = $this->arguments;
        foreach ($options as $key => $value) {
            if (!isset(self::OPTIONS[$key])) {
                throw new InvalidArgumentException(sprintf('Unknown Carve render option "%s".', $key));
            }
            $arguments[self::OPTIONS[$key]] = $value;
        }

        try {
            return new self(...$arguments);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Invalid Carve render options: ' . $exception->getMessage(), 0, $exception);
        }
    }

    public function getIncludeRoot(): ?string
    {
        return $this->includeRootReal;
    }

    public function render(string $carve): string
    {
        return $this->cached('render', hash('xxh3', $carve), fn (): string => $this->renderEngine($carve, $this->options()));
    }

    public function renderResult(string $carve): RenderedCarve
    {
        return $this->cached('result', hash('xxh3', $carve), function () use ($carve): RenderedCarve {
            $tree = $this->parse($carve);
            $view = null;
            $html = $this->renderEngineResult($tree, $this->options(), $view)->html;
            $toc = [];
            $frontmatter = null;
            $this->collectMetadata($view ?? $tree, $toc, $frontmatter);
            if (in_array($this->profile, ['comment', 'minimal'], true)) {
                // C2-H-160: these profiles write every heading as plain text, so no entry would have a target.
                $toc = [];
            }

            return new RenderedCarve($carve, $html, $toc, $frontmatter);
        });
    }

    public function renderText(string $carve): string
    {
        return $this->writeTarget('text', $carve);
    }

    public function renderMarkdown(string $carve): string
    {
        return $this->writeTarget('markdown', $carve);
    }

    public function renderAnsi(string $carve): string
    {
        return $this->writeTarget('ansi', $carve);
    }

    public function parse(string $carve): Document
    {
        return Carve::parse($carve, $this->parseOptions());
    }

    public function renderFile(string $path): string
    {
        return $this->renderFileWithReport($path)['value'];
    }

    public function renderFileAs(string $path, string $format = 'html'): string
    {
        if (!in_array($format, ['html', 'text', 'markdown', 'ansi'], true)) {
            throw new InvalidArgumentException(sprintf('Unknown Carve output format "%s". Use html, text, markdown or ansi.', $format));
        }
        if ($format === 'html') {
            return $this->renderFile($path);
        }
        [$sourcePath, $source] = $this->readFile($path);

        return $this->writeTarget($format, $source, $sourcePath);
    }

    /**
     * @throws \RuntimeException
     *
     * @return array{value: string, warnings: array<mixed>, dependencies: array<mixed>, suppressedWarnings: int}
     */
    public function renderFileWithReport(string $path): array
    {
        [$sourcePath, $source] = $this->readFile($path);
        if ($this->includeRootReal === null) {
            return ['value' => $this->render($source), 'warnings' => [], 'dependencies' => [], 'suppressedWarnings' => 0];
        }
        if ($this->includeResolver === null) {
            throw new RuntimeException('Carve include resolver is unavailable.');
        }
        $key = hash('xxh3', serialize([$sourcePath, hash('xxh3', $source)]));
        $compute = function () use ($sourcePath, $source): array {
            $includes = new Includes($this->includeResolver, $this->entryIdentity($sourcePath));
            $options = $this->options($includes, PHP_INT_MAX);
            $result = $this->renderEngineResult($source, $options);
            $deps = Carve::includeDependencies($source, $this->parseOptions($includes));
            $unresolved = array_values(array_filter($result->diagnostics, static fn (Diagnostic $d): bool => $d->code->value === 'include-unresolved'));
            $warnings = [];
            $positions = [];
            foreach (array_slice($unresolved, 0, self::MAX_INCLUDE_WARNINGS) as $diagnostic) {
                $warnings[] = $this->warning($diagnostic, $sourcePath, $source, $positions);
            }
            $dependencies = [];
            $targets = [];
            foreach ($deps as $dependency) {
                if (!$dependency->read && preg_match('~^[A-Za-z][A-Za-z0-9+.-]*:~', $dependency->path) === 1) {
                    // The resolver refuses a path with a scheme without looking for a file, so there is none to watch.
                    $dependencies[] = ['path' => $dependency->path, 'resolved' => false];

                    continue;
                }
                $target = $this->dependencyTarget($dependency);
                $targets[] = $target;
                $path = $this->containedIdentity($this->canonicalInRoot($target) ?? $target);
                $dependencies[] = ['path' => $path ?? self::OUTSIDE_ROOT, 'resolved' => $dependency->read];
            }
            $suppressed = count($unresolved) - count($warnings);
            $report = ['value' => $result->html, 'warnings' => $warnings, 'dependencies' => $dependencies, 'suppressedWarnings' => $suppressed];

            return ['report' => $report, 'states' => $this->dependencyStates($targets)];
        };
        $entry = $this->cached('file', $key, $compute);
        if ($this->activeCache !== null && $entry['states'] !== $this->dependencyStates(array_keys($entry['states']))) {
            $this->activeCache->delete($this->cacheKey('file', $key));
            $entry = $this->cached('file', $key, $compute);
        }
        foreach ($entry['report']['warnings'] as $warning) {
            $this->logger?->warning('Carve include warning: {message}', $warning);
        }

        return $entry['report'];
    }

    /**
     * The root-relative path of an entry file, spelled as the resolver spells an included one, so a cycle is seen.
     */
    private function entryIdentity(string $sourcePath): string
    {
        return substr($sourcePath, strlen((string)$this->includeRootReal) + 1);
    }

    /**
     * The path the resolver tried, before `..` and links are resolved.
     */
    private function dependencyTarget(IncludeDependency $dependency): string
    {
        if ($dependency->file !== null) {
            return $this->includeRootReal . '/' . $dependency->file;
        }
        if (str_starts_with($dependency->path, '/')) {
            return $dependency->path;
        }
        $directory = $dependency->from === null || !str_contains($dependency->from, '/') ? '' : '/' . dirname($dependency->from);

        return $this->includeRootReal . $directory . '/' . $dependency->path;
    }

    /**
     * The path a target has, or would have once it exists, when that is inside the include root (C2-N-012): links are
     * resolved in the part that exists, and the names behind it are applied to the result.
     */
    private function canonicalInRoot(string $target): ?string
    {
        $missing = [];
        $existing = $target;
        while (!file_exists($existing) && !is_link($existing)) {
            $parent = dirname($existing);
            if ($parent === $existing) {
                return null;
            }
            $missing[] = basename($existing);
            $existing = $parent;
        }
        $canonical = realpath($existing);
        if ($canonical === false) {
            return null;
        }
        foreach (array_reverse($missing) as $name) {
            $canonical = match ($name) {
                '.' => $canonical,
                '..' => dirname($canonical),
                default => rtrim($canonical, '/') . '/' . $name,
            };
        }

        return str_starts_with($canonical, $this->includeRootReal . '/') ? $canonical : null;
    }

    /**
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $diagnostic
     * @param string $sourcePath
     * @param string $source
     * @param array<string, \MarkupCarve\SymfonyCarve\SourcePositions> $positions The files read for earlier warnings.
     *
     * @return array{rule: string, message: string, file: string|null, line: int, column: int}
     */
    private function warning(Diagnostic $diagnostic, string $sourcePath, string $source, array &$positions): array
    {
        $entry = $this->entryIdentity($sourcePath);
        $file = $diagnostic->file ?? $entry;
        $positions[$file] ??= new SourcePositions(
            $file === $entry ? $source : (string)@file_get_contents($this->includeRootReal . '/' . $file),
        );
        [$line, $column] = $positions[$file]->at($diagnostic->range->startOffset ?? 0);

        return [
            'rule' => $diagnostic->code->value,
            'message' => $diagnostic->message,
            'file' => $this->containedIdentity($file),
            'line' => $line,
            'column' => $column,
        ];
    }

    private function writeTarget(string $target, string $source, ?string $path = null): string
    {
        $registry = $this->writers ?? Carve::writers();
        $writerTarget = $target === 'text' && !$registry->has('text') ? 'plain' : $target;
        if (!$registry->has($writerTarget)) {
            throw new RuntimeException(sprintf('Carve %s writer not available yet.', $target));
        }
        $includes = $path !== null && $this->includeResolver !== null
            ? new Includes($this->includeResolver, $this->entryIdentity($path)) : null;
        $writerOptions = $writerTarget === $target && !in_array($target, ['markdown', 'plain', 'ansi'], true)
            ? $this->options($includes)
            : new Options(
                extensions: $this->engineDefinitions,
                profile: RenderProfile::from($this->profile ?? 'full'),
                smartTypography: $this->smartTypography,
                urlPolicy: $this->typedUrlPolicy(),
                headingShift: $target === 'markdown' ? $this->engineHeadingShift : OptionDefault::Unset,
                roundtrip: $target === 'markdown' ? $this->roundtrip : OptionDefault::Unset,
            );

        return Carve::writeTo($writerTarget, Carve::parse($source, $this->parseOptions($includes)), $writerOptions, $registry);
    }

    private function renderEngine(Document|string $source, Options $options): string
    {
        return $this->renderEngineResult($source, $options)->html;
    }

    /**
     * @throws \MarkupCarve\Carve\CarveRenderError
     */
    private function renderEngineResult(Document|string $source, Options $options, ?Document &$view = null): RenderResult
    {
        $transforms = $this->engineTransforms;
        $transforms[] = new DocumentTransform('symfony.metadata', static function (Document $renderView) use (&$view): Document {
            $view = $renderView;

            return $renderView;
        });
        $result = Carve::renderWithDocumentTransforms($source, $transforms, $options);
        if ($options->strictLosses) {
            $losses = array_values(array_filter($result->diagnostics, static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss));
            if ($losses !== []) {
                throw new CarveRenderError($losses);
            }
        }

        return $result;
    }

    /**
     * @param array<mixed> $extensions
     *
     * @return array{array<\MarkupCarve\Carve\Extension\ExtensionDefinition>, array<\MarkupCarve\Carve\Extension\DocumentTransform>}
     */
    private static function orderedExtensions(array $extensions): array
    {
        $definitions = [];
        $transforms = [];
        foreach ($extensions as $extension) {
            $entries = $extension instanceof ExtensionProvider ? $extension->definitions() : [$extension];
            foreach ($entries as $entry) {
                if (!$entry instanceof ExtensionDefinition) {
                    continue;
                }
                if ($entry->documentTransform !== null) {
                    $transforms[] = new DocumentTransform($entry->name, $entry->documentTransform);
                    $entry = new ExtensionDefinition($entry->name, $entry->version, $entry->slots, $entry->matcher, $entry->parent, $entry->transform, $entry->renderer, $entry->buildTimeRenderer, $entry->semanticKeys, $entry->quotes, null, $entry->exporters, trustedRaw: $entry->trustedRaw);
                }
                $definitions[] = $entry;
            }
            if ($extension instanceof Bundle) {
                array_push($transforms, ...$extension->transforms());
            }
        }

        return [$definitions, $transforms];
    }

    private function options(?Includes $includes = null, OptionDefault|int $maxLosses = OptionDefault::Unset): Options
    {
        try {
            $profile = RenderProfile::from($this->profile ?? 'full');
            $mode = RenderMode::from($this->mode);
            $headingIds = HeadingIds::from($this->headingIds);
            $softBreak = SoftBreak::from($this->softBreak);
        } catch (ValueError $exception) {
            throw new InvalidArgumentException('Invalid Carve render option: ' . $exception->getMessage(), 0, $exception);
        }

        return new Options(
            rawHtml: $this->rawHtml,
            profile: $profile,
            mode: $mode,
            sections: $this->sections,
            headingIds: $headingIds,
            headingShift: $this->engineHeadingShift,
            maxLosses: $maxLosses,
            symbols: $this->symbols,
            sourceLines: $this->sourceLines,
            smartTypography: $this->smartTypography,
            softBreak: $softBreak,
            labels: $this->typedLabels(),
            extensions: $this->engineDefinitions,
            renderers: $this->engineRenderers,
            urlPolicy: $this->typedUrlPolicy(),
            includes: $includes,
            roundtrip: $this->roundtrip,
            idPrefix: $this->idPrefix,
        );
    }

    private function parseOptions(?Includes $includes = null): Options
    {
        try {
            $headingIds = HeadingIds::from($this->headingIds);
        } catch (ValueError $exception) {
            throw new InvalidArgumentException('Invalid Carve headingIds option: ' . $exception->getMessage(), 0, $exception);
        }

        return new Options(extensions: $this->engineDefinitions, headingIds: $headingIds, includes: $includes);
    }

    private function typedLabels(): Labels
    {
        $core = [];
        $extensions = [];
        foreach ($this->labels as $key => $value) {
            if (str_contains($key, '.')) {
                $extensions[$key] = $value;
            } else {
                $field = match ($key) {
                    'note', 'tip', 'warning', 'danger', 'info', 'success', 'example', 'quote' => 'admonition' . ucfirst($key),
                    default => $key,
                };
                $core[$field] = $value;
            }
        }

        return new Labels(...$core, extensions: $extensions);
    }

    private function typedUrlPolicy(): UrlPolicy
    {
        foreach (array_keys($this->urlPolicy) as $key) {
            if ($key !== 'allow' && $key !== 'deny') {
                throw new InvalidArgumentException('Unknown Carve URL policy key: ' . $key);
            }
        }

        return new UrlPolicy($this->urlSchemes('allow'), $this->urlSchemes('deny'));
    }

    /**
     * The configured URL schemes on one side of the policy.
     *
     * @throws \InvalidArgumentException
     *
     * @return list<string>|null
     */
    private function urlSchemes(string $key): ?array
    {
        $values = $this->urlPolicy[$key] ?? null;
        if ($values === null) {
            return null;
        }
        if (!is_array($values)) {
            throw new InvalidArgumentException('Carve URL schemes must be a list.');
        }
        $schemes = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('Carve URL schemes must be strings.');
            }
            $schemes[] = $value;
        }

        return $schemes;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param list<array{level: int, text: string, html: string, id: string}> $toc
     * @param array{format: string, content: string}|null $frontmatter
     */
    private function collectMetadata(Document $tree, array &$toc, ?array &$frontmatter): void
    {
        $walker = new NodeWalker($tree);
        $this->collectNodeMetadata($tree, $walker, $toc, $frontmatter);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeWalker $walker
     * @param list<array{level: int, text: string, html: string, id: string}> $toc
     * @param array{format: string, content: string}|null $frontmatter
     */
    private function collectNodeMetadata(TypedNode $node, NodeWalker $walker, array &$toc, ?array &$frontmatter): void
    {
        if ($node instanceof Frontmatter) {
            $frontmatter = ['format' => $node->format, 'content' => $node->value];
        } elseif ($node instanceof Heading) {
            $text = trim($this->plainText($node));
            $id = ($node->attrs === null ? null : $node->attrs->id) ?? $node->generatedId ?? '';
            $toc[] = [
                'level' => $node->level,
                'text' => $text,
                'html' => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'id' => $id === '' ? '' : $this->idPrefix . $id,
            ];
        }
        if ($node instanceof BlockExtension && $node->slots !== null && $node->slots->items !== []) {
            foreach ($node->slots->items as $slot) {
                foreach ($slot as $child) {
                    $this->collectNodeMetadata($child, $walker, $toc, $frontmatter);
                }
            }

            return;
        }
        $children = $node instanceof BlockExtension && $node->children !== [] ? $node->children : $walker->children($node);
        foreach ($children as $child) {
            if ($child instanceof TypedNode) {
                $this->collectNodeMetadata($child, $walker, $toc, $frontmatter);
            }
        }
    }

    private function plainText(TypedNode $node): string
    {
        // C2-H-143: a note is not part of the heading text.
        if ($node instanceof InlineFootnote) {
            return '';
        }
        // The transform marks its anchor and the references it froze under one key; only the anchor has no text.
        $permalink = $node instanceof Attributed ? $node->nodeData()->items['carve.headingPermalinks'] ?? null : null;
        if ($permalink instanceof JsonValue && $permalink->json === '"chrome"') {
            return '';
        }
        $children = $node instanceof InlineExtension
            ? ($node->children !== [] ? $node->children : ($node->fallback ?? []))
            : (new NodeWalker($node))->children($node);
        if ($children === []) {
            return $this->leafText($node);
        }
        $text = '';
        foreach ($children as $item) {
            if ($item instanceof TypedNode) {
                $text .= $this->plainText($item);
            }
        }

        return $text;
    }

    private function leafText(TypedNode $node): string
    {
        return match (true) {
            $node instanceof Text, $node instanceof Code, $node instanceof LiteralInline, $node instanceof Math => $node->value,
            $node instanceof Image => $node->alt ?? '',
            $node instanceof SmartPunctuation => $this->smartTypography ? $node->glyph : $node->source,
            $node instanceof Symbol => $this->symbols[$node->name] ?? ':' . $node->name . ':',
            $node instanceof Mention => $node->label ?? '@' . $node->target,
            $node instanceof Tag => '#' . $node->name,
            $node instanceof NonBreakingSpace => "\u{00A0}",
            $node instanceof SoftBreakNode, $node instanceof HardBreakNode => ' ',
            $node instanceof Autolink => $node->text ?? $node->href,
            $node instanceof Abbreviation => $node->key,
            $node instanceof CaptionNumber => (string)($node->n ?? ''),
            default => '',
        };
    }

    /**
     * @template T
     *
     * @param string $kind
     * @param string $key
     * @param \Closure(): T $compute
     *
     * @return T
     */
    private function cached(string $kind, string $key, Closure $compute): mixed
    {
        if ($this->activeCache === null) {
            return $compute();
        }

        return $this->activeCache->get($this->cacheKey($kind, $key), function (ItemInterface $item) use ($compute): mixed {
            if ($this->cacheTtl !== null) {
                $item->expiresAfter($this->cacheTtl);
            }

            return $compute();
        });
    }

    private function cacheKey(string $kind, string $key): string
    {
        return $this->cachePrefix . '.' . $kind . '.' . $this->cacheSignature . '.' . $key;
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @return array{string, string}
     */
    private function readFile(string $path): array
    {
        $sourcePath = realpath($path);
        if ($sourcePath === false || !is_file($sourcePath)) {
            throw new InvalidArgumentException(sprintf('Carve source is not a readable file: %s', $path));
        }
        $source = @file_get_contents($sourcePath);
        if ($source === false) {
            throw new InvalidArgumentException(sprintf('Carve source is not readable: %s', $path));
        }
        $root = $this->includeRootReal;
        if ($root !== null && $sourcePath !== $root && !str_starts_with($sourcePath, $root . DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException('Carve source must be inside carve.include_root.');
        }

        return [$sourcePath, $source];
    }

    /**
     * @param array<string> $targets
     *
     * @return array<string, array{string|null, string|null}>
     */
    private function dependencyStates(array $targets): array
    {
        $states = [];
        foreach ($targets as $target) {
            $path = $this->canonicalInRoot($target);
            $states[$target] = [$path, $path !== null && is_file($path) ? (hash_file('xxh3', $path) ?: null) : null];
        }

        return $states;
    }

    private function containedIdentity(?string $identity): ?string
    {
        $root = $this->includeRootReal;
        if ($identity === null || $root === null) {
            return $identity;
        }
        if ($identity === $root) {
            return '.';
        }
        if (str_starts_with($identity, $root . DIRECTORY_SEPARATOR)) {
            $identity = substr($identity, strlen($root) + 1);
        } elseif (str_starts_with($identity, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $identity) === 1) {
            return self::OUTSIDE_ROOT;
        }
        $identity = str_replace('\\', '/', $identity);

        return in_array('..', explode('/', $identity), true) ? self::OUTSIDE_ROOT : $identity;
    }
}
