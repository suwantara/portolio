<?php

test('docker compose allows disabling startup migrations through the environment', function () {
    $compose = file_get_contents(dirname(__DIR__, 2).'/docker-compose.yml');

    expect($compose)
        ->toContain('RUN_MIGRATIONS: ${RUN_MIGRATIONS:-true}')
        ->not->toContain("RUN_MIGRATIONS: 'true'");
});

test('deployment environment examples document the migration toggle', function () {
    foreach (['.env.example', '.env.dokploy.example'] as $file) {
        expect(file_get_contents(dirname(__DIR__, 2).'/'.$file))
            ->toContain('RUN_MIGRATIONS=true');
    }
});

test('supervisor does not force the php-fpm master to run as www-data', function () {
    $config = file_get_contents(dirname(__DIR__, 2).'/docker/supervisord.conf');

    expect($config)
        ->toMatch('/^\[program:php-fpm\]/m')
        ->not->toMatch('/^\[program:php-fpm\](?:(?!^\[)[\s\S])*?^user=www-data$/m');
});

test('container images are pinned by digest', function () {
    $dockerfile = file_get_contents(dirname(__DIR__, 2).'/Dockerfile');
    $compose = file_get_contents(dirname(__DIR__, 2).'/docker-compose.yml');

    expect($dockerfile)
        ->toMatch('/FROM node:22-bookworm-slim@sha256:[a-f0-9]{64}/')
        ->toMatch('/FROM php:8\\.5\\.13-fpm-bookworm@sha256:[a-f0-9]{64}/')
        ->toMatch('/COPY --from=composer:2@sha256:[a-f0-9]{64}/')
        ->and($compose)
        ->toMatch('/image: postgres:18-alpine@sha256:[a-f0-9]{64}/');
});
