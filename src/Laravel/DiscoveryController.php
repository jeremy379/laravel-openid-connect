<?php

declare(strict_types=1);

namespace OpenIDConnect\Laravel;

use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Laravel\Passport\Passport;
use Nyholm\Psr7\Uri;
use OpenIDConnect\Services\IssuedByGetter;
use Psr\Http\Message\UriInterface;

class DiscoveryController
{
    /**
     * Compatible with https://openid.net/specs/openid-connect-discovery-1_0.html, chapter 3
     */
    public function __invoke(Request $request, LaravelCurrentRequestService $currentRequestService)
    {
        $configuredIssuer = config('openid.issuedBy', 'laravel');
        $issuer = IssuedByGetter::get($currentRequestService, $configuredIssuer);
        $issuerOrigin = $this->issuerOrigin($configuredIssuer, $issuer);
        $endpointBaseUrl = $this->configuredUrl('openid.discovery.endpoint_base_url');
        $endpointOrigin = $endpointBaseUrl ?? $issuerOrigin;
        $originPort = $endpointOrigin === null ? null : parse_url(
            $endpointBaseUrl === null ? $issuer : config('openid.discovery.endpoint_base_url'),
            PHP_URL_PORT,
        );
        $urls = $this->urlGenerator($request, $endpointOrigin, $endpointBaseUrl);
        $endpoint = fn (string $name): string => $this->endpoint($urls, $name, $endpointOrigin, $originPort);

        $response = [
            'issuer' => $issuer,
            'authorization_endpoint' => $endpoint('passport.authorizations.authorize'),
            'token_endpoint' => $endpoint('passport.token'),
            'grant_types_supported' => $this->getSupportedGrantTypes(),
            'response_types_supported' => $this->getSupportedResponseTypes(),
            'subject_types_supported' => [
                'public',
            ],
            'id_token_signing_alg_values_supported' => [
                'RS256',
            ],
            'scopes_supported' => $this->getSupportedScopes(),
            'token_endpoint_auth_methods_supported' => [
                'client_secret_basic',
                'client_secret_post',
            ],
            "code_challenge_methods_supported" => [
                "plain",
                "S256",
            ],
        ];

        if (Route::has('openid.userinfo')) {
            $response['userinfo_endpoint'] = $endpoint('openid.userinfo');
        }

        $jwksUri = $this->configuredUrl('openid.discovery.jwks_uri');
        if ($jwksUri !== null) {
            $response['jwks_uri'] = (string) $jwksUri;
        } elseif (Route::has('openid.jwks')) {
            $response['jwks_uri'] = $endpoint('openid.jwks');
        }

        if (Route::has('openid.end_session_endpoint')) {
            $response['end_session_endpoint'] = $endpoint('openid.end_session_endpoint');
        }

        return response()->json($response, 200, [], JSON_PRETTY_PRINT);
    }

    private function issuerOrigin(string $configuredIssuer, string $issuer): ?UriInterface
    {
        if (in_array($configuredIssuer, ['laravel', 'server'], true)) {
            return null;
        }

        return $this->trustedUri($issuer, 'openid.issuedBy')->withPath('');
    }

    private function configuredUrl(string $setting): ?UriInterface
    {
        $url = config($setting);
        if ($url === null || $url === '' || $url === false) {
            return null;
        }

        if (!is_string($url)) {
            throw new InvalidArgumentException($setting . ' must be a string URL.');
        }

        return $this->trustedUri($url, $setting);
    }

    private function trustedUri(string $url, string $setting): UriInterface
    {
        if (preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException($setting . ' must not contain whitespace or control characters.');
        }

        $origin = new Uri($url);
        if (
            !in_array($origin->getScheme(), ['http', 'https'], true)
            || $origin->getHost() === ''
            || parse_url($url, PHP_URL_USER) !== null
            || parse_url($url, PHP_URL_QUERY) !== null
            || parse_url($url, PHP_URL_FRAGMENT) !== null
        ) {
            throw new InvalidArgumentException($setting . ' must be an absolute HTTP(S) URL without credentials, query, or fragment.');
        }

        return $origin;
    }

    /**
     * Forwarded headers are client-controlled whenever all proxies are trusted, and a raw Host header may
     * carry an invalid port. Neither may shape, or break, the endpoints advertised for a fixed issuer.
     * The request host has already passed Laravel's host validation; it is replaced by the trusted origin.
     * A configured endpoint base URL is the complete public base: it replaces the mount path and forced root.
     */
    private function urlGenerator(Request $request, ?UriInterface $origin, ?UriInterface $configuredBaseUrl): UrlGenerator
    {
        $urls = clone URL::getFacadeRoot();
        if ($origin === null) {
            $urls->setRequest($this->requestWithoutForwardedPrefix($request));
        } else {
            $urls->setRequest($this->trustedRequest($request));
            if ($configuredBaseUrl !== null) {
                $urls->forceRootUrl($configuredBaseUrl->__toString());
            }
        }
        if (config('openid.forceHttps', true)) {
            $urls->forceScheme('https');
        } elseif ($origin !== null) {
            $urls->forceScheme($origin->getScheme());
        }

        return $urls;
    }

    /**
     * Request-based issuer modes trust the request host, which Laravel's trusted-host check covers.
     * That check does not cover X-Forwarded-Prefix, so the prefix may not shape the endpoint paths.
     */
    private function requestWithoutForwardedPrefix(Request $request): Request
    {
        $trustedRequest = $request->duplicate();
        $trustedRequest->headers->remove('X-Forwarded-Prefix');

        return $trustedRequest;
    }

    private function trustedRequest(Request $request): Request
    {
        $trustedRequest = $request->duplicate();
        foreach (['X-Forwarded-Prefix', 'X-Forwarded-Host', 'X-Forwarded-Port', 'X-Forwarded-Proto', 'Forwarded'] as $header) {
            $trustedRequest->headers->remove($header);
        }
        $trustedRequest->headers->set('Host', $request->getHost());

        return $trustedRequest;
    }

    /**
     * An explicitly configured port is kept even when the endpoint scheme differs from the configured one.
     */
    private function endpoint(UrlGenerator $urls, string $name, ?UriInterface $origin, ?int $originPort): string
    {
        if ($origin === null) {
            return $urls->route($name);
        }

        $url = new Uri($urls->route($name));
        $scheme = $url->getScheme();
        $host = $origin->getHost();
        $port = $originPort;
        $domain = Route::getRoutes()->getByName($name)->getDomain();
        if ($domain !== null && !str_contains($domain, '{')) {
            $routeOrigin = new Uri($scheme . '://' . $domain);
            $host = $routeOrigin->getHost();
            $port = $routeOrigin->getPort();
        }

        return (string) (new Uri())
            ->withScheme($scheme)
            ->withHost($host)
            ->withPort($port)
            ->withPath($url->getPath());
    }

    /**
     * Returns JSON array containing a list of the OAuth 2.0 [RFC6749] scope values that this server supports.
     * The server MUST support the openid scope value.
     * Servers MAY choose not to advertise some supported scope values even when this parameter is used,
     * although those defined in [OpenID.Core] SHOULD be listed, if supported.
     */
    private function getSupportedScopes(): array
    {
        $scopes = array_keys(config('openid.passport.tokens_can'));

        if (!config('openid.discovery.hide_scopes', false)) {
            return $scopes;
        }

        /**
         * Otherwise, only return scopes from the OpenID Core Spec, section 5.4
         */
        return array_values(array_intersect($scopes, [
            'openid',
            'profile',
            'email',
            'address',
            'phone',
        ]));
    }

    private function getSupportedGrantTypes(): array
    {
        // See PassportServiceProvider for grant types that cannot be disabled
        $grants = [
            'authorization_code', // Cannot be disabled in Passport
            'client_credentials', // Cannot be disabled in Passport
            'refresh_token',  // Cannot be disabled in Passport
        ];

        if (Passport::$implicitGrantEnabled) {
            $grants[] = "implicit";
        }

        if (Passport::$passwordGrantEnabled) {
            $grants[] = "password";
        }

        return $grants;
    }

    /**
     * Returns JSON array containing a list of the OAuth 2.0 response_type values that this OP supports.
     * Dynamic OpenID Providers MUST support the code, id_token, and the id_token token Response Type values.
     */
    private function getSupportedResponseTypes(): array
    {
        /**
         * These are always possible with Auth Code Grant
         */
        $response_types = [
            'code',
        ];

        if (Passport::$implicitGrantEnabled) {
            /**
             * Return all variants, indicating both Auth Code & implicit are allowed
             */
            return array_merge($response_types, [
                'token',
                /**
                * TODO: Allow `id_token`, `id_token token`, `code id_token`, `code token`, `code id_token token`
                * if we build the Implict Flow path.
                * See https://github.com/jeremy379/laravel-openid-connect/issues/6
                */
            ]);
        }

        return $response_types;
    }
}
