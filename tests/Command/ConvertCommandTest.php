<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests\Command;

use MarkupCarve\Carve\Carve;
use MarkupCarve\SymfonyCarve\CarveTools;
use MarkupCarve\SymfonyCarve\Command\ConvertCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ConvertCommandTest extends CommandTestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function inputs(): array
    {
        return [
            'markdown' => ['a.md', "**bold**\n"],
            'html' => ['a.html', '<p><strong>bold</strong></p>'],
            'djot' => ['a.djot', "*bold*\n"],
        ];
    }

    #[DataProvider('inputs')]
    public function testGuessesTheFormatFromTheExtension(string $name, string $content): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));

        // C2-T-003: keep the conversion assertions until both 0.2 importers arrive.
        $api = new ReflectionClass(Carve::class);
        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $this->file($name, $content)]));
        self::assertSame('*bold*', trim($tester->getDisplay()));
    }

    public function testFromOverridesAndOutputWritesAFile(): void
    {
        // C2-T-003: Markdown import is pending, see carve-php#5237.
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        $target = $this->dir . '/out.crv';

        self::assertSame(Command::SUCCESS, $tester->execute([
            'path' => $this->file('a.txt', "**bold**\n"),
            '--from' => 'markdown',
            '--output' => $target,
        ]));
        self::assertSame('*bold*', trim((string)file_get_contents($target)));
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function lossyInputs(): array
    {
        return [
            'html' => ['a.html', "<p>é</p>\n<p>a</p><script>x()</script>", "é\n\na\n", ":2:9: warning import-element-dropped Raw content dropped with rawHtml off\n"],
            'markdown' => ['a.md', "é\n\n> ```js title=\"x\"\n> a\n> ```\n", "é\n\n> ```js\n> a\n> ```\n", ":3:9: warning import-attribute-dropped Code fence info after the language dropped\n"],
            'djot' => ['a.djot', "a\n\n{.z}\n", "a\n", ":3:1: warning import-attribute-dropped Block attributes have no following block in their container; dropped.\n"],
        ];
    }

    #[DataProvider('lossyInputs')]
    public function testPrintsTheLossesOfTheImportAsWarnings(string $name, string $content, string $converted, string $loss): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        $path = $this->file($name, $content);

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path], ['capture_stderr_separately' => true]));
        self::assertSame($converted, $tester->getDisplay());
        self::assertSame($path . $loss, $tester->getErrorOutput());

        $target = $this->dir . '/out.crv';
        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path, '--output' => $target]));
        self::assertStringContainsString($path . $loss, $tester->getDisplay());
        self::assertSame($converted, file_get_contents($target));
    }

    public function testCountsTheLossesTheImportHeldBack(): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        $path = $this->file('a.html', '<p>a</p>' . str_repeat('<script>x</script>', 103));

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path], ['capture_stderr_separately' => true]));
        self::assertStringEndsWith($path . ": 3 more not shown\n", $tester->getErrorOutput());
    }

    public function testPrintsNoWarningForAnImportWithoutLosses(): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        $path = $this->file('a.md', "# T\n\n[a](b) <b>x</b>\n");

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path], ['capture_stderr_separately' => true]));
        self::assertSame('', $tester->getErrorOutput());
    }

    public function testAnUnknownFormatOrMissingFileFails(): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));

        self::assertSame(Command::FAILURE, $tester->execute(['path' => $this->file('a.txt', 'x')]));
        self::assertSame(Command::FAILURE, $tester->execute(['path' => $this->file('b.md', 'x'), '--from' => 'rst']));
        self::assertSame(Command::FAILURE, $tester->execute(['path' => $this->dir . '/missing.md']));
    }
}
