<?php

test('migrate locked runs migrations without PostgreSQL advisory locking on sqlite', function () {
    $this->artisan('app:migrate-locked')->assertSuccessful();
});
