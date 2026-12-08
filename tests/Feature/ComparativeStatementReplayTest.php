<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Liberu\Accounting\FinancialStatementsFilament\Pages\FinancialStatements;
use Livewire\Livewire;
use Tests\Support\ComparativeStatementFixture;
use Tests\Support\ComparativeStatementReplay;

it('matches comparative periods and dimension drill-through to independent posted book rows', function (): void {
    Http::preventStrayRequests();
    $this->travelTo(new DateTimeImmutable('2026-01-31T09:00:00Z'));
    $fixture = new ComparativeStatementFixture(User::factory()->create());
    $before = ComparativeStatementReplay::digests();

    $results = ComparativeStatementReplay::run($this, $fixture->reader, $fixture->book->getKey(), $fixture->revenue->getKey(), $fixture->expense->getKey());

    expect($fixture->book->legalEntity->currency_code)->toBe('USD')
        ->and($results['unfiltered']['current']['revenue'])->toHaveCount(4)
        ->and($results['unfiltered']['current']['revenue'][3]['dimensions'])->toBeNull()
        ->and($results['intersection']['current']['revenue'])->toHaveCount(1)
        ->and($results['no match']['current']['revenue'])->toBe([])
        ->and(ComparativeStatementReplay::digests())->toBe($before);
});

it('renders persisted single-period profit and loss through the existing Filament report page', function (): void {
    Http::preventStrayRequests();
    $this->travelTo(new DateTimeImmutable('2026-01-31T09:00:00Z'));
    $fixture = new ComparativeStatementFixture(User::factory()->create());
    $this->actingAs($fixture->reader);
    Filament::setCurrentPanel(Filament::getPanel('app'));
    $before = ComparativeStatementReplay::digests();

    Livewire::test(FinancialStatements::class, ['bookId' => $fixture->book->getKey()])
        ->assertOk()->assertSee('2026-01-01', escape: false)->assertSee('2026-01-31', escape: false)
        ->assertSee('404.06')->assertSee('147.81')->assertSee('256.25')
        ->assertDontSee('831.07')->assertDontSee('99.11')->assertDontSee('411.13');

    expect(ComparativeStatementReplay::digests())->toBe($before);
});
