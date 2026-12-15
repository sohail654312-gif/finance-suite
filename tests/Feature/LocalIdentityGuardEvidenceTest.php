<?php

declare(strict_types=1);

use App\Actions\Jetstream\DeleteUser;
use App\Filament\App\Pages\EditProfile;
use App\Http\Middleware\EnsureTwoFactorEnabled;
use App\Models\Company;
use App\Models\User;
use App\Services\TeamManagementService;
use App\Support\PersistedTeamAccess;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Laravel\Jetstream\Features;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

it('redirects an unnamed requested panel route to enrolment and leaves synthetic registration reachable without company access', function (): void {
    Http::preventStrayRequests();
    config(['accounting.enforce_2fa' => true]);
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Role::findOrCreate('admin', 'web');
    $owner->assignRole('admin');
    $request = Request::create('/synthetic-finance', 'GET');
    $this->actingAs($owner->fresh());
    $guard = app(EnsureTwoFactorEnabled::class);

    $restricted = $guard->handle($request, static fn (): Response => new Response('Synthetic tenant setup'));
    expect($restricted->getStatusCode())->toBe(302)
        ->and($restricted->headers->get('location'))->toBe(EditProfile::getUrl(tenant: $team));

    $withoutCompany = User::factory()->create(['current_team_id' => null]);
    $withoutCompany->assignRole('admin');
    $this->actingAs($withoutCompany->fresh());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    expect(Filament::getCurrentPanel()->hasTenancy())->toBeTrue();
    expect($guard->handle($request, static fn (): Response => new Response('Synthetic tenant setup'))->getContent())
        ->toBe('Synthetic tenant setup')
        ->and(PersistedTeamAccess::selectedTeamId())->toBeNull()
        ->and($withoutCompany->getTenants(Filament::getPanel('app'))->isEmpty())->toBeTrue();
    Http::assertNothingSent();
});

it('keeps source identity fixtures isolated and removes only the requested disposable local account artefacts', function (): void {
    Http::preventStrayRequests();
    config(['jetstream.features' => [Features::profilePhotos()], 'jetstream.profile_photo_disk' => 'public']);
    Storage::fake('public');
    $target = User::factory()->create();
    $unrelated = User::factory()->create();
    $target->forceFill(['profile_photo_path' => 'synthetic-target/avatar.png'])->save();
    Storage::disk('public')->put('synthetic-target/avatar.png', 'synthetic picture fixture');
    $ownedToken = $target->createToken('synthetic target access')->accessToken;
    $otherToken = $unrelated->createToken('synthetic unrelated access')->accessToken;
    $service = app(DeletesUsers::class);
    expect($service)->toBeInstanceOf(DeleteUser::class);

    $service->delete($target->fresh());

    expect($target->fresh())->toBeNull()
        ->and($ownedToken->fresh())->toBeNull()
        ->and($unrelated->fresh())->not->toBeNull()
        ->and($otherToken->fresh())->not->toBeNull();
    Storage::disk('public')->assertMissing('synthetic-target/avatar.png');
    Http::assertNothingSent();
});

it('reads only local accounting identity fields and preserves the configured synthetic avatar without fetching it', function (): void {
    Http::preventStrayRequests();
    $company = Company::factory()->create([
        'hmrc_vat_number' => null, 'hmrc_paye_reference' => null, 'hmrc_corporation_tax_utr' => null,
    ]);
    expect($company->isVatRegistered())->toBeFalse()
        ->and($company->hasPayeScheme())->toBeFalse()
        ->and($company->isCorporationTaxRegistered())->toBeFalse();
    $company->update([
        'hmrc_vat_number' => 'TESTVAT01',
        'hmrc_paye_reference' => 'TESTPAYE01',
        'hmrc_corporation_tax_utr' => '0000000000',
    ]);
    expect($company->fresh()->isVatRegistered())->toBeTrue()
        ->and($company->fresh()->hasPayeScheme())->toBeTrue()
        ->and($company->fresh()->isCorporationTaxRegistered())->toBeTrue();
    $user = User::factory()->create(['profile_photo_path' => 'https://example.test/synthetic-avatar.png']);
    expect($user->fresh()->profile_photo_url)->toBe('https://example.test/synthetic-avatar.png');
    Http::assertNothingSent();
});
