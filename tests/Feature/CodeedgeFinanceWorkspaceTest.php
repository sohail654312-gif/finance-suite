<?php

declare(strict_types=1);

use App\Models\JournalEntry;
use App\Models\User;
use App\Support\PersistedTeamAccess;
use Filament\Facades\Filament;
use Tests\Support\SupplierPayablesDemo;

it('serves the Codeedge login and reset screens without changing their authentication endpoints', function (): void {
    config(['finance-suite.demo' => true]);
    $this->get('/login')->assertOk()
        ->assertSee('Sign in | Codeedge Finance Suite')
        ->assertSee('/brand/codeedge.svg')
        ->assertSee('/brand/codeedge-icon.svg')
        ->assertSee('Demo workspace')
        ->assertSee('name="_token"', false)
        ->assertSee('autocomplete="current-password"', false)
        ->assertDontSee('Liberu Accounting')
        ->assertDontSee('Continue with Google');
    $this->get('/forgot-password')->assertOk()
        ->assertSee('Reset password | Codeedge Finance Suite')
        ->assertSee(route('password.email'))
        ->assertSee('name="_token"', false);
    expect(Filament::getPanel('admin')->getBrandLogo())->toEndWith('/brand/codeedge.svg')
        ->and(Filament::getPanel('app')->getBrandLogo())->toEndWith('/brand/codeedge.svg')
        ->and(Filament::getPanel('customer')->getBrandLogo())->toEndWith('/brand/codeedge.svg')
        ->and(Filament::getPanel('vendor')->getBrandLogo())->toEndWith('/brand/codeedge.svg');
    expect(is_file(public_path('brand/codeedge.svg')))->toBeTrue();
});

it('authenticates a synthetic preparer and shows operational activity for their workspace only', function (): void {
    config(['finance-suite.demo' => true]);
    $demo = SupplierPayablesDemo::seed('demo-only-test-237x', today()->toDateString());
    $teamId = $demo->workspace->getKey();
    JournalEntry::factory()->count(3)->create(['team_id' => $demo->outsider->current_team_id, 'user_id' => $demo->outsider->getKey(), 'is_posted' => false]);
    JournalEntry::factory()->create(['team_id' => $teamId, 'user_id' => $demo->preparer->getKey(), 'is_posted' => false]);
    $this->get('/app')->assertRedirect(route('login'));
    $this->post('/login', ['email' => $demo->preparer->email, 'password' => 'demo-only-test-237x'])->assertRedirect();
    $this->assertAuthenticatedAs($demo->preparer);
    $response = $this->get('/app')->assertOk()->assertSee('Codeedge Finance Suite')
        ->assertSee('/brand/finance-suite.css')->assertSee('Payables Demo Workspace A')->assertSee('Posted journals')->assertSee('Draft journals')
        ->assertSee('Quick links')->assertSee('Customer invoices')->assertSee('Bank reconciliation')
        ->assertDontSee('Payables Demo Workspace B')->assertDontSee('Filament v');
    expect($response->getContent())->toMatch('/Posted journals<\/dt>\s*<dd><strong>1<\/strong>/')
        ->toMatch('/Draft journals<\/dt>\s*<dd><strong>1<\/strong>/');
});

it('does not display workspace records or links for an unauthorized saved selection', function (): void {
    $demo = SupplierPayablesDemo::seed();
    $demo->preparer->forceFill(['current_team_id' => $demo->outsider->current_team_id])->save();
    $this->actingAs(User::findOrFail($demo->preparer->getKey()));
    expect(PersistedTeamAccess::selectedTeamId())->toBeNull();
    $this->get('/app')->assertOk()->assertSee('Select an active workspace')
        ->assertDontSee('Payables Demo Workspace B')->assertDontSee('Quick links')->assertDontSee('Posted journals');
});

it('advertises only server-configured sign-in providers', function (): void {
    config([
        'finance-suite.demo' => false, 'socialstream.providers' => ['google', 'github'],
        'services.google.client_id' => 'test-only-id', 'services.google.client_secret' => 'test-only-secret',
        'services.google.redirect' => 'https://example.test/oauth/google/callback', 'services.github.client_id' => null,
    ]);

    $this->get('/login')->assertOk()->assertSee('Continue with Google')->assertDontSee('Continue with Github')
        ->assertDontSee('test-only-secret');
});
