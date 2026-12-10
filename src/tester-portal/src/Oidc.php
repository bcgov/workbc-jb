<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

use GuzzleHttp\Client;

/**
 * Keycloak (IDIR) OpenID Connect sign-in: authorization code flow with PKCE, the same realm and
 * flow the Job Board admin uses (src/admin/src/Auth/AuthService.php). Works with a public client
 * (KEYCLOAK_CLIENT_SECRET empty) or a confidential one.
 */
final class Oidc
{
    public function __construct(private readonly Config $config, private readonly Client $http)
    {
    }

    /**
     * @return array{url:string,pending:array{state:string,nonce:string,verifier:string}} the Keycloak URL to
     *         send the browser to, and the values to keep (sealed, in a cookie) until it comes back
     */
    public function begin(): array
    {
        $pending = [
            'state' => bin2hex(random_bytes(16)),
            'nonce' => bin2hex(random_bytes(16)),
            'verifier' => self::base64Url(random_bytes(48)),
        ];
        $url = $this->endpoint('auth') . '?' . http_build_query([
            'client_id' => $this->config->keycloakClientId,
            'response_type' => 'code',
            'scope' => 'openid profile',
            'redirect_uri' => $this->redirectUri(),
            'state' => $pending['state'],
            'nonce' => $pending['nonce'],
            'code_challenge' => self::base64Url(hash('sha256', $pending['verifier'], true)),
            'code_challenge_method' => 'S256',
            'kc_idp_hint' => 'idir',
        ]);

        return ['url' => $url, 'pending' => $pending];
    }

    /**
     * Exchanges the code for an ID token and returns its checked claims.
     *
     * @param array{state:string,nonce:string,verifier:string} $pending
     * @return array<string,mixed>
     * @throws \RuntimeException with a message that is safe to show the user
     */
    public function complete(array $pending, string $state, string $code): array
    {
        if ($state === '' || !hash_equals($pending['state'], $state)) {
            throw new \RuntimeException('Sign-in state did not match. Please try again.');
        }
        if ($code === '') {
            throw new \RuntimeException('Sign-in was cancelled or failed.');
        }
        try {
            $response = $this->http->post($this->endpoint('token'), [
                'http_errors' => false,
                // A public client (no secret) proves itself with the PKCE verifier alone.
                'form_params' => [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $this->redirectUri(),
                    'code_verifier' => $pending['verifier'],
                    'client_id' => $this->config->keycloakClientId,
                ] + ($this->config->keycloakClientSecret === '' ? [] : ['client_secret' => $this->config->keycloakClientSecret]),
            ]);
        } catch (\Throwable $e) {
            error_log(json_encode(['event' => 'keycloak_token_request_failed', 'error' => $e->getMessage()]));
            throw new \RuntimeException('Sign-in failed while contacting the identity provider.');
        }
        $tokens = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($tokens) || !isset($tokens['id_token'])) {
            error_log(json_encode([
                'event' => 'keycloak_token_request_rejected',
                'status' => $response->getStatusCode(),
                'error' => is_array($tokens) ? ($tokens['error'] ?? null) : null,
            ]));
            throw new \RuntimeException('Sign-in failed while contacting the identity provider.');
        }

        return $this->validatedClaims((string) $tokens['id_token'], $pending['nonce']);
    }

    /**
     * Keycloak only redirects back to a registered URI, and /signin-oidc is the one registered for the
     * client, so sign-out returns there too; App shows the signed-out page when it arrives without a code.
     */
    public function logoutUrl(): string
    {
        return $this->endpoint('logout') . '?' . http_build_query([
            'post_logout_redirect_uri' => $this->redirectUri(),
            'client_id' => $this->config->keycloakClientId,
        ]);
    }

    /**
     * The ID token comes straight from Keycloak's token endpoint over TLS in exchange for the PKCE verifier, so per
     * OpenID Connect Core §3.1.3.7 the TLS server validation stands in for checking the token signature.
     * Issuer, audience, expiry and nonce are still verified.
     *
     * @return array<string,mixed>
     */
    public function validatedClaims(string $idToken, string $nonce): array
    {
        $parts = explode('.', $idToken);
        $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;
        if (!is_array($claims)) {
            throw new \RuntimeException('Identity provider returned an unreadable token.');
        }
        $audience = (array) ($claims['aud'] ?? []);
        $valid = ($claims['iss'] ?? '') === $this->issuer()
            && in_array($this->config->keycloakClientId, $audience, true)
            && (int) ($claims['exp'] ?? 0) > time() - 60
            && hash_equals($nonce, (string) ($claims['nonce'] ?? ''));
        if (!$valid) {
            error_log(json_encode(['event' => 'id_token_rejected', 'iss' => $claims['iss'] ?? null, 'aud' => $audience]));
            throw new \RuntimeException('Identity provider returned an invalid token.');
        }

        return $claims;
    }

    private function issuer(): string
    {
        return "{$this->config->keycloakDomain}/auth/realms/{$this->config->keycloakRealm}";
    }

    private function endpoint(string $name): string
    {
        return $this->issuer() . '/protocol/openid-connect/' . $name;
    }

    private function redirectUri(): string
    {
        return $this->config->publicUrl . '/signin-oidc';
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
