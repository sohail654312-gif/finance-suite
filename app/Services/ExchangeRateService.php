<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class ExchangeRateService
{
    private readonly string $apiKey;

    private readonly string $apiUrl;

    public function __construct()
    {
        $this->apiKey = config('services.exchange_rate_api.key') ?? '';
        $this->apiUrl = config('services.exchange_rate_api.url') ?? '';
    }

    public function updateExchangeRates(): void
    {
        if (! $this->canRefresh()) {
            return;
        }
        $defaultCurrency = Currency::where('is_default', true)->first();
        if ($defaultCurrency === null) {
            return;
        }

        foreach (Currency::where('is_default', false)->cursor() as $currency) {
            $this->refreshPair($defaultCurrency, $currency);
        }
    }

    private function canRefresh(): bool
    {
        return ! config('finance-suite.demo') && filled($this->apiKey) && filled($this->apiUrl);
    }

    private function refreshPair(Currency $base, Currency $quote): void
    {
        try {
            $response = Http::connectTimeout(3)->timeout(10)->get($this->apiUrl, [
                'apikey' => $this->apiKey,
                'base_currency' => $base->code,
                'currencies' => $quote->code,
            ]);
        } catch (ConnectionException) {
            return;
        }
        if (! $response->successful()) {
            return;
        }

        $value = $response->json('data.'.$quote->code);
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || preg_match('/^\d{1,10}(?:\.\d{1,10})?$/D', (string) $value) !== 1
            || bccomp((string) $value, '0', 10) <= 0) {
            return;
        }

        ExchangeRate::updateOrCreate(
            ['from_currency_id' => $base->getKey(), 'to_currency_id' => $quote->getKey(), 'date' => today()->toDateString()],
            ['rate' => (string) $value],
        );
    }

    /**
     * The most recent rate for each currency pair, newest first.
     *
     * @return list<array{from: ?string, to: ?string, rate: float, date: ?string}>
     */
    public function getLatestRates(): array
    {
        return ExchangeRate::with(['fromCurrency', 'toCurrency'])
            ->orderByDesc('date')
            ->get()
            ->unique(fn (ExchangeRate $r): string => $r->from_currency_id.'-'.$r->to_currency_id)
            ->map(fn (ExchangeRate $r): array => [
                'from' => $r->fromCurrency?->code,
                'to' => $r->toCurrency?->code,
                'rate' => (float) $r->rate,
                'date' => $r->date->toDateString(),
            ])
            ->values()
            ->all();
    }

    public function getExchangeRate(Currency $fromCurrency, Currency $toCurrency): float|int|null
    {
        $stored = fn (): ?ExchangeRate => ExchangeRate::where('from_currency_id', $fromCurrency->getKey())
            ->where('to_currency_id', $toCurrency->getKey())
            ->whereDate('date', '<=', today()->toDateString())->where('rate', '>', 0)
            ->latest('date')->first();
        $exchangeRate = $stored();
        if ($exchangeRate === null && $this->canRefresh() && $fromCurrency->is_default && ! $toCurrency->is_default) {
            $this->refreshPair($fromCurrency, $toCurrency);
            $exchangeRate = $stored();
        }

        return $exchangeRate?->rate;
    }
}
