<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\SymfonyCarve\CarveRenderer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class RenderCacheTest extends TestCase
{
    public function testRenderIsServedFromThePool(): void
    {
        $pool = new ArrayAdapter();
        $renderer = new CarveRenderer(cache: $pool);

        $first = $renderer->render('# Cached');
        $keys = array_keys($pool->getValues());

        self::assertCount(1, $keys);
        self::assertStringStartsWith('carve.render.', $keys[0]);
        self::assertSame($first, $pool->getItem($keys[0])->get());
        self::assertSame($first, $renderer->render('# Cached'));
        self::assertCount(1, $pool->getValues());
    }

    public function testDifferentOptionsDoNotShareAnEntry(): void
    {
        $pool = new ArrayAdapter();
        $plain = new CarveRenderer(cache: $pool);
        $comment = $plain->withOptions(['profile' => 'comment']);

        self::assertStringContainsString('<h1', $plain->render('# Title'));
        self::assertStringNotContainsString('<h1', $comment->render('# Title'));
        self::assertCount(2, $pool->getValues());
    }

    public function testTheResultObjectRoundTripsThroughThePool(): void
    {
        $pool = new ArrayAdapter();
        $renderer = new CarveRenderer(cache: $pool);

        $renderer->renderResult('# One');
        $cached = $renderer->renderResult('# One');

        self::assertSame(['One'], array_column($cached->toc(), 'text'));
    }

    public function testAClosureExtensionDisablesCachingWithoutAVersion(): void
    {
        $pool = new ArrayAdapter();
        // C2-X-001: cache fingerprinting now uses an immutable extension definition.
        $extension = new ExtensionDefinition('test.cache', '1', renderer: static fn (): string => '');

        (new CarveRenderer(extensions: [$extension], cache: $pool))->render('text');
        self::assertSame([], $pool->getValues());

        (new CarveRenderer(extensions: [$extension], cache: $pool, cacheVersion: '1'))->render('text');
        self::assertCount(1, $pool->getValues());
    }

    public function testTtlAndPrefixAreApplied(): void
    {
        $pool = new ArrayAdapter();
        (new CarveRenderer(cache: $pool, cacheTtl: 60, cachePrefix: 'docs'))->render('x');

        self::assertStringStartsWith('docs.render.', (string)array_key_first($pool->getValues()));
    }

    public function testAReservedCharacterInThePrefixIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CarveRenderer(cachePrefix: 'a:b');
    }

    public function testAChangedIncludeInvalidatesTheFileEntry(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-cache-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ part.crv }}\n");
        file_put_contents($root . '/part.crv', "First.\n");
        $renderer = new CarveRenderer(includeRoot: $root, cache: new ArrayAdapter());

        try {
            self::assertStringContainsString('First.', $renderer->renderFile($root . '/main.crv'));
            file_put_contents($root . '/part.crv', "Second.\n");
            self::assertStringContainsString('Second.', $renderer->renderFile($root . '/main.crv'));
        } finally {
            unlink($root . '/part.crv');
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testCreatingAMissingIncludeInvalidatesTheFileEntry(): void
    {
        $root = sys_get_temp_dir() . '/symfony-carve-cache-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/main.crv', "{{ later.crv }}\n");
        $renderer = new CarveRenderer(includeRoot: $root, cache: new ArrayAdapter());

        try {
            self::assertStringNotContainsString('Arrived.', $renderer->renderFile($root . '/main.crv'));
            file_put_contents($root . '/later.crv', "Arrived.\n");
            self::assertStringContainsString('Arrived.', $renderer->renderFile($root . '/main.crv'));
        } finally {
            unlink($root . '/later.crv');
            unlink($root . '/main.crv');
            rmdir($root);
        }
    }

    public function testExtensionsDoNotShareAnEntryBesideAClosure(): void
    {
        $pool = new ArrayAdapter();
        $renderer = static fn (Name|ExtensionDefinition $extension): CarveRenderer => new CarveRenderer(
            extensions: [$extension],
            renderers: ['carve.toc' => static fn (): string => '<nav>contents</nav>'],
            cache: $pool,
            cacheVersion: 'v1',
        );

        self::assertStringContainsString('section-number', $renderer(Name::HeadingNumbers)->render("= Hi\n"));
        self::assertStringContainsString('permalink', $renderer(Name::HeadingPermalinks)->render("= Hi\n"));

        $renderer(new ExtensionDefinition('test.one', '1', renderer: static fn (): string => ''))->render("= Hi\n");
        $renderer(new ExtensionDefinition('test.two', '1', renderer: static fn (): string => ''))->render("= Hi\n");
        self::assertCount(4, $pool->getValues());
    }

    public function testAProviderIsReadOnce(): void
    {
        $provider = new class implements ExtensionProvider {
            public int $calls = 0;

            public function definitions(): array
            {
                $this->calls++;

                return [new ExtensionDefinition('test.once', '1', renderer: static fn (): string => '')];
            }
        };
        new CarveRenderer(extensions: [$provider], cache: new ArrayAdapter(), cacheVersion: '1');

        self::assertSame(1, $provider->calls);
    }

    public function testAnonymousRenderersDoNotShareAnEntry(): void
    {
        $one = new class (static fn (): string => 'One') implements NodeRenderer {
            public function __construct(private Closure $text)
            {
            }

            public function render(Node $node, RenderHost $host): OutputNode
            {
                return new Text(($this->text)());
            }
        };
        $two = new class (static fn (): string => 'Two') implements NodeRenderer {
            public function __construct(private Closure $text)
            {
            }

            public function render(Node $node, RenderHost $host): OutputNode
            {
                return new Text(($this->text)());
            }
        };
        $pool = new ArrayAdapter();
        foreach (['One' => $one, 'Two' => $two] as $text => $renderer) {
            $carve = new CarveRenderer(extensions: ['table_of_contents'], renderers: ['carve.toc' => $renderer], cache: $pool, cacheVersion: '1');
            self::assertStringStartsWith($text, $carve->render("= Hi\n"));
        }
    }
}
