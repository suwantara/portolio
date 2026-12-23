<?php

return [

    'csp' => [
        'enabled' => (bool) env('CSP_ENABLED', true),

        'mode' => env('CSP_MODE', 'report-only'),

        'policy' => env(
            'CSP_POLICY',
            "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'; object-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; media-src 'self' blob: https:",
        ),

        'report_uri' => env('CSP_REPORT_URI'),
    ],

];
