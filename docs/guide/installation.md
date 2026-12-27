# Installation

Install the published 0.2 release from Packagist. Composer will also install the published carve-php 0.2 engine.

```sh
composer require markup-carve/symfony-carve:^0.2
```

Converting documents into Carve (`carve:convert`, `CarveTools::fromHtml()`, `fromMarkdown()` and `fromDjot()`) also needs the PHP DOM extension (`ext-dom`). Rendering, formatting and linting work without it.

Register the bundle (Symfony Flex does this automatically; otherwise add it to `config/bundles.php`):

```php
return [
    // ...
    MarkupCarve\SymfonyCarve\CarveBundle::class => ['all' => true],
];
```
