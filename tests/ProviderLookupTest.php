<?php

declare(strict_types=1);

namespace MarkupCarve\MediaEmbed\Test;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\MediaEmbed\MediaEmbedExtension;
use MarkupCarve\MediaEmbed\MediaEmbedLinter;
use MediaEmbed\Http\HttpClientInterface;
use MediaEmbed\MediaEmbed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Providers without an iframe player, and providers whose page is requested to find the embed.
 */
class ProviderLookupTest extends TestCase
{
    /**
     * @var string
     */
    protected const URL = 'https://www.screencast.com/t/Hh4ulI0M';

    /**
     * @var string
     */
    protected const PLAYER = 'https://www.screencast.com/users/CamtasiaTraining/folders/Camtasia/media/abc-123/embed';

    /**
     * A client that answers from a list and then with null.
     *
     * @param array<string|null> $answers
     *
     * @return \MediaEmbed\Http\HttpClientInterface&object{requests: int}
     */
    protected function client(array $answers): HttpClientInterface
    {
        return new class ($answers) implements HttpClientInterface {
            public int $requests = 0;

            /**
             * @param array<string|null> $answers
             */
            public function __construct(private array $answers)
            {
            }

            /**
             * @param string $url
             * @param array<string, mixed> $options
             *
             * @return string|null
             */
            public function get(string $url, array $options = []): ?string
            {
                return $this->answers[$this->requests++] ?? null;
            }
        };
    }

    /**
     * @param \MarkupCarve\MediaEmbed\MediaEmbedExtension $extension
     * @param string $source
     *
     * @return array<string>
     */
    protected function lint(MediaEmbedExtension $extension, string $source): array
    {
        return array_map(
            static fn (Diagnostic $diagnostic): string => $diagnostic->code->value . ': ' . $diagnostic->message,
            (new MediaEmbedLinter($extension))->lint($source),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function oEmbedOnlyProviders(): array
    {
        return [
            'flickr' => ['flickr', 'https://www.flickr.com/photos/bees/2341623661/'],
            'tumblr' => ['tumblr', 'https://staff.tumblr.com/post/123456789012'],
            'bluesky' => ['bluesky', 'https://bsky.app/profile/bsky.app/post/3l6oveex3ii2l'],
            'speaker-deck' => ['speaker-deck', 'https://speakerdeck.com/holman/git-and-github-secrets'],
        ];
    }

    /**
     * @param string $slug
     * @param string $url
     *
     * @return void
     */
    #[DataProvider('oEmbedOnlyProviders')]
    public function testProviderWithoutIframePlayerIsNotClaimed(string $slug, string $url): void
    {
        $provider = (new MediaEmbed())->getProvider($slug);
        if ($provider === null || $provider->iframePlayer !== null) {
            $this->markTestSkipped('This media-embed release has no oEmbed-only ' . $slug . ' provider.');
        }
        foreach (['::media[' . $url . ']', ':media[' . $url . ']', '::' . $slug . '[' . $url . ']', '::' . $slug . '[123]'] as $source) {
            $content = substr($source, (int)strpos($source, '[') + 1, -1);
            foreach ([[], ['mode' => 'static'], ['profile' => 'comment']] as $options) {
                $html = Carve::render('Before ' . "\n\n" . $source, TestOptions::from(['extensions' => [new MediaEmbedExtension()]] + $options));
                $this->assertStringContainsString('Before', $html);
                $this->assertStringContainsString($content, $html);
                $this->assertStringNotContainsString('<iframe', $html);
            }
            $this->assertSame(
                [sprintf('media-embed-unresolved: Provider "%s" offers no iframe player for "%s", so nothing is embedded.', $slug, $content)],
                $this->lint(new MediaEmbedExtension(), $source),
            );
        }
    }

    /**
     * @return void
     */
    public function testOneLookupServesTheClaimAndEveryOutput(): void
    {
        $client = $this->client([self::PLAYER]);
        $options = TestOptions::from(['extensions' => [new MediaEmbedExtension(new MediaEmbed(httpClient: $client))]]);
        $tree = Carve::parse('::media[' . self::URL . ']{width=300}', $options);

        $html = Carve::render($tree, $options);
        $this->assertStringContainsString('<iframe', $html);
        $this->assertStringContainsString('src="' . self::PLAYER, $html);
        $this->assertStringContainsString('width="300"', $html);
        $this->assertStringContainsString('[Screencast](' . self::PLAYER, Carve::writeTo('markdown', $tree, $options));
        $this->assertSame(1, $client->requests);
    }

    /**
     * A tree read back in another process has no earlier lookup, and the new one can fail.
     *
     * @return void
     */
    public function testFailedLookupAtOutputKeepsTheFallback(): void
    {
        foreach ([':', '::'] as $marker) {
            $first = TestOptions::from(['extensions' => [new MediaEmbedExtension(new MediaEmbed(httpClient: $this->client([self::PLAYER])))]]);
            $tree = Carve::parse($marker . 'media[' . self::URL . ']', $first);
            $later = [new MediaEmbedExtension(new MediaEmbed(httpClient: $this->client([])))];
            foreach (['interactive', 'static'] as $mode) {
                $html = Carve::render($tree, TestOptions::from(['extensions' => $later, 'mode' => $mode]));
                $this->assertStringContainsString('<p><a href="' . self::PLAYER, $html);
            }
            $this->assertStringContainsString('](' . self::PLAYER, Carve::writeTo('markdown', $tree, TestOptions::from(['extensions' => $later])));
        }
    }

    /**
     * A tree claimed without a providers list must not link to a provider that the list of the output excludes.
     *
     * @return void
     */
    public function testExcludedProviderGetsNoFallback(): void
    {
        $restricted = [new MediaEmbedExtension(null, ['providers' => ['youtube']])];
        foreach (['::vimeo[123456789]', ':vimeo[123456789]', '::media[https://vimeo.com/123456789]'] as $source) {
            $tree = Carve::parse($source, TestOptions::from(['extensions' => [new MediaEmbedExtension()]]));
            foreach (['interactive', 'static'] as $mode) {
                $this->assertStringNotContainsString('vimeo', Carve::render($tree, TestOptions::from(['extensions' => $restricted, 'mode' => $mode])));
            }
            $this->assertStringNotContainsString('vimeo', Carve::writeTo('markdown', $tree, TestOptions::from(['extensions' => $restricted])));
        }

        // A catchall with the name of an allowed provider can have claimed any URL.
        $renamed = [new MediaEmbedExtension(null, ['catchall' => 'youtube'])];
        $tree = Carve::parse('::youtube[https://vimeo.com/123456789]', TestOptions::from(['extensions' => $renamed]));
        $this->assertStringNotContainsString('vimeo', Carve::render($tree, TestOptions::from(['extensions' => $restricted])));
    }

    /**
     * @return void
     */
    public function testLookupsAreKeptInALimitedNumber(): void
    {
        $client = $this->client(array_fill(0, 1002, self::PLAYER));
        $options = TestOptions::from(['extensions' => [new MediaEmbedExtension(new MediaEmbed(httpClient: $client))]]);
        $requests = [];
        foreach ([...range(0, 1000), 1000, 0] as $i) {
            Carve::render('::media[https://www.screencast.com/t/Hh4ulI' . $i . ']', $options);
            $requests[] = $client->requests;
        }
        $this->assertSame([1001, 1001, 1002], array_slice($requests, -3));
    }

    /**
     * @return void
     */
    public function testLinterReportsAFailedLookupFromOneRequest(): void
    {
        $client = $this->client([null, self::PLAYER]);

        $this->assertSame(
            ['media-embed-unresolved: The lookup of "' . self::URL . '" at provider "screencast" failed, so nothing is embedded.'],
            $this->lint(new MediaEmbedExtension(new MediaEmbed(httpClient: $client)), '::media[' . self::URL . ']'),
        );
        $this->assertSame(1, $client->requests);
    }

    /**
     * @return void
     */
    public function testFailedLookupIsRememberedForAMinute(): void
    {
        $client = $this->client([null, self::PLAYER]);
        $extension = new MediaEmbedExtension(new MediaEmbed(httpClient: $client));
        $source = '::media[' . self::URL . "]\n\n::screencast[" . self::URL . ']';

        $this->assertStringNotContainsString('<iframe', Carve::render($source, TestOptions::from(['extensions' => [$extension]])));
        $this->assertCount(2, $this->lint($extension, $source));
        $this->assertSame(1, $client->requests);

        $fetched = new ReflectionProperty(MediaEmbedExtension::class, 'fetched');
        $fetched->setValue($extension, [self::URL => [null, time() - 60]]);
        $this->assertSame([], $this->lint($extension, $source));
        $this->assertSame(2, $client->requests);
    }

    /**
     * @return void
     */
    public function testExcludedProviderIsNotRequested(): void
    {
        $client = $this->client([]);
        $extension = new MediaEmbedExtension(new MediaEmbed(httpClient: $client), ['providers' => ['youtube']]);
        $messages = [
            '::media[' . self::URL . ']' => 'media-embed-provider-not-allowed: "' . self::URL . '" resolves to provider "screencast", which the providers list does not allow.',
            '::screencast[' . self::URL . ']' => 'media-embed-provider-not-allowed: Provider "screencast" is not in the providers list, so nothing is embedded.',
            '::youtube[' . self::URL . ']' => 'media-embed-unresolved: "' . self::URL . '" is a screencast URL, not a youtube one, so nothing is embedded.',
        ];
        foreach ($messages as $source => $message) {
            $this->assertStringContainsString('class="ext-', Carve::render($source, TestOptions::from(['extensions' => [$extension]])));
            $this->assertSame([$message], $this->lint($extension, $source));
        }
        $this->assertSame(0, $client->requests);
    }
}
