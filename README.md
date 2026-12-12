# carve-php-media-embed

[![CI](https://img.shields.io/github/actions/workflow/status/markup-carve/carve-php-media-embed/ci.yml?branch=main&label=CI)](https://github.com/markup-carve/carve-php-media-embed/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/markup-carve/carve-php-media-embed)](https://packagist.org/packages/markup-carve/carve-php-media-embed)
[![License](https://img.shields.io/github/license/markup-carve/carve-php-media-embed)](LICENSE)

Media embed extension for `markup-carve/carve-php` 0.2. It resolves provider directives through `dereuromark/media-embed`. See the [Carve documentation](https://markup-carve.github.io/carve/).

## Install

```sh
composer require markup-carve/carve-php-media-embed
```

## Usage

```php
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use MarkupCarve\MediaEmbed\MediaEmbedExtension;

echo Carve::render('::youtube[dQw4w9WgXcQ]', new Options(extensions: [new MediaEmbedExtension()]));
```

Use `::youtube[ID]` for a standalone video. Use `:youtube[ID]` inside running text.

## Documentation

- [Carve documentation](https://markup-carve.github.io/carve/)
- [Guide](docs/guide.md)
- [Documentation index](docs/README.md)
- [Security details](docs/guide.md#security)
