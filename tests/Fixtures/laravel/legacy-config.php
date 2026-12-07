<?php

return [
    'issuedBy' => 'laravel',
    'forceHttps' => false,
    'routes' => ['discovery' => true, 'jwks' => true, 'jwks_url' => '/oauth/jwks'],
    'discovery' => ['hide_scopes' => false],
];
