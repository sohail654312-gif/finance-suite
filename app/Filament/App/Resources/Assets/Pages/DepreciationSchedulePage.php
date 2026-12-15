<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Assets\Pages;

use App\Filament\App\Resources\Assets\AssetResource;
use App\Models\Asset;
use App\Support\PersistedTeamAccess;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\Page;
use Livewire\Attributes\Locked;

class DepreciationSchedulePage extends Page
{
    #[\Override]
    protected static string $resource = AssetResource::class;

    #[\Override]
    protected string $view = 'filament.app.resources.asset-resource.pages.depreciation-schedule-page';

    #[Locked]
    public string $assetKey;

    public function mount(int|string $record): void
    {
        $this->assetKey = (string) $record;
        $this->recordForWorkspace();
    }

    private function recordForWorkspace(): Asset
    {
        $teamId = PersistedTeamAccess::selectedTeamId();
        abort_unless(AssetResource::canAccess() && $teamId !== null && (int) Filament::getTenant()?->getKey() === $teamId, 403);

        return Asset::query()->where('team_id', $teamId)->whereKey($this->assetKey)->firstOrFail();
    }

    #[\Override]
    protected function getViewData(): array
    {
        $asset = $this->recordForWorkspace();

        return [
            'assetName' => $asset->asset_name,
            'rows' => $asset->depreciationCalculations()->where('team_id', $asset->team_id)
                ->orderBy('year')->orderBy('id')->get(),
        ];
    }

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->url(fn (): string => AssetResource::getUrl())
                ->label('Back to Assets')
                ->icon('heroicon-o-arrow-left'),
        ];
    }
}
