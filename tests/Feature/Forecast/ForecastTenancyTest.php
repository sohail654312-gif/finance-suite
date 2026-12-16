<?php

// src/tests/Feature/Forecast/ForecastTenancyTest.php
declare(strict_types=1);

namespace Tests\Feature\Forecast;

use App\Filament\App\Pages\ForecastComparison;
use App\Models\Account;
use App\Models\ForecastScenario;
use App\Models\Team;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ForecastService;
use App\Services\TeamManagementService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ForecastTenancyTest extends TestCase
{
    use RefreshDatabase;

    public function test_scenario_stamps_actor_team(): void
    {
        $user = User::factory()->create();
        $team = Team::forceCreate(['user_id' => $user->id, 'name' => 'Acme', 'personal_team' => false]);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $this->actingAs($user);

        $scenario = ForecastScenario::create(['name' => 'Base case']);

        $this->assertSame($team->id, (int) $scenario->team_id);
    }

    public function test_comparison_page_uses_the_active_tenant_not_the_auth_team(): void
    {
        $user = User::factory()->create();
        $teamA = Team::forceCreate(['user_id' => $user->id, 'name' => 'A', 'personal_team' => false]);
        $teamB = Team::forceCreate(['user_id' => $user->id, 'name' => 'B', 'personal_team' => false]);

        // Auth current team is A, but the active Filament tenant is B — they can drift.
        $user->forceFill(['current_team_id' => $teamA->id])->save();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($teamB);

        $accB = Account::factory()->create(['team_id' => $teamB->id, 'account_type' => 'revenue']);
        Transaction::create(['account_id' => $accB->id, 'transaction_date' => '2026-01-01', 'amount' => 500]);
        $accA = Account::factory()->create(['team_id' => $teamA->id, 'account_type' => 'revenue']);
        Transaction::create(['account_id' => $accA->id, 'transaction_date' => '2026-01-01', 'amount' => 999]);

        $scenario = ForecastScenario::create(['name' => 'S', 'team_id' => $teamB->id]);

        $page = new ForecastComparison();
        $page->data = ['forecast_scenario_id' => $scenario->id, 'periods' => 1];
        $page->generate();

        // Must be team B's actuals (500), never team A's (999).
        $this->assertSame([1 => 500.0], $page->result['baseline']['revenue']);
    }

    public function test_comparison_form_rejects_excessive_periods_and_clears_results_for_a_foreign_scenario(): void
    {
        $owner = User::factory()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Owned', 'personal_team' => false]);
        $foreign = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Foreign', 'personal_team' => false]);
        $scenario = ForecastScenario::create(['team_id' => $team->id, 'name' => 'Owned scenario']);
        $foreignScenario = ForecastScenario::create(['team_id' => $foreign->id, 'name' => 'Foreign scenario']);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($team);

        Livewire::test(ForecastComparison::class)
            ->fillForm(['forecast_scenario_id' => $scenario->id, 'periods' => 121])
            ->call('generate')->assertHasErrors(['data.periods'])
            ->set('data.periods', 2)
            ->call('generate')->assertHasNoErrors()
            ->assertSee('Net income: baseline vs scenario')
            ->set('data.forecast_scenario_id', $foreignScenario->id)
            ->call('generate')->assertSet('result', null);
    }

    public function test_keeps_the_forecast_blank_until_the_workspace_is_selected(): void
    {
        $owner = User::factory()->create();
        app(TeamManagementService::class)->createPersonalTeamForUser($owner);
        $this->actingAs($owner->fresh());
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant(null, isQuiet: true);
        $this->mock(ForecastService::class)->shouldNotReceive('compare');

        Livewire::test(ForecastComparison::class)
            ->set('data.periods', 3)->call('generate')->assertSet('result', null);
    }
}
