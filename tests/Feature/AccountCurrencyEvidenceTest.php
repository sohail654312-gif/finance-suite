<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Services\GeneralLedgerService;
use App\Services\TeamManagementService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-12-15 12:00:00'));
    Http::preventStrayRequests();
    Currency::query()->where('is_default', true)->update(['is_default' => false]);
    $this->pkr = Currency::factory()->create(['code' => 'PKR', 'is_default' => true]);
    $this->eur = Currency::factory()->create(['code' => 'EUR', 'is_default' => false]);
    $user = User::factory()->create();
    $this->team = app(TeamManagementService::class)->createPersonalTeamForUser($user);
    $this->actingAs($user->fresh());
});

it('reports current account display currency only with a persisted rate and exact decimal rounding', function (): void {
    $account = Account::factory()->create(['currency_id' => $this->eur->getKey(), 'team_id' => $this->team->id, 'balance' => '2.50']);
    expect($account->getBalanceInCurrency($this->eur))->toBe('2.50')
        ->and($account->getBalanceInDefaultCurrency())->toBeNull()
        ->and($account->getBalanceInCurrency(new Currency()))->toBeNull();

    $pair = ['from_currency_id' => $this->eur->getKey(), 'to_currency_id' => $this->pkr->getKey()];
    ExchangeRate::create($pair + ['date' => '2026-12-16', 'rate' => '900.00']);
    expect($account->getBalanceInDefaultCurrency())->toBeNull();
    ExchangeRate::create($pair + ['date' => '2026-12-15', 'rate' => '313.37000000']);
    expect($account->getBalanceInDefaultCurrency())->toBe('783.43');
    Http::assertNothingSent();
});

it('keeps default currency handling explicit and never replaces a missing currency with a base-unit guess', function (): void {
    $account = Account::factory()->create(['currency_id' => null, 'team_id' => $this->team->id, 'balance' => '7.25']);
    expect($account->getBalanceInDefaultCurrency())->toBe('7.25')
        ->and($account->getBalanceInCurrency($this->eur))->toBeNull();

    $ledger = app(GeneralLedgerService::class);
    config(['accounting.reporting_currency' => 'EUR']);
    expect($ledger->reportingCurrency()->getKey())->toBe($this->eur->getKey());
    config(['accounting.reporting_currency' => 'UNAVAILABLE']);
    expect($ledger->reportingCurrency()->getKey())->toBe($this->pkr->getKey());
    $this->pkr->update(['is_default' => false]);
    expect($account->getBalanceInDefaultCurrency())->toBeNull()
        ->and($account->getBalanceInCurrency($this->eur))->toBeNull()
        ->and($ledger->reportingCurrency())->toBeNull();
    Http::assertNothingSent();
});

it('keeps dated trial balances and the current display separate without using future or missing quotes', function (): void {
    $account = Account::factory()->create([
        'team_id' => $this->team->id,
        'currency_id' => $this->eur->getKey(),
        'account_type' => 'asset',
        'normal_balance' => 'debit',
        'opening_balance' => '2.50',
        'balance' => '7.25',
    ]);
    $ledger = app(GeneralLedgerService::class);
    $pair = ['from_currency_id' => $this->eur->getKey(), 'to_currency_id' => $this->pkr->getKey()];
    ExchangeRate::create($pair + ['date' => '2026-12-12', 'rate' => '300.25']);
    ExchangeRate::create($pair + ['date' => '2026-12-15', 'rate' => '310.00']);

    expect(fn () => $ledger->getTrialBalance('2026-12-11', $this->pkr))
        ->toThrow(DomainException::class, 'on or before the report date');
    $row = $ledger->getTrialBalance('2026-12-12', $this->pkr)->sole();
    expect($row)->toMatchArray(['account_id' => $account->getKey(), 'currency' => 'PKR', 'debit' => '750.63', 'credit' => '0.00'])
        ->and($account->getBalanceInDefaultCurrency())->toBe('2247.50')
        ->and($account->fresh()->balance)->toBe('7.25');
    Http::assertNothingSent();
});
