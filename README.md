# symfony-carve

[![CI](https://github.com/markup-carve/symfony-carve/actions/workflows/ci.yml/badge.svg)](https://github.com/markup-carve/symfony-carve/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/packagist/php-v/markup-carve/symfony-carve)](https://packagist.org/packages/markup-carve/symfony-carve)
[![License](https://img.shields.io/packagist/l/markup-carve/symfony-carve)](LICENSE)
[![Packagist](https://img.shields.io/packagist/v/markup-carve/symfony-carve)](https://packagist.org/packages/markup-carve/symfony-carve)
[![Downloads](https://img.shields.io/packagist/dt/markup-carve/symfony-carve)](https://packagist.org/packages/markup-carve/symfony-carve)

Symfony bundle for applications that render Carve 0.2 through carve-php. It provides Twig filters, services, validation, and console commands for rendering, formatting, linting, and HTML, Markdown, GFM, and Djot import; see the [Symfony Carve documentation](https://markup-carve.github.io/symfony-carve/).

**[View the live demo →](https://markup-carve.github.io/symfony-carve-demo/)**

## Install

```sh
composer require markup-carve/symfony-carve:^0.2
```

Requires PHP `^8.2` and Symfony `^6.4` or `^7.0`. The Twig filter also requires `symfony/twig-bundle`.

## Usage

```twig
{{ '= Hello'|carve }}
```

Raw HTML is disabled and the Carve URL policy denies unsafe schemes by default. See [configuration](https://markup-carve.github.io/symfony-carve/guide/configuration) for these settings.

Style lint rules such as `heading-marker-mixed` are off by default; turn them on for `carve:lint`, `carve_lint()` and `ValidCarve` with `carve.lint.rules`:

```yaml
# config/packages/carve.yaml
carve:
  lint:
    rules:
      heading-marker-mixed: on
```

See [lint rules](https://markup-carve.github.io/symfony-carve/guide/lint) for per-call states and `carve:lint --rule`.

## Documentation

- [Symfony Carve documentation](https://markup-carve.github.io/symfony-carve/)
- [Carve documentation](https://markup-carve.github.io/carve/)
