# Configuration

```yaml
carve:
  raw_html: false
  url_policy: []
  profile: full
  mode: interactive
  sections: true
  heading_ids: keep-case
  source_lines: false
  roundtrip: false
  smart_typography: true
  soft_break_mode: newline
  symbols: {}
  labels: {}
  extensions: []
  renderers: {}
  diagrams: []
  include_root: null
  lint:
    rules: {}
  cache:
    enabled: false
    pool: cache.app
    ttl: null
    prefix: carve
    version: null
```

`raw_html: false` is the secure default. Enabling it passes `rawHtml: true` to Carve and should be reserved for trusted input. An empty `url_policy` uses the engine's secure default. A policy map can supply `allow` or `deny` scheme lists. `profile` accepts `full`, `article`, `comment`, or `minimal`. `mode` accepts `interactive` or `static`. `heading_ids` accepts `off`, `keep-case`, `lower`, `ascii`, `ascii-lower`, `ascii-strict`, or `ascii-strict-lower`.

The 0.1 `safe_mode`, three-way `raw_html`, `on_disallowed`, and `xhtml` settings have no Carve equivalents. Use `raw_html`, `url_policy`, and `profile` for content policy. `profile: null` selects the full profile. `soft_break_mode` maps to the engine `softBreak` option. Per-call `withOptions()` accepts `raw_html`, `url_policy`, `profile` or `preset`, `mode`, `sections`, `heading_ids`, `source_lines`, `smart_typography`, `soft_break_mode`, `renderers`, `roundtrip`, and `id_prefix`.

`roundtrip: true` makes HTML and Markdown output carry what an import needs to rebuild the Carve source: frontmatter goes into a `<template data-carve-frontmatter>` element, and Markdown keeps Carve containers as `<!-- carve: ... -->` comments. Use it when the output is stored and converted back, for example with `carve:convert --from=html`:

```php
$html = $renderer->withOptions(['roundtrip' => true])->render("---\ntitle: Hi\n---\n\n# One\n");
// <template data-carve-frontmatter>---
// title: Hi
// ---</template>
// <section data-carve-generated-id id="One">...

$tools->fromHtml($html); // "---\ntitle: Hi\n---\n\n= One\n"
```

`id_prefix` is a per-call option without a configuration key, because two texts on one page need two values. It puts a text before every id in the HTML and before every link to one, so equal headings and footnotes do not collide:

```twig
{{ article.body|carve({id_prefix: 'article-'}) }}
{{ comment.body|carve({id_prefix: 'comment-' ~ comment.id ~ '-'}) }}
```

The first text then writes `article-fn1` where it wrote `fn1`. `carve_file()` and the heading ids of `carve_document()` follow it too. The prefix takes ASCII letters, digits, hyphens, underscores, dots, and tildes. It does not change ids in raw HTML or in the HTML string of a host renderer, and text, Markdown, and ANSI output ignore it. The default is no prefix.

`lint.rules` turns lint rules on or off for `carve:lint`, `carve_lint()` and `ValidCarve`; see [Lint Rules](lint.md).

`renderers` maps extension names to host renderers or `standard`. The bundle registers `carve.toc` and `carve.tocPlacement` as `standard` when their respective extensions are configured. A host entry for either name takes precedence. `symbols` and `labels` are engine render maps; their names are used as written, hyphens included. `source_lines` adds source line attributes. `sections` controls section wrappers around headings. `smart_typography` defaults to true. Cache keys include every render setting and the installed engine and bundle versions. When a registered extension or renderer contains a closure, set `cache.version` to opt in to caching and change it whenever the closure changes.
