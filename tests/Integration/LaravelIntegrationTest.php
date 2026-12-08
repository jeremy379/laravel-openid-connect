<?php

namespace OpenIDConnect\Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Contracts\AuthorizationViewResponse;
use Laravel\Passport\Http\Responses\SimpleViewResponse;
use Laravel\Passport\Passport;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use OpenIDConnect\Exceptions\IdentityEntityNotConfiguredException;
use OpenIDConnect\Laravel\PassportServiceProvider;
use OpenIDConnect\Repositories\IdentityRepository;
use OpenIDConnect\Tests\Feature\Traits\WithSigningKey;
use OpenIDConnect\Tests\Fixtures\ApplicationIdentity;
use OpenIDConnect\Tests\Fixtures\ApplicationIdentityRepository;
use OpenIDConnect\Tests\Fixtures\ApplicationUser;
use OpenIDConnect\Tests\Fixtures\FirstPartyClient;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase;

class LaravelIntegrationTest extends TestCase
{
    use WithSigningKey;

    private array $environmentOverrides = [];

    protected function getPackageProviders($app): array
    {
        return [PassportServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->ensureSigningKeyExists();
        $privateKey = file_get_contents(dirname(__DIR__, 2) . '/tmp/private.key');
        $publicKey = openssl_pkey_get_details(openssl_pkey_get_private($privateKey))['key'];
        $app['config']->set([
            'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            'app.url' => 'https://id.example',
            'database.default' => 'testing',
            'database.connections.testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
            'auth.providers.users.model' => ApplicationUser::class,
            'openid.issuedBy' => 'https://id.example',
            'openid.routes.userinfo' => true,
            'passport.private_key' => $privateKey,
            'passport.public_key' => $publicKey,
        ]);
        $app['config']->set($this->environmentOverrides);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__, 2) . '/vendor/laravel/passport/database/migrations');
        $this->app['db']->connection()->getSchemaBuilder()->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->string('name');
            $table->string('password');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        Passport::tokensCan(config('openid.passport.tokens_can'));
        Passport::useClientModel(FirstPartyClient::class);
        $this->app->bind(AuthorizationViewResponse::class, fn () => new SimpleViewResponse(fn () => response('Consent')));
    }

    protected function tearDown(): void
    {
        Passport::useClientModel(Client::class);
        TrustProxies::flushState();
        Request::setTrustedProxies([], -1);
        parent::tearDown();
    }

    public function test_real_routes_reject_host_and_forwarded_header_endpoint_poisoning(): void
    {
        TrustProxies::at(['127.0.0.1']);
        TrustProxies::withHeaders(
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO
        );
        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'attacker.example:9443',
            'HTTP_X_FORWARDED_HOST' => 'forwarded.attacker.example',
            'HTTP_X_FORWARDED_PORT' => '9444',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ])->get('/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('issuer', 'https://id.example')
            ->assertJsonPath('authorization_endpoint', 'https://id.example/oauth/authorize')
            ->assertJsonPath('token_endpoint', 'https://id.example/oauth/token')
            ->assertJsonPath('userinfo_endpoint', 'https://id.example/oauth/userinfo')
            ->assertJsonPath('jwks_uri', 'https://id.example/oauth/jwks');
    }

    public function test_a_forwarded_prefix_from_a_trust_all_proxy_setup_does_not_change_endpoint_paths(): void
    {
        TrustProxies::at('*');
        $this->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_HOST' => 'attacker.example',
            'HTTP_X_FORWARDED_PREFIX' => '/evil#',
        ])->get('/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('issuer', 'https://id.example')
            ->assertJsonPath('authorization_endpoint', 'https://id.example/oauth/authorize')
            ->assertJsonPath('token_endpoint', 'https://id.example/oauth/token')
            ->assertJsonPath('userinfo_endpoint', 'https://id.example/oauth/userinfo')
            ->assertJsonPath('jwks_uri', 'https://id.example/oauth/jwks');
    }

    /**
     * @param array<string, string> $server
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRequestPorts')]
    public function test_invalid_request_ports_do_not_break_fixed_issuer_discovery(bool $trustAll, array $server): void
    {
        if ($trustAll) {
            TrustProxies::at('*');
        }
        $this->withServerVariables($server)->get('/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('authorization_endpoint', 'https://id.example/oauth/authorize')
            ->assertJsonPath('jwks_uri', 'https://id.example/oauth/jwks');
    }

    public static function invalidRequestPorts(): array
    {
        return [
            'forwarded port out of range' => [true, ['HTTP_X_FORWARDED_PORT' => '99999']],
            'negative forwarded port' => [true, ['HTTP_X_FORWARDED_PORT' => '-1']],
            'forwarded host port out of range' => [true, ['HTTP_X_FORWARDED_HOST' => 'evil.example:99999']],
            'rfc 7239 forwarded host' => [true, ['HTTP_FORWARDED' => 'host=evil.example:99999;proto=http']],
        ];
    }

    public function test_request_based_issuers_ignore_a_forwarded_prefix(): void
    {
        TrustProxies::at('*');
        $this->app['config']->set('openid.issuedBy', 'laravel');
        $this->withServerVariables(['HTTP_X_FORWARDED_PREFIX' => '/evil#'])
            ->get('https://id.example/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('token_endpoint', 'https://id.example/oauth/token')
            ->assertJsonPath('jwks_uri', 'https://id.example/oauth/jwks');
    }

    public function test_a_proxy_base_path_is_configured_through_the_endpoint_base_url(): void
    {
        TrustProxies::at('*');
        $this->app['config']->set('openid.discovery.endpoint_base_url', 'https://id.example/identity');
        $this->withServerVariables(['HTTP_X_FORWARDED_PREFIX' => '/evil'])
            ->get('/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('token_endpoint', 'https://id.example/identity/oauth/token');
    }

    #[DefineEnvironment('pathIssuer')]
    public function test_a_path_issuer_is_discoverable_at_its_configured_path(): void
    {
        $this->get('https://id.example/tenant/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('issuer', 'https://id.example/tenant')
            ->assertJsonPath('token_endpoint', 'https://id.example/oauth/token');
    }

    protected function pathIssuer($app): void
    {
        $this->environmentOverrides = [
            'openid.issuedBy' => 'https://id.example/tenant',
            'openid.routes.discovery_url' => '/tenant/.well-known/openid-configuration',
        ];
        $app['config']->set($this->environmentOverrides);
    }

    public function test_signed_token_matches_discovery_and_userinfo_uses_the_same_identity(): void
    {
        $this->useApplicationIdentity();
        $this->app['config']->set('openid.token_headers.kid', 'integration-signing-key');
        $tokens = $this->exchangeAuthorizationCode(tokenOrigin: 'https://attacker.example:9443');
        $discovery = $this->get('https://id.example/.well-known/openid-configuration')->assertOk()->json();
        $token = (new Parser(new JoseEncoder()))->parse($tokens['id_token']);
        $publicKey = InMemory::plainText($this->app['config']->get('passport.public_key'));

        $this->assertTrue((new Validator())->validate($token, new SignedWith(new Sha256(), $publicKey)));
        $this->assertSame($discovery['issuer'], $token->claims()->get('iss'));
        $this->assertSame('regression-nonce', $token->claims()->get('nonce'));
        $this->assertSame('user@example.test', $token->claims()->get('email'));
        $publicKeyDetails = openssl_pkey_get_details(openssl_pkey_get_public($publicKey->contents()));
        $this->get($discovery['jwks_uri'])->assertOk()
            ->assertJsonPath('keys.0.kid', $token->headers()->get('kid'))
            ->assertJsonPath('keys.0.n', rtrim(strtr(base64_encode($publicKeyDetails['rsa']['n']), '+/', '-_'), '='));

        $this->app['auth']->forgetGuards();
        $this->getJson('https://id.example/oauth/userinfo', ['Authorization' => 'Bearer ' . $tokens['access_token']])
            ->assertOk()
            ->assertJsonPath('sub', $token->claims()->get('sub'))
            ->assertJsonPath('email', 'user@example.test')
            ->assertJsonMissingPath('name');
    }

    public function test_a_missing_identity_fails_during_the_real_token_exchange(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(IdentityEntityNotConfiguredException::class);
        $this->expectExceptionMessage('App\Entities');
        $this->exchangeAuthorizationCode();
    }

    public function test_a_missing_identity_fails_through_the_userinfo_route(): void
    {
        Passport::actingAs(new ApplicationUser(['id' => 42]), ['openid', 'email']);
        $this->withoutExceptionHandling();
        $this->expectException(IdentityEntityNotConfiguredException::class);
        $this->expectExceptionMessage('App\Entities');

        $this->getJson('https://id.example/oauth/userinfo');
    }

    public function test_an_invalid_identity_fails_through_the_userinfo_route(): void
    {
        $this->app->bind(IdentityRepository::class, fn () => new IdentityRepository(\stdClass::class));
        Passport::actingAs(new ApplicationUser(['id' => 42]), ['openid', 'email']);
        $this->withoutExceptionHandling();
        $this->expectException(IdentityEntityNotConfiguredException::class);
        $this->expectExceptionMessage('stdClass');

        $this->getJson('https://id.example/oauth/userinfo');
    }

    public function test_an_invalid_identity_fails_during_the_real_token_exchange(): void
    {
        $this->app->bind(IdentityRepository::class, fn () => new IdentityRepository(\stdClass::class));
        $this->withoutExceptionHandling();
        $this->expectException(IdentityEntityNotConfiguredException::class);
        $this->expectExceptionMessage('stdClass');
        $this->exchangeAuthorizationCode();
    }

    public function test_userinfo_rejects_an_unauthenticated_request(): void
    {
        $this->getJson('https://id.example/oauth/userinfo')->assertUnauthorized();
    }

    public function test_jwks_without_an_explicit_key_id_remains_available(): void
    {
        $this->get('https://id.example/oauth/jwks')->assertOk()
            ->assertJsonPath('keys.0.kty', 'RSA')
            ->assertJsonPath('keys.0.alg', 'RS256')
            ->assertJsonPath('keys.0.use', 'sig')
            ->assertJsonPath('keys.0.e', 'AQAB')
            ->assertJsonMissingPath('keys.0.kid');
    }

    public function test_custom_repository_and_claim_sets_work_through_token_and_userinfo_routes(): void
    {
        $this->app['config']->set('openid.repositories.identity', ApplicationIdentityRepository::class);
        $this->app['config']->set('openid.custom_claim_sets', ['organization' => ['org_id']]);
        Passport::tokensCan(['openid' => 'OpenID', 'organization' => 'Organization']);
        $tokens = $this->exchangeAuthorizationCode('openid organization');
        $token = (new Parser(new JoseEncoder()))->parse($tokens['id_token']);

        $this->assertSame('example-organization', $token->claims()->get('org_id'));
        $this->assertFalse($token->claims()->has('email'));
        $this->app['auth']->forgetGuards();
        $this->getJson('https://id.example/oauth/userinfo', ['Authorization' => 'Bearer ' . $tokens['access_token']])
            ->assertOk()
            ->assertJsonPath('org_id', 'example-organization')
            ->assertJsonMissingPath('email');
    }

    public function test_public_clients_can_exchange_a_pkce_code_for_an_id_token(): void
    {
        $this->useApplicationIdentity();
        $tokens = $this->exchangeAuthorizationCode(isConfidential: false);
        $token = (new Parser(new JoseEncoder()))->parse($tokens['id_token']);

        $this->assertSame('https://id.example', $token->claims()->get('iss'));
        $this->assertSame('regression-nonce', $token->claims()->get('nonce'));
    }

    public function test_oauth_without_openid_does_not_require_an_identity_entity(): void
    {
        $tokens = $this->exchangeAuthorizationCode('email');

        $this->assertArrayHasKey('access_token', $tokens);
        $this->assertArrayNotHasKey('id_token', $tokens);
    }

    #[DefineEnvironment('pathIssuer')]
    public function test_signed_token_preserves_the_exact_path_issuer(): void
    {
        $this->useApplicationIdentity();
        $tokens = $this->exchangeAuthorizationCode();
        $token = (new Parser(new JoseEncoder()))->parse($tokens['id_token']);
        $metadata = $this->get('https://id.example/tenant/.well-known/openid-configuration')->assertOk()->json();

        $this->assertSame('https://id.example/tenant', $token->claims()->get('iss'));
        $this->assertSame($metadata['issuer'], $token->claims()->get('iss'));
    }

    #[DefineEnvironment('legacyPublishedConfiguration')]
    public function test_an_old_published_config_retains_its_request_based_issuer(): void
    {
        $this->get('http://tenant.example:8080/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('issuer', 'http://tenant.example:8080')
            ->assertJsonPath('token_endpoint', 'http://tenant.example:8080/oauth/token');
    }

    protected function legacyPublishedConfiguration($app): void
    {
        $this->environmentOverrides = [
            'openid' => [
                'issuedBy' => 'laravel',
                'forceHttps' => false,
                'passport' => ['tokens_can' => ['openid' => 'OpenID']],
                'discovery' => ['hide_scopes' => false],
            ],
        ];
        $app['config']->set($this->environmentOverrides);
    }

    private function useApplicationIdentity(): void
    {
        $this->app->bind(IdentityRepository::class, fn () => new IdentityRepository(ApplicationIdentity::class));
    }

    private function exchangeAuthorizationCode(
        string $scopes = 'openid email',
        string $tokenOrigin = 'https://id.example',
        bool $isConfidential = true,
    ): array {
        $user = ApplicationUser::create([
            'name' => 'Test User',
            'email' => 'user@example.test',
            'password' => 'unused',
        ]);
        $client = $this->app->make(ClientRepository::class)
            ->createAuthorizationCodeGrantClient('Integration client', ['https://client.example/callback'], $isConfidential);
        $codeVerifier = str_repeat('pkce-verifier-', 5);
        $challenge = $isConfidential ? [] : [
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        $this->actingAs($user, 'web');
        $authorization = $this->get('https://id.example/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $client->getKey(),
            'redirect_uri' => 'https://client.example/callback',
            'scope' => $scopes,
            'state' => 'regression-state',
            'nonce' => 'regression-nonce',
            ...$challenge,
        ]))->assertRedirect();
        parse_str(parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('regression-state', $query['state']);

        return $this->postJson($tokenOrigin . '/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client->getKey(),
            ...($isConfidential ? ['client_secret' => $client->plainSecret] : ['code_verifier' => $codeVerifier]),
            'redirect_uri' => 'https://client.example/callback',
            'code' => $query['code'],
        ])->assertOk()->json();
    }
}
