<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\LocalAvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

it('serves a local fallback for each panel and profile without sharing an account name', function (): void {
    Http::preventStrayRequests();
    $user = User::factory()->make(['name' => 'Synthetic Person To Keep Local', 'profile_photo_path' => null]);
    $url = asset('images/member-avatar.svg');

    foreach (['app', 'admin', 'customer', 'vendor'] as $id) {
        $panel = Filament::getPanel($id);
        Filament::setCurrentPanel($panel);
        expect($panel->getDefaultAvatarProvider())->toBe(LocalAvatarProvider::class)
            ->and(Filament::getUserAvatarUrl($user))->toBe($url);
    }
    expect($user->profile_photo_url)->toBe($url)
        ->and(file_exists(public_path('images/member-avatar.svg')))->toBeTrue();
    Http::assertNothingSent();
});

it('leaves explicitly set profile photos unchanged', function (): void {
    $explicit = 'https://example.test/synthetic-profile.jpg';
    $user = User::factory()->make(['profile_photo_path' => $explicit]);
    expect($user->profile_photo_url)->toBe($explicit);
});
