<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests\Twig;

use InvalidArgumentException;
use MarkupCarve\SymfonyCarve\CarveRenderer;
use MarkupCarve\SymfonyCarve\Twig\CarveExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;

final class CarveExtensionOptionsTest extends TestCase
{
    public function testFilterAndFunctionTakeRenderOptions(): void
    {
        $out = $this->render(
            "{{ source|carve({preset: 'comment'}) }}|{{ carve(source, {sections: false}) }}",
            ['source' => "# Title\na\nb"],
        );
        [$filter, $function] = explode('|', $out);

        self::assertStringNotContainsString('<h1', $filter);
        self::assertStringContainsString('<h1', $function);
        // C2-H-137: section rendering is the supported per-call switch.
        self::assertStringNotContainsString('<section', $function);
    }

    public function testFilterFunctionAndDocumentTakeAnIdPrefix(): void
    {
        $out = $this->render(
            "{{ source|carve({id_prefix: 'a-'}) }}|{{ carve(source, {id_prefix: 'b-'}) }}|{{ carve_document(source, {id_prefix: 'c-'}).toc[0].id }}",
            ['source' => '= One'],
        );
        [$filter, $function, $id] = explode('|', $out);

        self::assertStringContainsString('id="a-One"', $filter);
        self::assertStringContainsString('id="b-One"', $function);
        self::assertSame('c-One', $id);
    }

    public function testAnUnknownOptionFailsTheTemplate(): void
    {
        $this->expectException(RuntimeError::class);

        $this->render("{{ 'x'|carve({include_root: '/'}) }}");
    }

    public function testFormatFilterAlignsTablesOnRequest(): void
    {
        // U-055: use 0.2 native table header syntax.
        $source = "|= a |= bbb |\n| cccc | d |\n";

        self::assertStringContainsString('| cccc | d    |', $this->render('{{ source|carve_format(align_tables = true)|raw }}', ['source' => $source]));
        self::assertStringNotContainsString('| cccc | d    |', $this->render('{{ source|carve_format|raw }}', ['source' => $source]));
    }

    public function testFormatOutputIsEscaped(): void
    {
        self::assertStringContainsString('&lt;', $this->render('{{ "<b>"|carve_format }}'));
    }

    public function testCarveDocumentExposesTocAndFrontmatter(): void
    {
        $out = $this->render(
            "{% set doc = carve_document(source) %}{{ doc.meta('title') }}|{% for h in doc.toc %}{{ h.text }},{% endfor %}|{{ doc.html|raw }}",
            ['source' => "---json\n{\"title\": \"Hi\"}\n---\n\n# One\n"],
            // C2-A-021: frontmatter is a core 0.2 tree node.
            new CarveRenderer(),
        );

        self::assertStringStartsWith('Hi|One,|', $out);
        self::assertStringContainsString('<h1>One</h1>', $out);
    }

    public function testCarveLintReturnsFindings(): void
    {
        $out = $this->render('{% for f in carve_lint(source) %}{{ f.rule }}@{{ f.line }}{% endfor %}', ['source' => "**bold**\n"]);

        self::assertMatchesRegularExpression('/^[a-z-]+@1/', $out);
    }

    public function testCarveLintTakesRuleStates(): void
    {
        $template = '{% for f in carve_lint(source, rules) %}{{ f.rule }}@{{ f.line }}{% endfor %}';
        $source = "= A\n\n## B\n";

        self::assertSame('', $this->render($template, ['source' => $source, 'rules' => []]));
        self::assertSame('heading-marker-mixed@1', $this->render($template, ['source' => $source, 'rules' => ['heading-marker-mixed' => 'on']]));
    }

    public function testCarveFileRendersRelativeToTheIncludeRoot(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-twig-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/main.crv', "# Main\n\n{{ part.crv }}\n");
        file_put_contents($root . '/part.crv', "Included.\n");

        try {
            $out = $this->render("{{ carve_file('main.crv') }}", [], new CarveRenderer(includeRoot: $root));

            self::assertStringContainsString('<h1', $out);
            self::assertStringContainsString('Included.', $out);
        } finally {
            unlink($root . '/part.crv');
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testCarveFileRefusesAPathOutsideTheRoot(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-twig-' . bin2hex(random_bytes(4));
        mkdir($root);

        try {
            $this->render("{{ carve_file('" . __FILE__ . "') }}", [], new CarveRenderer(includeRoot: $root));
            self::fail('A file outside the root rendered.');
        } catch (RuntimeError $error) {
            self::assertInstanceOf(InvalidArgumentException::class, $error->getPrevious());
        } finally {
            rmdir($root);
        }
    }

    public function testCarveFileNeedsAnIncludeRoot(): void
    {
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('carve.include_root');

        $this->render("{{ carve_file('" . __FILE__ . "') }}");
    }

    /**
     * @param string $template
     * @param array<string, mixed> $context
     * @param \MarkupCarve\SymfonyCarve\CarveRenderer|null $renderer
     */
    private function render(string $template, array $context = [], ?CarveRenderer $renderer = null): string
    {
        $twig = new Environment(new ArrayLoader(['tpl' => $template]));
        $twig->addExtension(new CarveExtension($renderer ?? new CarveRenderer()));

        return $twig->render('tpl', $context);
    }
}
