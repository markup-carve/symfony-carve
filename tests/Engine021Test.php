<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\QuoteGlyphs;
use MarkupCarve\SymfonyCarve\CarveRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Engine021Test extends TestCase
{
    #[Test]
    public function testTheBundleUsesTheTypedArrowContract(): void
    {
        $renderer = new CarveRenderer();
        $source = "a <=> b\n\n---> <--- <---> ===> <=== <===>\n";

        self::assertSame("<p>a &lt;=&gt; b</p>\n<p>⟶ ⟵ ⟷ ⟹ ⟸ ⟺</p>", $renderer->render($source));
        self::assertInstanceOf(Document::class, $renderer->parse($source));
    }

    #[Test]
    public function testMetadataUsesTheTransformedHeadingView(): void
    {
        $renderer = new CarveRenderer(extensions: ['heading_numbers']);
        self::assertSame('1 Hello', $renderer->renderResult("# Hello\n")->toc()[0]['text']);

        $combined = new CarveRenderer(symbols: ['smile' => '☺'], extensions: ['heading_numbers', 'heading_permalinks']);
        self::assertSame('1 Hello – ☺', $combined->renderResult("# Hello -- :smile:\n")->toc()[0]['text']);

        $raw = new CarveRenderer(rawHtml: true);
        self::assertSame('Real', $raw->renderResult("<h2 id=\"manual\">Raw</h2>\n\n# Real\n")->toc()[0]['id']);
    }

    #[Test]
    public function testTypedLabelsAndPolicyValidation(): void
    {
        self::assertSame('<p>Text</p>', (new CarveRenderer(labels: ['carve.details' => 'Details']))->render('Text'));
        $this->expectException(InvalidArgumentException::class);
        new CarveRenderer(urlPolicy: ['wrong' => ['https']]);
    }

    #[Test]
    public function testInlineCodeAndExtensionBodyAppearOnceInMetadata(): void
    {
        $renderer = new CarveRenderer(extensions: ['details']);
        self::assertSame('Hello world', $renderer->renderResult("# Hello `world`\n")->toc()[0]['text']);
        self::assertCount(1, $renderer->renderResult(":::details\n# Hidden\n:::\n")->toc());
    }

    #[Test]
    public function testLeafInlineTextAppearsInToc(): void
    {
        $renderer = new CarveRenderer();
        self::assertSame('@alice', $renderer->renderResult("# @alice\n")->toc()[0]['text']);
        self::assertSame("A\u{00A0}B", $renderer->renderResult("# A\\ B\n")->toc()[0]['text']);
        self::assertSame('#topic', $renderer->renderResult("# #topic\n")->toc()[0]['text']);
    }

    #[Test]
    public function testLegacyHostRendererOverrideStillRenders(): void
    {
        $renderer = new CarveRenderer(extensions: ['table_of_contents'], renderers: [
            'carve.toc' => static fn (): string => '<nav>Host</nav>',
        ]);
        self::assertStringContainsString('<nav>Host</nav>', $renderer->render("# Hello\n"));
    }

    #[Test]
    public function testAuthoredHeadingIdIsUsedInTheToc(): void
    {
        $renderer = new CarveRenderer(extensions: [
            ['type' => 'default_attributes', 'defaults' => ['heading' => ['id' => 'custom']]],
        ]);

        self::assertStringContainsString('<section id="custom">', $renderer->render("# Hello\n"));
        self::assertSame('custom', $renderer->renderResult("# Hello\n")->toc()[0]['id']);
    }

    #[Test]
    public function testStandardRendererVariantUsesTypedBundle(): void
    {
        $source = ":::: tabs\n::: tab \"A\"\nBody\n:::\n::::\n";
        $renderer = new CarveRenderer(extensions: ['tabs'], renderers: [
            'carve.tabs' => ['standard' => ['mode' => 'aria']],
        ]);

        self::assertStringContainsString('role="tablist"', $renderer->render($source));
        self::assertStringContainsString('role="tabpanel"', $renderer->render($source));
        self::assertStringNotContainsString('type="radio"', $renderer->render($source));
    }

    #[Test]
    public function testProfilesWithoutHeadingsHaveNoToc(): void
    {
        foreach (['comment', 'minimal'] as $profile) {
            self::assertSame([], (new CarveRenderer(profile: $profile))->renderResult("= Hi\n")->toc());
        }
        self::assertCount(1, (new CarveRenderer(profile: 'article'))->renderResult("= Hi\n")->toc());
    }

    #[Test]
    public function testTocTextMatchesTheVisibleHeading(): void
    {
        $texts = static fn (CarveRenderer $renderer, string $source): array => array_column($renderer->renderResult($source)->toc(), 'text');
        $renderer = new CarveRenderer();

        self::assertSame(['Intro'], $texts($renderer, "= Intro^[Footnote text]\n"));
        self::assertSame(['A -- B'], $texts(new CarveRenderer(smartTypography: false), "= A -- B\n"));
        // The permalink transform freezes references into links under the key it marks its own anchor with.
        self::assertSame(['One', 'See One'], $texts(new CarveRenderer(extensions: ['heading_permalinks']), "= One\n\n== See </#One>\n"));
    }

    #[Test]
    public function testTheTocLinksToAHeadingWithCustomQuotes(): void
    {
        $extension = new ExtensionDefinition(
            'test.quotes',
            '1',
            quotes: new QuoteGlyphs('«', '»', '‹', '›'),
            documentTransform: static fn (Document $view): Document => $view,
            apostrophe: 'ʼ',
        );
        $result = (new CarveRenderer(extensions: [$extension]))->renderResult("= It's\n");

        self::assertStringContainsString('id="' . $result->toc()[0]['id'] . '"', $result->html);
    }
}
