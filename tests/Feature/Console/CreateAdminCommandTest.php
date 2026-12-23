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

test('it fails fast when stdin is an open non tty pipe without no interaction', function () {
    putenv('ADMIN_PASSWORD');

    $environment = array_merge(
        array_filter(
            getenv(),
            fn ($value) => is_string($value) && $value !== '',
        ),
        [
            'APP_ENV' => 'testing',
            'ADMIN_PASSWORD' => '',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
        ],
    );

    $process = proc_open(
        [PHP_BINARY, base_path('artisan'), 'app:create-admin', 'blocked@example.com'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        base_path(),
        $environment,
    );

    expect($process)->toBeResource();

    try {
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $exitCode = null;
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline) {
            $output .= (string) stream_get_contents($pipes[1]);
            $output .= (string) stream_get_contents($pipes[2]);

            $status = proc_get_status($process);

            if (! $status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }

            usleep(50_000);
        }

        $output .= (string) stream_get_contents($pipes[1]);
        $output .= (string) stream_get_contents($pipes[2]);

        if ($exitCode === null) {
            proc_terminate($process);
            $this->fail("Command hung waiting for stdin:\n".$output);
        }
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        $closeCode = proc_close($process);
    }

    expect($exitCode === -1 ? $closeCode : $exitCode)->not->toBe(0)
        ->and($output)->toContain('standard input is not a TTY');
});
