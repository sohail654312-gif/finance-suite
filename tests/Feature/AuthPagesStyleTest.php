<?php

use Illuminate\Support\Str;

it('renders the Codeedge login without changing where the user signs in', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('Sign in | Codeedge Finance Suite')
        ->assertSee('/brand/codeedge.svg')
        ->assertSee('ce-auth-shell', false)
        ->assertSee(route('login'))
        ->assertSee('Back to home');
});

it('renders the branded sign-up page with a return to sign in', function () {
    $this->get('/register')
        ->assertOk()
        ->assertSee('Sign up | Codeedge Finance Suite')
        ->assertSee('ce-auth-shell', false)
        ->assertSee(route('login'))
        ->assertSee('Create account');
});

it('renders the branded forgot-password page', function () {
    $this->get('/forgot-password')
        ->assertOk()
        ->assertSee('Reset password | Codeedge Finance Suite')
        ->assertSee('ce-auth-shell', false)
        ->assertSee(route('password.email'))
        ->assertSee('Back to sign in');
});

it('renders the branded reset-password page without dropping its token', function () {
    $token = Str::random(40);
    $this->get('/reset-password/'.$token)
        ->assertOk()
        ->assertSee('Choose a new password | Codeedge Finance Suite')
        ->assertSee('ce-auth-shell', false)
        ->assertSee(route('password.update'))
        ->assertSee('name="token" value="'.$token.'"', false);
});
