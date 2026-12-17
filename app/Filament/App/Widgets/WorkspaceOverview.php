<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Filament\App\Pages\PendingApprovals;
use App\Filament\App\Resources\BankStatements\BankStatementResource;
use App\Filament\App\Resources\Bills\BillResource;
use App\Filament\App\Resources\Invoices\InvoiceResource;
use App\Filament\App\Resources\JournalEntries\JournalEntryResource;
use App\Models\Team;
use App\Support\PersistedTeamAccess;
use Filament\Widgets\Widget;

class WorkspaceOverview extends Widget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.app.widgets.workspace-overview';

    protected function getViewData(): array
    {
        $teamId = PersistedTeamAccess::selectedTeamId();
        if ($teamId === null) {
            return ['workspace' => null, 'stats' => [], 'shortcuts' => []];
        }

        $shortcuts = [];
        foreach ([
            [InvoiceResource::class, 'Customer invoices', 'Review sales invoices and receipts'],
            [BillResource::class, 'Supplier bills', 'Review bills and supplier payment records'],
            [BankStatementResource::class, 'Bank reconciliation', 'Review imported statements and matching'],
            [JournalEntryResource::class, 'Journal entries', 'Review draft and posted ledger entries'],
        ] as [$resource, $label, $detail]) {
            if ($resource::canAccess()) {
                $shortcuts[] = ['label' => $label, 'detail' => $detail, 'url' => $resource::getUrl(panel: 'app')];
            }
        }
        if (PendingApprovals::canAccess()) {
            $shortcuts[] = ['label' => 'Pending approvals', 'detail' => 'See items that require your review', 'url' => PendingApprovals::getUrl(panel: 'app')];
        }

        $stats = [];
        if (JournalEntryResource::canAccess()) {
            $stats[] = ['label' => 'Posted journals', 'period' => 'This month to date', 'value' => JournalEntryResource::getEloquentQuery()
                ->where('is_posted', true)->where('entry_date', '>=', today()->startOfMonth()->toDateString())
                ->where('entry_date', '<', today()->addDay()->toDateString())->count()];
            $stats[] = ['label' => 'Draft journals', 'period' => 'Not posted to the ledger', 'value' => JournalEntryResource::getEloquentQuery()
                ->where('is_posted', false)->count()];
        }
        if (BankStatementResource::canAccess()) {
            $stats[] = ['label' => 'Bank statements to reconcile', 'period' => 'Not marked reconciled', 'value' => BankStatementResource::getEloquentQuery()
                ->where('reconciled', false)->count()];
        }

        return ['workspace' => Team::query()->whereKey($teamId)->value('name'), 'stats' => $stats, 'shortcuts' => $shortcuts];
    }
}
