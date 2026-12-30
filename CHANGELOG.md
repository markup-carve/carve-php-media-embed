# Changelog

## [Unreleased]

## [0.2.2] - 2026-12-30

### Fixed

- A directive for a provider without an iframe player, such as Flickr, Tumblr, Bluesky or Speaker Deck, no longer aborts the whole document. Its content stays as text, and the linter says why (#50).
- If a page lookup fails after the directive was claimed, the output keeps a link instead of nothing. With a `providers` list it stays empty, and a provider outside the list is no longer requested (#50).
- URLs with a username, such as TikTok and Mastodon links, are embedded instead of staying text (#51).
- `data-carve-source` keeps escapes and writes ids and classes that the shorthand cannot hold as `id="..."` or `class="..."`, so rendering it again gives the same embed (#51).
- A block embed ends with a blank line in Markdown output. The next heading, list or paragraph used to start on the line of the link (#53).
- A malformed `start` or `t` value such as `90ss` is ignored. It used to override the timestamp in the URL (#49).
- `MediaEmbedLinter` also checks captions, admonition titles and citation parts, and reports warnings in source order (#46).
- `MediaEmbedLinter` reads `carve-lint-*` comments exactly like `Carve::lint()`: a comma may follow the keyword (#46), and a tab next to the keyword or a second space in front of it no longer works (#48).
- The Spotify example of the guide uses a full URL, because a bare id produces no player (#47).

### Improvements

- The extension keeps the result of a page lookup for a minute, also a failed one, so rendering and linting share one request (#50, #53).
- Linting documents with many findings and suppression comments is faster (#46).
- Require carve-php 0.2.4 or later (#54).

## [0.2.1] - 2026-12-12

### Fixed

- Support the published carve-php 0.2.1 typed extension and diagnostic APIs; provider embeds and lint findings work with the current engine (#43).
- Update the README and guide examples to pass `Options`, as required by carve-php 0.2.1. The old array examples raised a `TypeError` (#44).
- Clarify that a leaf embed under the `comment` or `minimal` profile degrades to a plain URL (#44).

### Improvements

- Show attribute spans in semantic name examples (#42).
- Complete the patch release citations (#45).

## [0.2.0] - 2026-12-04

### Breaking

- Port to Carve 0.2: `MediaEmbedExtension` is an `ExtensionProvider`
  passed in the `extensions` option of `Carve::render()`, with one `media-embed.<name>`
  inline extension per directive name. Static mode writes the link through the build-time
  renderer; the `comment` and `minimal` profiles replace 0.1 safe mode for the link fallback (#24)
- `MediaEmbedLinter::lint()` returns `Diagnostics\Diagnostic` objects (byte range, tree
  path); `MediaEmbedLinter::lineOf()` derives the line. `diagnose()` takes a 0.2 `Node` (#24)

### Improvements

- `linkOnly` config key writes every embed as a link (#24)
- The Markdown writer writes an embed as `[provider name](embed-url)` when the extension
  is passed to `Carve::writeTo()`; the plain-text and ANSI writers write the embed URL
  (#26, #29, #31)
- A standalone `::youtube[ID]` line renders as a block embed, for every provider and for
  `::media[...]` (#36)

## [0.1.7] - 2026-11-12

### Fixed

- `MediaEmbedLinter` honors carve-lint suppression comments
  (`carve-lint-disable`, `carve-lint-enable`, `carve-lint-disable-line`,
  `carve-lint-disable-next-line`) with the same scoping as carve-php's
  `DocumentLinter`, so a comment naming `media-embed-unresolved` or
  `media-embed-provider-not-allowed` now silences it (#20)

### Changed

- Require carve-php `^0.1.17` (#22)

## [0.1.6] - 2026-10-23

### Added

- `MediaEmbedLinter` reports media directives that render no embed:
  `media-embed-unresolved` for an unrecognized or mismatched URL or empty content,
  `media-embed-provider-not-allowed` for a provider outside the `providers` list.
  Merge its warnings with carve-php's `DocumentLinter` (#17)
- `MediaEmbedExtension::handles()` and `diagnose()` expose the same check per node (#17)

### Changed

- Require carve-php `^0.1.14` (#17)

## [0.1.5] - 2026-10-08

### Fixed

- `data-carve-source` records the directive's attribute block, so restoring a
  directive from the stamp no longer drops its id, classes, dimensions, title,
  loading hint or start offset. The block is written in canonical order
  (`#id`, then `.class`, then key-value attributes), because the authored
  spelling does not reach the renderer: `{.a class="b"}` arrives merged. The
  stamp re-renders to the same embed rather than being a byte copy of the
  source
- The stamp no longer leaves a double space before the next iframe attribute

## [0.1.4] - 2026-10-08

### Changed

- Require carve-php `^0.1.11`. Class attributes now reach the iframe merged: a
  directive written `{.a class="b c"}` emits `class="a b c"`, where the previous
  pin dropped the `.a` shorthand
- A renderer that declares the HTML target without extending `HtmlRenderer` gets
  an iframe rather than the plain-target link fallback, and safe mode and static
  mode are read through the renderer capability interfaces
- The class value is read from the merged `class` attribute rather than assembled
  from the class list, which may hold an explicit multi-name value unsplit

## [0.1.3] - 2026-08-18

### Security

- Require carve-php `^0.1.5`, which probes **every** candidate in a list-valued
  URL attribute instead of trusting the value's leading scheme.
  `srcset="safe.png 1x, javascript:alert(1) 2x"` passed the probe on its second
  entry. Upgrade if you render untrusted Carve or import untrusted HTML.

## [0.1.2] - 2026-08-10

### Changed

- Require carve-php `^0.1.4`, the current security and parser/writer
  convergence release
- Correct the Composer branch alias for the repository's `main` branch and
  pre-1.0 release line
- Move CI to the current checkout action runtime

## [0.1.1] - 2026-07-12

### Fixed

- Demo scripts fataled against the tagged release: they still imported the
  pre-rename `Carve\CarveConverter` class; now `MarkupCarve`, and the
  wildcard carve-php constraint is `^0.1.1`
- README uses a consistent 30+ provider count

## [0.1.0] - 2026-07-02

### Added
- Carve media-embed extension integrating dereuromark/media-embed with markup-carve/carve-php.
- Per-provider shorthand directive `:youtube[ID]` for direct provider lookup by slug.
- Catchall `:media[URL]` directive for URL-based provider detection across 30+ platforms.
- Directive attribute `start`/`t` for timestamp/start-offset support on providers that declare it.
- Directive attributes `title`, `loading`, `width`, `height`, `class` forwarded to the iframe.
- Graceful link degradation in safe-mode (strip/escape raw HTML) and static-mode renderers.
- Non-HTML renderer support (Markdown, PlainText, Carve) via a readable link fallback.
- Provider allowlist via `providers` config key to restrict which platforms are accepted.
