<?php

declare(strict_types=1);

use App\Filament\App\Resources\CreditMemos\Pages\CreateCreditMemo;
use App\Filament\App\Resources\CreditMemos\Pages\EditCreditMemo;
use App\Models\CreditMemo;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Services\TeamManagementService;
use Illuminate\Validation\ValidationException;

it('asks for an updated customer or invoice selection when checked draft form data no longer matches the workspace records', function (string $stage, string $reason): void {
    $owner = User::factory()->create();
    $team = app(TeamManagementService::class)->createPersonalTeamForUser($owner);
    $this->actingAs($owner->fresh());
    $customer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $otherCustomer = Customer::factory()->create(['team_id' => $team->getKey()]);
    $invoice = Invoice::factory()->create(['team_id' => $team->getKey(), 'customer_id' => $otherCustomer->getKey()]);
    $before = $invoice->fresh()->getRawOriginal();

    if ($stage === 'create') {
        $form = new class() extends CreateCreditMemo
        {
            public function checked(array $data): array
            {
                return $this->mutateFormDataBeforeCreate($data);
            }
        };
    } else {
        $form = new class() extends EditCreditMemo
        {
            public function checked(array $data): array
            {
                return $this->mutateFormDataBeforeSave($data);
            }
        };
    }

    try {
        $form->checked([
            'customer_id' => $reason === 'customer_id' ? $customer->getKey() + $otherCustomer->getKey() + 700 : $customer->getKey(),
            'invoice_id' => $invoice->getKey(),
        ]);
        $this->fail('The stale form selection should be rejected.');
    } catch (ValidationException $error) {
        expect(array_keys($error->errors()))->toBe(['data.'.$reason]);
    }
    expect(CreditMemo::query()->count())->toBe(0)
        ->and($invoice->fresh()->getRawOriginal())->toBe($before);
})->with([['create', 'customer_id'], ['edit', 'customer_id'], ['edit', 'invoice_id']]);
