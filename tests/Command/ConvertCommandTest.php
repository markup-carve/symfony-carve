<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests\Command;

use MarkupCarve\Carve\Carve;
use MarkupCarve\SymfonyCarve\CarveTools;
use MarkupCarve\SymfonyCarve\Command\ConvertCommand;
use MarkupCarve\SymfonyCarve\Command\ImportLosses;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\StreamOutput;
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
        self::assertSame($path . $loss, $tester->getErrorOutput(true));

        $target = $this->dir . '/out.crv';
        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path, '--output' => $target]));
        self::assertStringContainsString($path . $loss, $tester->getDisplay(true));
        self::assertSame($converted, file_get_contents($target));
    }

    public function testCountsTheLossesTheImportHeldBack(): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        $path = $this->file('a.html', '<p>a</p>' . str_repeat('<script>x</script>', 103));

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path], ['capture_stderr_separately' => true]));
        self::assertStringEndsWith($path . ": 3 more not shown\n", $tester->getErrorOutput(true));
    }

    public function testKeepsTheLossesOutOfADocumentWrittenToABuffer(): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $this->file('a.html', '<p>a</p><script>x()</script>')]));
        self::assertSame("a\n", $tester->getDisplay());
    }

    public function testPrintsOneLinePerLossForAFileNameWithALineBreak(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Windows file names have no line breaks.');
        }
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        $path = $this->file("a\nb.html", '<script>x()</script>');

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('a\\x0Ab.html:1:1: warning', $tester->getErrorOutput());
        self::assertSame(1, substr_count($tester->getErrorOutput(), "\n"));
    }

    public function testIndexesNoLinesForAnImportWithoutLosses(): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        // The first import loads the classes of the importer.
        $tester->execute(['path' => $this->file('a.html', '<p>a</p>')]);
        $path = $this->file('a.html', str_repeat("\n", 1_000_000) . '<p>a</p>');
        $before = memory_get_usage();
        memory_reset_peak_usage();

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path]));
        // The line index alone takes 16 MiB.
        self::assertLessThan(14 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testIndexesNoLinesForAPositionedLoss(): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        $loss = '<p>Hi</p><script>x</script>';
        // The first import loads the classes of the importer.
        $tester->execute(['path' => $this->file('a.html', $loss)], ['capture_stderr_separately' => true]);
        $path = $this->file('a.html', $loss . str_repeat("\n", 1_000_000) . $loss);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        self::assertSame(Command::SUCCESS, $tester->execute(['path' => $path], ['capture_stderr_separately' => true]));
        // The line index alone takes 16 MiB.
        self::assertLessThan(14 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertStringContainsString($path . ':1:10: warning', $tester->getErrorOutput());
        self::assertStringContainsString($path . ':1000001:10: warning', $tester->getErrorOutput());
    }

    public function testPlacesLossesAsTheEngineDoes(): void
    {
        $tester = new CommandTester(new ConvertCommand(new CarveTools()));
        $loss = '<script>x</script>';
        $path = $this->file('a.html', "\u{FEFF}<p>é</p>{$loss}{$loss}\r\n\n<p>😀\xFF</p>{$loss}\n{$loss}");

        $tester->execute(['path' => $path], ['capture_stderr_separately' => true]);
        preg_match_all('/:(\d+:\d+): warning/', $tester->getErrorOutput(), $matches);
        self::assertSame(['1:9', '1:27', '3:10', '4:1'], $matches[1]);
    }

    public function testCopiesNoLongLineToPlaceALoss(): void
    {
        $source = '<p>' . str_repeat('é', 2_000_000) . '</p><script>x</script>';
        $result = (new CarveTools())->importResult($source, 'html');
        $output = new BufferedOutput();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        ImportLosses::write($output, $result, 'a.html', $source, true, false);

        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
        self::assertStringStartsWith('a.html:1:2000008: warning', $output->fetch());
    }

    public function testPlacesLossesUnderEverySubstituteCharacter(): void
    {
        // The long run puts the end of a counted piece inside a character.
        $source = '<p>ab' . str_repeat('😀', 50_000) . "\xFF\xE2\x82</p><script>x</script>";
        $result = (new CarveTools())->importResult($source, 'html');
        $previous = mb_substitute_character();
        try {
            foreach ([0x3F, 'none', 'long', 'entity'] as $character) {
                mb_substitute_character($character);
                $output = new BufferedOutput();
                ImportLosses::write($output, $result, 'a.html', $source, true, false);
                self::assertStringStartsWith('a.html:1:50012: warning', $output->fetch());
                self::assertSame($character, mb_substitute_character());
            }
        } finally {
            mb_substitute_character($previous);
        }
    }

    public function testKeepsNoLinesOfManyDroppedConstructs(): void
    {
        $source = '';
        for ($i = 0; $i < 5_000; $i++) {
            $source .= "[r{$i}]: javascript:x\n\n";
        }
        $result = (new CarveTools())->importResult($source, 'markdown');
        $path = $this->dir . '/losses.txt';
        $stream = fopen($path, 'wb');
        self::assertNotFalse($stream);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        ImportLosses::write(new StreamOutput($stream), $result, 'a.md', $source, false, false);

        // The lines together take more than 2 MiB.
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(5_000, $lines);
        self::assertSame('a.md:9999: warning markdown-definition Denied URL scheme in reference definition', $lines[4_999]);
    }

    public function testPlacesLossesWithTheMbstringPolyfill(): void
    {
        // PHP drops a disabled function, so symfony/polyfill-mbstring defines it, as it does without the extension.
        // The script is a file: escapeshellarg() drops non-ASCII bytes under LC_CTYPE=C and double quotes on Windows.
        $script = $this->file('polyfill.php', <<<'PHP'
            <?php
            require $argv[1];
            $output = new Symfony\Component\Console\Output\BufferedOutput();
            foreach (["<p>a\xFF</p>", '<p>' . str_repeat('é', 40_000) . "\xFF\xE2\x82</p>"] as $html) {
                $source = $html . '<script>x</script>';
                $import = new MarkupCarve\Carve\Option\PhpImport(MarkupCarve\Carve\Option\ImportFormat::Html);
                $result = MarkupCarve\Carve\Carve::importDocument($source, host: $import);
                MarkupCarve\SymfonyCarve\Command\ImportLosses::write($output, $result, 'a.html', $source, true, false);
            }
            echo (new ReflectionFunction('mb_scrub'))->isInternal() ? 'native ' : 'polyfill ', $output->fetch();
            PHP);
        $command = [
            PHP_BINARY,
            '-d',
            'disable_functions=mb_substitute_character,mb_scrub,mb_convert_encoding',
            $script,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
        ];
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $lines, $status);

        $printed = implode("\n", $lines);
        self::assertSame(0, $status, $printed);
        self::assertStringStartsWith('polyfill a.html:1:10: warning', $printed);
        self::assertStringContainsString("\na.html:1:40010: warning", $printed);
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
