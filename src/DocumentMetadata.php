<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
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

/**
 * The headings and the frontmatter of one rendered document.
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
     * The shown children by object id: the notes, references and headings read the same tree.
     *
     * @var array<int, list<\MarkupCarve\Carve\Ast\Node>>
     */
    private array $children = [];

    /**
     * The text of a cross-reference by the id it points to, read when the first heading holds one.
     *
     * @var array<string, string>|null
     */
    private ?array $references = null;

    /**
     * The first footnote of each key.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Footnote>
     */
    private array $notes = [];

    /**
     * The footnotes the page shows, by object id, read when the first footnote or footnote reference is met.
     *
     * @var array<int, true>|null
     */
    private ?array $shownNotes = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param bool $smartTypography
     * @param array<string, string> $symbols
     * @param string $idPrefix
     */
    public function __construct(
        private readonly Document $tree,
        private readonly bool $smartTypography,
        private readonly array $symbols,
        private readonly string $idPrefix,
    ) {
        $this->walker = new NodeWalker($tree);
        $this->collect($tree);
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

    private function collect(Node $node): void
    {
        if ($node instanceof Footnote && !$this->isShown($node)) {
            return;
        }
        if ($node instanceof Frontmatter) {
            $this->frontmatter = ['format' => $node->format, 'content' => $node->value];
        } elseif ($node instanceof Heading) {
            $text = trim($this->plainText($node, true));
            $id = self::headingId($node);
            $this->toc[] = [
                'level' => $node->level,
                'text' => $text,
                'html' => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'id' => $id === null ? '' : $this->idPrefix . $id,
            ];
        }
        foreach ($this->shownChildren($node) as $child) {
            $this->collect($child);
        }
    }

    /**
     * The children the page shows: an extension holds its content in its slots and once more in its fallback.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function shownChildren(Node $node): array
    {
        if ($node instanceof Text) {
            return [];
        }

        return $this->children[spl_object_id($node)] ??= array_values(array_filter(match (true) {
            $node instanceof BlockExtension && $node->slots !== null && $node->slots->items !== [] => array_merge(...array_values($node->slots->items)),
            $node instanceof BlockExtension && $node->children !== [] => $node->children,
            default => $this->walker->children($node),
        }, static fn (mixed $child): bool => $child instanceof Node));
    }

    private static function headingId(Heading $heading): ?string
    {
        return $heading->attrs->id ?? $heading->generatedId;
    }

    /**
     * Whether the body refers to a footnote, directly or through another one. The page leaves out every other note.
     */
    private function isShown(Footnote $note): bool
    {
        $this->shownNotes ??= $this->readNotes();

        return isset($this->shownNotes[spl_object_id($note)]);
    }

    /**
     * @return array<int, true>
     */
    private function readNotes(): array
    {
        $shown = [];
        $pending = $this->noteKeys([$this->tree]);
        while ($pending !== []) {
            $note = $this->notes[array_pop($pending)] ?? null;
            if ($note === null || isset($shown[spl_object_id($note)])) {
                continue;
            }
            $shown[spl_object_id($note)] = true;
            array_push($pending, ...$this->noteKeys($this->shownChildren($note)));
        }

        return $shown;
    }

    /**
     * The keys of the notes these nodes refer to outside of footnotes. Footnotes on the way are kept in `$notes`.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $stack
     *
     * @return list<string>
     */
    private function noteKeys(array $stack): array
    {
        $keys = [];
        while ($stack !== []) {
            $current = array_pop($stack);
            if ($current instanceof Footnote) {
                $this->notes[self::noteKey($current)] ??= $current;

                continue;
            }
            if ($current instanceof FootnoteRef) {
                $keys[] = self::noteKey($current);
            }
            array_push($stack, ...array_reverse($this->shownChildren($current)));
        }

        return $keys;
    }

    private static function noteKey(Footnote|FootnoteRef $node): string
    {
        return $node->namespace . "\0" . $node->key;
    }

    /**
     * A reference to a missing footnote stays on the page as it was written.
     */
    private function noteText(FootnoteRef $reference): string
    {
        $this->shownNotes ??= $this->readNotes();

        return isset($this->notes[self::noteKey($reference)]) ? '' : '[^' . $reference->key . ']';
    }

    /**
     * C2-H-096: a resolved cross-reference is the text of its heading, or the label and number of its caption.
     */
    private function referenceText(Xref $reference): string
    {
        if ($reference->href === null) {
            return '</#' . $reference->key . '>';
        }
        if ($this->references === null) {
            $this->references = [];
            $this->indexReferences($this->tree, null);
        }

        return $this->references[substr($reference->href, 1)] ?? '';
    }

    private function indexReferences(Node $node, ?string $holder): void
    {
        if ($node instanceof Heading) {
            $id = self::headingId($node);
            if ($id !== null) {
                $this->references[$id] ??= $this->plainText($node, false);
            }

            return;
        }
        if ($node instanceof Caption && $holder !== null) {
            $label = $this->captionLabel($node);
            if ($label !== null) {
                $this->references[$holder] ??= $label;
            }

            return;
        }
        if ($node instanceof FigureGroup) {
            $this->indexPanels($node);
        }
        $holder = ($node instanceof Attributed ? $node->attributes()?->id : null) ?? $holder;
        foreach ($this->shownChildren($node) as $child) {
            $this->indexReferences($child, $holder);
        }
    }

    /**
     * A panel is named by the label of its group and its letter, such as `Figure 1a`.
     */
    private function indexPanels(FigureGroup $group): void
    {
        $label = $group->caption === null ? null : $this->captionLabel($group->caption);
        if ($label === null) {
            return;
        }
        $position = 0;
        foreach ($group->children as $panel) {
            if ($panel instanceof Comment) {
                continue;
            }
            $id = $panel instanceof Attributed ? $panel->attributes()?->id : null;
            if ($id !== null) {
                $this->references[$id] ??= $label . self::panelLetter($position);
            }
            $position++;
        }
    }

    /**
     * C2-H-096: `a` to `z`, then `aa`, `ab` and so on.
     */
    private static function panelLetter(int $position): string
    {
        $letters = '';
        for ($rest = $position + 1; $rest > 0; $rest = intdiv($rest - 1, 26)) {
            $letters = 'abcdefghijklmnopqrstuvwxyz'[($rest - 1) % 26] . $letters;
        }

        return $letters;
    }

    /**
     * The caption up to its number, such as `Figure 1`, or null for a caption without one.
     */
    private function captionLabel(Caption $caption): ?string
    {
        $label = '';
        $stack = [$caption];
        while ($stack !== []) {
            $node = array_pop($stack);
            $children = $this->shownChildren($node);
            if ($children === []) {
                $label .= $this->plainText($node, false);
            }
            if ($node instanceof CaptionNumber) {
                return $label;
            }
            array_push($stack, ...array_reverse($children));
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $references Whether cross-references give their text; the text one takes from a heading holds no other.
     */
    private function plainText(Node $node, bool $references): string
    {
        // C2-H-143: a note is not part of the heading text.
        if ($node instanceof InlineFootnote) {
            return '';
        }
        if ($node instanceof Xref) {
            return $references ? $this->referenceText($node) : '';
        }
        if ($node instanceof FootnoteRef) {
            return $references ? $this->noteText($node) : '';
        }
        // The transform marks its anchor and the references it froze under one key; only the anchor has no text.
        $permalink = $node instanceof Attributed ? $node->nodeData()->items['carve.headingPermalinks'] ?? null : null;
        if ($permalink instanceof JsonValue && $permalink->json === '"chrome"') {
            return '';
        }
        $children = $node instanceof InlineExtension
            ? ($node->children !== [] ? $node->children : ($node->fallback ?? []))
            : $this->shownChildren($node);
        if ($children === []) {
            return $this->leafText($node);
        }
        $text = '';
        foreach ($children as $item) {
            if ($item instanceof Node) {
                $text .= $this->plainText($item, $references);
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
