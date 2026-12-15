<?php

declare(strict_types=1);

use App\Filament\App\Pages\PersonalAccessTokensPage;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Livewire\Livewire;

function signInToTokenFixture(): User
{
    $user = User::factory()->create();
    $workspace = app(TeamManagementService::class)->createPersonalTeamForUser($user);
    test()->actingAs($user->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($workspace, isQuiet: true);

    return $user;
}

it('renders only own token metadata and never the credential of a synthetic token', function (): void {
    $user = signInToTokenFixture();
    $other = User::factory()->create();
    $foreign = $other->createToken('Synthetic other account token', ['accounting.general-ledger.read']);
    $own = $user->createToken('Synthetic ledger token', ['accounting.general-ledger.read']);
    $own->accessToken->forceFill(['last_used_at' => '2026-12-06 12:00:00'])->save();

    Livewire::test(PersonalAccessTokensPage::class)->assertOk()
        ->assertSee('Synthetic ledger token')->assertSee('2026-12-06')
        ->assertDontSee('Synthetic other account token')
        ->assertDontSee($own->plainTextToken)->assertDontSee($own->accessToken->token)
        ->assertDontSee($foreign->plainTextToken);
});

it('revokes the exact selected token when the account has another token with the same name', function (): void {
    $user = signInToTokenFixture();
    $first = $user->createToken('Synthetic duplicate token label', ['accounting.general-ledger.read']);
    $second = $user->createToken('Synthetic duplicate token label', ['accounting.general-ledger.read']);

    $page = Livewire::test(PersonalAccessTokensPage::class)->assertOk();
    $page->call('revokeApiToken', $second->accessToken->id)->assertNotified('API token revoked');
    expect($user->tokens()->sole()->id)->toBe($first->accessToken->id);
    $page->call('revokeApiToken', $second->accessToken->id)->assertNotified('Token is no longer available');
    $page->call('revokeApiToken', $first->accessToken->id)->assertNotified('API token revoked')
        ->assertSee('No API tokens are recorded for this account.');
});
