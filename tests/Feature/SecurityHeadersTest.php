<?php

use App\Models\User;

test('public responses include baseline security headers', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
        ->assertHeaderMissing('X-Powered-By');
});

test('authenticated responses include baseline security headers', function () {
    $user = User::factory()->admin()->create();

    $this->actingAs($user)
        ->get(route('portfolio.edit'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
});

test('error responses include baseline security headers', function () {
    $this->get('/this-page-does-not-exist')
        ->assertNotFound()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeaderMissing('X-Powered-By');
});

test('responses include a report only content security policy by default', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertHeader('Content-Security-Policy-Report-Only')
        ->assertHeaderMissing('Content-Security-Policy');
});

test('content security policy can be enforced with a report uri', function () {
    config([
        'security.csp.mode' => 'enforce',
        'security.csp.report_uri' => 'https://reports.example.test/csp',
    ]);

    $response = $this->get(route('home'))->assertOk();

    $policy = $response->headers->get('Content-Security-Policy');

    expect($policy)
        ->toContain("default-src 'self'")
        ->toContain("script-src 'self'")
        ->toContain("object-src 'none'")
        ->toContain('report-uri https://reports.example.test/csp');

    $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

test('content security policy can be disabled', function () {
    config(['security.csp.enabled' => false]);

    $this->get(route('home'))
        ->assertOk()
        ->assertHeaderMissing('Content-Security-Policy')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
});
