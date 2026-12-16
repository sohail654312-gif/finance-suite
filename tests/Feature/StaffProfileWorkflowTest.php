<?php

declare(strict_types=1);

use App\Filament\App\Pages\EditProfile;
use App\Filament\App\Pages\UpdateProfileInformationPage;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

it('validates profile details and updates only the signed-in workspace member', function (string $page): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create(['name' => 'Synthetic operator', 'email' => 'synthetic-operator@example.test']);
    $other = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    $identityFields = ['name', 'email', 'current_team_id'];
    $before = $other->fresh()->only($identityFields);

    Livewire::test($page)->assertSchemaStateSet(['name' => 'Synthetic operator', 'email' => 'synthetic-operator@example.test'])
        ->fillForm(['name' => 'Invalid edit', 'email' => 'invalid email'])->call('submit')->assertHasFormErrors(['email']);
    expect($owner->fresh()->name)->toBe('Synthetic operator');
    $updated = Livewire::test($page)->fillForm(['name' => 'Synthetic operations lead', 'email' => 'synthetic-operator@example.test'])
        ->call('submit')->assertHasNoFormErrors();
    if ($page === EditProfile::class) {
        $updated->assertNotified('Profile updated successfully');
    }

    expect($owner->fresh()->name)->toBe('Synthetic operations lead')
        ->and($owner->fresh()->current_team_id)->toBe($team->getKey())
        ->and($other->fresh()->only($identityFields))->toBe($before);
})->with([[EditProfile::class], [UpdateProfileInformationPage::class]]);

it('does not claim a native staff profile change was saved when persistence declines it', function (): void {
    Notification::fake();
    $owner = User::factory()->create(['name' => 'Original synthetic profile', 'email' => 'synthetic-original-profile@example.test']);
    app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);
    $before = $owner->fresh()->getRawOriginal();
    $events = User::getEventDispatcher();
    User::setEventDispatcher(clone $events);
    try {
        User::updating(static fn (User $record): ?bool => $record->isDirty('name') ? false : null);
        Livewire::test(UpdateProfileInformationPage::class)
            ->set('name', 'Updated synthetic profile')->call('submit')->assertHasFormErrors(['name']);
    } finally {
        User::setEventDispatcher($events);
    }
    expect(session()->has('status'))->toBeFalse()
        ->and($owner->fresh()->getRawOriginal())->toBe($before);
    Notification::assertNothingSent();
});

it('keeps the existing native profile page discoverable in account navigation', function (): void {
    expect(UpdateProfileInformationPage::shouldRegisterNavigation())->toBeTrue();
});
