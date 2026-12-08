[![Tests](https://github.com/jeremy379/laravel-openid-connect/actions/workflows/tests.yml/badge.svg)](https://github.com/jeremy379/laravel-openid-connect/actions/workflows/tests.yml)

# OpenID Connect for Laravel

OpenID Connect support for [Laravel Passport](https://laravel.com/docs/10.x/passport) to the PHP League's OAuth2 Server.

This was starter over the work of [ronvanderheijden/openid-connect](https://github.com/ronvanderheijden/openid-connect).

## Older version than laravel 12 ?

Use tag 2.7.0 https://github.com/jeremy379/laravel-openid-connect/tree/2.7.0

## Requirements

* Requires PHP version `^8.2`.
* [lcobucci/jwt](https://github.com/lcobucci/jwt) version `^4.0` or `^5.0`.
* [league/oauth2-server](https://github.com/thephpleague/oauth2-server) `^8.2` or `^9.2`.
* Laravel 12 or 13 (Laravel 13 requires PHP 8.3+), with Laravel Passport 13
* Laravel Passport installed and configured

## Installation

```sh
composer require jeremy379/laravel-openid-connect
```

Now when calling the `oauth/authorize` endpoint, provide the `openid` scope to get an `id_token`.
Provide more scopes (e.g. `openid profile email`) to receive additional claims in the `id_token`.

The id_token will be returned after the call to the `oauth/token` endpoint.

## Configuration

### Add the scope in your AuthServiceProvider in boot() method

If you do not have a `AuthServiceProvider`, create one in `app/Providers` and link it in `bootstrap/providers.php`

```php
public function boot(): void
    {
        Passport::tokensCan(config('openid.passport.tokens_can'));
    }
```

You may want to combine existing scope and oauth implementation with the open ID connect.

```php
$scopes = array_merge($yourScopes, config('openid.passport.tokens_can'));
Passport::tokensCan($scopes);
```

### Register the authorization view

Laravel passport v13+ does not automatically register the authorization view resulting in an `BindingResolutionException` when you access the /oauth/authorize endpoint, we need to tell passport which view to use

You have multiple options to link your views:

- You can add it to your `AuthServiceProvider`

```php
public function boot(): void
    {
        Passport::authorizationView('auth.oauth.authorize');
    }
```

- Or you can add into your 'AppServiceProvider'

```php
public function register(): void
    {
        //...
        $this->app->bind(AuthorizationViewResponse::class, fn() => new SimpleViewResponse('auth.approve'));

    }
```

An example of views can be found in the [view-example/views](https://github.com/jeremy379/laravel-openid-connect/tree/main/view-example/views)

### Register package passport provider

In `boostrap/providers.php`, add `\OpenIDConnect\Laravel\PassportServiceProvider::class`

Alternatively, you can register in in your `AppServiceProvider.php`

```php
public function register(): void
    {
        //...
        $this->app->register(\OpenIDConnect\Laravel\PassportServiceProvider::class);
    }
```

And disable auto discovery of Laravel provider in composer json. This will ensure only our provider is used.

```
"extra": {
        "laravel": {
            "dont-discover": [
                "laravel/passport"
            ]
        }
    },
```

Then run `php artisan package:discover`

### OpenID need to be linked to a user/identity entity, create that entity

Create an entity class in `app/Entities/` named `IdentityEntity` or `UserEntity`. This entity is used to collect the claims.

You can customize the entity setup by using another IdentityRepository, this is customizable in the config file.

This step is required: if neither class exists (or it does not implement `IdentityEntityInterface`), requesting a token with the `openid` scope throws an `IdentityEntityNotConfiguredException` instead of issuing an ID token.

```php

# app/Entities/IdentityEntity.php
namespace App\Entities;

use League\OAuth2\Server\Entities\Traits\EntityTrait;
use OpenIDConnect\Claims\Traits\WithClaims;
use OpenIDConnect\Entities\Traits\WithCustomPermittedFor;
use OpenIDConnect\Interfaces\IdentityEntityInterface;

class IdentityEntity implements IdentityEntityInterface
{
    use EntityTrait;
    use WithClaims;
    use WithCustomPermittedFor;

    /**
     * The user to collect the additional information for
     */
    protected User $user;

    /**
     * Custom audiences
     * explanation: https://openid.net/specs/openid-connect-core-1_0.html#IDToken
     * When building id token, client id is merged with getPermittedFor()
     */
    public function __construct()
    {
        $this->setPermittedFor([
            'https://api.example.com/v1/resource',
            'custom aud 2'
        ]);
    }

    /**
     * The identity repository creates this entity and provides the user id
     * @param mixed $identifier
     */
    public function setIdentifier($identifier): void
    {
        $this->identifier = $identifier;
        $this->user = User::findOrFail($identifier);
    }

    /**
     * When building the id_token, this entity's claims are collected
     */
    public function getClaims(): array
    {
        return [
            'email' => $this->user->email,
        ];
    }
}
```

### The id token is a JWT and the client should verify the signature.

Here is an example to verify the signature with lcobucci/jwt

```php
$config = Configuration::forSymmetricSigner(
    new \Lcobucci\JWT\Signer\Rsa\Sha256(),
    InMemory::file(base_path('oauth-public.key')) //This is the public key generate by passport. You need to share it.
  );
  
  //Parse the token
  
  $token = $config->parser()->parse($idtoken);
  
  $signatureValid = $config->validator()->validate($token, new \Lcobucci\JWT\Validation\Constraint\SignedWith($config->signer(), $config->signingKey()));
```

### Publishing the config

In case you want to change the default scopes, add custom claim sets or change the repositories, you can publish the openid config using:

```sh
php artisan vendor:publish --tag=openid
```

### Using nonce

When `nonce` is required, you need to pass it as a query parameter to `passport.authorizations.approve` during authorization step.

Example based on default Passport's `authorize.blade.php`:

```
<form method="post" action="{{ route('passport.authorizations.approve').'?nonce='.$request->nonce }}">
```

### Optional Configuration

You can add any JWT Token Headers that you want to the `token_headers` array in your `openid` configuration file.

This can be useful to define things like the [`kid`(Key ID)](https://datatracker.ietf.org/doc/html/rfc7517#section-4.5).  The `kid` can be any string as long as it can uniquely identify the key you want to use in your [JWKS](https://datatracker.ietf.org/doc/html/rfc7517#section-5). This can be useful when changing or rolling keys.

Example:

```php
'token_headers' => ['kid' => base64_encode('public-key-added-2023-01-01')]
```

Additionally, you can configure the JWKS url and some settings for discovery in the config file.

When the signing keys are published elsewhere (for instance with `routes.jwks` disabled), advertise that
document in discovery. OpenID Connect Discovery requires `jwks_uri`; without this setting or the built-in
JWKS route, it is omitted and strict clients reject the metadata:

```
OPENID_DISCOVERY_JWKS_URI=https://keys.example.com/jwks.json
```

Add `jwks_uri` under `discovery` in previously published configs to use it.

_Note: If you define a `kid` header, it will be added to the JWK returned at the jwks_url (if `jwks` is enabled in the configuration)._

### Issuer

The issuer (`iss` claim of the ID token and `issuer` in the discovery document) is a fixed URL: the `OPENID_ISSUER` environment variable when set, otherwise your `APP_URL`.

```
OPENID_ISSUER=https://id.example.com
```

Make sure it matches the URL your clients use to reach the provider, they compare it with the `iss` claim.

The issuer can also be derived from the incoming request by setting `OPENID_ISSUER=laravel` (or `'issuedBy' => 'laravel'` in the published config). This was the default before and is useful when one application serves several domains, but the value then comes from the `Host` header of the request: only use it when the hosts your application answers to are restricted (for instance with Laravel's `trustHosts()` middleware or in your web server configuration).

`OPENID_ISSUER=server` reads `$_SERVER['HTTP_HOST']` directly. Behind a trusted proxy, Laravel's `trustHosts()` validates the proxy-provided host instead, so it does not protect this mode: the web server or ingress must reject unexpected `Host` headers (or overwrite them). Prefer a fixed issuer.

In both modes, `X-Forwarded-Prefix` is ignored when advertising endpoints, because trusted-host checks do not cover it. Configure `OPENID_DISCOVERY_ENDPOINT_BASE_URL` when endpoints sit behind a path prefix.

If you published the config file before this change, it still contains `'issuedBy' => 'laravel'`; update it to benefit from the fixed issuer.

### UserInfo endpoint

The package provides an optional `GET /oauth/userinfo` endpoint as defined by [OpenID Connect Core §5.3](https://openid.net/specs/openid-connect-core-1_0.html#UserInfo). It is **disabled by default** and can be enabled in your published config:

```php
'routes' => [
    // ...
    'userinfo' => true,
],
```

Once enabled:
- The endpoint requires a valid Bearer access token (protected by Passport's `auth:api` guard).
- It returns the claims from your `IdentityEntity::getClaims()` filtered to the scopes granted on the token.
- The `sub` claim (the user's identifier) is always included.

Example response for a token with the `openid email` scopes:

```json
{
    "sub": "42",
    "email": "jon.snow@dorne.com"
}
```

When enabled, the `userinfo_endpoint` field is automatically included in the OpenID Connect Discovery document (`/.well-known/openid-configuration`).

### Discovery endpoint origin

For a fixed issuer, discovery endpoint URLs use the issuer's scheme, host, and port rather than the incoming
`Host`, `X-Forwarded-Host`, `X-Forwarded-Port` or `X-Forwarded-Prefix` headers. The issuer's path is not
prefixed to the endpoints. A base path provided by the web server (an application installed in a
subdirectory) is kept.

If the endpoints use a different trusted origin, or sit behind a reverse proxy that strips a path prefix,
configure their complete public base URL (a base path is allowed, a query or fragment is not). It is
authoritative: its path replaces the application's mount path and any `URL::forceRootUrl()`, so include
the full public path once, for instance `/identity` rather than repeating a prefix the app already adds:

```
OPENID_DISCOVERY_ENDPOINT_BASE_URL=https://oauth.example.com/identity
```

An empty value is treated as unset. The `forceHttps` setting still applies to discovery endpoint URLs.
Applications with a previously published config can add `endpoint_base_url` under `discovery`.

Without this setting, an application-level `URL::forceRootUrl()` path is kept, on the trusted origin.

Static route domains take precedence over this origin and use their own explicit port (or the scheme's
default port) and no configured base path, not the issuer's or incoming request's port. Parameterized
route domains do not establish a trusted origin for fixed issuers. Keep route domains host-only:
Laravel matches a route domain against the request host without its port, so a domain such as
`login.example:8443` never matches a request.

An explicit port in the issuer or endpoint base URL is kept when `forceHttps` or a route's scheme
changes the endpoint scheme (`http://id.example:80` advertises `https://id.example:80/...`); omit the
port to use the default port of the final scheme. `forceHttps` is applied before route URLs are
generated, as before, without changing the application's URL generator.

### Issuers with a path

For `OPENID_ISSUER=https://id.example.com/tenant`, clients discover the provider at
`https://id.example.com/tenant/.well-known/openid-configuration`. If the application
is served from the domain root, set the following in the published `openid.php`:

```php
'routes' => [
    // Keep your other route settings.
    'discovery_url' => '/tenant/.well-known/openid-configuration',
],
```

If a web-server mount or reverse proxy already puts the entire application under
`/tenant`, keep the default discovery route instead of adding the prefix twice.
The issuer path does not automatically prefix the OAuth endpoints: their named
routes remain the source of their paths.

### Upgrading from 3.3

The unreleased changes on `main` include breaking changes and are intended for the
next major release, not a backwards-compatible patch:

1. Provide `App\Entities\UserEntity`, `App\Entities\IdentityEntity`, or a custom
   `openid.repositories.identity` repository implementing the identity contract.
   The example entity is no longer an automatic fallback. A missing or invalid
   application entity fails both OpenID token issuance and authenticated UserInfo
   requests with `IdentityEntityNotConfiguredException`. Ordinary OAuth requests
   without the `openid` scope do not require an identity entity.
2. Set `OPENID_ISSUER` to the exact public issuer your clients already expect. The
   new default falls back to `APP_URL`; an internal hostname or `http://localhost`
   there can break discovery and token validation. Explicit issuer strings are
   not normalized: paths and trailing slashes are significant. A fixed issuer must be
   an absolute HTTP(S) URL without credentials, query or fragment: identifiers such as
   `my-app` that worked before now make discovery fail with `InvalidArgumentException`.
3. Use an HTTPS issuer in production. HTTP remains supported for local development;
   set `openid.forceHttps` to `false` for HTTP endpoint URLs. `forceHttps` affects
   endpoint URLs only and cannot repair an incorrect issuer or token `iss`.
4. Compare existing published configuration with the new defaults; do not overwrite
   your custom settings blindly. Old published configs retain their request-based
   issuer until explicitly changed. `laravel`/`server` modes, including the fallback
   when both issuer environment variables are absent, require restricted trusted
   hosts at the web server or Laravel middleware; `server` mode requires the web
   server or ingress itself to reject unexpected `Host` headers (see [Issuer](#issuer)).
5. Fixed-issuer discovery now advertises endpoints on trusted origins. Configure
   `OPENID_DISCOVERY_ENDPOINT_BASE_URL` when OAuth endpoints use a different origin,
   and add the `discovery.endpoint_base_url` key to old published configs when
   using that override. Check any explicit route domains, ports, and issuer-path routing.
   Behind a proxy that relied on `X-Forwarded-Prefix`, put that prefix in
   `OPENID_DISCOVERY_ENDPOINT_BASE_URL`: the header is now ignored in every issuer mode.
6. Rebuild cached configuration and, when used, cached routes after changing these
   settings (`php artisan config:cache` and `php artisan route:cache`). Environment
   changes do not replace values already stored in Laravel's config cache.

Before deploying, compare discovery's `issuer` to a newly issued token's `iss`,
verify the advertised endpoints are reachable, and run a login with an existing
client. Consumers requiring the previous behavior should stay on their existing
stable release until they have completed the migration.

See [TESTING.md](TESTING.md) for the automated release-validation matrix.

## Support

You can fill an issue in the github section dedicated for that. I'll try to maintain this fork.

Are you actively using this package and wanna help too? Reach out to me, I'm looking for help to maintain this package.

## License

OpenID Connect is open source and licensed under [the MIT licence](https://github.com/ronvanderheijden/openid-connect/blob/master/LICENSE.txt).
