<?php

declare(strict_types=1);

use App\Models\Budget;
use App\Models\Team;
use Illuminate\Support\Carbon;

it('preserves the configured currency decimal and reports no percentage denominator for an empty budget baseline', function (string|int|null $planned, string $forecast, float|int $variance, float|int $percentage): void {
    $budget = new Budget(['planned_amount' => $planned, 'forecast_amount' => $forecast]);

    expect($budget->variance)->toEqual($variance)
        ->and($budget->variance_percentage)->toEqual($percentage)
        ->and($budget->forecast_amount)->toBe($forecast);
})->with([
    [null, '18.50', 18.50, 0],
    ['0.00', '18.50', 18.50, 0],
    ['200.00', '244.00', 44.00, 22],
    ['200.00', '150.00', -50.00, -25],
]);

it('reflects local trial eligibility at the exact boundary and when the feature is disabled', function (?string $endsAt, bool $feature, bool $premium, bool $trial): void {
    $at = Carbon::parse('2026-12-15 10:00:00', 'UTC');
    $this->travelTo($at);
    config(['premium.enabled' => $feature]);
    $team = new Team(['premium_status' => 'trialing', 'premium_trial_ends_at' => $endsAt]);

    expect($team->hasPremiumAccess($at))->toBe($premium)
        ->and($team->isPremiumTrial())->toBe($trial);
})->with([
    [null, true, true, true],
    ['2026-12-15 09:59:59', true, false, false],
    ['2026-12-15 10:00:00', true, true, true],
    ['2026-12-15 10:00:01', true, true, true],
    [null, false, false, true],
]);
