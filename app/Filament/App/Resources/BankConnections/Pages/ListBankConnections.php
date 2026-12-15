<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\BankConnections\Pages;

use App\Filament\App\Resources\BankConnections\BankConnectionResource;
use App\Services\PlaidService;
use Exception;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Route;
use RuntimeException;

class ListBankConnections extends ListRecords
{
    private const PLAID_CONTINUATION = 'finance.plaid.link';

    #[\Override]
    protected static string $resource = BankConnectionResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Manual Connection'),

            Action::make('connect_plaid')
                ->label('Connect via Plaid')
                ->icon('heroicon-o-link')
                ->color('primary')
                ->visible(fn (): bool => $this->canStartPlaidLink())
                ->action(function () {
                    abort_unless($this->canStartPlaidLink(), 403);
                    session()->forget('plaid_link_token');

                    try {
                        $response = app(PlaidService::class)->createLinkToken((int) auth()->id());
                        $linkToken = $response['link_token'] ?? null;
                        if (! is_string($linkToken) || trim($linkToken) === '' || strlen($linkToken) > 4096) {
                            throw new RuntimeException('The bank provider did not supply a valid temporary link.');
                        }

                        session(['plaid_link_token' => $linkToken]);

                        Notification::make()
                            ->title('Ready to Connect')
                            ->body('Plaid Link is ready. Please complete the connection flow.')
                            ->info()
                            ->send();

                        return redirect()->route(self::PLAID_CONTINUATION);

                    } catch (Exception $e) {
                        Notification::make()
                            ->title('Connection Failed')
                            ->body('Could not start the bank connection. Review the setup and retry.')
                            ->danger()
                            ->send();
                    }
                })
                ->modalHeading('Connect Bank via Plaid')
                ->modalDescription('You will be redirected to securely connect your bank account through Plaid.')
                ->requiresConfirmation(),
        ];
    }

    private function canStartPlaidLink(): bool
    {
        // Optional host integration: don't request a token when this installation
        // has no registered, operator-configured continuation for bank consent.
        return Route::has(self::PLAID_CONTINUATION)
            && ! config('finance-suite.demo')
            && BankConnectionResource::canCreate();
    }
}
