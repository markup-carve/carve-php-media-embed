<?php

declare(strict_types=1);

namespace MarkupCarve\MediaEmbed\Test;

use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;

final class TestOptions
{
    /**
     * @param array<string, mixed> $settings
     */
    public static function from(array $settings): Options
    {
        return new Options(
            extensions: $settings['extensions'] ?? OptionDefault::Unset,
            mode: isset($settings['mode']) ? RenderMode::from($settings['mode']) : OptionDefault::Unset,
            profile: isset($settings['profile']) ? RenderProfile::from($settings['profile']) : OptionDefault::Unset,
        );
    }
}
