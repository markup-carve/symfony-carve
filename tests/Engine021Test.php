<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\SymfonyCarve\CarveRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class Engine021Test extends TestCase
{
    #[Test]
    public function testTheBundleUsesTheTypedArrowContract(): void
    {
        $renderer = new CarveRenderer();
        $source = "a <=> b\n\n---> <--- <---> ===> <=== <===>\n";

        self::assertSame("<p>a &lt;=&gt; b</p>\n<p>⟶ ⟵ ⟷ ⟹ ⟸ ⟺</p>", $renderer->render($source));
        self::assertInstanceOf(Document::class, $renderer->parse($source));
    }
}
