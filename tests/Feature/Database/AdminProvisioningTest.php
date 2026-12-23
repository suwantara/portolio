<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

function runIsAdminMigration(): void
{
    $migration = require database_path('migrations/2026_11_01_101414_add_is_admin_to_users_table.php');

    $migration->up();
}

function resetIsAdminColumn(): void
{
    Schema::table('users', function (Blueprint $table) {
        $table->dropColumn('is_admin');
    });
}

test('fresh installs do not promote an administrator automatically', function () {
    resetIsAdminColumn();

    runIsAdminMigration();

    expect(Schema::hasColumn('users', 'is_admin'))->toBeTrue()
        ->and(User::query()->where('is_admin', true)->count())->toBe(0);
});

test('installations with existing users do not promote the first user without an explicit signal', function () {
    resetIsAdminColumn();

    User::factory()->create(['email' => 'first@example.com']);
    User::factory()->create(['email' => 'second@example.com']);

    runIsAdminMigration();

    expect(User::query()->where('is_admin', true)->count())->toBe(0);
});

test('the configured initial administrator email is promoted explicitly', function () {
    resetIsAdminColumn();

    User::factory()->create(['email' => 'first@example.com']);
    User::factory()->create(['email' => 'second@example.com']);

    config(['auth.initial_admin_email' => ' Second@Example.com ']);

    runIsAdminMigration();

    expect(User::where('email', 'first@example.com')->firstOrFail()->is_admin)->toBeFalse()
        ->and(User::where('email', 'second@example.com')->firstOrFail()->is_admin)->toBeTrue();
});
