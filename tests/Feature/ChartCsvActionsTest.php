<?php

declare(strict_types=1);

use App\Filament\App\Resources\ChartOfAccounts\Pages\ListChartOfAccounts;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('imports chart rows through the real action, reports invalid rows and exports the resulting chart', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team);
    config(['filament.default_filesystem_disk' => 'public']);
    Storage::fake('public');
    $header = "account_number,account_name,account_type,normal_balance,opening_balance,parent_number,description,is_active\n";
    $csv = $header."\n9700,Synthetic parent,asset,,,,Parent,1\n9701,Synthetic orphan,liability,,,9799,Unknown parent,0\n"
        .",Missing number,asset,debit,0,,,1\n9702,Bad normal,asset,sideways,0,,,1\n,,,,,,,\n";
    $file = fn (string $csv) => UploadedFile::fake()->createWithContent('chart.csv', $csv);

    Livewire::test(ListChartOfAccounts::class)->callAction('importAccounts', data: ['file' => $file($csv)])
        ->assertHasNoActionErrors()->assertNotified('Imported: 2 created, 0 updated');
    $parent = Account::query()->where('team_id', $team->getKey())->where('account_number', 9700)->sole();
    $child = Account::query()->where('team_id', $team->getKey())->where('account_number', 9701)->sole();
    expect($parent->normal_balance)->toBe('debit')->and($child->normal_balance)->toBe('credit')
        ->and($parent->opening_balance)->toBe('0.00')->and($child->parent_id)->toBeNull()
        ->and((bool) $child->is_active)->toBeFalse()->and(Account::where('account_number', 9702)->exists())->toBeFalse();

    Livewire::test(ListChartOfAccounts::class)->callAction('importAccounts', data: [
        'file' => $file($header."9701,Synthetic child,asset,debit,0,9700,Resolved parent,1\n"),
    ])->assertNotified('Imported: 0 created, 1 updated');
    expect($child->fresh()->parent_id)->toBe($parent->getKey())->and($child->fresh()->account_type)->toBe('asset')
        ->and(JournalEntry::count())->toBe(0);

    Livewire::test(ListChartOfAccounts::class)->callAction('exportAccounts')->assertFileDownloaded('chart-of-accounts.csv');
});

it('reads the revenue and expense section labels and does not seed a chart before a panel tenant is selected', function (): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $records = collect(['revenue', 'expense'])->map(fn (string $type): Account => Account::factory()->create([
        'team_id' => $team->getKey(), 'account_name' => 'Synthetic chart '.$type, 'account_type' => $type,
        'normal_balance' => $type === 'revenue' ? 'credit' : 'debit',
    ]));
    $before = Account::query()->orderBy('id')->get()->map->getRawOriginal()->all();
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant(null, isQuiet: true);

    Livewire::test(ListChartOfAccounts::class)->assertCanSeeTableRecords($records->all())
        ->assertSee('Synthetic chart revenue')->assertSee('Synthetic chart expense')
        ->callAction('provisionChart')->assertHasNoActionErrors()->assertNotNotified('Chart already exists; nothing added.');

    expect(Account::query()->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before)
        ->and(JournalEntry::query()->count())->toBe(0);
});
