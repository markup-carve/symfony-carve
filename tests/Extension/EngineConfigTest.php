<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests\Extension;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\TrustedRawRenderer;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\SymfonyCarve\CarveBundle;
use MarkupCarve\SymfonyCarve\CarveRenderer;
use MarkupCarve\SymfonyCarve\Extension\EngineExtensionFactory;
use MarkupCarve\SymfonyCarve\Extension\ExtensionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Processor;

final class EngineConfigTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>|string}>
     */
    public static function extensionNames(): array
    {
        $special = ['default_attributes' => ['type' => 'default_attributes', 'defaults' => ['paragraph' => ['class' => 'note']]], 'fenced_render' => ['type' => 'fenced_render', 'language' => 'custom']];
        $cases = [];
        foreach (EngineExtensionFactory::types() as $name) {
            $cases[$name] = [$special[$name] ?? $name];
        }

        return $cases;
    }

    /**
     * @param array<string, mixed>|string $entry
     */
    #[DataProvider('extensionNames')]
    public function testEveryRegisteredNameCanRender(array|string $entry): void
    {
        $factory = new EngineExtensionFactory();
        if ($entry !== 'heading_levels' && $entry !== 'heading_level_shift') {
            self::assertNotSame([], $factory->create($entry));
        }
        self::assertNotSame('', (new CarveRenderer(extensions: [$entry]))->render('hello'));
    }

    public function testHeadingLevelsDefaultsToOneLevel(): void
    {
        self::assertStringContainsString('<h2>Title</h2>', (new CarveRenderer(extensions: ['heading_levels']))->render("# Title\n"));
    }

    public function testHeadingLevelShiftKeepsClampedOffsets(): void
    {
        $source = "# Title\n";
        self::assertStringContainsString('<h1>Title</h1>', (new CarveRenderer(extensions: [['type' => 'heading_levels', 'offset' => -1]]))->render($source));
        self::assertStringContainsString('<h6>Title</h6>', (new CarveRenderer(extensions: [['type' => 'heading_level_shift', 'offset' => 6]]))->render($source));
        self::assertStringContainsString('<h6>Title</h6>', (new CarveRenderer(extensions: ['heading_levels', ['type' => 'heading_level_shift', 'offset' => 5]]))->render($source));
        self::assertSame("## Title\n", (new CarveRenderer(extensions: ['heading_levels']))->renderMarkdown($source));
    }

    public function testTableOfContentsUsesStandardRenderer(): void
    {
        $source = "= A\n\n== B\n";
        $renderer = new CarveRenderer(extensions: ['table_of_contents']);
        $html = $renderer->render($source);

        self::assertStringContainsString('<nav', $html);
        self::assertStringContainsString('<a href="#B">B</a>', $html);
        $this->assertNoExtensionFallback($renderer, $source);
    }

    public function testTocPlacementUsesStandardRenderer(): void
    {
        $source = "Intro.\n\n::: toc\n:::\n\n= A\n\n== B\n";
        $renderer = new CarveRenderer(extensions: ['toc_placement']);
        $html = $renderer->render($source);

        self::assertStringContainsString('<nav', $html);
        self::assertStringContainsString('<a href="#B">B</a>', $html);
        $this->assertNoExtensionFallback($renderer, $source);
    }

    public function testTocObjectsRenderAsTheirConfigurationEntries(): void
    {
        $source = "= Guide\n\n::: toc\n:::\n\n== Walk";
        $options = ['collapsible' => true, 'summary' => 'Routes'];
        $bundle = Name::TableOfContents->create($options);
        $expected = (new CarveRenderer(extensions: [['type' => 'table_of_contents', ...$options]]))->render($source);

        self::assertStringContainsString('<summary>Routes</summary>', $expected);
        self::assertSame($expected, (new CarveRenderer(extensions: [$bundle]))->render($source));
        self::assertSame($expected, (new CarveRenderer(extensions: [Navigation::tableOfContents(collapsible: true, summary: 'Routes')]))->render($source));
        self::assertSame(
            (new CarveRenderer(extensions: ['toc_placement']))->render($source),
            (new CarveRenderer(extensions: [Name::TocPlacement->create([])]))->render($source),
        );
        $host = new CarveRenderer(extensions: [$bundle], renderers: ['carve.toc' => static fn (): string => '<nav>Host</nav>']);
        self::assertStringContainsString('<nav>Host</nav>', $host->render($source));
        $static = $bundle->definitions()[0]->withBuildTimeRenderer(static fn (): Element => new Element('nav', [], [new Text('Static')]));
        self::assertStringContainsString('<nav>Static</nav>', (new CarveRenderer(mode: 'static', extensions: [$static]))->render($source));
        self::assertSame($expected, (new CarveRenderer(extensions: [$static]))->render($source));
    }

    public function testHostRenderersTakePrecedenceAndDefaultsAreConditional(): void
    {
        $hostRenderer = static fn (): string => '<nav>Host</nav>';
        $renderer = new CarveRenderer(extensions: ['table_of_contents', 'toc_placement'], renderers: ['carve.toc' => $hostRenderer]);
        $renderers = (new ReflectionProperty(CarveRenderer::class, 'engineRenderers'))->getValue($renderer)->byName;
        self::assertSame(['carve.toc', 'carve.tocPlacement'], array_keys($renderers));
        self::assertInstanceOf(TrustedRawRenderer::class, $renderers['carve.toc']);
        self::assertInstanceOf(StandardRenderer::class, $renderers['carve.tocPlacement']);
        self::assertStringContainsString('<nav>Host</nav>', $renderer->render("= A\n\n== B\n"));

        $plainRenderers = (new ReflectionProperty(CarveRenderer::class, 'engineRenderers'))->getValue(new CarveRenderer());
        self::assertSame([], $plainRenderers->byName);
    }

    private function assertNoExtensionFallback(CarveRenderer $renderer, string $source): void
    {
        $options = (new ReflectionMethod(CarveRenderer::class, 'options'))->invoke($renderer);
        $result = Carve::renderWithDiagnostics($source, $options);
        self::assertNotContains('extension-fallback-rendered', array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics));
    }

    public function testExternalLinksNofollowOption(): void
    {
        $entry = ['type' => 'external_links', 'nofollow' => true];
        self::assertStringContainsString('nofollow', (new CarveRenderer(extensions: [$entry]))->render('[x](https://example.com)'));
    }

    public function testUnknownOptionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EngineExtensionFactory())->create(['type' => 'heading_permalinks', 'misspelled' => true]);
    }

    public function testBundleDocumentTransformsRun(): void
    {
        $entry = ['type' => 'default_attributes', 'defaults' => ['paragraph' => ['class' => 'note']]];
        $factory = new EngineExtensionFactory();
        self::assertStringContainsString('class="note"', (new CarveRenderer(extensions: [$entry]))->render('hello'));
    }

    public function testDocumentTransformsFollowConfigurationOrder(): void
    {
        $defaults = ['type' => 'default_attributes', 'defaults' => ['link' => ['class' => 'marked']]];
        $before = (new CarveRenderer(extensions: [$defaults, 'heading_permalinks']))->render("# Hello\n");
        $after = (new CarveRenderer(extensions: ['heading_permalinks', $defaults]))->render("# Hello\n");
        self::assertStringNotContainsString('permalink marked', $before);
        self::assertStringContainsString('permalink marked', $after);
    }

    public function testTocCaptureRunsTransformsOnceAndIncludesHeadingNumbers(): void
    {
        $calls = 0;
        $extension = new ExtensionDefinition('test.once', '1', documentTransform: static function (Document $view) use (&$calls): Document {
            ++$calls;

            return $view;
        });
        $renderer = new CarveRenderer(rawHtml: true, sections: false, extensions: [$extension, 'heading_numbers']);
        $calls = 0;
        $result = $renderer->renderResult("# Hello\n");
        self::assertSame(1, $calls);
        self::assertSame('1 Hello', $result->toc()[0]['text']);
        self::assertStringNotContainsString('data-carve-host-toc', $result->html);
        $literal = (new CarveRenderer(rawHtml: true))->renderResult("```{=html}\n<div data-carve-host-toc=\"12\">x</div>\n```\n");
        self::assertStringContainsString('data-carve-host-toc="12"', $literal->html);
        foreach ([true, false] as $sections) {
            $wrapped = new CarveRenderer(rawHtml: true, headingIds: 'off', sections: $sections);
            self::assertSame('', $wrapped->renderResult("`<section id=\"outer\">`{=html}\n\n# Hi\n")->toc()[0]['id']);
        }
    }

    public function testSoftBreakAndNullableProfile(): void
    {
        $renderer = new CarveRenderer(profile: null, softBreak: 'space');
        self::assertStringContainsString('a b', $renderer->render("a\nb"));
        $configuration = new Configuration(new CarveBundle(), null, 'carve');
        $resolved = (new Processor())->processConfiguration($configuration, [['profile' => null, 'soft_break_mode' => 'space']]);
        self::assertNull($resolved['profile']);
        self::assertSame('space', $resolved['soft_break_mode']);
    }

    public function testCoreFrontmatterAliasRemainsAccepted(): void
    {
        self::assertSame([], (new ExtensionFactory())->create('frontmatter'));
    }

    public function testPositionalLabelsAndRenderedTocRemainConsistent(): void
    {
        $positional = new CarveRenderer(false, [], 'full', null, null, 'interactive', true, 'keep-case', [], false, true, ['example' => 'Example']);
        self::assertStringContainsString('<p>hello</p>', $positional->render('hello'));
        $result = (new CarveRenderer(headingIds: 'lower', extensions: ['heading_level_shift', 'heading_permalinks']))->renderResult("# My Title\n");
        self::assertSame([['level' => 2, 'text' => 'My Title', 'html' => 'My Title', 'id' => 'my-title']], $result->toc());
        $custom = (new CarveRenderer(extensions: [['type' => 'heading_permalinks', 'css_class' => 'anchor-link']]))->renderResult("# Hello\n");
        self::assertSame('Hello', $custom->toc()[0]['text']);
        $trusted = (new CarveRenderer(rawHtml: true, extensions: ['heading_level_shift']))->renderResult("`<h2 id=\"manual\">Manual</h2>`{=html}\n\n# Real\n");
        self::assertSame('Real', $trusted->toc()[0]['id']);
        self::assertSame(2, $trusted->toc()[0]['level']);
        $duplicate = (new CarveRenderer(rawHtml: true, headingIds: 'lower', extensions: ['heading_level_shift']))->renderResult("`<h2 id=\"manual\">My Title</h2>`{=html}\n\n# My Title\n");
        self::assertSame('my-title', $duplicate->toc()[0]['id']);
        $noIds = (new CarveRenderer(rawHtml: true, headingIds: 'off', extensions: ['heading_level_shift']))->renderResult("`<h3 id=\"raw\">Real preview</h3>`{=html}\n\n# Real\n");
        self::assertSame(2, $noIds->toc()[0]['level']);
        self::assertSame('', $noIds->toc()[0]['id']);
        $noSections = (new CarveRenderer(rawHtml: true, sections: false, headingIds: 'off', extensions: ['heading_level_shift']))->renderResult("`<h3 id=\"raw\">Real preview</h3>`{=html}\n\n# Real\n");
        self::assertSame(2, $noSections->toc()[0]['level']);
        self::assertSame('', $noSections->toc()[0]['id']);
        $dataId = new CarveRenderer(extensions: [['type' => 'default_attributes', 'defaults' => ['heading' => ['data-id' => 'wrong']]]]);
        self::assertSame('Real', $dataId->renderResult("# Real\n")->toc()[0]['id']);
    }

    public function testNameCasesMatchTheirStrings(): void
    {
        $factory = new EngineExtensionFactory();
        $names = static function (array $extensions): array {
            $definitions = [];
            foreach ($extensions as $extension) {
                array_push($definitions, ...($extension instanceof Bundle ? $extension->definitions() : [$extension]));
            }

            return array_map(static fn (ExtensionDefinition $definition): string => $definition->name, $definitions);
        };
        self::assertSame($names($factory->create(['type' => 'heading_permalinks'])), $names($factory->create(Name::HeadingPermalinks)));
        self::assertSame(['carve.plantuml.plantuml', 'carve.plantuml.puml'], $names($factory->create(['type' => Name::Plantuml, 'css_class' => 'uml'])));
        self::assertStringContainsString('<pre class="uml">', (new CarveRenderer(extensions: [['type' => Name::Plantuml, 'css_class' => 'uml']]))->render("```puml\nA -> B\n```"));
        $toc = new CarveRenderer(extensions: [Name::TableOfContents]);
        self::assertStringContainsString('<nav', $toc->render("= A\n\n== B\n"));
        $this->assertNoExtensionFallback($toc, "= A\n\n== B\n");
    }

    public function testTabsModeAndInternalHostsOptions(): void
    {
        $factory = new EngineExtensionFactory();
        self::assertNotSame([], $factory->create(['type' => 'tabs', 'mode' => 'aria']));
        $html = (new CarveRenderer(extensions: [['type' => 'external_links', 'internal_hosts' => ['example.com']]]))->render('[x](https://example.com) [y](https://other.org)');
        self::assertSame(1, substr_count($html, 'target="_blank"'));
        $this->expectException(InvalidArgumentException::class);
        $factory->create(['type' => 'tabs', 'mode' => 'fancy']);
    }

    public function testPlantumlAlias(): void
    {
        $renderer = new CarveRenderer(diagrams: ['plantuml']);
        self::assertStringContainsString('class="puml"', $renderer->render("```puml\nA -> B\n```"));
        $graphviz = new CarveRenderer(diagrams: ['graphviz']);
        self::assertStringContainsString('class="dot"', $graphviz->render("```dot\nA -> B\n```"));
    }
}
