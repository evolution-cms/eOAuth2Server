<?php

return [
    'issuer' => 'http://127.0.0.1:' . (getenv('EOAS_DEMO_PORT') ?: '8399'),
    'dev' => ['allow_http_loopback' => true],
    'clients' => [
        'demo' => [
            'name' => 'ChatGPT OAuth demo',
            'auth_method' => 'none',
            'redirect_uris' => ['http://127.0.0.1:8390/callback'],
        ],
        'demo-confidential' => [
            'name' => 'ChatGPT confidential client demo',
            'auth_methods' => ['client_secret_basic', 'client_secret_post'],
            'secret_hash' => password_hash('eoas-local-fixture-secret', PASSWORD_DEFAULT),
            'redirect_uris' => ['http://127.0.0.1:8390/callback'],
        ],
    ],
];
