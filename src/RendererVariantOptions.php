<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve;

use MarkupCarve\Carve\Extension\Name;

/**
 * Bridges catalog renderer variants from host configuration to typed extension bundles.
 */
final readonly class RendererVariantOptions
{
    /**
     * @param array<array-key, scalar|array<array-key, scalar|array<array-key, scalar>>|object> $extensions
     * @param array<string, scalar|array<array-key, scalar|array<array-key, scalar>>|object> $renderers
     */
    public function __construct(private array $extensions, private array $renderers)
    {
    }

    /**
     * @return array<array-key, scalar|array<array-key, scalar|array<array-key, scalar>>|object>
     */
    public function extensions(): array
    {
        $extensions = $this->extensions;
        foreach ($this->renderers as $name => $renderer) {
            if (!is_array($renderer)) {
                continue;
            }
            $variant = self::variant($name, $renderer);
            if ($variant === null) {
                continue;
            }
            $found = false;
            foreach ($extensions as $index => $extension) {
                $type = is_string($extension) || $extension instanceof Name ? $extension : (is_array($extension) ? ($extension['type'] ?? null) : null);
                if (($type instanceof Name ? $type->value : $type) !== $variant['type']) {
                    continue;
                }
                $extensions[$index] = is_array($extension)
                    ? array_replace($extension, [$variant['option'] => $variant['value']])
                    : ['type' => $variant['type'], $variant['option'] => $variant['value']];
                $found = true;
            }
            if (!$found) {
                $extensions[] = ['type' => $variant['type'], $variant['option'] => $variant['value']];
            }
        }

        return $extensions;
    }

    /**
     * @param string $name
     * @param array<array-key, scalar|array<array-key, scalar>> $renderer
     */
    public static function isVariant(string $name, array $renderer): bool
    {
        return self::variant($name, $renderer) !== null;
    }

    /**
     * @param string $name
     * @param array<array-key, scalar|array<array-key, scalar>> $renderer
     *
     * @return array{type: string, option: string, value: string}|null
     */
    private static function variant(string $name, array $renderer): ?array
    {
        $typeAndOption = match ($name) {
            'carve.tabs' => ['tabs', 'mode'],
            'carve.codeGroup' => ['code_group', 'mode'],
            'carve.cite' => ['citations', 'mode'],
            'carve.smartQuotes' => ['smart_quotes', 'locale'],
            default => null,
        };
        if ($typeAndOption === null || array_keys($renderer) !== ['standard']) {
            return null;
        }
        [$type, $option] = $typeAndOption;
        $setting = $renderer['standard'];
        if (!is_array($setting) || array_keys($setting) !== [$option] || !is_string($setting[$option])) {
            return null;
        }

        return ['type' => $type, 'option' => $option, 'value' => $setting[$option]];
    }
}
