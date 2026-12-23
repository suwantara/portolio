<?php

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

test('login screen can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('home'));
});

test('admins are redirected to the portfolio editor after login', function () {
    $user = User::factory()->admin()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('portfolio.edit'));
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post(route('logout'));

    $this->assertGuest();
    $response->assertRedirect(route('home'));
});

test('users are rate limited', function () {
    $user = User::factory()->create();

    RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 5);

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $response->assertTooManyRequests();
});

test('login sets a remember cookie only when remember is checked', function () {
    $user = User::factory()->create();

    $withoutRemember = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $withoutRemember->assertRedirect();

    $rememberCookies = collect($withoutRemember->headers->getCookies())
        ->filter(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_'));

    expect($rememberCookies)->toHaveCount(0);

    app('session')->forgetDrivers();
    app('auth')->forgetGuards();
    app()->forgetInstance('auth.driver');
    app()->forgetInstance('session.store');
    $this->defaultCookies = [];

    $withRemember = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
        'remember' => 'on',
    ]);

    $withRemember->assertRedirect();

    $rememberCookies = collect($withRemember->headers->getCookies())
        ->filter(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_'));

    expect($rememberCookies)->toHaveCount(1);
});
