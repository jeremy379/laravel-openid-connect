<?php

namespace OpenIDConnect\Tests\Unit;

use Nyholm\Psr7\ServerRequest;
use OpenIDConnect\Interfaces\CurrentRequestServiceInterface;
use OpenIDConnect\Services\IssuedByGetter;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

class IssuedByTest extends TestCase
{
    private const ENV_KEYS = ['OPENID_ISSUER', 'APP_URL'];

    protected function tearDown(): void
    {
        $this->setEnv([]);
    }

    public function test_a_fixed_issuer_ignores_the_request_host()
    {
        $issuer = IssuedByGetter::get(
            $this->requestServiceFor('https://attacker.example/oauth/token'),
            'https://id.example.com',
        );

        $this->assertSame('https://id.example.com', $issuer);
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
