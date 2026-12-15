<?php

declare(strict_types=1);

use App\Filament\App\Resources\TaxForms\Pages\EditTaxForm;
use App\Filament\App\Resources\TaxForms\Pages\ListTaxForms;
use App\Models\Customer;
use App\Models\TaxForm;
use App\Models\User;
use App\Services\TeamManagementService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

it('downloads a synthetic draft PDF only for the supplied template and does not record a filing', function (): void {
    Http::preventStrayRequests();
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($team, isQuiet: true);
    $customer = Customer::factory()->create(['team_id' => $team->getKey(), 'customer_name' => 'Synthetic Tax Draft']);
    $attributes = ['team_id' => $team->getKey(), 'customer_id' => $customer->getKey(), 'tax_year' => '2026',
        'total_payments' => '123.45', 'total_tax_withheld' => '5.25', 'status' => 'draft', 'form_data' => []];
    $available = TaxForm::forceCreate($attributes + ['form_type' => '1099-MISC']);
    $unsupported = TaxForm::forceCreate($attributes + ['form_type' => '1099-NEC']);
    $before = $available->fresh()->getRawOriginal();

    Livewire::test(ListTaxForms::class)
        ->assertActionVisible(TestAction::make('generate_pdf')->table($available))
        ->assertActionHidden(TestAction::make('generate_pdf')->table($unsupported));
    Livewire::test(EditTaxForm::class, ['record' => $available->getRouteKey()])->assertSuccessful();
    $html = view('tax-forms.1099-misc', ['form' => $available, 'customer' => $customer])->render();
    expect($html)->toContain('DRAFT - NOT FOR FILING', 'Synthetic Tax Draft')
        ->and(fn () => $unsupported->generatePDF())->toThrow(DomainException::class, 'draft PDF is not available');
    $download = $available->generatePDF();
    expect($download->headers->get('content-type'))->toBe('application/pdf')
        ->and((string) $download->getContent())->toStartWith('%PDF')
        ->and($available->fresh()->getRawOriginal())->toBe($before)
        ->and($unsupported->fresh()->status)->toBe('draft');
    Http::assertNothingSent();
});
