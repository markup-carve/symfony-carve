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
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\Position;

/**
 * The headings and the frontmatter of one rendered document. What only the renderer decides, such as the text of a
 * cross-reference or which footnotes are shown, is read from the page.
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

    private readonly NodeWalker $walker;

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

    /**
     * The inner HTML of the heading being read.
     */
    private string $headingHtml = '';

    /**
     * The texts of the links to each fragment in the heading being read, in order.
     *
     * @var array<string, list<string>>|null
     */
    private ?array $linkTexts = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $view The tree the page was rendered from.
     * @param string $source
     * @param string $html
     * @param bool $headingIds Whether the renderer gives headings an id.
     * @param bool $smartTypography
     * @param array<string, string> $symbols
     * @param string $idPrefix
     */
    public function __construct(
        Document $view,
        private readonly string $source,
        private readonly string $html,
        private readonly bool $headingIds,
        private readonly bool $smartTypography,
        private readonly array $symbols,
        private readonly string $idPrefix,
    ) {
        $this->walker = new NodeWalker($view);
        $this->collect($view, false);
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

    private function collect(Node $node, bool $inNote): void
    {
        $inNote = $inNote || $node instanceof Footnote;
        if ($node instanceof Frontmatter) {
            $this->frontmatter = ['format' => $node->format, 'content' => $node->value];
        } elseif ($node instanceof Heading) {
            $this->addHeading($node, $inNote);
        }
        foreach ($this->shownChildren($node) as $child) {
            if ($child instanceof Node) {
                $this->collect($child, $inNote);
            }
        }
    }

    private function addHeading(Heading $heading, bool $inNote): void
    {
        $id = $heading->attrs->id ?? $heading->generatedId;
        $id = $id === null ? '' : $this->idPrefix . $id;
        // The page leaves out a footnote that nothing refers to.
        if ($inNote && $this->headingIds && !isset($this->pageIds()[$id])) {
            return;
        }
        $this->headingHtml = '';
        $this->linkTexts = null;
        $text = trim($this->plainText($heading, $id));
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
        if ($this->pageHeadings === null) {
            $this->pageHeadings = [];
            $pattern = '~(?:<section\b[^<>]*\sid="(?<section>[^"]*)"[^<>]*>\s*)?<h(?<level>[1-6])\b(?:[^<>]*\sid="(?<own>[^"]*)")?[^<>]*>(?<inner>.*?)</h\k<level>>~s';
            preg_match_all($pattern, $this->html, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $key = self::decode($match['own'] !== '' ? $match['own'] : $match['section']);
                $this->pageHeadings[$key] = array_key_exists($key, $this->pageHeadings) ? null : $match['inner'];
            }
        }

        return $this->pageHeadings[$id] ?? '';
    }

    /**
     * Reads the links of a heading from the page, before the first reference in it is resolved.
     */
    private function readLinks(string $id): void
    {
        if ($this->linkTexts !== null) {
            return;
        }
        $this->linkTexts = [];
        $this->headingHtml = $id === '' ? '' : $this->headingHtml($id);
        preg_match_all('~<a\b[^<>]*\shref="#([^"]*)"[^<>]*>(.*?)</a>~s', $this->headingHtml, $matches, PREG_SET_ORDER);
        foreach ($matches as [, $target, $inner]) {
            $this->linkTexts[self::decode($target)][] = self::decode(strip_tags($inner));
        }
    }

    /**
     * The text the renderer gave the next link to a fragment, or null when the heading has none.
     */
    private function nextLinkText(string $fragment, string $id): ?string
    {
        $this->readLinks($id);
        if (!isset($this->linkTexts[$fragment])) {
            return null;
        }

        return array_shift($this->linkTexts[$fragment]);
    }

    private function crossReferenceText(Xref $reference, string $id): string
    {
        if ($reference->href !== null) {
            return $this->nextLinkText($this->idPrefix . substr($reference->href, 1), $id) ?? $this->literalText($reference->pos, $id);
        }

        // A transform can give a heading the id after the reference was read.
        return $this->literalText($reference->pos, $id) ?: $this->nextLinkText($this->idPrefix . $reference->key, $id) ?? '';
    }

    /**
     * The source of a reference without a target, which the page shows as it was written.
     */
    private function literalText(?Position $position, string $id): string
    {
        if ($position === null) {
            return '';
        }
        $this->readLinks($id);
        $written = substr($this->source, $position->startOffset, $position->endOffset - $position->startOffset);

        return $written !== '' && str_contains(self::decode($this->headingHtml), $written) ? $written : '';
    }

    private static function decode(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $id The id of the heading the node is in.
     */
    private function plainText(Node $node, string $id): string
    {
        // C2-H-143: a note is not part of the heading text.
        if ($node instanceof InlineFootnote) {
            return '';
        }
        if ($node instanceof Xref) {
            return $this->crossReferenceText($node, $id);
        }
        if ($node instanceof FootnoteRef) {
            return $this->literalText($node->pos, $id);
        }
        if ($node instanceof Link && str_starts_with($node->href ?? '', '#')) {
            // Skipped, so that a cross-reference to the same target takes the next one.
            $this->nextLinkText($this->idPrefix . substr((string)$node->href, 1), $id);
        }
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
                $text .= $this->plainText($item, $id);
            }
        }

        return $text;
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
