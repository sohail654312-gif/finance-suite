<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditMemos\Pages;

use App\Filament\App\Resources\CreditMemos\CreditMemoResource;
use App\Models\Customer;
use App\Models\Invoice;
use App\Support\PersistedTeamAccess;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditCreditMemo extends EditRecord
{
    #[\Override]
    protected static string $resource = CreditMemoResource::class;

    #[\Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $teamId = PersistedTeamAccess::requireWritableTeamId();
        $invoiceId = array_key_exists('invoice_id', $data) ? $data['invoice_id'] : $this->getRecord()->getAttribute('invoice_id');
        $customerId = array_key_exists('customer_id', $data) ? $data['customer_id'] : $this->getRecord()->getAttribute('customer_id');
        if (! Customer::query()->whereKey($customerId)->where('team_id', $teamId)->exists()) {
            throw ValidationException::withMessages(['data.customer_id' => 'Select a customer from this team.']);
        }
        if ($invoiceId !== null && ! Invoice::query()->whereKey($invoiceId)->where('team_id', $teamId)
            ->where('customer_id', $customerId)->exists()) {
            throw ValidationException::withMessages(['data.invoice_id' => 'Select an invoice for this customer and team.']);
        }
        $data['team_id'] = $teamId;

        return $data;
    }

    #[\Override]
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        try {
            $this->getRecord()->getConnection()->transaction(function () use ($shouldRedirect, $shouldSendSavedNotification): void {
                parent::save($shouldRedirect, $shouldSendSavedNotification);
            });
        } catch (\DomainException $exception) {
            throw ValidationException::withMessages(['data.items' => $exception->getMessage()]);
        }
    }
}
