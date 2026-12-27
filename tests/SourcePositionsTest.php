<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\SymfonyCarve\SourcePositions;
use PHPUnit\Framework\TestCase;

final class SourcePositionsTest extends TestCase
{
    public function testEveryOffsetMatchesTheEngine(): void
    {
        $substitute = mb_substitute_character();
        mb_substitute_character('none');
        $source = "\xEF\xBB\xBFFirst\r\n\r\né🌍 **x**\r\n\xEF\xBB\xBFy\xFFz\n";
        $offsets = range(0, strlen($source));
        // In reading order, then backwards: the lookup keeps its last position.
        $positions = new SourcePositions($source);
        foreach ([...$offsets, ...array_reverse($offsets)] as $offset) {
            try {
                $expected = Carve::positionOf($source, $offset);
            } catch (CarveOptionError) {
                continue;
            }
            self::assertSame([$expected->line, $expected->column], $positions->at($offset), 'offset ' . $offset);
        }
        mb_substitute_character($substitute);
    }
}
