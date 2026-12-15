<?php

declare(strict_types=1);

use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\TeamManagementService;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

it('retains secure application link generation and the configured strong rule in a synthetic production boot', function (): void {
    Http::preventStrayRequests();
    $check = Mockery::mock(UncompromisedVerifier::class);
    $check->shouldReceive('verify')->andReturn(true);
    app()->instance(UncompromisedVerifier::class, $check);
    $oldEnvironment = app()['env'];
    $provider = new AppServiceProvider(app());
    try {
        // Merely boot production configuration in this disposable application;
        // there is no deployment or browser/network visit.
        app()['env'] = 'production';
        $provider->boot();
        expect(URL::to('/synthetic-dashboard'))->toStartWith('https://');

        $accepted = Validator::make(['password' => 'Synthetic-Valid-4#'], ['password' => ['required', Password::defaults()]]);
        expect($accepted->passes())->toBeTrue();
        foreach (['short4#', 'no-capitals-4#', 'NoNumber-Symbol#', 'NoSymbolNumber4'] as $draft) {
            expect(Validator::make(['password' => $draft], ['password' => ['required', Password::defaults()]])->fails())->toBeTrue();
        }
        $check->shouldHaveReceived('verify')->atLeast()->once();
    } finally {
        URL::forceScheme(null);
        app()['env'] = $oldEnvironment;
        $provider->boot();
    }
    Http::assertNothingSent();
});

it('does not create recurring financial rows from an unsaved expense or a draft with an incomplete schedule', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $attributes = [
        'team_id' => $team->getKey(), 'user_id' => $owner->getKey(),
        'date' => '2026-12-15', 'amount' => '19.20', 'description' => 'Synthetic recurring draft',
        'is_recurring' => true, 'recurrence_frequency' => 'monthly',
    ];
    $draft = new Expense($attributes);
    expect($draft->generateDue())->toBe(0)
        ->and(Expense::count())->toBe(0);
    $incomplete = Expense::create($attributes);
    $before = $incomplete->fresh()->getRawOriginal();
    expect($incomplete->generateDue())->toBe(0)
        ->and($incomplete->fresh()->getRawOriginal())->toBe($before)
        ->and(Expense::count())->toBe(1)
        ->and(JournalEntry::count())->toBe(0);
    Http::assertNothingSent();
});
