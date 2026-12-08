<?php

declare(strict_types=1);

use App\Filament\Customer\Pages\Auth\CustomerLogin;
use App\Models\Customer;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\PortalAccessNotification;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

it('uses each portal sign-in form with its own email mapping and guard', function (string $guard, string $model, string $emailAttribute, string $page): void {
    Http::preventStrayRequests();
    $password = 'Portal9!'.str()->random(24);
    $email = 'synthetic-'.$guard.'@example.test';
    $actor = $model::factory()->create([$emailAttribute => $email, 'password' => $password]);
    Filament::setCurrentPanel(Filament::getPanel($guard));
    Filament::setTenant(null);

    $this->get(Filament::getPanel($guard)->getLoginUrl())->assertOk()->assertSee('Sign in');
    Livewire::test($page)->fillForm(['email' => $email, 'password' => $password])
        ->call('authenticate')->assertHasNoFormErrors()->assertRedirect();
    expect(Auth::guard($guard)->id())->toBe($actor->getKey())
        ->and(Auth::guard('web')->check())->toBeFalse();
})->with([
    'customer' => ['customer', Customer::class, 'customer_email', CustomerLogin::class],
    'vendor' => ['vendor', Vendor::class, 'email', Login::class],
]);

it('builds the vendor setup message and sets a synthetic password through the normal signed URL', function (): void {
    Http::preventStrayRequests();
    Http::fake(['api.pwnedpasswords.com/range/*' => Http::response('')]);
    Notification::fake();
    $vendor = Vendor::factory()->create(['email' => 'synthetic-vendor-access@example.test', 'password' => null]);
    $staff = User::factory()->create();
    $staffBefore = $staff->fresh()->only(['email', 'current_team_id']);
    $this->get(route('portal.vendor.forgot'))->assertOk()->assertSee('Email');
    $this->from(route('portal.vendor.forgot'))->post(route('portal.vendor.forgot.send'), ['email' => $vendor->email])
        ->assertRedirect(route('portal.vendor.forgot'))
        ->assertSessionHas('status', 'If that email is on file, a set-password link has been sent.');

    $notification = Notification::sent($vendor, PortalAccessNotification::class)->sole();
    expect($notification->via($vendor))->toBe(['mail']);
    $mail = $notification->toMail($vendor);
    expect($mail->subject)->toBe('Set up your portal access')
        ->and(parse_url($mail->actionUrl, PHP_URL_PATH))->toBe('/vendor-portal/set-password/'.$vendor->getKey())
        ->and($mail->outroLines)->toContain('This link expires in 24 hours. If you did not expect this, ignore it.');
    $this->get($mail->actionUrl)->assertOk()->assertSee('Set password');
    $password = 'Portal9!'.str()->random(24);
    $this->post($mail->actionUrl, ['password' => $password, 'password_confirmation' => $password])
        ->assertSessionHasNoErrors()->assertRedirect(Filament::getPanel('vendor')->getLoginUrl());
    expect(Hash::check($password, $vendor->fresh()->password))->toBeTrue()
        ->and($staff->fresh()->only(['email', 'current_team_id']))->toBe($staffBefore);
    Notification::assertSentTimes(PortalAccessNotification::class, 1);
});
