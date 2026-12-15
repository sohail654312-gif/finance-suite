<?php

declare(strict_types=1);

use App\Filament\App\Resources\Assets\Pages\CreateAsset;
use App\Filament\App\Resources\Assets\Pages\DepreciationSchedulePage;
use App\Filament\App\Resources\Assets\Pages\ListAssets;
use App\Models\Asset;
use App\Models\DepreciationCalculation;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->assetOwner = User::factory()->create();
    $this->assetTeam = app(TeamManagementService::class)->createPersonalTeamForUser($this->assetOwner);
    $this->actingAs($this->assetOwner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($this->assetTeam, isQuiet: true);
    $this->asset = Asset::forceCreate(['team_id' => $this->assetTeam->id, 'asset_name' => 'Synthetic Workshop Asset',
        'asset_cost' => '1000.00', 'salvage_value' => '100.00', 'useful_life_years' => 3, 'depreciation_method' => 'straight_line',
        'acquisition_date' => '2026-01-01', 'is_active' => true]);
});

it('shows an empty asset schedule without calculating or posting and displays only recorded results after calculation', function (): void {
    Livewire::test(DepreciationSchedulePage::class, ['record' => $this->asset->getKey()])
        ->assertOk()->assertSee('Synthetic Workshop Asset')->assertSee('No depreciation calculations have been recorded')
        ->assertActionVisible('back');
    expect(DepreciationCalculation::count())->toBe(0);

    Livewire::test(ListAssets::class)->callAction(TestAction::make('calculate_depreciation')->table($this->asset))->assertHasNoActionErrors();
    $before = DepreciationCalculation::orderBy('id')->get()->map->getRawOriginal()->all();
    expect($before)->toHaveCount(3)->and(array_unique(array_column($before, 'team_id')))->toBe([$this->assetTeam->id]);

    Livewire::test(DepreciationSchedulePage::class, ['record' => $this->asset->getKey()])
        ->assertOk()->assertSee('2027-01-01')->assertSee('300.00')->assertSee('700.00')->assertSee('100.00')
        ->assertDontSee('No depreciation calculations have been recorded')->call('$refresh')->assertOk();
    Livewire::test(ListAssets::class)->callAction(TestAction::make('calculate_depreciation')->table($this->asset))->assertHasNoActionErrors();
    expect(DepreciationCalculation::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and(JournalEntry::count())->toBe(0);
});

it('gives a workspace viewer read-only access to its assets and depreciation history', function (): void {
    $other = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $foreign = $this->asset->replicate()->forceFill(['team_id' => $other->id, 'asset_name' => 'Different synthetic workspace asset']);
    $foreign->save();
    $this->asset->calculateDepreciation();
    $viewer = User::factory()->create(['current_team_id' => $this->assetTeam->id]);
    $this->assetTeam->users()->attach($viewer, ['role' => 'viewer']);
    $this->actingAs($viewer->fresh());

    Livewire::test(ListAssets::class)->assertCanSeeTableRecords([$this->asset])->assertCanNotSeeTableRecords([$foreign])
        ->assertSee('1,000.00 (currency unknown)')->assertSee('100.00 (currency unknown)')
        ->assertActionHidden(TestAction::make('calculate_depreciation')->table($this->asset));
    Livewire::test(DepreciationSchedulePage::class, ['record' => $this->asset->getKey()])
        ->assertOk()->assertSee('Synthetic Workshop Asset')->assertSee('700.00');
    expect(DepreciationCalculation::count())->toBe(3)->and(JournalEntry::count())->toBe(0);
});

it('refuses an invalid asset life without records and caps reducing-balance expense at the stated salvage floor', function (): void {
    $this->asset->update(['useful_life_years' => 0]);
    expect(fn () => $this->asset->calculateDepreciation())->toThrow(DomainException::class, 'Depreciation requires a valid asset')
        ->and(DepreciationCalculation::count())->toBe(0);
    $this->asset->update(['useful_life_years' => 1, 'depreciation_method' => 'reducing_balance']);
    $this->asset->calculateDepreciation();
    $record = DepreciationCalculation::sole();
    expect((float) $record->depreciation_amount)->toBe(900.0)
        ->and((float) $record->book_value)->toBe(100.0)
        ->and((int) $record->team_id)->toBe((int) $this->assetTeam->id)
        ->and(JournalEntry::count())->toBe(0);
});

it('creates an asset with the persisted workspace rather than the historical default', function (): void {
    $different = app(TeamManagementService::class)->createPersonalTeamForUser(User::factory()->create());
    $owner = User::findOrFail($different->user_id);
    $this->actingAs($owner);
    Filament::setTenant($different, isQuiet: true);
    Livewire::test(CreateAsset::class)->fillForm(['asset_name' => 'Synthetic Secondary Asset', 'asset_cost' => '150.00',
        'salvage_value' => '10.00', 'useful_life_years' => 5, 'depreciation_method' => 'straight_line', 'acquisition_date' => '2026-01-06'])
        ->call('create')->assertHasNoFormErrors();
    $asset = Asset::where('asset_name', 'Synthetic Secondary Asset')->sole();
    expect((int) $asset->team_id)->toBe((int) $different->id)
        ->and(DepreciationCalculation::count())->toBe(0)->and(JournalEntry::count())->toBe(0);
});
