<?php

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Password;

beforeEach(function () {
    config(['session.driver' => 'database']);
    resetIsolatedSessionState();
});

function resetIsolatedSessionState(): void
{
    app('session')->forgetDrivers();
    app('auth')->forgetGuards();
    app()->forgetInstance('auth.driver');
    app()->forgetInstance('session.store');
}

function loginTestSession(string $email, string $password = 'password', bool $remember = false): array
{
    resetIsolatedSessionState();

    $response = test()->post(route('login.store'), array_filter([
        'email' => $email,
        'password' => $password,
        'remember' => $remember ? '1' : null,
    ]));

    $response->assertRedirect();

    $sessionCookie = config('session.cookie');
    $sessionId = $response->getCookie($sessionCookie)->getValue();

    $rememberValue = null;

    foreach ($response->headers->getCookies() as $cookie) {
        if (str_starts_with($cookie->getName(), 'remember_')) {
            $rememberValue = $response->getCookie($cookie->getName())->getValue();
        }
    }

    resetIsolatedSessionState();

    return ['session' => $sessionId, 'remember' => $rememberValue];
}

function requestAsSession(string $sessionId): TestCase
{
    resetIsolatedSessionState();

    return test()->withCookie(config('session.cookie'), $sessionId);
}

function rememberCookieName(): string
{
    return 'remember_web_'.sha1(SessionGuard::class);
}

test('password reset revokes existing sessions and old remember cookies', function () {
    $user = User::factory()->create();

    $sessionA = loginTestSession($user->email, remember: true);
    $sessionB = loginTestSession($user->email);

    expect($sessionA['remember'])->not->toBeNull();

    requestAsSession($sessionA['session'])
        ->get(route('profile.edit'))
        ->assertOk();

    $token = Password::broker()->createToken($user);

    resetIsolatedSessionState();
    $this->defaultCookies = [];
    $this->unencryptedCookies = [];

    $this->post(route('password.update'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NewPassword123!',
        'password_confirmation' => 'NewPassword123!',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    requestAsSession($sessionA['session'])
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));

    requestAsSession($sessionB['session'])
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));

    requestAsSession('')
        ->withCookie(rememberCookieName(), $sessionA['remember'])
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));

    $fresh = loginTestSession($user->email, 'NewPassword123!');

    requestAsSession($fresh['session'])
        ->get(route('profile.edit'))
        ->assertOk();
});

test('changing password in settings keeps the current session and revokes other sessions', function () {
    $user = User::factory()->create();

    $sessionA = loginTestSession($user->email, remember: true);
    $sessionB = loginTestSession($user->email);

    $currentSessionId = $sessionB['session'];

    resetIsolatedSessionState();

    $response = $this->withCookie(config('session.cookie'), $currentSessionId)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    $currentSessionId = $response->getCookie(config('session.cookie'))?->getValue() ?? $currentSessionId;

    requestAsSession($currentSessionId)
        ->get(route('profile.edit'))
        ->assertOk();

    requestAsSession($sessionA['session'])
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));

    requestAsSession('')
        ->withCookie(rememberCookieName(), $sessionA['remember'])
        ->get(route('profile.edit'))
        ->assertRedirect(route('login'));

    $fresh = loginTestSession($user->email, 'NewPassword123!');

    requestAsSession($fresh['session'])
        ->get(route('profile.edit'))
        ->assertOk();
});

test('file session driver rejects old sessions after password change', function () {
    $directory = sys_get_temp_dir().'/portolio-sessions-'.uniqid();
    mkdir($directory);

    try {
        config([
            'session.driver' => 'file',
            'session.files' => $directory,
        ]);
        resetIsolatedSessionState();

        $user = User::factory()->create();

        $sessionA = loginTestSession($user->email);
        $sessionB = loginTestSession($user->email);

        resetIsolatedSessionState();

        $this->withCookie(config('session.cookie'), $sessionB['session'])
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        requestAsSession($sessionB['session'])
            ->get(route('profile.edit'))
            ->assertOk();

        requestAsSession($sessionA['session'])
            ->get(route('profile.edit'))
            ->assertRedirect(route('login'));
    } finally {
        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});
