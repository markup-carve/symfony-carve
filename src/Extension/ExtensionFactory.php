<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Extension;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\BlockExtensionPayloadItem;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Extension\AttributeMode;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Text;
use MarkupCarve\Carve\Extension\RenderHost;

final class ExtensionFactory
{
    /**
     * @var list<string>
     */
    public const TYPES = ['mermaid', 'plantuml', 'd2', 'graphviz', 'wavedrom', 'vega_lite', 'chart', 'abc'];

    /**
     * @param array<mixed> $entries
     *
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider>
     */
    public function createAll(array $entries): array
    {
        $definitions = [];
        foreach ($entries as $entry) {
            array_push($definitions, ...$this->create($entry));
        }

        return $definitions;
    }

    /**
     * @throws \InvalidArgumentException
     *
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider>
     */
    public function create(mixed $config): array
    {
        if (!is_string($config) && !is_array($config) && !$config instanceof ExtensionDefinition && !$config instanceof ExtensionProvider && !$config instanceof Name) {
            throw new InvalidArgumentException('A Carve extension entry needs a type.');
        }
        if ($config instanceof Name) {
            $config = $config->value;
        }
        if ($config === 'frontmatter' || $config === ['type' => 'frontmatter']) {
            return [];
        }
        if (is_string($config) && in_array($config, self::TYPES, true)) {
            return match ($config) {
                'plantuml' => [$this->diagram('plantuml'), $this->diagram('puml')],
                'graphviz' => [$this->diagram('graphviz'), $this->diagram('dot')],
                default => [$this->diagram($config)],
            };
        }

        return (new EngineExtensionFactory())->create($config);
    }

    private function diagram(string $language): ExtensionDefinition
    {
        $fence = $language === 'vega_lite' ? 'vega-lite' : $language;
        $name = 'symfony.' . $language;

        return new ExtensionDefinition(
            $name,
            '1',
            matcher: new Matcher(BlockExtensionForm::Fence, $fence),
            transform: static function (Claim $claim) use ($name): ?BlockExtension {
                $code = $claim->typedNode();
                if (!$code instanceof CodeBlock || !$claim->source instanceof BlockExtensionSource) {
                    return null;
                }

                return new BlockExtension(
                    [],
                    $name,
                    [$code->withAttrs(null)],
                    '1',
                    props: new JsonValue(json_encode(['body' => $code->value], JSON_THROW_ON_ERROR)),
                    payload: [new BlockExtensionPayloadItem('text/plain', new JsonValue(json_encode($code->value, JSON_THROW_ON_ERROR)))],
                    attrs: $code->attrs,
                    source: $claim->source,
                );
            },
            renderer: static function (TypedNode $node, RenderHost $host) use ($language): Element {
                $code = $node instanceof BlockExtension ? $node->fallback[0] ?? null : null;
                $attributes = $node instanceof BlockExtension ? self::attributes($node, $host, $language) : [];

                return new Element('pre', $attributes, [new Text($code instanceof CodeBlock ? $code->value : '')]);
            },
        );
    }

    /**
     * The authored attributes, filtered by the host, with the language class in front; an authored accessible name or
     * role replaces the default one.
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\Attribute>
     */
    private static function attributes(BlockExtension $node, RenderHost $host, string $language): array
    {
        $pairs = $node->attrs->keyValues ?? [];
        $names = array_map(static fn (array $pair): string => strtolower($pair[0]), $pairs);
        if (!in_array('role', $names, true)) {
            $pairs[] = ['role', 'img'];
        }
        if (!in_array('aria-label', $names, true) && !in_array('aria-labelledby', $names, true)) {
            $pairs[] = ['aria-label', $language];
        }
        $attrs = new Attributes($node->attrs?->id, [$language, ...$node->attrs->classes ?? []], $pairs);
        $attributes = $host->attributes($node->withAttrs($attrs), AttributeMode::Block);
        $title = $node->source?->title;
        if ($title !== null && !in_array('title', $names, true)) {
            $attributes[] = new Attribute('title', $title);
        }

        return $attributes;
    }
}
