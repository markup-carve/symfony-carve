<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use MarkupCarve\SymfonyCarve\CarveRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentMetadataTest extends TestCase
{
    /**
     * @param string $source
     * @param array<string> $texts
     */
    #[DataProvider('headingTexts')]
    public function testTocListsTheHeadingsOfThePage(string $source, array $texts): void
    {
        $result = (new CarveRenderer(extensions: ['details']))->renderResult($source);

        self::assertSame($texts, array_column($result->toc(), 'text'));
        preg_match_all('~<h[1-6][^>]*>(.*?)</h[1-6]>~s', $result->html, $matches);
        $page = array_map(static fn (string $html): string => trim(html_entity_decode(strip_tags((string)preg_replace('~<sup>\d+</sup>~', '', $html)))), $matches[1]);
        self::assertEqualsCanonicalizing($page, $texts);
        foreach ($result->toc() as $entry) {
            self::assertStringContainsString('id="' . $entry['id'] . '"', $result->html);
        }
    }

    /**
     * @return iterable<string, array{string, array<string>}>
     */
    public static function headingTexts(): iterable
    {
        yield 'reference to a heading' => ["= One\n\n= See </#One>\n", ['One', 'See One']];
        yield 'reference to a later heading' => ["= See </#One>\n\n= One\n", ['See One', 'One']];
        yield 'reference to a heading in an extension' => ["= See </#In>\n\n::: details \"More\"\n= In\n:::\n", ['See In', 'In']];
        yield 'a referenced heading gives no reference of its own' => ["= See </#Two>\n\n= Two </#Three>\n\n= Three\n", ['See Two', 'Two Three', 'Three']];
        yield 'reference of a heading to itself' => ["= A </#A>\n", ['A A']];
        yield 'reference without a target' => ["= See </#nope>\n", ['See </#nope>']];
        yield 'reference to a numbered caption' => ["{#f}\n![a](b.png)\n^ A *Big* Fig #: cat\n\n= See </#f>\n", ['See A Big Fig 1']];
        yield 'reference to a numbered table' => ["{#t}\n|= a |\n| b |\n^ Tab #\n\n= See </#t>\n", ['See Tab 1']];
        yield 'reference to a panel' => ["{#g}\n::: figure\n![a](b.png)\n^ one\n\n{#p}\n![a](b.png)\n^ two\n:::\n^ Fig #: G\n\n= See </#p> of </#g>\n", ['See Fig 1b of Fig 1']];
        yield 'reference to a panel behind a paragraph' => ["{#g}\n::: figure\nIntro\n\n{#p}\n![a](b.png)\n^ two\n:::\n^ Fig #: G\n\n= See </#p>\n", ['See Fig 1a']];
        yield 'reference to a caption around another one' => ["{#outer}\n> ![a](b.png)\n> ^ Inner #\n^ Outer #\n\n= See </#outer>\n", ['See Outer 1']];
        yield 'reference to a caption without a blank' => ["{#f}\n![a](b.png)\n^ Fig#: cat\n\n= See </#f>\n", ['See Fig 1']];
        yield 'reference and link to one target' => ["= One\n\n= See [t](#One) </#One> [u](#One)\n", ['One', 'See t One u']];
        yield 'missing reference before a link to its target' => ["== One\n\n= A </#Nope> [l](#Nope)\n", ['One', 'A </#Nope> l']];
        yield 'footnote reference beside its own spelling' => ["= A `[^1]`[^1] b[^x]\n\n[^1]: n\n", ['A [^1] b[^x]']];
        yield 'reference in a link' => ["= B\n\n= A [see </#B>](#B) </#B> z\n", ['B', 'A see B B z']];
        yield 'missing reference to an id without a heading' => ["{#t}\nx\n\n= A </#t> [l](#t)\n", ['A </#t> l']];
        yield 'missing references with attributes' => ["= A[^x]{.hot} </#y>{.b}\n", ['A[^x]{.hot} </#y>{.b}']];
        yield 'footnote reference in an unused snippet' => ['{$a}: hello[^n]' . "\n\n= One\n\n[^n]: = Two\n", ['One']];
        yield 'footnote without a reference' => ["= A\n\n[^1]: = Note\n", ['A']];
        yield 'reference to a missing footnote' => ["= A[^1]\n", ['A[^1]']];
        yield 'footnote with a reference' => ["= A[^1]\n\n[^1]: = Note\n", ['A', 'Note']];
        yield 'footnote reached through another one' => ["a[^1]\n\n[^1]: = F[^2]\n\n[^2]: = G\n\n[^3]: = H[^4]\n\n[^4]: = I\n", ['F', 'G']];
        yield 'footnotes that only refer to each other' => ["a\n\n[^1]: = F[^2]\n\n[^2]: = G[^1]\n", []];
        yield 'footnote reference in an extension' => ["::: details \"A[^1]\"\nx[^2]\n:::\n\n[^1]: = One\n\n[^2]: = Two\n", ['One', 'Two']];
    }

    public function testReferencesFollowTheOutputSettings(): void
    {
        $source = "= One -- two\n\n= See </#One-two>\n";

        self::assertSame(['One – two', 'See One – two'], array_column((new CarveRenderer())->renderResult($source)->toc(), 'text'));
        self::assertSame(['One -- two', 'See One -- two'], array_column((new CarveRenderer(smartTypography: false))->renderResult($source)->toc(), 'text'));
        $prefixed = (new CarveRenderer(idPrefix: 'a-'))->renderResult($source)->toc();
        self::assertSame([['a-One-two', 'One – two'], ['a-See', 'See One – two']], array_map(static fn (array $entry): array => [$entry['id'], $entry['text']], $prefixed));
    }

    public function testReferencesUseTheFinalIdsAndSymbols(): void
    {
        $texts = static fn (CarveRenderer $renderer, string $source): array => array_column($renderer->renderResult($source)->toc(), 'text');

        $ids = new CarveRenderer(extensions: [['type' => 'default_attributes', 'defaults' => ['heading' => ['id' => 'custom']]]]);
        self::assertSame(['Hello', 'See Hello'], $texts($ids, "= Hello\n\n{#see}\n= See </#custom>\n"));
        $result = (new CarveRenderer(symbols: ['smile' => '☺']))->renderResult("{#h}\n= One :smile:\n\n= See </#h>\n");
        self::assertStringContainsString('See <a href="#h">One </a>', $result->html);
        self::assertSame(['One ☺', 'See One'], array_column($result->toc(), 'text'));
    }

    public function testHeadingsInNotesStayWithoutHeadingIds(): void
    {
        $toc = (new CarveRenderer(headingIds: 'off'))->renderResult("= A[^1]\n\n[^1]: = Note\n")->toc();

        self::assertSame(['A', 'Note'], array_column($toc, 'text'));
    }

    public function testHeadingsInUnusedNotesAreLeftOutWithoutHeadingIds(): void
    {
        foreach (["= Page\n\n[^a]: == Lost\n", "= Page\n\n[^a]: == Lost[^b]\n\n[^b]: == Gone[^a]\n"] as $source) {
            $result = (new CarveRenderer(headingIds: 'off'))->renderResult($source);

            self::assertStringNotContainsString('Lost', $result->html);
            self::assertSame(['Page'], array_column($result->toc(), 'text'));
        }
    }

    public function testReferencesWithoutTheirHeadingOnThePage(): void
    {
        $texts = static fn (CarveRenderer $renderer, string $source): array => array_column($renderer->renderResult($source)->toc(), 'text');

        self::assertSame(['B', 'S B </#no>'], $texts(new CarveRenderer(headingIds: 'off'), "{#B}\n= B\n\n= S </#B> </#no>\n"));
        self::assertSame(['B', 'A B', 'C B'], $texts(new CarveRenderer(), "= B\n\n{#x}\n= A </#B>\n\n{#x}\n= C </#B>\n"));
        $shifted = new CarveRenderer(extensions: [['type' => 'heading_level_shift', 'offset' => 5]]);
        self::assertSame(['B', 'S B'], $texts($shifted, "= B\n\n== S </#B>\n"));
    }

    public function testRawHtmlGivesNoReferenceText(): void
    {
        $renderer = new CarveRenderer(rawHtml: true);
        $texts = static fn (string $source): array => array_column($renderer->renderResult($source)->toc(), 'text');

        self::assertSame(['B', 'M  B'], $texts("= B\n\n= M `<a href=\"#B\">zz</a>`{=html} </#B>\n"));
        self::assertSame(['B', 'S B'], $texts("= B\n\n```{=html}\n<h1>open\n```\n\n= S </#B>\n"));
    }

    public function testAShownNoteKeepsItsHeadingWhenAnExtensionChangesTheId(): void
    {
        $texts = static fn (string $extension, string $source): array => array_column((new CarveRenderer(extensions: [$extension]))->renderResult($source)->toc(), 'text');

        self::assertSame(['1 A', 'N1 Section 1 - A'], $texts('heading_numbers', "= A[^1]\n\n[^1]: = N1 </#A>\n"));
        self::assertSame(['1 A'], $texts('heading_numbers', "= A\n\n[^1]: = N1 </#A>\n"));
        self::assertSame(['A', 'N  (inl)'], $texts('inline_footnotes', "= A[^1]\n\n[^1]: = N ^[inl]\n"));
    }

    public function testACaptionReferenceOutsideThePageHeadingsShowsNoSource(): void
    {
        $toc = (new CarveRenderer(headingIds: 'off'))->renderResult("{#fig}\n![A](a.png)\n^ Figure #: x\n\n= S </#fig>\n")->toc();

        self::assertSame(['S'], array_column($toc, 'text'));
    }

    public function testPermalinksKeepTheCaptionNumbersInReferences(): void
    {
        $figure = "\n\n{#f}\n![a](b.png)\n^ Fig #: cat\n";
        $texts = static fn (string $source): array => array_column((new CarveRenderer(extensions: ['heading_permalinks']))->renderResult($source . $figure)->toc(), 'text');

        self::assertSame(['One Fig 1', 'Three One Fig 1'], $texts("= One </#f>\n\n= Three </#One>"));
        self::assertSame(['Two Fig 1 Two Fig 1 Two'], $texts('= Two </#f> </#Two>'));
        self::assertSame(['One Fig 1', 'S x One Fig 1'], $texts("= One </#f>\n\n= S [x](#One) </#One>"));
    }

    public function testReferencesKeepTheTextOfImagesAndMath(): void
    {
        $source = "{#h}\n= ![a > b](x.png) $`x^2`\n\n= S </#h>\n";
        foreach ([[], ['heading_permalinks']] as $extensions) {
            $toc = (new CarveRenderer(extensions: $extensions))->renderResult($source)->toc();

            self::assertSame(['a > b x^2', 'S a > b x^2'], array_column($toc, 'text'));
        }
    }

    public function testReferencesReadRawImagesAndAuthorSpansAsShown(): void
    {
        $renderer = new CarveRenderer(rawHtml: true, extensions: ['heading_permalinks']);
        $texts = static fn (string $source): array => array_column($renderer->renderResult($source)->toc(), 'text');

        self::assertSame('S a w', $texts("{#h}\n= `<img alt=\"a\" title=\"x > y\">`{=html} w\n\n= S </#h>\n")[1]);
        self::assertSame('S \(q\) w', $texts("{#h}\n= [\\\\(q\\\\)]{.math-note} w\n\n= S </#h>\n")[1]);
        self::assertSame('S y w', $texts("{#h}\n= $$`y` w\n\n= S </#h>\n")[1]);
    }

    public function testAReferenceToAHeadingInAnUnusedNoteStaysAsWritten(): void
    {
        $toc = (new CarveRenderer())->renderResult("= A </#q> z\n\n[^1]: n\n\n  {#q}\n  = Hidden\n")->toc();

        self::assertSame(['A </#q> z'], array_column($toc, 'text'));
    }
}
