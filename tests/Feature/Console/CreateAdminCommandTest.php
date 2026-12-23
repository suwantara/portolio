<?php

use App\Console\Commands\CreateAdmin;
use App\Models\User;

test('it creates an administrator', function () {
    putenv('ADMIN_PASSWORD=Password123!');

    try {
        $this->artisan('app:create-admin', [
            'email' => 'admin@example.com',
            '--name' => 'Site Admin',
        ])
            ->doesntExpectOutputToContain('Password123!')
            ->assertSuccessful();
    } finally {
        putenv('ADMIN_PASSWORD');
    }

    $user = User::where('email', 'admin@example.com')->firstOrFail();

    expect($user->name)->toBe('Site Admin')
        ->and($user->is_admin)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull();
});

test('it prompts for a hidden password interactively', function () {
    $this->artisan('app:create-admin', [
        'email' => 'admin@example.com',
        '--name' => 'Site Admin',
    ])
        ->expectsQuestion('Password', 'Password123!')
        ->doesntExpectOutputToContain('Password123!')
        ->assertSuccessful();

    $user = User::where('email', 'admin@example.com')->firstOrFail();

    expect($user->is_admin)->toBeTrue();
});

test('it does not expose a password command line option', function () {
    $command = app(CreateAdmin::class);

    expect($command->getDefinition()->hasOption('password'))->toBeFalse()
        ->and($command->getDefinition()->hasOption('password-stdin'))->toBeTrue();
});

test('it fails safely when non interactive and no password is supplied', function () {
    $this->artisan('app:create-admin', [
        'email' => 'admin@example.com',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('No password provided')
        ->assertFailed();

    expect(User::where('email', 'admin@example.com')->exists())->toBeFalse();
});

test('it rejects a duplicate email address', function () {
    User::factory()->create(['email' => 'admin@example.com']);
    putenv('ADMIN_PASSWORD=Password123!');

    try {
        $this->artisan('app:create-admin', [
            'email' => 'admin@example.com',
        ])->assertFailed();
    } finally {
        putenv('ADMIN_PASSWORD');
    }

    expect(User::where('email', 'admin@example.com')->count())->toBe(1);
});

test('it rejects a weak password', function () {
    putenv('ADMIN_PASSWORD=password');

    try {
        $this->artisan('app:create-admin', [
            'email' => 'admin@example.com',
        ])->assertFailed();
    } finally {
        putenv('ADMIN_PASSWORD');
    }

    expect(User::where('email', 'admin@example.com')->exists())->toBeFalse();
});
