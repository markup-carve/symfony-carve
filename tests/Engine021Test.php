<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\Document;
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
}
