<?php

test('example user is seeded in local and testing environments', function () {
    $this->seed();

    $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
});

test('example user is not seeded in production', function () {
    $originalEnvironment = $this->app['env'];

    try {
        $this->app['env'] = 'production';

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    } finally {
        $this->app['env'] = $originalEnvironment;
    }
});
