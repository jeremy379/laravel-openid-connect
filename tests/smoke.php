<?php

use GuzzleHttp\Client;
use OpenIDConnect\Tests\Factories\KeyFactory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';

$packageRoot = dirname(__DIR__);
$fixtureRoot = __DIR__ . '/Fixtures/laravel';
$filesystem = new Filesystem();
$workspace = sys_get_temp_dir() . '/oidc-smoke-' . bin2hex(random_bytes(8));
$publicKey = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents(KeyFactory::privateKeyPath())));
$discoveryPath = '/.well-known/openid-configuration';

$scenarios = [
    'unpublished defaults' => [
        'issuer' => 'https://id.example', 'origin' => 'https://id.example',
    ],
    'published override' => [
        'profile' => 'published',
        'env' => ['OPENID_DISCOVERY_ENDPOINT_BASE_URL' => 'https://oauth.example:8444'],
        'issuer' => 'https://id.example', 'origin' => 'https://oauth.example:8444',
    ],
    'HTTP development' => [
        'profile' => 'published',
        'env' => ['APP_URL' => 'http://localhost:8082', 'OIDC_SMOKE_FORCE_HTTPS' => 'false'],
        'issuer' => 'http://localhost:8082', 'origin' => 'http://localhost:8082',
    ],
    'issuer path' => [
        'profile' => 'published',
        'env' => ['OPENID_ISSUER' => 'https://id.example/tenant', 'OIDC_SMOKE_DISCOVERY_PATH' => '/tenant' . $discoveryPath],
        'path' => '/tenant' . $discoveryPath,
        'issuer' => 'https://id.example/tenant', 'origin' => 'https://id.example',
    ],
    'old published config' => [
        'profile' => 'legacy', 'host' => 'tenant.example:8080',
        'issuer' => 'http://tenant.example:8080', 'origin' => 'http://tenant.example:8080',
    ],
    'invalid issuer' => [
        'env' => ['OPENID_ISSUER' => 'https://id.example?query=1'], 'status' => 500,
    ],
    'invalid endpoint origin' => [
        'env' => ['OPENID_DISCOVERY_ENDPOINT_BASE_URL' => 'https://oauth.example?tenant=1'], 'status' => 500,
    ],
    'blank endpoint origin' => [
        'profile' => 'published',
        'env' => ['OPENID_DISCOVERY_ENDPOINT_BASE_URL' => ''],
        'issuer' => 'https://id.example', 'origin' => 'https://id.example',
    ],
    'endpoint origin with base path' => [
        'profile' => 'published',
        'env' => ['OPENID_DISCOVERY_ENDPOINT_BASE_URL' => 'https://oauth.example/identity/'],
        'issuer' => 'https://id.example', 'origin' => 'https://oauth.example/identity',
    ],
    'cached config and routes' => [
        'profile' => 'published', 'cache' => true,
        'env' => [
            'OPENID_ISSUER' => 'https://id.example:8443/tenant',
            'OIDC_SMOKE_DISCOVERY_PATH' => '/tenant' . $discoveryPath,
        ],
        'path' => '/tenant' . $discoveryPath,
        'issuer' => 'https://id.example:8443/tenant', 'origin' => 'https://id.example:8443',
    ],
];

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

try {
    foreach ($scenarios as $label => $scenario) {
        $applicationPath = $workspace . '/' . str_replace(' ', '-', $label);
        $filesystem->mkdir([
            $applicationPath . '/bootstrap/cache',
            $applicationPath . '/config',
            $applicationPath . '/storage/framework/cache',
            $applicationPath . '/storage/framework/sessions',
            $applicationPath . '/storage/framework/views',
            $applicationPath . '/storage/logs',
        ]);
        $filesystem->copy($fixtureRoot . '/bootstrap.php', $applicationPath . '/bootstrap/app.php');
        $filesystem->copy($fixtureRoot . '/auth.php', $applicationPath . '/config/auth.php');
        if (isset($scenario['profile'])) {
            $filesystem->copy($fixtureRoot . '/' . $scenario['profile'] . '-config.php', $applicationPath . '/config/openid.php');
        }

        $environment = array_replace([
            'OIDC_PACKAGE_ROOT' => $packageRoot,
            'OIDC_SMOKE_PATH' => $applicationPath,
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:' . base64_encode(str_repeat('b', 32)),
            'APP_URL' => 'https://id.example',
            'APP_CONFIG_CACHE' => $applicationPath . '/bootstrap/cache/config.php',
            'APP_ROUTES_CACHE' => $applicationPath . '/bootstrap/cache/routes.php',
            'APP_SERVICES_CACHE' => $applicationPath . '/bootstrap/cache/services.php',
            'APP_PACKAGES_CACHE' => $applicationPath . '/bootstrap/cache/packages.php',
            'PASSPORT_PUBLIC_KEY' => $publicKey['key'],
            'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array',
            'LOG_CHANNEL' => 'stderr',
            'OPENID_ISSUER' => false,
            'OPENID_DISCOVERY_ENDPOINT_BASE_URL' => false,
            'OIDC_SMOKE_FORCE_HTTPS' => false,
            'OIDC_SMOKE_DISCOVERY_PATH' => false,
        ], $scenario['env'] ?? []);

        if ($scenario['cache'] ?? false) {
            foreach (['config:cache', 'route:cache'] as $command) {
                (new Process([PHP_BINARY, $fixtureRoot . '/artisan.php', $command], $applicationPath, $environment))
                    ->mustRun();
            }
            $environment['APP_URL'] = 'https://changed.example';
            $environment['OPENID_ISSUER'] = 'https://changed.example';
            $environment['OPENID_DISCOVERY_ENDPOINT_BASE_URL'] = 'https://changed.example';
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $check($socket !== false, 'Cannot reserve a smoke-test port: ' . $errorMessage);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        $server = new Process([PHP_BINARY, '-S', $address, $fixtureRoot . '/public.php'], $applicationPath, $environment);
        $server->start();
        try {
            $check($server->waitUntil(fn ($type, $output) => str_contains($output, 'Development Server')), 'HTTP server did not start');
            $http = new Client([
                'base_uri' => 'http://' . $address, 'http_errors' => false, 'allow_redirects' => false, 'timeout' => 10,
            ]);
            $check($http->get('/up')->getStatusCode() === 200, $label . ': HTTP server is not ready');
            $headers = ['Host' => $scenario['host'] ?? 'attacker.example:9443', 'Accept' => 'application/json'];
            $response = $http->get($scenario['path'] ?? $discoveryPath, ['headers' => $headers]);
            $check($response->getStatusCode() === ($scenario['status'] ?? 200), $label . ': unexpected discovery status');

            if (($scenario['status'] ?? 200) === 200) {
                $metadata = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
                $check($metadata['issuer'] === $scenario['issuer'], $label . ': issuer changed');
                foreach ([
                    'authorization_endpoint' => '/oauth/authorize',
                    'token_endpoint' => '/oauth/token',
                    'jwks_uri' => '/oauth/jwks',
                ] as $field => $path) {
                    $check($metadata[$field] === $scenario['origin'] . $path, $label . ': untrusted ' . $field);
                }

                $jwks = $http->get('/oauth/jwks', ['headers' => $headers]);
                $check($jwks->getStatusCode() === 200, $label . ': JWKS unavailable');
                $keys = json_decode((string) $jwks->getBody(), true, 512, JSON_THROW_ON_ERROR);
                $expectedModulus = rtrim(strtr(base64_encode($publicKey['rsa']['n']), '+/', '-_'), '=');
                $check($keys['keys'][0]['n'] === $expectedModulus, $label . ': wrong signing key');

                if (($scenario['profile'] ?? null) === 'published') {
                    $check($metadata['userinfo_endpoint'] === $scenario['origin'] . '/oauth/userinfo', $label . ': wrong UserInfo origin');
                    $userinfo = $http->get('/oauth/userinfo', ['headers' => $headers]);
                    $check(
                        $userinfo->getStatusCode() === 401,
                        $label . ': expected UserInfo 401, got ' . $userinfo->getStatusCode()
                            . ' ' . (string) $userinfo->getBody() . PHP_EOL . $server->getErrorOutput(),
                    );
                }
            }

            echo 'PASS ' . $label . PHP_EOL;
        } finally {
            $server->stop();
        }
    }
} finally {
    $filesystem->remove($workspace);
}
