<?php

namespace OpenIDConnect\Tests\Unit;

use Nyholm\Psr7\ServerRequest;
use OpenIDConnect\Interfaces\CurrentRequestServiceInterface;
use OpenIDConnect\Services\IssuedByGetter;
use OpenIDConnect\Tests\Concerns\RestoresEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class IssuedByTest extends TestCase
{
    use RestoresEnvironment;

    private const ENV_KEYS = ['OPENID_ISSUER', 'APP_URL', 'OPENID_DISCOVERY_ENDPOINT_BASE_URL'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->rememberEnvironment([...self::ENV_KEYS, 'HTTP_HOST', 'REQUEST_SCHEME', 'HTTPS']);
    }

    protected function tearDown(): void
    {
        $this->restoreEnvironment();
        parent::tearDown();
    }

    public function test_a_fixed_issuer_ignores_the_request_host()
    {
        $issuer = IssuedByGetter::get(
            $this->requestServiceFor('https://attacker.example/oauth/token'),
            'https://id.example.com',
        );

        $this->assertSame('https://id.example.com', $issuer);
    }

    public function test_a_fixed_issuer_is_preserved_without_a_current_request_service(): void
    {
        $_SERVER['HTTP_HOST'] = 'attacker.example';
        $_SERVER['REQUEST_SCHEME'] = 'http';

        $this->assertSame('https://id.example/tenant', IssuedByGetter::get(null, 'https://id.example/tenant'));
    }

    public function test_laravel_mode_uses_the_request_host()
    {
        $issuer = IssuedByGetter::get(
            $this->requestServiceFor('https://tenant.example:8443/oauth/token'),
            'laravel',
        );

        $this->assertSame('https://tenant.example:8443', $issuer);
    }

    public function test_config_defaults_to_the_app_url()
    {
        $this->setEnv(['APP_URL' => 'https://app.example.com/']);

        $this->assertSame('https://app.example.com', $this->loadConfig()['issuedBy']);
    }

    public function test_config_prefers_the_openid_issuer_variable()
    {
        $this->setEnv(['APP_URL' => 'https://app.example.com', 'OPENID_ISSUER' => 'https://id.example.com']);

        $this->assertSame('https://id.example.com', $this->loadConfig()['issuedBy']);
    }

    public function test_config_can_opt_in_to_the_request_based_issuer()
    {
        $this->setEnv(['APP_URL' => 'https://app.example.com', 'OPENID_ISSUER' => 'laravel']);

        $this->assertSame('laravel', $this->loadConfig()['issuedBy']);
    }

    public function test_config_falls_back_to_the_request_based_issuer_without_app_url()
    {
        $this->setEnv([]);

        $this->assertSame('laravel', $this->loadConfig()['issuedBy']);
    }

    #[DataProvider('serverEnvironments')]
    public function test_server_fallback_preserves_the_configured_scheme_and_port(array $server, string $expected): void
    {
        unset($_SERVER['HTTP_HOST'], $_SERVER['REQUEST_SCHEME'], $_SERVER['HTTPS']);
        $_SERVER = array_replace($_SERVER, $server);

        $this->assertSame($expected, IssuedByGetter::get(null, 'server'));
        $this->assertSame($expected, IssuedByGetter::get(null, 'laravel'));
    }

    public static function serverEnvironments(): array
    {
        return [
            'explicit scheme' => [['HTTP_HOST' => 'id.example:8443', 'REQUEST_SCHEME' => 'https'], 'https://id.example:8443'],
            'TLS on' => [['HTTP_HOST' => 'id.example', 'HTTPS' => 'on'], 'https://id.example'],
            'TLS off' => [['HTTP_HOST' => 'localhost:8080', 'HTTPS' => 'off'], 'http://localhost:8080'],
            'no scheme' => [['HTTP_HOST' => 'localhost'], 'http://localhost'],
            'empty scheme' => [['HTTP_HOST' => 'id.example', 'REQUEST_SCHEME' => '', 'HTTPS' => '1'], 'https://id.example'],
            'missing host' => [[], 'http://'],
        ];
    }

    public function test_config_reads_the_endpoint_override_without_changing_the_issuer(): void
    {
        $this->setEnv([
            'APP_URL' => 'https://id.example/',
            'OPENID_DISCOVERY_ENDPOINT_BASE_URL' => 'https://oauth.example:8443',
        ]);

        $config = $this->loadConfig();
        $this->assertSame('https://id.example', $config['issuedBy']);
        $this->assertSame('https://oauth.example:8443', $config['discovery']['endpoint_base_url']);
    }

    public function test_an_explicit_issuer_is_not_normalized(): void
    {
        $this->setEnv(['OPENID_ISSUER' => 'https://id.example/tenant/']);

        $this->assertSame('https://id.example/tenant/', $this->loadConfig()['issuedBy']);
    }

    private function loadConfig(): array
    {
        return require __DIR__ . '/../../src/Laravel/config/openid.php';
    }

    /**
     * @param array<string, string> $values
     */
    private function setEnv(array $values): void
    {
        foreach (self::ENV_KEYS as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            if (isset($values[$key])) {
                $_ENV[$key] = $values[$key];
                $_SERVER[$key] = $values[$key];
                putenv($key . '=' . $values[$key]);
            }
        }
    }

    private function requestServiceFor(string $uri): CurrentRequestServiceInterface
    {
        return new class($uri) implements CurrentRequestServiceInterface {
            public function __construct(
                private string $uri,
            ) {
            }

            public function getRequest(): ServerRequestInterface
            {
                return new ServerRequest('POST', $this->uri);
            }
        };
    }
}
