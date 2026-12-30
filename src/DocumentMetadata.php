<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\Position;

/**
 * The headings and the frontmatter of one rendered document. The tree says which references have a target; their text,
 * which the renderer builds by rules of its own, is read from the page.
 *
 * @internal
 */
final class DocumentMetadata
{
    /**
     * @var list<array{level: int, text: string, html: string, id: string}>
     */
    private array $toc = [];

    /**
     * @var array{format: string, content: string}|null
     */
    private ?array $frontmatter = null;

    /**
     * C2-H-201: the bytes that references may add when their text is not read from the page.
     *
     * @var int
     */
    private const MAX_DERIVED_BYTES = 1_000_000;

    private readonly NodeWalker $walker;

    /**
     * The headings in tree order, and the footnote that holds them.
     *
     * @var list<array{\MarkupCarve\Carve\Ast\Node\Heading, \MarkupCarve\Carve\Ast\Node\Footnote|null}>
     */
    private array $found = [];

    /**
     * The first heading of each id among those the page shows.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $headings = [];

    /**
     * The first footnote of each key.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private array $notes = [];

    /**
     * The footnotes the body refers to, directly or through another one, by object id.
     *
     * @var array<int, true>|null
     */
    private ?array $reachedNotes = null;

    /**
     * @var array<string, string>
     */
    private array $targetTexts = [];

    private int $derivedBytes = 0;

    /**
     * The inner HTML of the headings on the page by id, null for an id that several headings carry.
     *
     * @var array<string, string|null>|null
     */
    private ?array $pageHeadings = null;

    /**
     * @var array<string, true>|null
     */
    private ?array $pageIds = null;

    private string $headingId = '';

    /**
     * The texts of the links to each fragment in the heading being read, in order; null until a reference needs them.
     *
     * @var array<string, list<string>>|null
     */
    private ?array $linkTexts = null;

    /**
     * How many of these links the nodes read so far account for.
     *
     * @var array<string, int>
     */
    private array $linksRead = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $view The tree the page was rendered from.
     * @param string $source
     * @param string $html
     * @param bool $rawHtml
     * @param bool $headingIds Whether the renderer gives headings an id.
     * @param bool $smartTypography
     * @param array<string, string> $symbols
     * @param string $idPrefix
     */
    public function __construct(
        private readonly Document $view,
        private readonly string $source,
        private readonly string $html,
        private readonly bool $rawHtml,
        private readonly bool $headingIds,
        private readonly bool $smartTypography,
        private readonly array $symbols,
        private readonly string $idPrefix,
    ) {
        $this->walker = new NodeWalker($view);
        $this->collect($view, null);
        $shown = [];
        foreach ($this->found as [$heading, $note]) {
            $id = self::idOf($heading);
            if ($note !== null && !$this->isShown($note, $id)) {
                continue;
            }
            $shown[] = $heading;
            if ($id !== null) {
                $this->headings[$id] ??= $heading;
            }
        }
        foreach ($shown as $heading) {
            $this->addHeading($heading);
        }
    }

    /**
     * @return list<array{level: int, text: string, html: string, id: string}>
     */
    public function toc(): array
    {
        return $this->toc;
    }

    /**
     * @return array{format: string, content: string}|null
     */
    public function frontmatter(): ?array
    {
        return $this->frontmatter;
    }

    private static function idOf(Heading $heading): ?string
    {
        return $heading->attrs->id ?? $heading->generatedId;
    }

    private function collect(Node $node, ?Footnote $note): void
    {
        if ($node instanceof Heading) {
            $this->found[] = [$node, $note];

            return;
        }
        if ($node instanceof Frontmatter) {
            $this->frontmatter = ['format' => $node->format, 'content' => $node->value];
        } elseif ($node instanceof Footnote) {
            $this->notes[self::noteKey($node)] ??= $node;
            $note = $node;
        }
        foreach ($this->shownChildren($node) as $child) {
            if ($child instanceof Node) {
                $this->collect($child, $note);
            }
        }
    }

    /**
     * The page leaves out a footnote that nothing refers to. An extension can change the id after the tree was read.
     */
    private function isShown(Footnote $note, ?string $id): bool
    {
        return !$this->headingIds || isset($this->pageIds()[$id === null ? '' : $this->idPrefix . $id]) || $this->isReached($note);
    }

    private function addHeading(Heading $heading): void
    {
        $id = self::idOf($heading);
        $id = $id === null ? '' : $this->idPrefix . $id;
        $this->headingId = $id;
        $this->linkTexts = null;
        $this->linksRead = [];
        $text = trim($this->plainText($heading));
        $this->toc[] = [
            'level' => $heading->level,
            'text' => $text,
            'html' => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'id' => $id,
        ];
    }

    /**
     * The children the page shows: an extension holds its content in its slots and once more in its fallback.
     *
     * @return array<mixed>
     */
    private function shownChildren(Node $node): array
    {
        if ($node instanceof BlockExtension && $node->slots !== null && $node->slots->items !== []) {
            return array_merge(...array_values($node->slots->items));
        }

        return $node instanceof BlockExtension && $node->children !== [] ? $node->children : $this->walker->children($node);
    }

    private static function noteKey(Footnote|FootnoteRef $node): string
    {
        return $node->namespace . "\0" . $node->key;
    }

    private function isReached(Footnote $note): bool
    {
        if ($this->reachedNotes === null) {
            $this->reachedNotes = [];
            $pending = [$this->view];
            while ($pending !== []) {
                $node = array_pop($pending);
                if ($node instanceof SnippetDefinition || ($node instanceof Footnote && !isset($this->reachedNotes[spl_object_id($node)]))) {
                    continue;
                }
                $target = $node instanceof FootnoteRef ? $this->notes[self::noteKey($node)] ?? null : null;
                if ($target !== null && !isset($this->reachedNotes[spl_object_id($target)])) {
                    $this->reachedNotes[spl_object_id($target)] = true;
                    $pending[] = $target;
                }
                foreach ($this->shownChildren($node) as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            }
        }

        return isset($this->reachedNotes[spl_object_id($note)]);
    }

    /**
     * @return array<string, true>
     */
    private function pageIds(): array
    {
        if ($this->pageIds === null) {
            preg_match_all('~<[a-z][^<>]*\sid="([^"]*)"~i', $this->html, $matches);
            $this->pageIds = array_fill_keys(array_map(self::decode(...), $matches[1]), true);
        }

        return $this->pageIds;
    }

    private function headingHtml(string $id): string
    {
        $this->pageHeadings ??= $this->readHeadings();

        return $this->pageHeadings[$id] ?? '';
    }

    /**
     * @return array<string, string|null>
     */
    private function readHeadings(): array
    {
        $pattern = '~(?:<section\b[^<>]*\sid="(?<section>[^"]*)"[^<>]*>\s*+)?<h(?<level>[1-6])\b(?:[^<>]*\sid="(?<own>[^"]*)")?[^<>]*>~';
        preg_match_all($pattern, $this->html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $headings = [];
        $closes = [];
        foreach ($matches as $match) {
            $level = $match['level'][0];
            $start = $match[0][1] + strlen($match[0][0]);
            // Kept per level, so that raw HTML without closing tags is not searched again for each heading.
            if (!isset($closes[$level]) || $closes[$level] < $start) {
                $closes[$level] = strpos($this->html, '</h' . $level . '>', $start);
                if ($closes[$level] === false) {
                    $closes[$level] = PHP_INT_MAX;
                }
            }
            $own = $match['own'][0] ?? '';
            $id = self::decode($own !== '' ? $own : $match['section'][0]);
            if ($id === '') {
                continue;
            }
            $known = array_key_exists($id, $headings);
            $headings[$id] = $known || $closes[$level] === PHP_INT_MAX ? null : substr($this->html, $start, $closes[$level] - $start);
        }

        return $headings;
    }

    /**
     * The text the renderer gave the next link to a fragment, or null when the page shows no such link in the heading.
     */
    private function nextLinkText(string $fragment): ?string
    {
        if ($this->linkTexts === null) {
            $this->linkTexts = [];
            $html = $this->headingId === '' ? '' : $this->headingHtml($this->headingId);
            preg_match_all('~<a\b(?=[^<>]*+>)[^<>]*\shref="#([^"]*)"[^<>]*>([^<]*+(?:<(?!/a>)[^<]*+)*+)</a>~', $html, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $target, $inner]) {
                $this->linkTexts[self::decode($target)][] = self::textOf($inner);
            }
        }
        $at = $this->linksRead[$fragment] ?? 0;
        $this->linksRead[$fragment] = $at + 1;

        return $this->linkTexts[$fragment][$at] ?? null;
    }

    /**
     * Counts a link of the author, so that a cross-reference to the same target takes the next one.
     */
    private function skipLinks(Link|RawInline $node): void
    {
        if ($node instanceof Link) {
            if (str_starts_with($node->href ?? '', '#')) {
                $fragment = $this->idPrefix . substr((string)$node->href, 1);
                $this->linksRead[$fragment] = ($this->linksRead[$fragment] ?? 0) + 1;
            }

            return;
        }
        if (!$this->rawHtml || $node->format !== 'html') {
            return;
        }
        preg_match_all('~<a\b[^<>]*\shref="#([^"]*)"~', $node->value, $matches);
        foreach ($matches[1] as $target) {
            $fragment = self::decode($target);
            $this->linksRead[$fragment] = ($this->linksRead[$fragment] ?? 0) + 1;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Xref $reference
     * @param bool $linked Whether an outer link holds the reference, which then has no link of its own.
     */
    private function referenceText(Xref $reference, bool $linked): string
    {
        $target = $reference->href === null ? $reference->key : substr($reference->href, 1);
        // A transform can give a heading its id, or take it away, after the reference was read.
        if ($reference->href === null && !isset($this->headings[$target])) {
            return $this->literalText($reference->pos);
        }
        $text = $linked ? null : $this->nextLinkText($this->idPrefix . $target);
        if ($text !== null) {
            return $text;
        }
        if (!isset($this->headings[$target])) {
            return $linked || $this->headingHtml($this->headingId) === '' ? '' : $this->literalText($reference->pos);
        }
        $this->targetTexts[$target] ??= $this->plainText($this->headings[$target], true);
        $this->derivedBytes += strlen($this->targetTexts[$target]);

        return $this->derivedBytes > self::MAX_DERIVED_BYTES ? $target : $this->targetTexts[$target];
    }

    /**
     * The source of a reference without a target, which the page shows as it was written.
     */
    private function literalText(?Position $position): string
    {
        if ($position === null) {
            return '';
        }

        return str_replace("\0", "\u{FFFD}", substr($this->source, $position->startOffset, $position->endOffset - $position->startOffset));
    }

    /**
     * The text of inline HTML as an entry shows it: an image gives its alternative text, math its source.
     */
    private static function textOf(string $html): string
    {
        $image = '~<img\b((?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+)>~';
        $html = (string)preg_replace_callback(
            $image,
            static fn (array $tag): string => preg_match('~\salt="([^"]*)"~', $tag[1], $alt) === 1 ? $alt[1] : '',
            $html,
        );
        $math = '~(<span class="math [^<>]*\srole="math"[^<>]*>)\\\\[(\[]([^<]*)\\\\[)\]](?=</span>)~';
        $html = (string)preg_replace($math, '$1$2', $html);

        return self::decode(strip_tags($html));
    }

    private static function decode(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $isTarget Whether this is the text a reference takes from its heading, which holds no other reference.
     * @param bool $linked
     */
    private function plainText(Node $node, bool $isTarget = false, bool $linked = false): string
    {
        // C2-H-143: a note is not part of the heading text.
        if ($node instanceof InlineFootnote) {
            return '';
        }
        if ($node instanceof Xref) {
            return $isTarget ? '' : $this->referenceText($node, $linked);
        }
        if ($node instanceof FootnoteRef) {
            return $isTarget || isset($this->notes[self::noteKey($node)]) ? '' : $this->literalText($node->pos);
        }
        if (!$isTarget && !$linked && $node instanceof Link && self::isFrozenReference($node)) {
            $text = $this->nextLinkText($this->idPrefix . substr((string)$node->href, 1));
            if ($text !== null) {
                return $text;
            }
        } elseif (!$isTarget && ($node instanceof Link || $node instanceof RawInline)) {
            $this->skipLinks($node);
        }
        $linked = $linked || $node instanceof Link;
        // The transform marks its anchor and the references it froze under one key; only the anchor has no text.
        $permalink = $node instanceof Attributed ? $node->nodeData()->items['carve.headingPermalinks'] ?? null : null;
        if ($permalink instanceof JsonValue && $permalink->json === '"chrome"') {
            return '';
        }
        $children = $node instanceof InlineExtension
            ? ($node->children !== [] ? $node->children : ($node->fallback ?? []))
            : $this->walker->children($node);
        if ($children === []) {
            return $this->leafText($node);
        }
        $text = '';
        foreach ($children as $item) {
            if ($item instanceof Node) {
                $text .= $this->plainText($item, $isTarget, $linked);
            }
        }

        return $text;
    }

    /**
     * Whether an extension put this link in place of a cross-reference, with the text of its heading.
     */
    private static function isFrozenReference(Link $link): bool
    {
        foreach ($link->nodeData()->items ?? [] as $value) {
            if ($value instanceof JsonValue && str_starts_with($value->json, '"heading-xref:')) {
                return true;
            }
        }

        return false;
    }

    private function leafText(Node $node): string
    {
        return match (true) {
            $node instanceof Text, $node instanceof Code, $node instanceof LiteralInline, $node instanceof Math => $node->value,
            $node instanceof Image => $node->alt ?? '',
            $node instanceof SmartPunctuation => $this->smartTypography ? $node->glyph : $node->source,
            $node instanceof Symbol => $this->symbols[$node->name] ?? ':' . $node->name . ':',
            $node instanceof Mention => $node->label ?? '@' . $node->target,
            $node instanceof Tag => '#' . $node->name,
            $node instanceof NonBreakingSpace => "\u{00A0}",
            $node instanceof SoftBreak, $node instanceof HardBreak => ' ',
            $node instanceof Autolink => $node->text ?? $node->href,
            $node instanceof Abbreviation => $node->key,
            $node instanceof CaptionNumber => (string)($node->n ?? ''),
            default => '',
        };
    }
}
