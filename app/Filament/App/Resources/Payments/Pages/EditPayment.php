<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Payments\Pages;

use App\Filament\App\Resources\Payments\PaymentResource;
use App\Models\Payment;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditPayment extends EditRecord
{
    #[\Override]
    protected static string $resource = PaymentResource::class;

    #[\Override]
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $receipt = Payment::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
            PaymentResource::authorizeEdit($receipt);
            $record->setRawAttributes($receipt->getAttributes(), sync: true);

            return parent::handleRecordUpdate($record, $data);
        });
    }

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->authorize(fn (Model $record): bool => PaymentResource::canDelete($record)),
        ];
    }
}
