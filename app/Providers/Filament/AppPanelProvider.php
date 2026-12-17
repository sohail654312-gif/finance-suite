<?php

namespace App\Providers\Filament;

use App\Filament\App\Widgets\WorkspaceOverview;
use App\Filament\ModulePlugins;
use App\Http\Middleware\EnsureAccountingSetup;
use App\Http\Middleware\EnsurePremiumAccess;
use App\Support\LocalAvatarProvider;
use App\Support\ThemeColors;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Liberu\Foundation\ApplicationCore\Http\Middleware\SecurityHeaders;
use Liberu\Foundation\Localization\Http\Middleware\SetLocale;

class AppPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('app')
            ->path('app')
            ->defaultAvatarProvider(LocalAvatarProvider::class)
            ->brandName('Codeedge Finance Suite')
            ->brandLogo(fn (): string => asset('brand/codeedge.svg'))
            ->brandLogoHeight('2.25rem')
            ->favicon(fn (): string => asset('brand/codeedge-icon.svg'))
            ->colors(array_replace(app(ThemeColors::class)->forSite(), ['primary' => Color::Blue]))
            ->navigationGroups([
                'Overview',
                'Sales',
                'Purchasing',
                'Vendors',
                'Banking',
                'Accounting',
                'Assets',
                'Payroll',
                'Tax & Compliance',
                'Reports',
                'Workspace & Integrations',
                'Settings',
                'Account',
            ])
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\Filament\App\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\Filament\App\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([WorkspaceOverview::class])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): View => view('filament.app.brand-styles'))
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetLocale::class,
                SecurityHeaders::class,
                EnsureAccountingSetup::class,
                EnsurePremiumAccess::class,
            ])
            ->plugins(app(ModulePlugins::class)->forPanel('app'))
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
