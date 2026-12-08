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
        $endpointBaseUrl = $this->configuredEndpointBaseUrl();
        $endpointOrigin = $endpointBaseUrl ?? $issuerOrigin;
        $urls = $endpointOrigin === null
            ? URL::getFacadeRoot()
            : $this->trustedUrlGenerator($request, $endpointBaseUrl);

        $response = [
            'issuer' => $issuer,
            'authorization_endpoint' => $this->endpoint($urls, 'passport.authorizations.authorize', $endpointOrigin),
            'token_endpoint' => $this->endpoint($urls, 'passport.token', $endpointOrigin),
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
            $response['userinfo_endpoint'] = $this->endpoint($urls, 'openid.userinfo', $endpointOrigin);
        }

        if (Route::has('openid.jwks')) {
            $response['jwks_uri'] = $this->endpoint($urls, 'openid.jwks', $endpointOrigin);
        }

        if (Route::has('openid.end_session_endpoint')) {
            $response['end_session_endpoint'] = $this->endpoint($urls, 'openid.end_session_endpoint', $endpointOrigin);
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

    private function configuredEndpointBaseUrl(): ?UriInterface
    {
        $configuredOrigin = config('openid.discovery.endpoint_base_url');
        if ($configuredOrigin === null || $configuredOrigin === '' || $configuredOrigin === false) {
            return null;
        }

        if (!is_string($configuredOrigin)) {
            throw new InvalidArgumentException('openid.discovery.endpoint_base_url must be a string URL.');
        }

        return $this->trustedUri($configuredOrigin, 'openid.discovery.endpoint_base_url');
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
    private function trustedUrlGenerator(Request $request, ?UriInterface $configuredBaseUrl): UrlGenerator
    {
        $trustedRequest = $request->duplicate();
        foreach (['X-Forwarded-Prefix', 'X-Forwarded-Host', 'X-Forwarded-Port', 'X-Forwarded-Proto', 'Forwarded'] as $header) {
            $trustedRequest->headers->remove($header);
        }
        $trustedRequest->headers->set('Host', $request->getHost());

        $urls = clone URL::getFacadeRoot();
        $urls->setRequest($trustedRequest);
        if ($configuredBaseUrl !== null) {
            $urls->forceRootUrl($configuredBaseUrl->__toString());
        }

        return $urls;
    }

    private function endpoint(UrlGenerator $urls, string $name, ?UriInterface $origin): string
    {
        $url = new Uri($urls->route($name));
        $route = Route::getRoutes()->getByName($name);
        $domain = $route->getDomain();
        $hasTrustedOrigin = $origin !== null;
        $origin ??= $url;
        $host = $origin->getHost();
        $port = $origin->getPort();
        $scheme = $origin->getScheme();
        if ($route->httpOnly()) {
            $scheme = 'http';
        } elseif ($route->httpsOnly() || config('openid.forceHttps', true)) {
            $scheme = 'https';
        }

        if (!$hasTrustedOrigin) {
            return (string) $url->withScheme($scheme)->withHost($host)->withPort($port);
        }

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
