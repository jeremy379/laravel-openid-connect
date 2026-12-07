<?php

namespace OpenIDConnect\Tests\Feature;

use Illuminate\Config\Repository;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use OpenIDConnect\Laravel\DiscoveryController;
use PHPUnit\Framework\TestCase;

class DiscoveryTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();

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

        $this->assertSame('https://auth.example:8443/oauth/authorize', $metadata['authorization_endpoint']);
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

    public function test_invalid_configured_endpoint_origin_fails_explicitly(): void
    {
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://oauth.example/unexpected-path');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The discovery endpoint origin must be an absolute HTTP(S) origin.');

        $this->discovery('https://id.example', 'https://id.example/.well-known/openid-configuration');
    }

    private function discovery(
        string $issuer,
        string $url,
        ?string $authorizationDomain = null,
        array $urlDefaults = [],
    ): array {
        $this->app['config']->set('openid.issuedBy', $issuer);
        $request = Request::create($url);
        $this->app->instance('request', $request);

        if ($urlDefaults !== []) {
            $this->app['url']->defaults($urlDefaults);
        }

        $router = $this->app['router'];
        $authorization = $router->get('/oauth/authorize', fn () => '')->name('passport.authorizations.authorize');
        if ($authorizationDomain !== null) {
            $authorization->domain($authorizationDomain);
        }
        $router->get('/oauth/token', fn () => '')->name('passport.token');
        $router->get('/oauth/userinfo', fn () => '')->name('openid.userinfo');
        $router->get('/oauth/jwks', fn () => '')->name('openid.jwks');
        $router->get('/oauth/logout', fn () => '')->name('openid.end_session_endpoint');
        $router->get('/.well-known/openid-configuration', DiscoveryController::class)->name('openid.discovery');
        $router->getRoutes()->refreshNameLookups();

        return $router->dispatch($request)->getData(true);
    }
}
