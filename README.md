[![PHP 8.2](https://github.com/jeremy379/laravel-openid-connect/actions/workflows/php82.yml/badge.svg)](https://github.com/jeremy379/laravel-openid-connect/actions/workflows/php82.yml)

# OpenID Connect for Laravel

OpenID Connect support for [Laravel Passport](https://laravel.com/docs/10.x/passport) to the PHP League's OAuth2 Server.

This was starter over the work of [ronvanderheijden/openid-connect](https://github.com/ronvanderheijden/openid-connect).

## Older version than laravel 12 ?

Use tag 2.7.0 https://github.com/jeremy379/laravel-openid-connect/tree/2.7.0

## Requirements

* Requires PHP version `^8.2`.
* [lcobucci/jwt](https://github.com/lcobucci/jwt) version `^4.0`.
* [league/oauth2-server](https://github.com/thephpleague/oauth2-server) `^8.2`.
* Laravel 12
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

An example of views can be found in the [view-example/views](https://github.com/jeremy379/laravel-openid-connect/tree/main/src)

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

_Note: If you define a `kid` header, it will be added to the JWK returned at the jwks_url (if `jwks` is enabled in the configuration)._

### Issuer

The issuer (`iss` claim of the ID token and `issuer` in the discovery document) is a fixed URL: the `OPENID_ISSUER` environment variable when set, otherwise your `APP_URL`.

```
OPENID_ISSUER=https://id.example.com
```

Make sure it matches the URL your clients use to reach the provider, they compare it with the `iss` claim.

The issuer can also be derived from the incoming request by setting `OPENID_ISSUER=laravel` (or `'issuedBy' => 'laravel'` in the published config). This was the default before and is useful when one application serves several domains, but the value then comes from the `Host` header of the request: only use it when the hosts your application answers to are restricted (for instance with Laravel's `trustHosts()` middleware or in your web server configuration).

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

For a fixed issuer, discovery endpoint URLs use the issuer's scheme, host, and port rather than the incoming Host header. Explicitly configured route domains are preserved. If the endpoints use a different trusted origin, configure it without a path:

```
OPENID_DISCOVERY_ENDPOINT_BASE_URL=https://oauth.example.com
```

The `forceHttps` setting still applies to discovery endpoint URLs. Applications with a previously published config can add `endpoint_base_url` under `discovery`.

## Support

You can fill an issue in the github section dedicated for that. I'll try to maintain this fork.

Are you actively using this package and wanna help too? Reach out to me, I'm looking for help to maintain this package.

## License

OpenID Connect is open source and licensed under [the MIT licence](https://github.com/ronvanderheijden/openid-connect/blob/master/LICENSE.txt).
