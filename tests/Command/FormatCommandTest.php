<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests\Command;

use MarkupCarve\SymfonyCarve\CarveTools;
use MarkupCarve\SymfonyCarve\Command\FormatCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class FormatCommandTest extends CommandTestCase
{
    /**
     * U-055: native 0.2 header cells replace the GFM separator row.
     *
     * @var string
     */
    private const TABLE = "|= a |= bbb |\n| cccc | d |\n";

    public function testPrintsTheCanonicalForm(): void
    {
        $tester = new CommandTester(new FormatCommand(new CarveTools()));

        self::assertSame(Command::SUCCESS, $tester->execute(['paths' => [$this->file('a.crv', "#   Title\n")]]));
        // C2-W-001 and U-043: Carve writes the canonical = heading marker.
        self::assertSame("= Title\n", $tester->getDisplay());
    }

    public function testCheckFailsOnUnformattedFilesWithoutChangingThem(): void
    {
        $path = $this->file('a.crv', "#   Title\n");
        // C2-W-001: the canonical 0.2 heading begins with =.
        $this->file('nested/ok.crv', "= Fine\n");
        $tester = new CommandTester(new FormatCommand(new CarveTools()));

        self::assertSame(Command::FAILURE, $tester->execute(['paths' => [$this->dir], '--check' => true]));
        self::assertStringContainsString('a.crv is not formatted', $tester->getDisplay());
        self::assertStringNotContainsString('ok.crv is not formatted', $tester->getDisplay());
        self::assertSame("#   Title\n", file_get_contents($path));
    }

    public function testWriteRewritesInPlace(): void
    {
        $path = $this->file('a.crv', "#   Title\n");
        $tester = new CommandTester(new FormatCommand(new CarveTools()));

        self::assertSame(Command::SUCCESS, $tester->execute(['paths' => [$path], '--write' => true]));
        // C2-W-001: in-place formatting uses the same canonical heading.
        self::assertSame("= Title\n", file_get_contents($path));
        self::assertSame(Command::SUCCESS, $tester->execute(['paths' => [$path], '--check' => true]));
    }

    public function testAlignTablesPadsColumns(): void
    {
        $path = $this->file('t.crv', self::TABLE);
        $tester = new CommandTester(new FormatCommand(new CarveTools()));

        $tester->execute(['paths' => [$path]]);
        self::assertStringNotContainsString('| cccc | d    |', $tester->getDisplay());
        $tester->execute(['paths' => [$path], '--align-tables' => true]);
        self::assertStringContainsString('| cccc | d    |', $tester->getDisplay());
    }

    public function testWriteAndCheckAreExclusive(): void
    {
        $tester = new CommandTester(new FormatCommand(new CarveTools()));

        self::assertSame(Command::FAILURE, $tester->execute(['paths' => [$this->dir], '--write' => true, '--check' => true]));
    }

    public function testPrintsConsoleMarkupUnchanged(): void
    {
        $source = "\\</#id>\n\n<info>abc</info>\n";
        $tester = new CommandTester(new FormatCommand(new CarveTools()));

        $tester->execute(['paths' => [$this->file('a.crv', $source)]]);
        self::assertSame("\\</#id>\n\n\\<info>abc\\</info>\n", $tester->getDisplay());
    }
}
