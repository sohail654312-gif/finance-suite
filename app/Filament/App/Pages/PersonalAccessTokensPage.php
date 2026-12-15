<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

class PersonalAccessTokensPage extends Page
{
    #[\Override]
    protected string $view = 'filament.pages.profile.personal-access-tokens';

    #[\Override]
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-key';

    #[\Override]
    protected static string|\UnitEnum|null $navigationGroup = 'Account';

    #[\Override]
    protected static ?int $navigationSort = 3;

    #[\Override]
    protected static ?string $title = 'Personal Access Tokens';

    public static function canAccess(): bool
    {
        return Auth::user() instanceof User;
    }

    #[\Override]
    protected function getViewData(): array
    {
        return ['tokens' => $this->authenticatedUser()->tokens()->latest('id')
            ->get(['id', 'name', 'created_at', 'last_used_at'])];
    }

    public function revokeApiToken(int $tokenId): void
    {
        $destroyed = $this->authenticatedUser()->tokens()->whereKey($tokenId)->delete();

        if ($destroyed === 0) {
            Notification::make()->title('Token is no longer available')->warning()->send();

            return;
        }

        Notification::make()->title('API token revoked')->success()->send();
    }

    private function authenticatedUser(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    #[\Override]
    public function getHeading(): string
    {
        return static::$title;
    }
}
