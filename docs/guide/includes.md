# Includes and File Rendering

`include_root` must be an absolute existing directory. The bundle passes Carve's `FileResolver` to rendering and reports dependencies and include warnings from the 0.2 diagnostic channel. It refuses source files outside that root. Missing or changed included files invalidate cached file renders. A report lists up to 100 include warnings and counts the others in `suppressedWarnings`.

One render expands at most 1,000 includes, and refused includes count too. An include past the limit stays unexpanded and is reported as `include-unresolved`; `carve:lint` calls it `include-budget`. The bundle has no setting for this limit, so split a document that needs more.

```php
$renderer = new CarveRenderer(includeRoot: '/srv/docs');
$html = $renderer->renderFile('/srv/docs/index.crv');
$report = $renderer->renderFileWithReport('/srv/docs/index.crv');
```

String rendering does not read files. `renderFileAs()` accepts `html`, `text`, `markdown`, and `ansi`. The latter three targets use the built-in Carve writers. A host can pass a `WriterRegistry` to the renderer constructor to provide its own writer under one of those names. Text, Markdown, and ANSI output use the exporters of the registered extensions.
