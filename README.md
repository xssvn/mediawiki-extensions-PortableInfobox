# PortableInfobox

**PortableInfobox** is an extension for MediaWiki that provides [Fandom-style infoboxes](https://community.fandom.com/wiki/Help:Infoboxes).

This version is a fork of [Universal Omega's port](https://github.com/Universal-Omega/PortableInfobox) of the original Fandom extension. It adds Parsoid support and various markup to that of Fandom's latest iteration.

Requires MediaWiki 1.47 or later.

## Installation

### Using [phuo](https://github.com/t7ru/phuo)

```sh
phuo add github:xssvn/PortableInfobox
```

### Traditional

```sh
git clone https://github.com/xssvn/mediawiki-extensions-PortableInfobox.git extensions/PortableInfobox
```

In `LocalSettings.php`:

```php
wfLoadExtension( 'PortableInfobox' );
```

## Configuration

Upstream's [options](https://github.com/Universal-Omega/PortableInfobox#configuration) still apply, except `$wgPortableInfoboxResponsiblyOpenCollapsed` now defaults to `false`. New additions include:

- `$wgPortableInfoboxDefaultTheme`: theme used when an infobox doesn't set one (default: `"wikia"`)
- `$wgPortableInfoboxAddSearchAux`: add the `searchaux` class so MediaWiki indexes infobox text as auxiliary, separate from the page text (default: `false`)
- `$wgPortableInfoboxAddNoExcerpt`: add the `noexcerpt` class so TextExtracts skips infoboxes (default: `false`)

## License

[GPLv3](./LICENSE)
