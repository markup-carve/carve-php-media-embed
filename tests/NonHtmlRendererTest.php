<?php

declare(strict_types=1);

namespace MarkupCarve\MediaEmbed\Test;

use MarkupCarve\Carve\Carve;
use MarkupCarve\MediaEmbed\MediaEmbedExtension;
use PHPUnit\Framework\TestCase;

/**
 * The 0.2 exporters use target-specific output when registered, and otherwise use the core fallback.
 */
class NonHtmlRendererTest extends TestCase
{
    /**
     * @param string $target
     * @param string $source
     *
     * @return string
     */
    protected function write(string $target, string $source): string
    {
        $extensions = TestOptions::from(['extensions' => [new MediaEmbedExtension()]]);

        return Carve::writeTo($target, Carve::parse($source, $extensions), $extensions);
    }

    /**
     * @return void
     */
    public function testMarkdownTargetEmitsLink(): void
    {
        $out = $this->write('markdown', ':youtube[dQw4w9WgXcQ]');

        $this->assertStringContainsString('dQw4w9WgXcQ', $out);
        $this->assertStringNotContainsString('<iframe', $out);
    }

    /**
     * @return void
     */
    public function testMarkdownTargetUsesProviderTitle(): void
    {
        $out = $this->write('markdown', ':youtube[dQw4w9WgXcQ]');

        $this->assertSame("[YouTube](//www.youtube.com/embed/dQw4w9WgXcQ?wmode=transparent)\n", $out);
    }

    public function testMarkdownUsesResolvedProviderForCatchallAndProviderDirectives(): void
    {
        $source = ':vimeo[76979871] :media[https://vimeo.com/76979871]';

        $this->assertSame(
            "[Vimeo](//player.vimeo.com/video/76979871?wmode=transparent) [Vimeo](//player.vimeo.com/video/76979871?wmode=transparent)\n",
            $this->write('markdown', $source),
        );
    }

    public function testMarkdownSeparatesABlockEmbedFromTheNextBlock(): void
    {
        $youtube = '[YouTube](//www.youtube.com/embed/abc?wmode=transparent)';
        $vimeo = '[Vimeo](//player.vimeo.com/video/123?wmode=transparent)';
        $documents = [
            "Before\n\n::youtube[abc]\n\nAfter\n" => "Before\n\n" . $youtube . "\n\nAfter\n",
            "::youtube[abc]\n\n::vimeo[123]\n" => $youtube . "\n\n" . $vimeo . "\n",
            "> ::youtube[abc]\n>\n> After\n" => '> ' . $youtube . "\n>\n> After\n",
            "- a\n\n  ::youtube[abc]\n\n  After\n" => "- a\n\n  " . $youtube . "\n\n  After\n",
            "- ::youtube[abc]\n- b\n" => '- ' . $youtube . "\n- b\n",
        ];
        foreach ($documents as $source => $markdown) {
            $this->assertSame($markdown, $this->write('markdown', $source));
        }
    }

    public function testUnregisteredExportKeepsCoreFallback(): void
    {
        $extensions = TestOptions::from(['extensions' => [new MediaEmbedExtension()]]);
        $tree = Carve::parse(':youtube[dQw4w9WgXcQ]', $extensions);

        $this->assertSame(
            "[//www.youtube.com/embed/dQw4w9WgXcQ?wmode=transparent](//www.youtube.com/embed/dQw4w9WgXcQ?wmode=transparent)\n",
            Carve::writeTo('markdown', $tree),
        );
    }

    public function testMarkdownEncodesUnsafeDestinationCharacters(): void
    {
        $this->assertSame(
            "[YouTube](//www.youtube.com/embed/abc%29def?wmode=transparent)\n",
            $this->write('markdown', ':youtube[abc)def]'),
        );
        $this->assertSame(
            "[YouTube](//www.youtube.com/embed/a%20b?wmode=transparent)\n",
            $this->write('markdown', ':youtube[a b]'),
        );
    }

    /**
     * @return void
     */
    public function testMarkdownUnknownProviderIsNotClaimed(): void
    {
        $out = $this->write('markdown', ':spoiler[hidden text]');

        // Extension must not emit a link for non-media directives.
        $this->assertStringNotContainsString('](http', $out);
        $this->assertStringNotContainsString('](', $out);
        $this->assertStringContainsString('hidden text', $out);
    }

    /**
     * @return void
     */
    public function testPlainTextTargetEmitsLink(): void
    {
        $out = $this->write('plain', ':youtube[dQw4w9WgXcQ]');

        $this->assertStringContainsString('dQw4w9WgXcQ', $out);
        $this->assertStringNotContainsString('<iframe', $out);
        $this->assertSame("//www.youtube.com/embed/dQw4w9WgXcQ?wmode=transparent\n", $out);
    }
}
