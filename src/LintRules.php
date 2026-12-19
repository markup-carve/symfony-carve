<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve;

use InvalidArgumentException;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\LintRule;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Options;

/**
 * Lint rules turned on or off by id, validated once from the bundle configuration or a caller's map.
 */
final readonly class LintRules
{
    /**
     * @var string
     */
    private const PLATFORM_PREFIX = 'platform-';

    /**
     * @param array<string, \MarkupCarve\Carve\Option\RuleState> $byId
     */
    public function __construct(public array $byId = [])
    {
    }

    /**
     * @param array<array-key, \MarkupCarve\Carve\Option\RuleState|string|bool|int|float|null> $rules Rule id to `'on'`, `'off'`, a boolean or a `RuleState`.
     *
     * @throws \InvalidArgumentException
     */
    public static function from(array $rules): self
    {
        $byId = [];
        foreach ($rules as $id => $state) {
            if (!is_string($id) || LintRule::tryFrom($id) === null) {
                throw new InvalidArgumentException(sprintf('Carve lint rule "%s" is not known.', $id));
            }
            $byId[$id] = self::state($id, $state);
        }

        return new self($byId);
    }

    /**
     * The rules of this set with `$overrides` taking precedence.
     */
    public function with(self $overrides): self
    {
        return $overrides->byId === [] ? $this : new self(array_merge($this->byId, $overrides->byId));
    }

    /**
     * The engine runs `platform-*` rules only for a selected platform, so turning one on selects GitHub (the only
     * platform) and keeps the unlisted platform rules off.
     */
    public function options(?Includes $includes = null): Options
    {
        $byId = $this->byId;
        $platforms = [];
        foreach ($byId as $id => $state) {
            if ($state === RuleState::On && str_starts_with($id, self::PLATFORM_PREFIX)) {
                $platforms = [Platform::Github];
            }
        }
        if ($platforms !== []) {
            foreach (LintRule::cases() as $rule) {
                if (str_starts_with($rule->value, self::PLATFORM_PREFIX)) {
                    $byId[$rule->value] ??= RuleState::Off;
                }
            }
        }

        return new Options(includes: $includes, platforms: $platforms, rules: $byId);
    }

    private static function state(string $id, RuleState|string|float|int|bool|null $state): RuleState
    {
        if ($state instanceof RuleState) {
            return $state;
        }
        if (is_bool($state)) {
            return $state ? RuleState::On : RuleState::Off;
        }

        return (is_string($state) ? RuleState::tryFrom($state) : null)
            ?? throw new InvalidArgumentException(sprintf('Carve lint rule "%s" must be "on" or "off".', $id));
    }
}
