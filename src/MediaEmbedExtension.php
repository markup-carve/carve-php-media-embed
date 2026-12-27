<?php

declare(strict_types=1);

namespace MarkupCarve\MediaEmbed;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Export\ExportHost;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Content;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MediaEmbed\Exception\EmbedCodeUnavailableException;
use MediaEmbed\MediaEmbed;
use MediaEmbed\Object\MediaObject;

/**
 * Claims `:<provider>[...]` and the catchall `:media[...]` inline extensions (C2-X-006) and renders them as embeds.
 * Pass an instance in the `extensions` option of `Carve::render()` (and of `parse`, `format`, `write`).
 */
class MediaEmbedExtension implements ExtensionProvider
{
    /**
     * Qualified-name prefix of the extension nodes this package creates (C2-X-001).
     *
     * @var string
     */
    public const NAME_PREFIX = 'media-embed.';

    /**
     * @var string
     */
    public const VERSION = '1';

    /**
     * Profiles for untrusted content: an embed degrades to a plain link there, as 0.1 safe mode did.
     *
     * @var array<string>
     */
    public const LINK_ONLY_PROFILES = ['comment', 'minimal'];

    protected MediaEmbed $mediaEmbed;

    /**
     * @var array<string, mixed>
     */
    protected array $config;

    /**
     * @var int
     */
    private const LOOKUP_SECONDS = 60;

    /**
     * @var int
     */
    private const LOOKUP_LIMIT = 1000;

    /**
     * Results for URLs of providers that need an HTTP lookup, so the claim, the output and the linter share one lookup.
     * The newest ones only, and only for a short time, as one extension can serve a long-running process.
     *
     * @var array<string, array{0: \MediaEmbed\Object\MediaObject|null, 1: int}> Media, null for a failed lookup, and the second it was fetched.
     */
    private array $fetched = [];

    /**
     * @param \MediaEmbed\MediaEmbed|null $mediaEmbed
     * @param array<string, mixed> $config
     */
    public function __construct(?MediaEmbed $mediaEmbed = null, array $config = [])
    {
        $this->mediaEmbed = $mediaEmbed ?? new MediaEmbed();
        $this->config = $config + [
            'catchall' => 'media',
            'providers' => null,
            'linkOnly' => false,
        ];
    }

    /**
     * One definition per directive name: the catchall and every provider slug MediaEmbed knows.
     *
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    public function definitions(): array
    {
        $names = array_unique(array_merge([(string)$this->config['catchall']], array_map('strval', array_keys($this->mediaEmbed->getHosts()))));
        $definitions = [];
        foreach ($names as $name) {
            foreach (['inline', 'leaf'] as $form) {
                $definitions[] = (new ExtensionDefinition(
                    self::NAME_PREFIX . $name . ($form === 'leaf' ? '.leaf' : ''),
                    self::VERSION,
                    [],
                    matcher: new Matcher($form === 'leaf' ? BlockExtensionForm::Leaf : InlineExtensionForm::Inline, $name),
                    transform: fn (Claim $claim): ?TypedNode => $this->claim($claim),
                    renderer: fn (TypedNode $node, RenderHost $host): Raw|Content => $this->output($this->renderEmbed(TypedTree::toInternal($node), $host), $node, $host),
                    buildTimeRenderer: fn (TypedNode $node, RenderHost $host): Raw|Content => $this->output($this->renderLink(TypedTree::toInternal($node)), $node, $host),
                    trustedRaw: true,
                ))->withExporter(ExportTarget::Markdown, fn (TypedNode $node, ExportHost $host): string => $this->markdownLink(TypedTree::toInternal($node)) ?: ($this->isRestricted() ? '' : $host->fallback()));
            }
        }

        return $definitions;
    }

    /**
     * Turn a resolvable directive into an extension node; an unresolvable one stays the core node (the transform returns null),
     * which the engine renders as its unclaimed-extension span.
     *
     * @param \MarkupCarve\Carve\Extension\Claim $claim
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    protected function claim(Claim $claim): ?TypedNode
    {
        $claimed = TypedTree::toInternal($claim->typedNode());
        $content = $this->content($claimed);
        $media = $this->resolveNode($claim->name, $content, self::attrs($claimed));
        if ($media === null) {
            return null;
        }
        $label = new Node('text', []);
        $label->f['value'] = $media->getEmbedSrc();
        $link = new Node('link', [$label]);
        $link->f['href'] = $media->getEmbedSrc();
        $node = new Node($claim->form === BlockExtensionForm::Leaf ? 'block_extension' : 'inline_extension', []);
        $node->f = [
            'name' => self::NAME_PREFIX . $claim->name . ($claim->form === BlockExtensionForm::Leaf ? '.leaf' : ''),
            'version' => self::VERSION,
            'props' => ['type' => $claim->name, 'content' => $content],
            'fallback' => $claim->form === BlockExtensionForm::Leaf ? [new Node('paragraph', [$link])] : [$link],
        ];

        return TypedTree::fromEncoded((new TreeEncoder())->encode($node, null));
    }

    /**
     * The written HTML, or the fallback the claim stored where the media no longer resolves. With a
     * `providers` list there is no fallback, as it can link to the player of an excluded provider.
     *
     * @param string $html
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     *
     * @return \MarkupCarve\Carve\Extension\Output\Raw|\MarkupCarve\Carve\Extension\Output\Content
     */
    private function output(string $html, TypedNode $node, RenderHost $host): Raw|Content
    {
        return match (true) {
            $html === '' && $this->isRestricted() => new Raw(''),
            $html === '' && $node instanceof BlockExtension => $host->blocks($node->fallback ?? []),
            $html === '' && $node instanceof InlineExtension => $host->inlines($node->fallback ?? []),
            default => new Raw($html),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     *
     * @return string Empty when the media does not resolve.
     */
    protected function renderEmbed(Node $node, RenderHost $host): string
    {
        if ($this->config['linkOnly'] || in_array($host->profile->value, self::LINK_ONLY_PROFILES, true)) {
            return $this->renderLink($node);
        }
        $media = $this->mediaFor($node);
        if ($media === null) {
            return '';
        }

        return $this->stampSource($media->getEmbedCode(), $node);
    }

    /**
     * The link an embed degrades to: in static mode (C2-X-052), a link-only profile, or with `linkOnly`.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string Empty when the media does not resolve.
     */
    protected function renderLink(Node $node): string
    {
        $media = $this->mediaFor($node);
        if ($media === null) {
            return '';
        }

        $html = $this->stampSource($this->linkFallback($media), $node);

        return $node->type === 'block_extension' ? '<p>' . $html . '</p>' : $html;
    }

    /**
     * Write a provider link for Markdown while leaving the core URL fallback intact.
     */
    protected function markdownLink(Node $node): string
    {
        $media = $this->mediaFor($node);
        if ($media === null) {
            return '';
        }

        $name = preg_replace('/([\\\\`*_{}\[\]()#+.!|<>~-])/u', '\\\\$1', $media->name()) ?? $media->name();
        $href = preg_replace_callback(
            '/[\x00-\x20\x7F<>()\\\\]/',
            static fn (array $match): string => rawurlencode($match[0]),
            $media->getEmbedSrc(),
        ) ?? $media->getEmbedSrc();

        // The engine joins block output as it is, so a block ends with its own blank line.
        return '[' . $name . '](' . $href . ')' . ($node->type === 'block_extension' ? "\n\n" : '');
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MediaEmbed\Object\MediaObject|null
     */
    protected function mediaFor(Node $node): ?MediaObject
    {
        $props = is_array($node->f['props'] ?? null) ? $node->f['props'] : [];

        return $this->resolveNode((string)($props['type'] ?? ''), (string)($props['content'] ?? ''), self::attrs($node));
    }

    /**
     * @param \MediaEmbed\Object\MediaObject $media
     *
     * @return string
     */
    protected function linkFallback(MediaObject $media): string
    {
        $href = htmlspecialchars($media->getEmbedSrc(), ENT_QUOTES, 'UTF-8');
        $text = htmlspecialchars($media->name(), ENT_QUOTES, 'UTF-8');

        return '<a href="' . $href . '" rel="noopener noreferrer">' . $text . '</a>';
    }

    /**
     * @param string $type
     * @param string $content
     * @param int|null $width Per-directive width override (takes precedence over config).
     * @param int|null $height Per-directive height override (takes precedence over config).
     *
     * @return \MediaEmbed\Object\MediaObject|null
     */
    protected function resolve(string $type, string $content, ?int $width = null, ?int $height = null): ?MediaObject
    {
        $content = trim($content);
        if ($content === '') {
            return null;
        }

        $isCatchall = $type === $this->config['catchall'];
        if (!$isCatchall && !$this->allows($type)) {
            return null;
        }
        if (!$isCatchall && !$this->isUrl($content)) {
            return $this->applyDimensions($this->playable($this->mediaEmbed->parseId($content, $type)), $width, $height);
        }

        $permits = fn (string $slug): bool => $isCatchall ? $this->allows($slug) : $slug === $type;
        $fetches = $this->fetchesPage($content);
        if ($fetches && !$permits((string)$this->mediaEmbed->getProviderForUrl($content)?->slug)) {
            return null;
        }

        $known = $fetches ? $this->fetched[$content] ?? null : null;
        $isFresh = $known !== null && time() - $known[1] < self::LOOKUP_SECONDS;
        $media = $isFresh ? $known[0] : $this->playable($this->mediaEmbed->parseUrl($content));
        if ($fetches && !$isFresh) {
            unset($this->fetched[$content]);
            $this->fetched = array_slice($this->fetched, 1 - self::LOOKUP_LIMIT, null, true) + [$content => [$media, time()]];
        }
        if ($media === null || !$permits($media->slug())) {
            return null;
        }

        return $this->applyDimensions($media, $width, $height);
    }

    /**
     * Whether parseUrl() can request the page of this URL. Only then is the provider looked up first, as that
     * matches the URL a second time.
     *
     * @param string $url
     *
     * @return bool
     */
    private function fetchesPage(string $url): bool
    {
        foreach ($this->mediaEmbed->getHosts() as $host) {
            if (empty($host['fetch-match'])) {
                continue;
            }
            foreach ((array)$host['url-match'] as $pattern) {
                if (preg_match('~' . $pattern . '~imu', $url) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return bool
     */
    private function isRestricted(): bool
    {
        return is_array($this->config['providers']);
    }

    /**
     * Whether the `providers` list, which also gates the catchall, allows this provider.
     *
     * @param string $slug
     *
     * @return bool
     */
    private function allows(string $slug): bool
    {
        $providers = $this->config['providers'];

        return !is_array($providers) || in_array($slug, $providers, true);
    }

    /**
     * @param string $content
     *
     * @return bool
     */
    private function isUrl(string $content): bool
    {
        return preg_match('/^https?:\/\//i', $content) === 1;
    }

    /**
     * The media object, or null for a provider that offers oEmbed only and so has no iframe to write.
     *
     * @param \MediaEmbed\Object\MediaObject|null $media
     *
     * @return \MediaEmbed\Object\MediaObject|null
     */
    private function playable(?MediaObject $media): ?MediaObject
    {
        try {
            $media?->getEmbedSrc();
        } catch (EmbedCodeUnavailableException) {
            return null;
        }

        return $media;
    }

    /**
     * Whether a directive of this name is one this extension renders: the catchall
     * or a provider slug the MediaEmbed instance knows.
     *
     * @param string $type
     *
     * @return bool
     */
    public function handles(string $type): bool
    {
        return $type === $this->config['catchall'] || isset($this->mediaEmbed->getHosts()[$type]);
    }

    /**
     * Why a handled directive renders no embed, as `[rule, message]`, or null when it
     * embeds (or is not a directive this extension handles).
     *
     * @param \MarkupCarve\Carve\Node $node A core `inline_extension` or `leaf_extension` node.
     *
     * @return array{0: string, 1: string}|null
     */
    public function diagnose(Node $node): ?array
    {
        if ($node->type !== 'inline_extension' && $node->type !== 'leaf_extension') {
            return null;
        }
        $type = (string)($node->f['name'] ?? '');
        if (!$this->handles($type)) {
            return null;
        }

        $content = trim($this->content($node));
        if ($content === '') {
            return [MediaEmbedLinter::RULE_UNRESOLVED, sprintf('"%s%s[]" names no media, so nothing is embedded.', $node->type === 'leaf_extension' ? '::' : ':', $type)];
        }
        if ($this->resolve($type, $content) !== null) {
            return null;
        }

        $isCatchall = $type === $this->config['catchall'];
        if (!$isCatchall && !$this->allows($type)) {
            return [MediaEmbedLinter::RULE_PROVIDER_NOT_ALLOWED, sprintf('Provider "%s" is not in the providers list, so nothing is embedded.', $type)];
        }

        $isUrl = $this->isUrl($content);
        $provider = $isCatchall || $isUrl ? $this->mediaEmbed->getProviderForUrl($content) : $this->mediaEmbed->getProvider($type);
        $slug = $provider->slug ?? $type;
        if ($isCatchall && $provider === null) {
            return [MediaEmbedLinter::RULE_UNRESOLVED, sprintf('No provider recognizes "%s", so nothing is embedded.', $content)];
        }
        if ($isCatchall && !$this->allows($slug)) {
            return [MediaEmbedLinter::RULE_PROVIDER_NOT_ALLOWED, sprintf('"%s" resolves to provider "%s", which the providers list does not allow.', $content, $slug)];
        }
        if (!$isCatchall && $slug !== $type) {
            return [MediaEmbedLinter::RULE_UNRESOLVED, sprintf('"%s" is a %s URL, not a %s one, so nothing is embedded.', $content, $slug, $type)];
        }
        if ($provider !== null && $provider->iframePlayer === null) {
            return [MediaEmbedLinter::RULE_UNRESOLVED, sprintf('Provider "%s" offers no iframe player for "%s", so nothing is embedded.', $slug, $content)];
        }
        if ($provider !== null && ($isCatchall || $isUrl)) {
            return [MediaEmbedLinter::RULE_UNRESOLVED, sprintf('The lookup of "%s" at provider "%s" failed, so nothing is embedded.', $content, $slug)];
        }

        return [MediaEmbedLinter::RULE_UNRESOLVED, sprintf('"%s" is not a %s URL or id, so nothing is embedded.', $content, $type)];
    }

    /**
     * @param string $type
     * @param string $content
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return \MediaEmbed\Object\MediaObject|null
     */
    private function resolveNode(string $type, string $content, ?Attrs $attrs): ?MediaObject
    {
        $width = $this->parsePositiveInt($attrs?->get('width'));
        $height = $this->parsePositiveInt($attrs?->get('height'));

        $media = $this->resolve($type, $content, $width, $height);
        $media = $this->applyStartOffset($media, $attrs);

        return $this->applyIframeAttributes($media, $attrs);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Attrs|null
     */
    private static function attrs(Node $node): ?Attrs
    {
        $attrs = $node->f['attrs'] ?? null;

        return $attrs instanceof Attrs ? $attrs : null;
    }

    /**
     * Stamp the rendered embed with its Carve source (data-carve-source) so a
     * WYSIWYG round-trip can rebuild the directive: the rendered iframe URL
     * cannot be reversed reliably.
     *
     * The attribute block is written back in canonical order rather than the
     * authored spelling, which does not survive to the renderer: `{.a class="b"}`
     * and `{class="a b"}` both arrive merged. So the stamp re-renders to the same
     * embed, it is not a byte copy of what the author typed.
     *
     * @param string $html Rendered embed markup (iframe or link fallback).
     * @param \MarkupCarve\Carve\Node $node The extension node.
     *
     * @return string
     */
    private function stampSource(string $html, Node $node): string
    {
        $props = is_array($node->f['props'] ?? null) ? $node->f['props'] : [];
        $content = (string)($props['content'] ?? '');
        // The engine's source record keeps the escapes that the plain content has lost, but is stale once the props were edited.
        $body = (string)($node->f['source']['body'] ?? '');
        if (preg_replace('/\\\\([[:punct:]])/', '$1', $body) !== $content) {
            $body = addcslashes($content, '\\/[]{}<*_`~^@#');
        }
        $source = ($node->type === 'block_extension' ? '::' : ':') . ($props['type'] ?? '') . '[' . $body . ']'
            . $this->attributeBlock(self::attrs($node));
        $stamp = 'data-carve-source="' . htmlspecialchars($source, ENT_QUOTES, 'UTF-8') . '"';

        return preg_replace_callback(
            '/<(iframe|a|span|div)\b/i',
            fn (array $m): string => '<' . $m[1] . ' ' . $stamp,
            $html,
            1,
        ) ?? $html;
    }

    /**
     * Spell the node's merged attributes as a Carve attribute block, or an empty
     * string when it carries none.
     *
     * Order is `#id`, then one `.class` per class in list order, then the
     * remaining key-value attributes in the order the parser merged them. An id
     * or class the shorthand cannot hold is written as `id="..."` or `class="..."`.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return string
     */
    private function attributeBlock(?Attrs $attrs): string
    {
        if ($attrs === null) {
            return '';
        }
        $parts = [];

        if (($attrs->id ?? '') !== '') {
            $parts[] = $this->isShorthandName($attrs->id) ? '#' . $attrs->id : $this->attribute('id', $attrs->id);
        }

        foreach ($attrs->classes as $class) {
            $parts[] = $this->isShorthandName($class) ? '.' . $class : $this->attribute('class', $class);
        }

        foreach ($attrs->pairs as [$name, $value]) {
            $parts[] = $this->attribute($name, $value);
        }

        return $parts === [] ? '' : '{' . implode(' ', $parts) . '}';
    }

    /**
     * @param string $name
     *
     * @return bool
     */
    private function isShorthandName(string $name): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]+\z/', $name) === 1;
    }

    /**
     * @param string $name
     * @param string $value
     *
     * @return string
     */
    private function attribute(string $name, string $value): string
    {
        return $name . '="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    /**
     * The written URL or id. A mention or tag on its own is neither; as an id it would give a player without a video.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private function content(Node $node): string
    {
        $children = array_values(array_filter($node->children ?? [], fn (Node $child): bool => $child->type !== 'text' || trim((string)($child->f['value'] ?? '')) !== ''));
        if (count($children) === 1 && in_array($children[0]->type, ['mention', 'tag'], true)) {
            return '';
        }

        return $this->extractChildText($node);
    }

    /**
     * Recursively collect the plain text of a node's children.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return string
     */
    private function extractChildText(Node $node): string
    {
        $text = '';
        foreach ($node->children ?? [] as $child) {
            // Smart punctuation, mentions and tags keep their source spelling: an id or URL means the typed bytes.
            $value = match ($child->type) {
                'smart_punctuation' => $child->f['source'] ?? null,
                'mention' => '@' . ($child->f['target'] ?? ''),
                'tag' => '#' . ($child->f['name'] ?? ''),
                default => $child->f['value'] ?? null,
            };
            $text .= is_string($value) ? $value : $this->extractChildText($child);
        }

        return $text;
    }

    /**
     * Apply width/height to the media object. Per-directive values take precedence over config.
     *
     * @param \MediaEmbed\Object\MediaObject|null $media
     * @param int|null $width Per-directive override; falls back to config when null.
     * @param int|null $height Per-directive override; falls back to config when null.
     *
     * @return \MediaEmbed\Object\MediaObject|null
     */
    private function applyDimensions(?MediaObject $media, ?int $width = null, ?int $height = null): ?MediaObject
    {
        if ($media === null) {
            return null;
        }

        $w = $width ?? (isset($this->config['width']) ? (int)$this->config['width'] : null);
        $h = $height ?? (isset($this->config['height']) ? (int)$this->config['height'] : null);

        if ($w !== null) {
            $media = $media->withWidth($w);
        }
        if ($h !== null) {
            $media = $media->withHeight($h);
        }

        return $media;
    }

    /**
     * Apply allowlisted iframe attributes from the directive node: title, loading, CSS classes.
     *
     * Only a fixed set of known-safe attribute names is forwarded; arbitrary author attributes
     * are intentionally NOT passed through.
     *
     * @param \MediaEmbed\Object\MediaObject|null $media
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return \MediaEmbed\Object\MediaObject|null
     */
    private function applyIframeAttributes(?MediaObject $media, ?Attrs $attrs): ?MediaObject
    {
        if ($media === null || $attrs === null) {
            return $media;
        }

        // title - accessibility label for the iframe
        $title = $attrs->get('title');
        if ($title !== null && $title !== '') {
            $media = $media->withAttribute('title', $title);
        }

        // loading - lazy/eager only; any other value is silently ignored
        $loading = $attrs->get('loading');
        if ($loading === 'lazy' || $loading === 'eager') {
            $media = $media->withAttribute('loading', $loading);
        }

        // CSS classes: 0.2 merges the `.class` shorthand and `class="..."` into one list (C2-A-035).
        $class = $attrs->classes === [] ? null : implode(' ', $attrs->classes);
        if ($class !== null) {
            $media = $media->withAttribute('class', $class);
        }

        return $media;
    }

    /**
     * Parse a string as a positive integer; returns null for empty, non-numeric, or non-positive input.
     *
     * @param string|null $value
     *
     * @return int|null
     */
    private function parsePositiveInt(?string $value): ?int
    {
        if ($value === null || $value === '' || !ctype_digit($value)) {
            return null;
        }
        $int = (int)$value;

        return $int > 0 ? $int : null;
    }

    /**
     * Apply a start-offset to the media object if the node carries a `start` or `t` attribute
     * and the resolved provider supports timestamps.
     *
     * Accepts an optional trailing 's' suffix (e.g. '90s' → 90). Invalid or non-numeric values
     * are silently ignored. Providers that do not declare `supports-timestamp` are also skipped.
     *
     * When both a URL-embedded timestamp and a `start`/`t` attribute are present, the attribute
     * wins because it is applied after the MediaObject is constructed.
     *
     * @param \MediaEmbed\Object\MediaObject|null $media
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return \MediaEmbed\Object\MediaObject|null
     */
    private function applyStartOffset(?MediaObject $media, ?Attrs $attrs): ?MediaObject
    {
        if ($media === null || $attrs === null) {
            return $media;
        }

        // Prefer 'start'; fall back to 't' (YouTube-style alias).
        $raw = $attrs->get('start') ?? $attrs->get('t');
        if ($raw === null) {
            return $media;
        }

        // Digits with one optional trailing 's' (e.g. '90s' → 90); anything else is silently ignored.
        if (preg_match('/\A([0-9]+)s?\z/', (string)$raw, $match) !== 1) {
            return $media;
        }

        $seconds = (int)$match[1];

        // Only apply when the resolved provider declares timestamp support.
        $stub = $this->mediaEmbed->getHosts()[$media->slug()] ?? null;
        if ($stub === null || empty($stub['supports-timestamp'])) {
            return $media;
        }

        $media = $media->withParam($stub['timestamp-param'] ?? 'start', $seconds);

        return $media;
    }
}
