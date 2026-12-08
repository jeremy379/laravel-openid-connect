<?php

return [
    'passport' => [

        /**
         * Place your Passport and OpenID Connect scopes here.
         * To receive an `id_token, you should at least provide the openid scope.
         */
        'tokens_can' => [
            'openid' => 'Enable OpenID Connect',
            'profile' => 'Information about your profile',
            'email' => 'Information about your email address',
            'phone' => 'Information about your phone numbers',
            'address' => 'Information about your address',
            // 'login' => 'See your login information',
        ],
    ],

    /**
     * Place your custom claim sets here.
     */
    'custom_claim_sets' => [
        // 'login' => [
        //     'last-login',
        // ],
        // 'company' => [
        //     'company_name',
        //     'company_address',
        //     'company_phone',
        //     'company_email',
        // ],
    ],

    /**
     * You can override the repositories below.
     */
    'repositories' => [
        'identity' => \OpenIDConnect\Repositories\IdentityRepository::class,
    ],

    'routes' => [
        /**
         * When set to true, this package will expose the OpenID Connect Discovery endpoint.
         *  - /.well-known/openid-configuration
         */
        'discovery' => true,
        /**
         * For an issuer with a path, include that path before /.well-known/openid-configuration.
         * Leave the default when the web server already mounts the application at the issuer path.
         */
        'discovery_url' => '/.well-known/openid-configuration',
        /**
         * When set to true, this package will expose the JSON Web Key Set endpoint.
         */
        'jwks' => true,
         /**
          * Optional URL to change the JWKS path to align with your custom Passport routes.
          * Defaults to /oauth/jwks
          */
        'jwks_url' => '/oauth/jwks',
        /**
         * When set to true, this package will expose the UserInfo endpoint at /oauth/userinfo.
         * The endpoint is protected by Passport's auth:api guard and returns claims
         * for the authenticated user filtered by the access token's granted scopes.
         */
        'userinfo' => false,
    ],

    /**
     * Settings for the discovery endpoint
     */
    'discovery' => [
        /**
        * Hide scopes that aren't from the OpenID Core spec from the Discovery,
        * default = false (all scopes are listed)
        */
        'hide_scopes' => false,

        /**
         * Optional trusted public base URL of the discovery endpoints when it differs from the issuer's origin.
         * When set it is authoritative: scheme, host, port and path (for instance a path stripped by a proxy)
         * replace the request's mount path and any URL::forceRootUrl(). X-Forwarded-Prefix is ignored.
         * Explicit route domains still take precedence. No query or fragment. An empty value means unset.
         */
        'endpoint_base_url' => env('OPENID_DISCOVERY_ENDPOINT_BASE_URL'),

        /**
         * Optional absolute URL of a JWKS document published outside this application (for instance when
         * routes.jwks is disabled). It replaces the built-in JWKS route in discovery. OpenID Connect Discovery
         * requires jwks_uri: without this setting or the JWKS route, it is omitted. An empty value means unset.
         */
        'jwks_uri' => env('OPENID_DISCOVERY_JWKS_URI'),
    ],

    /**
     * The signer to be used
     */
    'signer' => \Lcobucci\JWT\Signer\Rsa\Sha256::class,

    /**
     * Optional associative array that will be used to set headers on the JWT
     */
    'token_headers' => [],

    /**
     * By default, microseconds are included.
     */
    'use_microseconds' => true,

    /**
     * Value of the issuer: the `iss` claim of the ID token and the `issuer` of the discovery document.
     *
     * By default this is a fixed URL: OPENID_ISSUER when set, otherwise APP_URL (without trailing slash).
     * A fixed issuer is recommended, it does not depend on the Host header of the incoming request.
     *
     * Other options:
     *  - laravel: use the scheme and host of the current Request (previous default, set OPENID_ISSUER=laravel).
     *    Only use it when the hosts your application answers to are restricted (trusted hosts / web server).
     *  - server: use $_SERVER to detect the scheme and host. trustHosts() does not cover the raw HTTP_HOST
     *    behind a trusted proxy: the web server or ingress must reject unexpected Host headers.
     *  In both modes, X-Forwarded-Prefix is ignored for discovery endpoints.
     *  - any other value must be an absolute HTTP(S) URL without credentials, query or fragment; it is
     *    used as-is (paths and trailing slashes are significant). Discovery fails for other values.
     *
     * When neither OPENID_ISSUER nor APP_URL is set, it falls back to laravel.
     */
    'issuedBy' => env('OPENID_ISSUER') ?: (rtrim((string) env('APP_URL', ''), '/') ?: 'laravel'),

    /**
     * By default, https is enforce. You can disable it here.
     */
    'forceHttps' => true,
];
