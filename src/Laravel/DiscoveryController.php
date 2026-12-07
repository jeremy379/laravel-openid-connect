<?php

namespace OpenIDConnect\Laravel;

use Illuminate\Http\Request;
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
        if (config('openid.forceHttps', true)) {
            URL::forceScheme('https'); // for route() calls below
        }

        $configuredIssuer = config('openid.issuedBy', 'laravel');
        $issuer = IssuedByGetter::get($currentRequestService, $configuredIssuer);
        $endpointOrigin = $this->endpointOrigin($configuredIssuer, $issuer);

        $response = [
            'issuer' => $issuer,
            'authorization_endpoint' => $this->endpoint('passport.authorizations.authorize', $endpointOrigin),
            'token_endpoint' => $this->endpoint('passport.token', $endpointOrigin),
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
            $response['userinfo_endpoint'] = $this->endpoint('openid.userinfo', $endpointOrigin);
        }

        if (Route::has('openid.jwks')) {
            $response['jwks_uri'] = $this->endpoint('openid.jwks', $endpointOrigin);
        }

        if (Route::has('openid.end_session_endpoint')) {
            $response['end_session_endpoint'] = $this->endpoint('openid.end_session_endpoint', $endpointOrigin);
        }

        return response()->json($response, 200, [], JSON_PRETTY_PRINT);
    }

    private function endpointOrigin(string $configuredIssuer, string $issuer): ?UriInterface
    {
        $configuredOrigin = config('openid.discovery.endpoint_base_url');

        if ($configuredOrigin === null && in_array($configuredIssuer, ['laravel', 'server'], true)) {
            return null;
        }

        $origin = new Uri($configuredOrigin ?? $issuer);
        if (
            !in_array($origin->getScheme(), ['http', 'https'], true)
            || $origin->getHost() === ''
            || $origin->getUserInfo() !== ''
            || $origin->getQuery() !== ''
            || $origin->getFragment() !== ''
            || ($configuredOrigin !== null && !in_array($origin->getPath(), ['', '/'], true))
        ) {
            throw new InvalidArgumentException('The discovery endpoint origin must be an absolute HTTP(S) origin.');
        }

        return $origin;
    }

    private function endpoint(string $name, ?UriInterface $origin): string
    {
        $url = route($name);
        if ($origin === null) {
            return $url;
        }

        $route = Route::getRoutes()->getByName($name);
        $domain = $route?->getDomain();
        $host = $origin->getHost();
        $port = $origin->getPort();

        if ($domain !== null && !str_contains($domain, '{')) {
            $routeOrigin = new Uri($origin->getScheme() . '://' . $domain);
            $host = $routeOrigin->getHost();
            $port = $routeOrigin->getPort() ?? $port;
        }

        $scheme = $origin->getScheme();
        if ($route?->httpOnly()) {
            $scheme = 'http';
        } elseif ($route?->httpsOnly() || config('openid.forceHttps', true)) {
            $scheme = 'https';
        }

        return (string) (new Uri($url))
            ->withScheme($scheme)
            ->withHost($host)
            ->withPort($port);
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
        return array_intersect($scopes, [
            'openid',
            'profile',
            'email',
            'address',
            'phone',
        ]);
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
