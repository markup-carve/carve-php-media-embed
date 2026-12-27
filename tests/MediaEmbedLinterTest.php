<?php

declare(strict_types=1);

namespace MarkupCarve\MediaEmbed\Test;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\MediaEmbed\MediaEmbedExtension;
use MarkupCarve\MediaEmbed\MediaEmbedLinter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MediaEmbedLinterTest extends TestCase
{
    /**
     * @param string $source
     * @param array<string, mixed> $config
     *
     * @return array<string>
     */
    protected function rules(string $source, array $config = []): array
    {
        $linter = new MediaEmbedLinter(new MediaEmbedExtension(null, $config));

        return array_map(static fn (Diagnostic $w): string => $w->code->value, $linter->lint($source));
    }

    /**
     * @return array<string, array{0: string, 1: array<string>, 2?: array<string, mixed>}>
     */
    public static function cases(): array
    {
        return [
            'leaf provider id embeds' => ['::youtube[dQw4w9WgXcQ]', []],
            'leaf catchall URL no provider knows' => ['::media[https://example.com/clip]', [MediaEmbedLinter::RULE_UNRESOLVED]],
            'leaf names no media' => ['::youtube[]', [MediaEmbedLinter::RULE_UNRESOLVED]],
            'provider id embeds' => [':youtube[dQw4w9WgXcQ]', []],
            'catchall URL embeds' => [':media[https://www.youtube.com/watch?v=dQw4w9WgXcQ]', []],
            'catchall URL no provider knows' => [':media[https://example.com/clip]', [MediaEmbedLinter::RULE_UNRESOLVED]],
            'provider URL of another provider' => [':vimeo[https://www.youtube.com/watch?v=dQw4w9WgXcQ]', [MediaEmbedLinter::RULE_UNRESOLVED]],
            'provider given an unknown URL' => [':youtube[https://example.com/clip]', [MediaEmbedLinter::RULE_UNRESOLVED]],
            'whitespace-only content' => [':youtube[ ]', [MediaEmbedLinter::RULE_UNRESOLVED]],
            'directive of another extension is not ours' => [':kbd[Ctrl]', []],
            'provider outside the allowlist' => [':vimeo[76979871]', [MediaEmbedLinter::RULE_PROVIDER_NOT_ALLOWED], ['providers' => ['youtube']]],
            'catchall resolving outside the allowlist' => [
                ':media[https://vimeo.com/76979871]',
                [MediaEmbedLinter::RULE_PROVIDER_NOT_ALLOWED],
                ['providers' => ['youtube']],
            ],
            'renamed catchall' => [
                ':embed[https://example.com/clip] :media[https://example.com/clip]',
                [MediaEmbedLinter::RULE_UNRESOLVED],
                ['catchall' => 'embed'],
            ],
            'nested in a list' => ["- item :media[https://example.com/clip]\n", [MediaEmbedLinter::RULE_UNRESOLVED]],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $expected
     * @param array<string, mixed> $config
     *
     * @return void
     */
    #[DataProvider('cases')]
    public function testRules(string $source, array $expected, array $config = []): void
    {
        $this->assertSame($expected, $this->rules($source, $config));
    }

    /**
     * Suppression comments as specified for authoring lint: the warning's line decides.
     *
     * @return array<string, array{0: string, 1: array<int>}>
     */
    public static function suppressionCases(): array
    {
        $bad = ':media[https://example.com/clip]';

        return [
            'next-line with the rule id' => ["%% carve-lint-disable-next-line media-embed-unresolved\n$bad\n\n$bad\n", [4]],
            'next-line without ids silences every rule' => ["%% carve-lint-disable-next-line\n$bad\n", []],
            'next-line naming another rule' => ["%% carve-lint-disable-next-line media-embed-provider-not-allowed\n$bad\n", [2]],
            'comma and space separated ids' => ["%% carve-lint-disable-next-line foo,media-embed-unresolved bar\n$bad\n", []],
            'next-line reaches into a list item' => ["%% carve-lint-disable-next-line\n- item $bad\n", []],
            'trailing comment disables its own line' => ["$bad %% carve-lint-disable-line media-embed-unresolved\n\n$bad\n", [3]],
            'document scope until enable' => [
                "%% carve-lint-disable media-embed-unresolved\n\n$bad\n\n%% carve-lint-enable media-embed-unresolved\n\n$bad\n",
                [7],
            ],
            'enable without ids ends a disable without ids' => ["%% carve-lint-disable\n\n$bad\n\n%% carve-lint-enable\n\n$bad\n", [7]],
            'later enable keeps a next-line suppression' => [
                "%% carve-lint-disable\n%% carve-lint-disable-next-line\n$bad %% carve-lint-enable\n",
                [],
            ],
            'directive in code is inert' => ["```\n%% carve-lint-disable\n```\n\n$bad\n", [5]],
            'fenced comment body is inert' => ["%%%\ncarve-lint-disable\n%%%\n\n$bad\n", [5]],
            'braced comment is inert' => ["{% carve-lint-disable %}\n\n$bad\n", [3]],
            'no space after the opener is inert' => ["%%carve-lint-disable\n\n$bad\n", [3]],
        ];
    }

    /**
     * @param string $source
     * @param array<int> $lines
     *
     * @return void
     */
    #[DataProvider('suppressionCases')]
    public function testSuppressionComments(string $source, array $lines): void
    {
        $warnings = (new MediaEmbedLinter())->lint($source);

        // A 0.2 diagnostic carries a byte range, not a line (C2-A-173), so the line is derived from it.
        $actualLines = [];
        foreach ($warnings as $warning) {
            $this->assertNotNull($warning->range);
            $actualLines[] = MediaEmbedLinter::lineOf($source, $warning->range->startOffset);
        }
        $this->assertSame($lines, $actualLines);
    }

    /**
     * A 0.2 diagnostic is on channel `lint` with a UTF-8 byte range and an RFC 6901 path (C2-A-173); the 0.1 line
     * and codepoint column fields are gone, so the line is derived and the column is not asserted.
     *
     * @return void
     */
    public function testPositionUsesByteOffsetsAndPath(): void
    {
        $source = "Intro\n\nä :media[https://example.com/clip]\n";
        $warnings = (new MediaEmbedLinter())->lint($source);

        $this->assertCount(1, $warnings);
        $this->assertNotNull($warnings[0]->range);
        $this->assertSame(3, MediaEmbedLinter::lineOf($source, $warnings[0]->range->startOffset));
        $this->assertSame('lint', $warnings[0]->channel->value);
        $this->assertSame('warning', $warnings[0]->severity->value);
        $this->assertSame('/children/1/children/1', $warnings[0]->path);
        $this->assertSame(':media[https://example.com/clip]', substr($source, $warnings[0]->range->startOffset, $warnings[0]->range->endOffset - $warnings[0]->range->startOffset));
        $this->assertStringContainsString('https://example.com/clip', $warnings[0]->message);
    }

    /**
     * No warning means the renderer emits an iframe, and a warning means it does not.
     *
     * @return void
     */
    public function testAgreesWithTheRenderer(): void
    {
        foreach ([':youtube[dQw4w9WgXcQ]', ':media[https://example.com/clip]', ':vimeo[https://youtu.be/dQw4w9WgXcQ]'] as $source) {
            $embeds = str_contains(Carve::render($source, TestOptions::from(['extensions' => [new MediaEmbedExtension()]])), '<iframe');
            $this->assertSame($embeds, (new MediaEmbedLinter())->lint($source) === [], $source);
        }
    }

    /**
     * @return void
     */
    public function testDirectivesOutsideChildListsAreReported(): void
    {
        $sources = [
            "| x |\n^ Clip :media[bad]" => ['/children/0/caption/children/0/children/1', 13, 24],
            "> q\n^ Clip :media[bad]" => ['/children/0/caption/children/0/children/1', 11, 22],
            "![a](b.png)\n^ Clip :media[bad]" => ['/children/0/caption/children/0/children/1', 19, 30],
            "::: note \"Title :media[bad]\"\nx\n:::" => ['/children/0/title/1', 16, 27],
        ];
        foreach ($sources as $source => [$path, $start, $end]) {
            $diagnostics = (new MediaEmbedLinter())->lint($source);
            $this->assertCount(1, $diagnostics, $source);
            $this->assertSame(MediaEmbedLinter::RULE_UNRESOLVED, $diagnostics[0]->code->value);
            $this->assertSame($path, $diagnostics[0]->path);
            $this->assertSame([$start, $end], [$diagnostics[0]->range?->startOffset, $diagnostics[0]->range?->endOffset]);
        }
        $this->assertSame([], (new MediaEmbedLinter())->lint("| x |\n^ Clip :youtube[dQw4w9WgXcQ]"));
    }

    /**
     * @return void
     */
    public function testWarningsAreInSourceOrder(): void
    {
        $diagnostics = (new MediaEmbedLinter())->lint("::: note \"T :media[one]\"\n:media[two]\n:::");

        $this->assertSame([12, 25], array_map(static fn (Diagnostic $d): ?int => $d->range?->startOffset, $diagnostics));
    }

    /**
     * The keyword ends at a space or comma (C2-B-215), so both linters must agree on what a comment silences.
     *
     * @return void
     */
    public function testControlCommentSeparatorsMatchTheCoreLinter(): void
    {
        $silences = [
            '%% carve-lint-disable-next-line %s' => true,
            '%% carve-lint-disable-next-line,%s' => true,
            '%% carve-lint-disable-next-line, other,%s' => true,
            "%% carve-lint-disable-next-line\t%s" => false,
            "%% carve-lint-disable-next-line \t%s" => false,
            "%% carve-lint-disable-next-line other\t%s" => false,
            '%%  carve-lint-disable-next-line %s' => false,
            '%% carve-lint-disable-next-lines %s' => false,
        ];
        $core = Carve::lint('[x][nope]');
        $this->assertNotSame([], $core);
        $rule = $core[0]->code->value;
        foreach ($silences as $comment => $silenced) {
            $own = (new MediaEmbedLinter())->lint(str_replace('%s', MediaEmbedLinter::RULE_UNRESOLVED, $comment) . "\n:media[bad]");
            $this->assertCount($silenced ? 0 : 1, $own, $comment);
            $codes = array_map(
                static fn (Diagnostic $d): string => $d->code->value,
                Carve::lint(str_replace('%s', $rule, $comment) . "\n[x][nope]"),
            );
            $this->assertSame(!$silenced, in_array($rule, $codes, true), $comment);
        }
    }
}
