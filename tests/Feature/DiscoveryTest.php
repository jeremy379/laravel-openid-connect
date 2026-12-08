<?php

namespace OpenIDConnect\Tests\Feature;

use Illuminate\Config\Repository;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use Laravel\Passport\Passport;
use OpenIDConnect\Laravel\DiscoveryController;
use OpenIDConnect\Tests\Concerns\RestoresEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DiscoveryTest extends TestCase
{
    use RestoresEnvironment;

    private Application $app;
    private array $optionalRoutes = ['userinfo', 'jwks', 'end_session_endpoint'];
    private ?string $authorizationScheme = null;
    private bool $originalImplicitGrant;
    private bool $originalPasswordGrant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rememberEnvironment(['HTTP_HOST', 'REQUEST_SCHEME', 'HTTPS']);
        $this->originalImplicitGrant = Passport::$implicitGrantEnabled;
        $this->originalPasswordGrant = Passport::$passwordGrantEnabled;
        Passport::$implicitGrantEnabled = false;
        Passport::$passwordGrantEnabled = false;

        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->instance('config', new Repository([
            'app' => ['asset_url' => null],
            'openid' => [
                'forceHttps' => true,
                'passport' => ['tokens_can' => ['openid' => 'OpenID Connect']],
                'discovery' => ['hide_scopes' => false],
            ],
        ]));
        $this->app->instance(ViewFactory::class, $this->createStub(ViewFactory::class));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        $this->app->flush();
        Passport::$implicitGrantEnabled = $this->originalImplicitGrant;
        Passport::$passwordGrantEnabled = $this->originalPasswordGrant;
        $this->restoreEnvironment();

        parent::tearDown();
    }

    public function test_fixed_issuer_keeps_discovery_endpoints_independent_of_host_and_port(): void
    {
        $metadata = $this->discovery(
            'https://id.example:8443/tenant',
            'https://attacker.example:9443/.well-known/openid-configuration',
        );

        $this->assertSame('https://id.example:8443/tenant', $metadata['issuer']);
        $this->assertSame('https://id.example:8443/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertSame('https://id.example:8443/oauth/token', $metadata['token_endpoint']);
        $this->assertSame('https://id.example:8443/oauth/userinfo', $metadata['userinfo_endpoint']);
        $this->assertSame('https://id.example:8443/oauth/jwks', $metadata['jwks_uri']);
        $this->assertSame('https://id.example:8443/oauth/logout', $metadata['end_session_endpoint']);
        $this->assertSame(['public'], $metadata['subject_types_supported']);
        $this->assertSame(['RS256'], $metadata['id_token_signing_alg_values_supported']);
        $this->assertSame(['client_secret_basic', 'client_secret_post'], $metadata['token_endpoint_auth_methods_supported']);
        $this->assertSame(['plain', 'S256'], $metadata['code_challenge_methods_supported']);

        $this->assertSame('https://attacker.example:9443/other', $this->app['url']->to('/other'));
    }

    public function test_configured_endpoint_origin_can_differ_from_the_issuer(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://oauth.example:8444');

        $metadata = $this->discovery(
            'https://id.example',
            'https://attacker.example/.well-known/openid-configuration',
        );

        $this->assertSame('https://id.example', $metadata['issuer']);
        $this->assertSame('https://oauth.example:8444/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertSame('https://oauth.example:8444/oauth/jwks', $metadata['jwks_uri']);
    }

    public function test_static_route_domain_is_preserved_without_trusting_the_request_port(): void
    {
        $metadata = $this->discovery(
            'https://id.example:8443',
            'https://attacker.example:9443/.well-known/openid-configuration',
            'auth.example',
        );

        $this->assertSame('https://auth.example/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertSame('https://id.example:8443/oauth/token', $metadata['token_endpoint']);
    }

    public function test_request_based_issuer_preserves_request_based_endpoints(): void
    {
        $metadata = $this->discovery(
            'laravel',
            'https://tenant.example:8443/.well-known/openid-configuration',
        );

        $this->assertSame('https://tenant.example:8443', $metadata['issuer']);
        $this->assertSame('https://tenant.example:8443/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertSame('https://tenant.example:8443/oauth/jwks', $metadata['jwks_uri']);
    }

    public function test_http_issuer_remains_available_when_https_is_not_forced(): void
    {
        $this->app['config']->set('openid.forceHttps', false);

        $metadata = $this->discovery(
            'http://id.example:8080',
            'http://attacker.example:9443/.well-known/openid-configuration',
        );

        $this->assertSame('http://id.example:8080', $metadata['issuer']);
        $this->assertSame('http://id.example:8080/oauth/authorize', $metadata['authorization_endpoint']);
    }

    public function test_parameterized_route_domain_is_not_treated_as_a_trusted_host(): void
    {
        $metadata = $this->discovery(
            'https://id.example',
            'https://attacker.example/.well-known/openid-configuration',
            '{tenant}.example',
            ['tenant' => 'attacker'],
        );

        $this->assertSame('https://id.example/oauth/authorize', $metadata['authorization_endpoint']);
    }

    public function test_configured_endpoint_base_url_can_carry_a_base_path(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://oauth.example/auth/');

        $metadata = $this->discovery('https://id.example/tenant', 'https://attacker.example/.well-known/openid-configuration');

        $this->assertSame('https://id.example/tenant', $metadata['issuer']);
        $this->assertSame('https://oauth.example/auth/oauth/token', $metadata['token_endpoint']);
        $this->assertSame('https://oauth.example/auth/oauth/jwks', $metadata['jwks_uri']);
    }

    public function test_static_route_domains_do_not_inherit_the_configured_base_path(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://oauth.example/auth');

        $metadata = $this->discovery(
            'https://id.example',
            'https://attacker.example/.well-known/openid-configuration',
            'login.example',
        );

        $this->assertSame('https://login.example/oauth/authorize', $metadata['authorization_endpoint']);
        $this->assertSame('https://oauth.example/auth/oauth/token', $metadata['token_endpoint']);
    }

    public function test_issuer_path_is_not_prefixed_to_endpoints(): void
    {
        $metadata = $this->discovery('https://id.example/tenant/', 'https://attacker.example/.well-known/openid-configuration');

        $this->assertSame('https://id.example/tenant/', $metadata['issuer']);
        $this->assertSame('https://id.example/oauth/token', $metadata['token_endpoint']);
    }

    public function test_a_subdirectory_installation_keeps_its_server_provided_base_path(): void
    {
        $metadata = $this->discovery(
            'https://id.example',
            'https://attacker.example/sub/.well-known/openid-configuration',
            server: [
                'SCRIPT_FILENAME' => '/var/www/public/index.php',
                'SCRIPT_NAME' => '/sub/index.php',
                'PHP_SELF' => '/sub/index.php',
            ],
        );

        $this->assertSame('https://id.example/sub/oauth/token', $metadata['token_endpoint']);
    }

    public function test_an_invalid_host_port_does_not_break_fixed_issuer_discovery(): void
    {
        $metadata = $this->discovery(
            'https://id.example',
            '/.well-known/openid-configuration',
            server: ['HTTP_HOST' => 'id.example:99999'],
        );

        $this->assertSame('https://id.example/oauth/token', $metadata['token_endpoint']);
    }

    public function test_a_configured_base_path_replaces_the_server_mount_path(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://id.example/app');

        $metadata = $this->discovery(
            'https://id.example',
            'https://id.example/app/.well-known/openid-configuration',
            server: [
                'SCRIPT_FILENAME' => '/var/www/public/index.php',
                'SCRIPT_NAME' => '/app/index.php',
                'PHP_SELF' => '/app/index.php',
            ],
        );

        $this->assertSame('https://id.example/app/oauth/authorize', $metadata['authorization_endpoint']);
    }

    public function test_a_configured_base_url_replaces_the_application_forced_root(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://oauth.example/identity');
        $this->app->instance('request', Request::create('https://app.example'));
        $this->app['url']->forceRootUrl('https://app.example/identity');

        $metadata = $this->discovery('https://id.example', 'https://id.example/.well-known/openid-configuration');

        $this->assertSame('https://oauth.example/identity/oauth/token', $metadata['token_endpoint']);
    }

    public function test_an_application_forced_root_path_is_kept_without_a_configured_base_url(): void
    {
        $this->app->instance('request', Request::create('https://app.example'));
        $this->app['url']->forceRootUrl('https://app.example/identity');

        $metadata = $this->discovery('https://id.example', 'https://attacker.example/.well-known/openid-configuration');

        $this->assertSame('https://id.example/identity/oauth/token', $metadata['token_endpoint']);
    }

    #[DataProvider('explicitStandardPorts')]
    public function test_an_explicit_standard_port_survives_a_scheme_change(
        string $issuer,
        ?string $routeScheme,
        string $expected,
    ): void {
        $this->authorizationScheme = $routeScheme;

        $metadata = $this->discovery($issuer, 'https://attacker.example/.well-known/openid-configuration');

        $this->assertSame($expected, $metadata['authorization_endpoint']);
    }

    public static function explicitStandardPorts(): array
    {
        return [
            'http port 80 forced to https' => ['http://id.example:80', null, 'https://id.example:80/oauth/authorize'],
            'https port 443 on an http-only route' => ['https://id.example:443', 'http', 'http://id.example:443/oauth/authorize'],
            'no explicit port' => ['http://id.example', null, 'https://id.example/oauth/authorize'],
        ];
    }

    #[DataProvider('issuerModes')]
    public function test_https_is_forced_before_routes_are_generated(string $issuer, string $expected): void
    {
        $this->app->instance('request', Request::create('http://tenant.example'));
        $this->app['url']->formatHostUsing(
            fn (string $root): string => str_starts_with($root, 'https://') ? $root . '/secure' : $root,
        );

        $metadata = $this->discovery($issuer, 'http://tenant.example/.well-known/openid-configuration');

        $this->assertSame($expected, $metadata['token_endpoint']);
        $this->assertSame('http://tenant.example/other', $this->app['url']->to('/other'));
    }

    public function test_a_fixed_origin_scheme_is_applied_before_routes_are_generated_without_forced_https(): void
    {
        $this->app['config']->set('openid.forceHttps', false);
        $this->app->instance('request', Request::create('https://id.example'));
        $this->app['url']->formatHostUsing(
            fn (string $root): string => str_starts_with($root, 'https://') ? $root . '/secure' : $root,
        );

        $metadata = $this->discovery('http://id.example:8080', 'https://id.example/.well-known/openid-configuration');

        $this->assertSame('http://id.example:8080/oauth/token', $metadata['token_endpoint']);
    }

    public static function issuerModes(): array
    {
        return [
            'request-based issuer' => ['laravel', 'https://tenant.example/secure/oauth/token'],
            'fixed issuer' => ['https://id.example', 'https://id.example/secure/oauth/token'],
        ];
    }

    public function test_a_configured_jwks_uri_is_advertised_without_the_jwks_route(): void
    {
        $this->optionalRoutes = [];
        $this->app['config']->set('openid.discovery.jwks_uri', 'https://keys.example/tenant/jwks.json');

        $metadata = $this->discovery('https://id.example', 'https://attacker.example/.well-known/openid-configuration');

        $this->assertSame('https://keys.example/tenant/jwks.json', $metadata['jwks_uri']);
    }

    public function test_a_configured_jwks_uri_replaces_the_jwks_route(): void
    {
        $this->app['config']->set('openid.discovery.jwks_uri', 'https://keys.example/jwks.json');

        $metadata = $this->discovery('laravel', 'https://tenant.example/.well-known/openid-configuration');

        $this->assertSame('https://keys.example/jwks.json', $metadata['jwks_uri']);
    }

    #[DataProvider('unsetEndpointBaseUrls')]
    public function test_a_blank_jwks_uri_keeps_the_jwks_route(mixed $value): void
    {
        $this->app['config']->set('openid.discovery.jwks_uri', $value);

        $metadata = $this->discovery('https://id.example', 'https://attacker.example/.well-known/openid-configuration');

        $this->assertSame('https://id.example/oauth/jwks', $metadata['jwks_uri']);
    }

    #[DataProvider('invalidJwksUris')]
    public function test_an_invalid_jwks_uri_fails_explicitly(mixed $value, string $message): void
    {
        $this->app['config']->set('openid.discovery.jwks_uri', $value);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->discovery('https://id.example', 'https://id.example/.well-known/openid-configuration');
    }

    public static function invalidJwksUris(): array
    {
        return [
            'relative' => ['/jwks.json', 'openid.discovery.jwks_uri must be an absolute HTTP(S) URL'],
            'query' => ['https://keys.example/jwks?x=1', 'openid.discovery.jwks_uri must be an absolute HTTP(S) URL'],
            'not a string' => [['https://keys.example'], 'openid.discovery.jwks_uri must be a string URL.'],
        ];
    }

    #[DataProvider('unsetEndpointBaseUrls')]
    public function test_blank_endpoint_base_url_is_treated_as_unset(mixed $value): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', $value);

        $metadata = $this->discovery('https://id.example', 'https://attacker.example/.well-known/openid-configuration');

        $this->assertSame('https://id.example/oauth/token', $metadata['token_endpoint']);
    }

    public static function unsetEndpointBaseUrls(): array
    {
        return ['null' => [null], 'empty string' => [''], 'false' => [false]];
    }

    public function test_non_string_endpoint_base_url_fails_explicitly(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', ['https://oauth.example']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('openid.discovery.endpoint_base_url must be a string URL.');

        $this->discovery('https://id.example', 'https://id.example/.well-known/openid-configuration');
    }

    #[DataProvider('invalidOrigins')]
    public function test_invalid_origins_are_rejected(string $origin): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', $origin);
        $this->expectException(InvalidArgumentException::class);

        $this->discovery('https://id.example', 'http://attacker.example/.well-known/openid-configuration');
    }

    public static function invalidOrigins(): array
    {
        return [
            'relative' => ['/oauth'],
            'scheme relative' => ['//oauth.example'],
            'unsupported scheme' => ['ftp://oauth.example'],
            'credentials' => ['https://user:password@oauth.example'],
            'empty credentials' => ['https://@oauth.example'],
            'query' => ['https://oauth.example?token=secret'],
            'empty query' => ['https://oauth.example?'],
            'fragment' => ['https://oauth.example#fragment'],
            'empty fragment' => ['https://oauth.example#'],
            'space' => ['https://oauth.example/ '],
            'control character' => ["https://oauth.example/\n"],
            'invalid port' => ['https://oauth.example:99999'],
        ];
    }

    #[DataProvider('invalidIssuers')]
    public function test_invalid_fixed_issuers_are_rejected_by_discovery(string $issuer): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->discovery($issuer, 'http://attacker.example/.well-known/openid-configuration');
    }

    public static function invalidIssuers(): array
    {
        return [
            ['relative-issuer'],
            ['ftp://id.example'],
            ['https://user@id.example'],
            ['https://id.example?query=1'],
            ['https://id.example#fragment'],
            ['https://id.example?'],
            ['https://id.example#'],
            ['https://@id.example'],
            ["https://id.example/path\n"],
        ];
    }

    #[DataProvider('configurationErrors')]
    public function test_configuration_errors_identify_the_setting_and_problem(
        string $issuer,
        ?string $origin,
        string $message,
    ): void {
        $this->app['config']->set('openid.discovery.endpoint_base_url', $origin);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->discovery($issuer, 'http://attacker.example/.well-known/openid-configuration');
    }

    public static function configurationErrors(): array
    {
        return [
            [
                'https://id.example', "https://oauth.example/\n",
                'openid.discovery.endpoint_base_url must not contain whitespace or control characters.',
            ],
            [
                "https://id.example/\n", null,
                'openid.issuedBy must not contain whitespace or control characters.',
            ],
            [
                'https://id.example', 'https://user@oauth.example',
                'openid.discovery.endpoint_base_url must be an absolute HTTP(S) URL without credentials, query, or fragment.',
            ],
        ];
    }

    public function test_a_valid_endpoint_override_does_not_hide_an_invalid_fixed_issuer(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://oauth.example');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('openid.issuedBy');

        $this->discovery('https://id.example?query=1', 'https://id.example/.well-known/openid-configuration');
    }

    #[DataProvider('endpointOrigins')]
    public function test_endpoint_origins_preserve_the_trusted_scheme_host_and_port(
        string $issuer,
        ?string $override,
        bool $forceHttps,
        string $expected,
    ): void {
        $this->app['config']->set('openid.discovery.endpoint_base_url', $override);
        $this->app['config']->set('openid.forceHttps', $forceHttps);

        $metadata = $this->discovery($issuer, 'http://attacker.example:9443/.well-known/openid-configuration');

        $this->assertSame($expected . '/oauth/token', $metadata['token_endpoint']);
        $this->assertSame($issuer, $metadata['issuer']);
    }

    public static function endpointOrigins(): array
    {
        return [
            'HTTPS standard port' => ['https://id.example:443/', null, false, 'https://id.example'],
            'HTTP development' => ['http://localhost:8080/tenant', null, false, 'http://localhost:8080'],
            'HTTP standard port' => ['http://localhost:80', null, false, 'http://localhost'],
            'HTTPS forced locally' => ['http://id.example:8080', null, true, 'https://id.example:8080'],
            'IPv6' => ['https://[::1]:8443/tenant', null, false, 'https://[::1]:8443'],
            'override with slash' => ['https://id.example', 'https://oauth.example/', true, 'https://oauth.example'],
            'override nonstandard port' => ['https://id.example:8443', 'https://oauth.example:9443', false, 'https://oauth.example:9443'],
            'HTTP override' => ['https://id.example', 'http://localhost:8080', false, 'http://localhost:8080'],
        ];
    }

    #[DataProvider('routeDomains')]
    public function test_static_route_domains_use_their_own_ports(string $domain, string $expected): void
    {
        $metadata = $this->discovery(
            'https://id.example:8443',
            'http://attacker.example:9443/.well-known/openid-configuration',
            $domain,
        );

        $this->assertSame($expected . '/oauth/authorize', $metadata['authorization_endpoint']);
    }

    public static function routeDomains(): array
    {
        return [
            ['auth.example', 'https://auth.example'],
            ['auth.example:443', 'https://auth.example'],
            ['auth.example:9444', 'https://auth.example:9444'],
            ['[::1]:9444', 'https://[::1]:9444'],
        ];
    }

    #[DataProvider('routeSchemes')]
    public function test_explicit_route_schemes_take_precedence(string $routeScheme, bool $forceHttps, string $expected): void
    {
        $this->authorizationScheme = $routeScheme;
        $this->app['config']->set('openid.forceHttps', $forceHttps);
        $metadata = $this->discovery('http://id.example', 'http://attacker.example/.well-known/openid-configuration');

        $this->assertSame($expected . '/oauth/authorize', $metadata['authorization_endpoint']);
    }

    public static function routeSchemes(): array
    {
        return [
            ['https', false, 'https://id.example'],
            ['http', true, 'http://id.example'],
        ];
    }

    #[DataProvider('routeSchemePorts')]
    public function test_explicit_route_ports_survive_a_scheme_change(string $scheme, string $domain, string $expected): void
    {
        $this->authorizationScheme = $scheme;
        $metadata = $this->discovery(
            'https://id.example:8443',
            'https://attacker.example:9443/.well-known/openid-configuration',
            $domain,
        );

        $this->assertSame($expected . '/oauth/authorize', $metadata['authorization_endpoint']);
    }

    public static function routeSchemePorts(): array
    {
        return [
            ['http', 'auth.example:443', 'http://auth.example:443'],
            ['https', 'auth.example:80', 'https://auth.example:80'],
        ];
    }

    public function test_legacy_modes_can_opt_into_a_trusted_endpoint_origin(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://oauth.example');
        $metadata = $this->discovery('laravel', 'http://tenant.example:8080/.well-known/openid-configuration');

        $this->assertSame('http://tenant.example:8080', $metadata['issuer']);
        $this->assertSame('https://oauth.example/oauth/token', $metadata['token_endpoint']);
    }

    public function test_server_mode_keeps_legacy_endpoints_without_an_override(): void
    {
        $_SERVER['HTTP_HOST'] = 'tenant.example:8080';
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $this->app['config']->set('openid.forceHttps', false);
        $metadata = $this->discovery('server', 'http://tenant.example:8080/.well-known/openid-configuration');

        $this->assertSame('http://tenant.example:8080', $metadata['issuer']);
        $this->assertSame('http://tenant.example:8080/oauth/token', $metadata['token_endpoint']);
    }

    public function test_legacy_route_domains_keep_the_existing_request_port_behavior(): void
    {
        $this->app['config']->set('openid.forceHttps', false);
        $metadata = $this->discovery(
            'laravel',
            'http://tenant.example:8080/.well-known/openid-configuration',
            'auth.example',
        );

        $this->assertSame('http://auth.example:8080/oauth/authorize', $metadata['authorization_endpoint']);
    }

    public function test_custom_scopes_are_advertised_when_the_hide_setting_is_missing(): void
    {
        $this->app['config']->set('openid.passport.tokens_can', ['openid' => 'OpenID', 'custom' => 'Custom']);
        $this->app['config']->set('openid.discovery', []);
        $metadata = $this->discovery('https://id.example', 'https://id.example/.well-known/openid-configuration');

        $this->assertSame(['openid', 'custom'], $metadata['scopes_supported']);
    }

    public function test_forced_https_does_not_change_the_application_url_generator(): void
    {
        $metadata = $this->discovery('https://id.example', 'http://attacker.example/.well-known/openid-configuration');

        $this->assertSame('https://id.example/oauth/token', $metadata['token_endpoint']);
        $this->assertSame('http://attacker.example/other', $this->app['url']->to('/other'));
        $this->assertSame($this->app['request'], $this->app['url']->getRequest());
    }

    public function test_missing_optional_routes_are_not_advertised(): void
    {
        $this->optionalRoutes = [];
        $metadata = $this->discovery('https://id.example', 'http://attacker.example/.well-known/openid-configuration');

        $this->assertArrayNotHasKey('userinfo_endpoint', $metadata);
        $this->assertArrayNotHasKey('jwks_uri', $metadata);
        $this->assertArrayNotHasKey('end_session_endpoint', $metadata);
    }

    public function test_enabled_optional_grants_are_advertised(): void
    {
        Passport::$implicitGrantEnabled = true;
        Passport::$passwordGrantEnabled = true;
        $metadata = $this->discovery('https://id.example', 'https://id.example/.well-known/openid-configuration');

        $this->assertSame(['authorization_code', 'client_credentials', 'refresh_token', 'implicit', 'password'], $metadata['grant_types_supported']);
        $this->assertSame(['code', 'token'], $metadata['response_types_supported']);
    }

    public function test_disabled_grants_and_custom_scopes_are_not_advertised_when_hidden(): void
    {
        $this->app['config']->set('openid.passport.tokens_can', ['custom' => 'Custom', 'openid' => 'OpenID', 'email' => 'Email']);
        $this->app['config']->set('openid.discovery.hide_scopes', true);
        $metadata = $this->discovery('https://id.example', 'https://id.example/.well-known/openid-configuration');

        $this->assertSame(['authorization_code', 'client_credentials', 'refresh_token'], $metadata['grant_types_supported']);
        $this->assertSame(['code'], $metadata['response_types_supported']);
        $this->assertSame(['openid', 'email'], $metadata['scopes_supported']);
    }

    private function discovery(
        string $issuer,
        string $url,
        ?string $authorizationDomain = null,
        array $urlDefaults = [],
        array $server = [],
    ): array {
        $this->app['config']->set('openid.issuedBy', $issuer);
        $request = Request::create($url, 'GET', [], [], [], $server);
        $this->app->instance('request', $request);

        if ($urlDefaults !== []) {
            $this->app['url']->defaults($urlDefaults);
        }

        $router = $this->app['router'];
        $authorization = $router->get('/oauth/authorize', fn () => '')->name('passport.authorizations.authorize');
        if ($authorizationDomain !== null) {
            $authorization->domain($authorizationDomain);
        }
        if ($this->authorizationScheme !== null) {
            $authorization->setAction([...$authorization->getAction(), $this->authorizationScheme]);
        }
        $router->get('/oauth/token', fn () => '')->name('passport.token');
        foreach ([
            'userinfo' => '/oauth/userinfo',
            'jwks' => '/oauth/jwks',
            'end_session_endpoint' => '/oauth/logout',
        ] as $routeName => $path) {
            if (in_array($routeName, $this->optionalRoutes, true)) {
                $router->get($path, fn () => '')->name('openid.' . $routeName);
            }
        }
        $router->get('/.well-known/openid-configuration', DiscoveryController::class)->name('openid.discovery');
        $router->getRoutes()->refreshNameLookups();

        return $router->dispatch($request)->getData(true);
    }
}
