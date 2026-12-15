<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Services\ExchangeRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExchangeRateUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function currencies(): array
    {
        return [
            Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'is_default' => true]),
            Currency::create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'is_default' => false]),
        ];
    }

    public function test_update_exchange_rates_persists_correct_currency_ids(): void
    {
        config()->set('services.exchange_rate_api', ['key' => 'test', 'url' => 'https://fx.test/latest']);
        [$usd, $eur] = $this->currencies();

        Http::fake(['fx.test/*' => Http::response(['data' => ['EUR' => 0.92]], 200)]);

        app(ExchangeRateService::class)->updateExchangeRates();

        $this->assertDatabaseHas('exchange_rates', [
            'from_currency_id' => $usd->currency_id,
            'to_currency_id' => $eur->currency_id,
            'rate' => 0.92,
        ]);
    }

    public function test_get_exchange_rate_returns_stored_rate(): void
    {
        [$usd, $eur] = $this->currencies();
        ExchangeRate::create([
            'from_currency_id' => $usd->currency_id,
            'to_currency_id' => $eur->currency_id,
            'rate' => 0.92,
            'date' => '2026-06-10',
        ]);

        $this->assertEquals(0.92, app(ExchangeRateService::class)->getExchangeRate($usd, $eur));
    }

    public function test_disabled_or_unconfigured_refresh_never_touches_provider(): void
    {
        [$usd, $eur] = $this->currencies();
        config()->set('services.exchange_rate_api', ['key' => '', 'url' => '']);
        Http::fake();
        app(ExchangeRateService::class)->updateExchangeRates();
        $this->assertNull(app(ExchangeRateService::class)->getExchangeRate($usd, $eur));

        config()->set('services.exchange_rate_api', ['key' => 'synthetic-key', 'url' => 'https://fx.test/latest']);
        config()->set('finance-suite.demo', true);
        app(ExchangeRateService::class)->updateExchangeRates();
        $this->assertNull(app(ExchangeRateService::class)->getExchangeRate($usd, $eur));
        Http::assertNothingSent();
    }

    public function test_missing_default_base_does_not_call_the_provider(): void
    {
        config()->set('services.exchange_rate_api', ['key' => 'synthetic-key', 'url' => 'https://fx.test/latest']);
        Currency::create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => 'EUR', 'is_default' => false]);
        Http::fake();

        app(ExchangeRateService::class)->updateExchangeRates();

        Http::assertNothingSent();
        $this->assertDatabaseCount('exchange_rates', 0);
    }

    public function test_single_pair_cache_miss_ignores_future_quotes_and_refreshes_only_the_needed_pair(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-12-15T00:00:00Z'));
        config()->set('services.exchange_rate_api', ['key' => 'synthetic-key', 'url' => 'https://fx.test/latest']);
        [$usd, $eur] = $this->currencies();
        Currency::create(['code' => 'GBP', 'name' => 'Pound', 'symbol' => 'GBP', 'is_default' => false]);
        ExchangeRate::create(['from_currency_id' => $usd->getKey(), 'to_currency_id' => $eur->getKey(), 'rate' => '8.25', 'date' => '2026-12-16']);
        Http::preventStrayRequests();
        Http::fake(['fx.test/*' => Http::response(['data' => ['EUR' => '0.915']])]);

        $this->assertSame(0.915, app(ExchangeRateService::class)->getExchangeRate($usd, $eur));
        $this->assertNull(app(ExchangeRateService::class)->getExchangeRate($eur, $usd));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['base_currency'] === 'USD' && $request['currencies'] === 'EUR');
        $this->assertDatabaseCount('exchange_rates', 2);
    }

    public function test_bad_quotes_never_replace_a_previously_stored_rate(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-12-15T00:00:00Z'));
        config()->set('services.exchange_rate_api', ['key' => 'synthetic-key', 'url' => 'https://fx.test/latest']);
        [$usd, $eur] = $this->currencies();
        ExchangeRate::create(['from_currency_id' => $usd->getKey(), 'to_currency_id' => $eur->getKey(), 'rate' => '0.915', 'date' => '2026-12-15']);
        Http::preventStrayRequests();
        Http::fake(['fx.test/*' => Http::sequence()
            ->push(['data' => ['EUR' => '0.00']])
            ->push(['data' => ['EUR' => '-1.00']])
            ->push(['data' => ['EUR' => ['value' => '2']]])
            ->push(['data' => ['EUR' => '0.00000000001']])
            ->push(['message' => 'synthetic unavailable'], 503)]);

        for ($i = 0; $i < 5; $i++) {
            app(ExchangeRateService::class)->updateExchangeRates();
        }

        $this->assertDatabaseCount('exchange_rates', 1);
        $this->assertSame(0.915, ExchangeRate::sole()->rate);
        Http::assertSentCount(5);
    }

    public function test_a_connection_failure_returns_no_quote_and_leaves_exchange_history_untouched(): void
    {
        config()->set('services.exchange_rate_api', ['key' => 'synthetic-key', 'url' => 'https://fx.test/latest']);
        [$usd, $eur] = $this->currencies();
        Http::preventStrayRequests();
        Http::fake(['fx.test/*' => Http::failedConnection()]);

        $this->assertNull(app(ExchangeRateService::class)->getExchangeRate($usd, $eur));
        $this->assertDatabaseCount('exchange_rates', 0);
    }
}
