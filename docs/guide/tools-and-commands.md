# Tools, Validation, and Commands

`CarveTools::format()` uses `Carve::format()`. `lint()` maps Carve diagnostics to `LintFinding` objects with `rule`, `message`, `file`, `line`, and `column`; columns count characters, not bytes. `fromHtml()` uses the Carve HTML importer. `ValidCarve` uses Carve parse and render diagnostics for strict and profile validation; its `lint` flag calls the 0.2 lint catalog. `lint()`, `ValidCarve(rules: [...])` and `carve:lint --rule=id` turn lint rules on or off over `carve.lint.rules`; see [Lint Rules](lint.md).

Commands remain `carve:render`, `carve:fmt`, `carve:lint`, `carve:convert`. `carve:convert` accepts `html`, `markdown`, `gfm` and `djot`. `markdown` and `gfm` both read GitHub Flavored Markdown, as the 0.1 command did, so tables, task lists and strikethrough convert; `CarveTools::fromMarkdown()` does the same. All import formats need the PHP DOM extension (`ext-dom`).

`carve:convert` prints a warning on the error output for each construct that Carve could not keep, such as a dropped `<script>` or the text after the language of a code fence. The exit code stays 0. In code, `CarveTools::importResult($source, 'html')` returns the engine's `ImportResult` with the converted `source` and its `diagnostics`; `import()` and the `from...()` methods return only the source.

The engine supplies Markdown, text, and ANSI writers for the renderer, Twig filters, and commands. They apply the configured `profile` as the HTML output does, so content the profile does not allow is written as text, and a source over its length limit raises `CarveInputError`.
