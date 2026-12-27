<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve;

use MarkupCarve\Carve\Carve;

/**
 * Line and column of byte offsets in one source (C2-T-019): the column counts code points and an initial BOM has no
 * width. `Carve::positionOf()` scans from the start on every call; this reads the source once.
 *
 * @internal
 */
final class SourcePositions
{
    /**
     * @var list<int>
     */
    private array $lineStarts = [0];

    /**
     * The last resolved offset and its column, so findings on one long line continue from each other.
     *
     * @var array{int, int}
     */
    private array $last = [0, 1];

    public function __construct(private readonly string $source)
    {
        $at = -1;
        while (($at = strpos($source, "\n", $at + 1)) !== false) {
            $this->lineStarts[] = $at + 1;
        }
    }

    /**
     * @return array{int, int} The 1-based line and column.
     */
    public function at(int $offset): array
    {
        $offset = max(0, min($offset, strlen($this->source)));
        $low = 0;
        $high = count($this->lineStarts) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->lineStarts[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        [$from, $column] = $this->last;
        if ($from < $this->lineStarts[$low] || $from > $offset) {
            $from = $this->lineStarts[$low];
            $column = 1;
        }
        if ($from === 0 && $offset >= 3 && str_starts_with($this->source, "\xEF\xBB\xBF")) {
            $from = 3;
        }
        $column += self::length(substr($this->source, $from, $offset - $from));
        $this->last = [$offset, $column];

        return [$low + 1, $column];
    }

    private static function length(string $text): int
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return mb_strlen($text, 'UTF-8');
        }

        // The engine decides how many characters ill-formed bytes are; the prefix keeps it from skipping a BOM here.
        return Carve::positionOf('x' . $text, strlen($text) + 1)->column - 2;
    }
}
