<?php

declare(strict_types=1);

use App\Filament\App\Widgets\SocialLinksWidget;
use App\Models\User;
use App\Settings\GeneralSettings;
use Livewire\Livewire;

it('renders the dashboard widget with configured web links only', function (): void {
    $this->actingAs(User::factory()->create());
    $settings = app(GeneralSettings::class);
    $settings->github_url = 'https://example.test/project';
    $settings->facebook_url = null;
    $settings->twitter_url = 'javascript:alert(1)';
    $settings->youtube_url = null;
    $settings->save();

    Livewire::withoutLazyLoading()->test(SocialLinksWidget::class)
        ->assertSee('Social links')
        ->assertSee('GitHub')
        ->assertSeeHtml('href="https://example.test/project"')
        ->assertSeeHtml('rel="noopener noreferrer"')
        ->assertDontSee('Twitter')
        ->assertDontSee('No social links configured.');

    $settings->github_url = null;
    $settings->save();
    Livewire::withoutLazyLoading()->test(SocialLinksWidget::class)
        ->assertSee('No social links configured.');
});
