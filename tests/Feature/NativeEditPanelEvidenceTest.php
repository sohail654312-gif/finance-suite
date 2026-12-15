<?php

declare(strict_types=1);

use App\Filament\App\Resources\BankStatements\Pages\EditBankStatement;
use App\Filament\App\Resources\ChartOfAccounts\Pages\EditChartOfAccounts;
use App\Filament\App\Resources\ReconciliationRules\Pages\EditReconciliationRule;
use App\Filament\App\Resources\TaxRates\Pages\EditTaxRate;
use App\Models\Account;
use App\Models\BankStatement;
use App\Models\ReconciliationRule;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('loads the persisted reference before any native accounting editor asks for confirmation or saves a change', function (string $kind): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);

    $ownedBank = Account::factory()->create(['team_id' => $team->getKey(), 'account_name' => 'Synthetic bank reference']);
    [$class, $model, $expectedState] = match ($kind) {
        'account' => [EditChartOfAccounts::class, $ownedBank, ['account_name' => 'Synthetic bank reference']],
        'statement' => [EditBankStatement::class, BankStatement::factory()->create([
            'team_id' => $team->getKey(), 'account_id' => $ownedBank->getKey(), 'statement_date' => '2026-12-11',
        ]), ['account_id' => (string) $ownedBank->getKey()]],
        'rule' => [EditReconciliationRule::class, ReconciliationRule::factory()->create([
            'team_id' => $team->getKey(), 'action_account_id' => $ownedBank->getKey(), 'name' => 'Synthetic matching rule',
        ]), ['name' => 'Synthetic matching rule']],
        'rate' => [EditTaxRate::class, TaxRate::factory()->create([
            'team_id' => $team->getKey(), 'name' => 'Synthetic user-configured rate',
        ]), ['name' => 'Synthetic user-configured rate']],
    };
    $stored = $model->fresh()->getRawOriginal();

    $page = Livewire::test($class, ['record' => $model->getRouteKey()])->assertSuccessful()->assertActionExists('delete');
    foreach ($expectedState as $field => $value) {
        expect((string) $page->get('data.'.$field))->toBe($value);
    }
    expect($model->fresh()->getRawOriginal())->toBe($stored);
    Http::assertNothingSent();
})->with(['account', 'statement', 'rule', 'rate']);
