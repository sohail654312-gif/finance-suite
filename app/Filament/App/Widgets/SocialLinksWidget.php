<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Settings\GeneralSettings;
use Filament\Widgets\Widget;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Override;

class SocialLinksWidget extends Widget
{
    #[Override]
    public function render(): View
    {
        $settings = app(GeneralSettings::class);

        $links = array_filter([
            'GitHub' => $settings->github_url,
            'Facebook' => $settings->facebook_url,
            'Twitter' => $settings->twitter_url,
            'YouTube' => $settings->youtube_url,
        ], static fn (?string $url): bool => $url !== null
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true));

        return app(Factory::class)->make('filament.app.widgets.social-links-widget', [
            'links' => $links,
        ]);
    }
}
