<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('offers a recovery challenge without scripting and consumes the used code only once', function (): void {
    $password = 'Synthetic-Pilot-Password-Only';
    $recovery = 'test-recovery-code-not-for-a-real-account';
    $user = User::factory()->create(['password' => Hash::make($password)]);
    $user->forceFill([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode([$recovery], JSON_THROW_ON_ERROR)),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $signin = ['email' => $user->email, 'password' => $password];

    $this->post('/login', $signin)->assertRedirect('/two-factor-challenge');
    $this->assertGuest();
    $this->get('/two-factor-challenge')->assertOk()
        ->assertSee('<details', false)
        ->assertSee('name="recovery_code"', false)
        ->assertDontSee('x-ref="recovery_code"', false);
    $this->post('/two-factor-challenge', ['recovery_code' => $recovery])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->recoveryCodes())->not->toContain($recovery);

    $this->post('/logout')->assertRedirect();
    $this->post('/login', $signin)->assertRedirect('/two-factor-challenge');
    $this->postJson('/two-factor-challenge', ['recovery_code' => $recovery])->assertUnprocessable();
    $this->assertGuest();
});
