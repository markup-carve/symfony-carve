<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Output\OutputWriter;
use MarkupCarve\SymfonyCarve\CarveRenderer;
use MarkupCarve\SymfonyCarve\CarveTools;
use PHPUnit\Framework\TestCase;

final class CarvePortTest extends TestCase
{
    public function testParseReturnsTheCarveTreeAndRenderUsesItsHtmlPolicy(): void
    {
        // C2-T-005, C2-H-127, and C2-H-128.
        $renderer = new CarveRenderer();
        $tree = $renderer->parse("= Hello\n");

        self::assertInstanceOf(Document::class, $tree);
        self::assertSame(NodeType::Document, $tree->type());
        self::assertSame('3.0', $tree->astVersion);
        self::assertStringContainsString('<h1>Hello</h1>', $renderer->render("= Hello\n"));
        self::assertStringContainsString('&lt;b&gt;', $renderer->render('`<b>x</b>`{=html}'));
        self::assertStringContainsString('<b>x</b>', (new CarveRenderer(rawHtml: true))->render('`<b>x</b>`{=html}'));
        self::assertStringNotContainsString('javascript:', $renderer->render('[bad](javascript:alert(1))'));
    }

    public function testRegisteredWriterServesTheExistingTextEntryPoint(): void
    {
        // C2-T-005: target writers are supplied through the Carve registry.
        $writer = new class implements OutputWriter {
            public function target(): string
            {
                return 'text';
            }

            public function write(Document $tree, ?Options $options = null): string
            {
                return (string)count($tree->children);
            }
        };
        $registry = Carve::writers()->register($writer);

        self::assertSame('2', (new CarveRenderer(writers: $registry))->renderText("one\n\ntwo\n"));
    }

    public function testBuiltInPlainWriterServesTheTextEntryPoint(): void
    {
        // C2-T-005: the reserved plain writer now serves text output.
        self::assertSame("one\n", (new CarveRenderer())->renderText('one'));
    }

    public function testFormatLintAndHtmlImportUseCarve(): void
    {
        // C2-W-001, C2-W-103, and C2-M-001.
        $tools = new CarveTools();
        self::assertSame("= Title\n", $tools->format("# Title\n"));
        self::assertNotSame([], $tools->lint("**bold**\n"));
        self::assertSame("Hello /there/\n", $tools->fromHtml('<p>Hello <em>there</em></p>'));
    }

    public function testStaticExtensionRenderingWaitsForTheD3Hook(): void
    {
        // C2-X-033 and D3: the static renderer channel is pending, see carve-php#5245.
        $html = (new CarveRenderer(mode: 'static', diagrams: ['mermaid']))->render("```mermaid\ngraph TD; A-->B\n```\n");
        self::assertStringContainsString('<code class="language-mermaid">', $html);
    }
}
