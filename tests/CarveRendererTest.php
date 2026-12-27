<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\SymfonyCarve\CarveRenderer;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Stringable;

final class CarveRendererTest extends TestCase
{
    public function testFileRenderExpandsContainedIncludesAndReportsDependencies(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-' . bin2hex(random_bytes(6));
        mkdir($root . '/chapters', 0777, true);
        file_put_contents($root . '/main.crv', "# Main\n\n{{ chapters/one.crv }}\n");
        file_put_contents($root . '/chapters/one.crv', "Included.\n");

        try {
            $result = (new CarveRenderer(includeRoot: $root))->renderFileWithReport($root . '/main.crv');
            self::assertStringContainsString('Included.', $result['value']);
            self::assertSame([['path' => 'chapters/one.crv', 'resolved' => true]], $result['dependencies']);
        } finally {
            unlink($root . '/chapters/one.crv');
            unlink($root . '/main.crv');
            rmdir($root . '/chapters');
            rmdir($root);
        }
    }

    public function testFileRenderLogsSanitizedWarningWithoutResolverDetail(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ missing.crv }}\n");
        $records = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->willReturnCallback(
            function (string|Stringable $message, array $context = []) use (&$records): void {
                $records[] = $context;
            },
        );

        try {
            $result = (new CarveRenderer(includeRoot: $root, logger: $logger))->renderFileWithReport($root . '/main.crv');
            self::assertSame('include-unresolved', $result['warnings'][0]['rule']);
            self::assertStringNotContainsString($root, json_encode($result['warnings'], JSON_THROW_ON_ERROR));
            self::assertCount(1, $records);
            self::assertSame('include-unresolved', $records[0]['rule']);
            self::assertArrayNotHasKey('detail', $records[0]);
        } finally {
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testARelativeIncludeRootIsRefused(): void
    {
        // `src` exists relative to the working directory, so a root that gets
        // canonicalized first would be accepted here.
        self::assertDirectoryExists(getcwd() . '/src');

        $this->expectException(InvalidArgumentException::class);
        new CarveRenderer(includeRoot: 'src');
    }

    public function testTraversalAndSymlinkEscapeStayLiteralAndReportNoPath(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-' . bin2hex(random_bytes(6));
        $outside = tempnam(sys_get_temp_dir(), 'symfony-carve-secret-');
        mkdir($root);
        file_put_contents($outside, "SECRET\n");
        symlink($outside, $root . '/linked.crv');
        file_put_contents($root . '/main.crv', '{{ ../' . basename($outside) . " }}\n\n{{ linked.crv }}\n\n{{ " . $outside . " }}\n");

        try {
            $result = (new CarveRenderer(includeRoot: $root))->renderFileWithReport($root . '/main.crv');
            self::assertStringNotContainsString('SECRET', $result['value']);
            // The traversal and the absolute spec name paths outside the root
            // and are masked; the symlink names one inside it, so its own
            // spelling says which directive was refused.
            self::assertSame(
                [
                    ['path' => CarveRenderer::OUTSIDE_ROOT, 'resolved' => false],
                    ['path' => 'linked.crv', 'resolved' => false],
                    ['path' => CarveRenderer::OUTSIDE_ROOT, 'resolved' => false],
                ],
                $result['dependencies'],
            );
            self::assertCount(3, $result['warnings']);
            foreach ($result['warnings'] as $warning) {
                self::assertSame('include-unresolved', $warning['rule']);
                self::assertSame(['rule', 'message', 'file', 'line', 'column'], array_keys($warning));
                self::assertSame('main.crv', $warning['file']);
            }
            // `message` quotes the directive the author typed, which is theirs
            // to know. The containment root is the host's, and the resolver's
            // own message embeds it on the engine's `detail` channel, which
            // this bundle never reports.
            self::assertStringNotContainsString($root, serialize($result));
        } finally {
            unlink($root . '/linked.crv');
            unlink($root . '/main.crv');
            unlink($outside);
            rmdir($root);
        }
    }

    public function testANestedRelativeIncludeResolvesAgainstItsOwnParent(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-' . bin2hex(random_bytes(6));
        mkdir($root . '/chapters/parts', 0777, true);
        file_put_contents($root . '/chapters/main.crv', "{{ one.crv }}\n");
        file_put_contents($root . '/chapters/one.crv', "{{ parts/deep.crv }}\n");
        file_put_contents($root . '/chapters/parts/deep.crv', "DEEP\n");

        try {
            $result = (new CarveRenderer(includeRoot: $root))->renderFileWithReport($root . '/chapters/main.crv');
            self::assertStringContainsString('DEEP', $result['value']);
            self::assertSame(
                [
                    ['path' => 'chapters/one.crv', 'resolved' => true],
                    ['path' => 'chapters/parts/deep.crv', 'resolved' => true],
                ],
                $result['dependencies'],
            );
        } finally {
            unlink($root . '/chapters/parts/deep.crv');
            unlink($root . '/chapters/one.crv');
            unlink($root . '/chapters/main.crv');
            rmdir($root . '/chapters/parts');
            rmdir($root . '/chapters');
            rmdir($root);
        }
    }

    public function testAMissingTargetIsReportedWhereItWouldBe(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-' . bin2hex(random_bytes(6));
        mkdir($root . '/chapters', 0777, true);
        file_put_contents($root . '/chapters/main.crv', "{{ later.crv }}\n");

        try {
            $result = (new CarveRenderer(includeRoot: $root))->renderFileWithReport($root . '/chapters/main.crv');
            self::assertStringContainsString('{{ later.crv }}', $result['value']);
            // Reported where the file WOULD be, so a cache watching the
            // dependency invalidates when somebody creates it.
            self::assertSame([['path' => 'chapters/later.crv', 'resolved' => false]], $result['dependencies']);
        } finally {
            unlink($root . '/chapters/main.crv');
            rmdir($root . '/chapters');
            rmdir($root);
        }
    }

    public function testFileRenderLeavesIncludesLiteralWithoutConfiguredRoot(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ child.crv }}\n");
        // The target is readable and sits beside the document, so a root that
        // fell back to the document's own directory would expand it.
        file_put_contents($root . '/child.crv', "SECRET\n");

        try {
            $result = (new CarveRenderer())->renderFileWithReport($root . '/main.crv');
            self::assertStringContainsString('{{ child.crv }}', $result['value']);
            self::assertStringNotContainsString('SECRET', $result['value']);
            self::assertSame([], $result['dependencies']);
        } finally {
            unlink($root . '/child.crv');
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testEveryHtmlApiReturnsTheFragmentWithoutAFinalNewline(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/main.crv', "# Main\n\nText.\n");

        try {
            $expected = "<section id=\"Main\">\n  <h1>Main</h1>\n  <p>Text.</p>\n</section>";
            self::assertSame($expected, (new CarveRenderer())->render("# Main\n\nText.\n"));
            self::assertSame($expected, (new CarveRenderer())->renderResult("# Main\n\nText.\n")->html);
            self::assertSame($expected, (new CarveRenderer())->renderFile($root . '/main.crv'));
            self::assertSame($expected, (new CarveRenderer(includeRoot: $root))->renderFile($root . '/main.crv'));
        } finally {
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testRendersHeading(): void
    {
        $html = (new CarveRenderer())->render('# Hello');

        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('Hello', $html);
    }

    public function testSafeModeStripsRawHtml(): void
    {
        $html = (new CarveRenderer(rawHtml: false))->render('<script>alert(1)</script>');

        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testSafeModeEscapesRawHtml(): void
    {
        $html = (new CarveRenderer(rawHtml: false))->render('<b>x</b>');

        $this->assertStringContainsString('&lt;b&gt;', $html);
    }

    public function testFreshConverterPerRenderAvoidsHeadingIdCollision(): void
    {
        $renderer = new CarveRenderer();
        $first = $renderer->render('# Title');
        $second = $renderer->render('# Title');

        $this->assertSame($first, $second);
    }

    public function testRendersPlainText(): void
    {
        // C2-H-137: pending Carve API, see carve-php#5235.
        $text = (new CarveRenderer())->renderText('# Hello *world*');

        $this->assertSame("Hello world\n", $text);
    }

    public function testRendersMarkdown(): void
    {
        // C2-H-137: pending Carve API, see carve-php#5235.
        $markdown = (new CarveRenderer())->renderMarkdown('# Hello *world*');

        $this->assertSame("# Hello **world**\n", $markdown);
    }

    public function testCommentProfileRestrictsHeadings(): void
    {
        $html = (new CarveRenderer(profile: 'comment'))->render('# Heading');

        $this->assertStringNotContainsString('<h1', $html);
        $this->assertStringContainsString('<p># Heading</p>', $html);
    }

    /**
     * C2-T-005 gives export targets their own options. A render profile applies
     * to HTML and does not change the source tree passed to an exporter.
     */
    public function testExportTargetsUseTheirOwnOptions(): void
    {
        // C2-H-137: pending Carve API, see carve-php#5235.
        $renderer = new CarveRenderer(profile: 'minimal');
        $source = '![alt](https://example.com/image.png)';

        $text = $renderer->renderText($source);
        $markdown = $renderer->renderMarkdown($source);

        $this->assertSame("alt\n", $text);
        $this->assertStringNotContainsString('example.com', $text);

        $this->assertSame($source . "\n", $markdown);
    }

    public function testDiagramsDefaultLeavesFencedBlockUnchanged(): void
    {
        $carve = "``` plantuml\nA -> B\n```";

        $default = (new CarveRenderer())->render($carve);
        $explicitEmpty = (new CarveRenderer(diagrams: []))->render($carve);

        // No FencedRenderExtension applied: rendered as a plain code block, and
        // the default and the explicit-empty config produce identical output.
        $this->assertStringNotContainsString('<pre class="plantuml"', $default);
        $this->assertStringContainsString('<code', $default);
        $this->assertSame($default, $explicitEmpty);
    }

    public function testPlantumlPresetRendersHydrationElement(): void
    {
        $carve = "``` plantuml\nA -> B\n```";

        $html = (new CarveRenderer(diagrams: ['plantuml']))->render($carve);

        // C2-X-005: the 0.2 fence matcher provides the diagram renderer.
        $this->assertStringContainsString('<pre class="plantuml" role="img" aria-label="plantuml">', $html);
        // C2-X-033: extension renderer HTML escapes the diagram body.
        $this->assertStringContainsString('A -&gt; B', $html);
    }

    public function testMermaidPresetRendersHydrationElement(): void
    {
        $carve = "``` mermaid\ngraph TD; A-->B\n```";

        $html = (new CarveRenderer(diagrams: ['mermaid']))->render($carve);

        $this->assertStringContainsString('<pre class="mermaid" role="img" aria-label="mermaid">', $html);
    }

    public function testUnknownDiagramNameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown Carve diagram: nope');
        new CarveRenderer(diagrams: ['nope']);
    }

    public function testDiagramsKeepAuthoredAttributes(): void
    {
        $renderer = new CarveRenderer(diagrams: ['mermaid']);

        $html = $renderer->render("{#flow .wide aria-label=\"Flow diagram\"}\n```mermaid \"Title\"\nA-->B\n```\n");
        self::assertStringContainsString('<pre id="flow" class="mermaid wide" aria-label="Flow diagram" role="img" title="Title">', $html);
        self::assertStringNotContainsString('onclick', $renderer->render("{onclick=x}\n```mermaid\nA-->B\n```\n"));
    }

    public function testTextTargetsUseExtensionExporters(): void
    {
        // The bundle rebuilds a definition with a document transform; its exporters have to survive that.
        $mermaid = Name::Mermaid->create()->definitions()[0];
        $mermaid = new ExtensionDefinition(
            $mermaid->name,
            '1',
            matcher: $mermaid->matcher,
            transform: $mermaid->transform,
            documentTransform: static fn (Document $view): Document => $view,
            exporters: array_fill_keys(['plain', 'markdown', 'ansi'], static fn (): string => 'Diagram'),
        );
        $renderer = new CarveRenderer(extensions: [$mermaid]);
        $source = "```mermaid\nA-->B\n```\n";

        self::assertSame("Diagram\n", $renderer->renderText($source));
        self::assertSame("Diagram\n", $renderer->renderMarkdown($source));
        self::assertSame("Diagram\n", $renderer->renderAnsi($source));
    }
}
