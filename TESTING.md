# Release validation

Run the tooling on PHP 8.2+ (locally or in a disposable container).
Install dependencies with Composer and generate the disposable test key with `sh bin/create_keys`.
PHP 8.2 is the minimum; Laravel 13 requires PHP 8.3 or later.

## Battle plan

| Area | Scenarios | Automated evidence |
| --- | --- | --- |
| Trusted discovery | Host and port poisoning, forwarded headers from a trusted proxy, `X-Forwarded-Prefix` with trust-all proxies (fixed and request-based issuers), invalid `Host`/forwarded ports, subdirectory installs, base-path endpoint origin (authoritative over mount path and forced root), blank or non-string overrides, separate endpoint origin, IPv6, malformed origins | `DiscoveryTest`, `LaravelIntegrationTest` |
| Compatibility | Fixed and request-based modes, old published config, HTTP development, explicit route schemes/domains/ports, explicit standard ports across scheme changes, scheme-aware URL formatters, no global URL-generator mutation | `DiscoveryTest`, `IssuedByTest`, HTTP smoke tests |
| Protocol | Required metadata, optional routes/grants, external `jwks_uri`, custom scopes, exact issuer including path/trailing slash, issuer-path discovery routing | `DiscoveryTest`, `IssuedByTest`, `LaravelIntegrationTest` |
| Tokens and identity | Confidential and public PKCE clients, JWT signature and nonce, discovery/token issuer equality, advertised JWKS, real Bearer-token UserInfo, custom repositories/claims, absent/invalid identities, no-OpenID OAuth | `LaravelIntegrationTest`, `IdentityRepositoryTest` |
| Deployment | Real HTTP server, unpublished/new/old published config, configured issuer path, native `config:cache` and `route:cache`, stale environment after caching | `composer test:smoke` |
| Assertion strength | Mutate discovery, issuer resolution and identity resolution; inspect every survivor | `composer test:mutation` |
| Supported runtimes | PHP 8.2-8.5 with Laravel 12; PHP 8.3-8.5 with Laravel 13 | GitHub Actions matrix, independently resolved dependencies |
| Dependency bounds | Lowest secure allowed dependencies on PHP 8.2 / Laravel 12 | Additional `--prefer-lowest --prefer-stable` CI job |
| Test isolation | Preserve original environment values; run in randomized order | `RestoresEnvironment`, random order (PHPUnit prints the seed to reproduce a failure) |

## Commands

```sh
composer lint
composer ecs-check
composer test
composer test -- --order-by=random
composer test:smoke
```

The HTTP smoke runner creates isolated temporary Laravel applications, serves them only on
container loopback, checks actual HTTP responses and public signing keys, and stops its servers
and removes its temporary applications even on failure. It does not touch the developer's demo
applications or their databases. The integration suite uses a booted Laravel application, real
Passport routes and an in-memory SQLite database, not mocked OAuth exchanges.

## Coverage and mutations

Enable Xdebug coverage or PCOV in the container:

```sh
XDEBUG_MODE=coverage composer test:coverage
composer test:coverage-check
XDEBUG_MODE=coverage composer test:mutation -- --coverage=tmp/coverage --skip-initial-tests --no-progress
```

Reuse coverage only immediately after a passing test run of the same code and dependency set.
After changing source or tests, regenerate it. Without `--skip-initial-tests`, Infection runs its
own baseline. The coverage gate requires 100% line coverage for `DiscoveryController`,
`IssuedByGetter` and `IdentityRepository`; the full-package percentage is reported separately.
No production source is excluded from that full report.

The mutation gate requires at least 99% MSI and covered MSI for those three classes, with no
configured ignored mutants. Reports are written under `tmp/`; inspect `infection.log` for
survivors and timeouts, rather than treating the percentage alone as proof. A truncation mutant
on the fixed one-element `['code']` response-type array is behaviorally equivalent.

CI uploads coverage and mutation reports. No coverage percentage or finite test matrix proves
that every host application's routing, reverse-proxy, identity implementation or relying-party
configuration is correct. The upgrade checklist and an existing-client login remain release gates.
