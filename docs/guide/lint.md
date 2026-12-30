# Lint Rules

`carve:lint`, `CarveTools::lint()`, the Twig `carve_lint()` function and `ValidCarve(lint: true)` run the carve-php lint rule catalog. Some rules are off unless you turn them on: the eight style rules that carve-php 0.2.3 turned off (`block-opener-overindented`, `fence-closer-indented`, `figure-group-single-panel`, `heading-marker-mixed`, `list-item-block-overindented`, `plus-attach`, `slash-emphasis-across-lines` and `table-column-arity`), `duplicate-reference-url`, `emphasis-as-heading`, `non-descriptive-link-text`, `references-placement-in-container`, the Djot migration rules and the platform rules. Any rule can be turned off.

`markdown-table-separator-row` is on by default since carve-php 0.2.4. It reports a row such as `|---|---|` from a pasted Markdown table, which Carve reads as an ordinary row of dashes. Mark the header cells with `|=` and delete the row.

## Configuration

`carve.lint.rules` maps rule ids to `on` or `off` (`true` and `false` work too). It applies to every lint entry point:

```yaml
# config/packages/carve.yaml
carve:
  lint:
    rules:
      heading-marker-mixed: on
      table-column-arity: on
      markdown-strong-double-star: off
```

An unknown rule id or state fails the container build with an `InvalidConfigurationException`, so a typo does not silently lint with the defaults.

The `platform-mention-token` and `platform-issue-reference` rules check GitHub-style mentions and issue references. Turning one of them on selects the GitHub platform for the run; the other stays off unless it is turned on as well.

## Per call

Each entry point takes its own map, applied over `carve.lint.rules`:

::: code-group

```php [Service]
use MarkupCarve\SymfonyCarve\CarveTools;

$findings = $tools->lint($source, rules: ['heading-marker-mixed' => 'on']);
```

```php [Validation]
use MarkupCarve\SymfonyCarve\Validator\ValidCarve;

#[ValidCarve(lint: true, rules: ['plus-attach' => 'on'])]
public string $body = '';
```

```twig [Twig]
{% for finding in carve_lint(source, {'heading-marker-mixed': 'on'}) %}
  {{ finding.line }}: {{ finding.rule }} {{ finding.message }}
{% endfor %}
```

```sh [Console]
# A bare id turns the rule on; id=off turns it off.
bin/console carve:lint content --rule=heading-marker-mixed --rule=markdown-strong-double-star=off
```

:::

For a file `doc.crv` holding `= A`, a blank line and `## B`, `bin/console carve:lint doc.crv` reports no problems. With `--rule=heading-marker-mixed` it lists `doc.crv:1:1`, `heading-marker-mixed` and "This document mixes the two heading markers. carve fmt rewrites the hash to the equals sign.", and exits 1.

The rule ids and their default states are in the [Carve lint rule catalog](https://github.com/markup-carve/carve/blob/main/spec/0.2/data/lint-rules.json).
