<?php

declare(strict_types=1);

namespace MarkupCarve\SymfonyCarve\Tests;

use InvalidArgumentException;
use MarkupCarve\Carve\Option\Platform;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\SymfonyCarve\CarveTools;
use MarkupCarve\SymfonyCarve\LintRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LintRulesTest extends TestCase
{
    /**
     * @var string
     */
    private const MIXED_HEADINGS = "= A\n\n## B\n";

    public function testStyleRulesAreOffUnlessTurnedOn(): void
    {
        self::assertSame([], (new CarveTools())->lint(self::MIXED_HEADINGS));

        $findings = (new CarveTools(['heading-marker-mixed' => 'on']))->lint(self::MIXED_HEADINGS);
        self::assertCount(1, $findings);
        self::assertSame('heading-marker-mixed', $findings[0]->rule);
        self::assertSame(1, $findings[0]->line);
    }

    public function testPerCallRulesOverrideTheConfiguredOnes(): void
    {
        $tools = new CarveTools(['heading-marker-mixed' => 'on']);

        self::assertSame([], $tools->lint(self::MIXED_HEADINGS, rules: ['heading-marker-mixed' => 'off']));
        self::assertCount(1, (new CarveTools())->lint(self::MIXED_HEADINGS, rules: ['heading-marker-mixed' => true]));
    }

    public function testADefaultOnRuleCanBeTurnedOff(): void
    {
        $findings = (new CarveTools())->lint("**bold**\n");
        self::assertNotSame([], $findings);

        self::assertSame([], (new CarveTools([$findings[0]->rule => 'off']))->lint("**bold**\n"));
    }

    public function testStatesAcceptStringsBooleansAndEnumCases(): void
    {
        $rules = LintRules::from(['plus-attach' => 'on', 'heading-marker-mixed' => false, 'table-column-arity' => RuleState::On]);

        self::assertSame(
            ['plus-attach' => RuleState::On, 'heading-marker-mixed' => RuleState::Off, 'table-column-arity' => RuleState::On],
            $rules->byId,
        );
    }

    /**
     * @return array<string, array{array<array-key, string|bool|int|null>, string}>
     */
    public static function invalidRules(): array
    {
        return [
            'unknown id' => [['heading-marker-mixd' => 'on'], 'not known'],
            'snake case id' => [['heading_marker_mixed' => 'on'], 'not known'],
            'list entry' => [['heading-marker-mixed'], 'not known'],
            'bad state' => [['heading-marker-mixed' => 'yes'], 'must be "on" or "off"'],
            'null state' => [['heading-marker-mixed' => null], 'must be "on" or "off"'],
            'integer state' => [['heading-marker-mixed' => 1], 'must be "on" or "off"'],
        ];
    }

    /**
     * @param array<array-key, string|bool|int|null> $rules
     * @param string $message
     */
    #[DataProvider('invalidRules')]
    public function testInvalidRulesThrow(array $rules, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        LintRules::from($rules);
    }

    public function testAPlatformRuleSelectsGithubAndKeepsTheOtherPlatformRuleOff(): void
    {
        $options = LintRules::from(['platform-mention-token' => 'on'])->options();

        self::assertSame([Platform::Github], $options->platforms);
        self::assertSame(RuleState::On, $options->rules['platform-mention-token']);
        self::assertSame(RuleState::Off, $options->rules['platform-issue-reference']);
        self::assertSame([], LintRules::from(['plus-attach' => 'on'])->options()->platforms);
    }

    public function testAPlatformRuleReportsAMention(): void
    {
        $source = "Thanks \\@octocat\n";

        self::assertSame([], (new CarveTools())->lint($source));
        $rules = array_map(
            static fn ($finding): string => $finding->rule,
            (new CarveTools(['platform-mention-token' => 'on']))->lint($source),
        );
        self::assertSame(['platform-mention-token'], $rules);
    }
}
