<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use MarkupCarve\SymfonyCarve\CarveRenderer;
use MarkupCarve\SymfonyCarve\CarveTools;
use MarkupCarve\SymfonyCarve\Tests\Command\CommandTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class IncludeReportTest extends CommandTestCase
{
    public function testANumericIncludeNameRendersFromTheCache(): void
    {
        $main = $this->file('main.crv', "{{ 1 }}\n");
        $this->file('1', "One.\n");
        $renderer = new CarveRenderer(includeRoot: $this->dir, cache: new ArrayAdapter());

        foreach (['computed', 'cached'] as $pass) {
            self::assertSame('<p>One.</p>', $renderer->renderFile($main), $pass);
        }
    }

    public function testAMissingParentRelativeIncludeIsReportedAndWatched(): void
    {
        $main = $this->file('nested/main.crv', "{{ ../later.crv }}\n");
        $renderer = new CarveRenderer(includeRoot: $this->dir, cache: new ArrayAdapter());

        self::assertSame([['path' => 'later.crv', 'resolved' => false]], $renderer->renderFileWithReport($main)['dependencies']);
        $this->file('later.crv', "Arrived.\n");
        self::assertSame('<p>Arrived.</p>', $renderer->renderFile($main));
    }

    public function testASelfIncludeIsRefusedOnTheFirstCycle(): void
    {
        $main = $this->file('main.crv', "= Top\n\n{{ main.crv }}\n");
        $renderer = new CarveRenderer(includeRoot: $this->dir);
        $report = $renderer->renderFileWithReport($main);

        self::assertSame("<section id=\"Top\">\n  <h1>Top</h1>\n  <p>{{ main.crv }}</p>\n</section>", $report['value']);
        self::assertCount(1, $report['dependencies']);
        self::assertSame(1, substr_count($renderer->renderFileAs($main, 'markdown'), '# Top'));

        $findings = (new CarveTools())->lint("= Top\n\n{{ main.crv }}\n", $this->dir, $main);
        self::assertSame(['include-cycle'], array_column($findings, 'rule'));
        self::assertNull($findings[0]->file);
    }

    public function testWarningsPastTheLimitAreCounted(): void
    {
        $denied = str_repeat("[go](file:///docs/report.pdf)\n\n", 120);
        $main = $this->file('main.crv', $denied . str_repeat("{{ missing.crv }}\n\n", 150));
        $report = (new CarveRenderer(includeRoot: $this->dir))->renderFileWithReport($main);

        self::assertCount(100, $report['warnings']);
        self::assertSame(50, $report['suppressedWarnings']);
    }

    public function testWarningColumnsCountCharacters(): void
    {
        $main = $this->file('main.crv', "\xEF\xBB\xBF{{ no.crv }}\n\nText.\n\n{{ part.crv }}\n");
        $this->file('part.crv', "é\n\n{{ gone.crv }}\n");
        $warnings = (new CarveRenderer(includeRoot: $this->dir))->renderFileWithReport($main)['warnings'];

        self::assertSame(
            [['main.crv', 1, 1], ['part.crv', 3, 1]],
            array_map(static fn (array $warning): array => [$warning['file'], $warning['line'], $warning['column']], $warnings),
        );
    }

    public function testABackslashInTheEntryNameIsNoDirectory(): void
    {
        $main = $this->file('a\\main.crv', "{{ part.crv }}\n");
        $this->file('part.crv', "Part.\n");

        self::assertSame('<p>Part.</p>', (new CarveRenderer(includeRoot: $this->dir))->renderFile($main));
    }

    public function testARetargetedLinkUpdatesTheReportedPath(): void
    {
        mkdir($this->dir . '/a');
        mkdir($this->dir . '/b');
        symlink($this->dir . '/a', $this->dir . '/current');
        $main = $this->file('main.crv', "{{ current/later.crv }}\n");
        $renderer = new CarveRenderer(includeRoot: $this->dir, cache: new ArrayAdapter());
        self::assertSame('a/later.crv', $renderer->renderFileWithReport($main)['dependencies'][0]['path']);

        unlink($this->dir . '/current');
        symlink($this->dir . '/b', $this->dir . '/current');
        clearstatcache(true);
        self::assertSame('b/later.crv', $renderer->renderFileWithReport($main)['dependencies'][0]['path']);
        unlink($this->dir . '/current');
    }

    public function testAnIncludeWithASchemeIsReportedAsWritten(): void
    {
        $urls = ['https://example.com/x.crv', 'https://example.com/a/../x.crv', 'x://example.com/x.crv'];
        $main = $this->file('nested/main.crv', '{{ ' . implode(" }}\n\n{{ ", $urls) . " }}\n");
        $report = (new CarveRenderer(includeRoot: $this->dir))->renderFileWithReport($main);

        self::assertSame($urls, array_column($report['dependencies'], 'path'));
    }
}
