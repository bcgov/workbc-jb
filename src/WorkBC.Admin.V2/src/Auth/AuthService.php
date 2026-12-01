<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Auth;

use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;
use WorkBC\AdminV2\Config\AppConfig;
use WorkBC\AdminV2\Db\Database;
use WorkBC\AdminV2\Http\HttpException;
use WorkBC\AdminV2\Http\Request;

/**
 * Keycloak (IDIR) OpenID Connect login – authorization code flow, the same realm/client the .NET admin uses.
 *
 * Port of Startup.cs (OIDC options), JobBoardAdminOpenIdConnectHelper (IDIR guid → AdminUsers lookup)
 * and JobBoardAdminAccountMiddleware (role gate + localhost development bypass).
 */
final class AuthService
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly Database $db,
        private readonly SessionManager $session,
        private readonly Client $http,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Development bypass: flag on + Development environment + request made to localhost. */
    public function isDevBypass(Request $request): bool
    {
        return $this->config->devModeBypassEnabled && $this->config->isDevelopment() && $request->isLocalhost();
    }

    public function currentUser(Request $request): ?CurrentUser
    {
        if ($this->isDevBypass($request)) {
            return new CurrentUser(1, Roles::SUPER_ADMIN, 'Scooby', 'FAKEUSER', true);
        }

        $adminId = $this->session->get('adminUserId');
        if (!is_int($adminId)) {
            return null;
        }
        if (!$this->ensureTokenFresh()) {
            $this->session->destroy();

            return null;
        }

        // Re-read the account on every request so a deleted or downgraded admin loses access immediately.
        $row = $this->db->first(
            'SELECT "Id", "AdminLevel", "GivenName", "SamAccountName" FROM "AdminUsers" WHERE "Id" = :id AND "Deleted" = false',
            ['id' => $adminId],
        );
        $role = $row === null ? null : Roles::fromLevel((int) $row['AdminLevel']);
        if ($row === null || $role === null) {
            $this->session->destroy();

            return null;
        }

        return new CurrentUser((int) $row['Id'], $role, (string) ($row['GivenName'] ?? ''), (string) ($row['SamAccountName'] ?? ''));
    }

    public function loginUrl(Request $request, string $returnTo): string
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $this->session->set('oidc', [
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'returnTo' => $this->safeReturnPath($returnTo),
        ]);

        return $this->endpoint('auth') . '?' . http_build_query([
            'client_id' => $this->config->keycloakClientId,
            'response_type' => 'code',
            'scope' => 'openid profile',
            'redirect_uri' => $this->redirectUri($request),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'kc_idp_hint' => 'idir',
        ]);
    }

    /** Handles /signin-oidc. Returns the in-app path to send the browser to. */
    public function handleCallback(Request $request): string
    {
        $pending = $this->session->get('oidc');
        $this->session->remove('oidc');
        if (!is_array($pending) || $request->str('state') === '' || !hash_equals((string) $pending['state'], $request->str('state'))) {
            throw new HttpException(400, 'Sign-in state did not match. Please try again.');
        }
        if ($request->str('error') !== '' || $request->str('code') === '') {
            throw new HttpException(401, 'Sign-in was cancelled or failed.');
        }

        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $request->str('code'),
            'redirect_uri' => $this->redirectUri($request),
            'code_verifier' => (string) $pending['verifier'],
        ]);
        if ($tokens === null || !isset($tokens['id_token'])) {
            throw new HttpException(401, 'Sign-in failed while contacting the identity provider.');
        }

        $claims = $this->validatedIdTokenClaims((string) $tokens['id_token'], (string) $pending['nonce']);
        $adminId = $this->resolveAdminUser($claims);
        if ($adminId === null) {
            // Signed in with IDIR but not a job board administrator.
            $this->session->regenerate();
            $this->session->set('idToken', (string) $tokens['id_token']);

            return '/not-authorized';
        }

        $this->session->regenerate();
        $this->session->set('adminUserId', $adminId);
        $this->storeTokens($tokens);

        return (string) $pending['returnTo'];
    }

    public function logoutUrl(Request $request): string
    {
        $idToken = $this->session->get('idToken');
        $this->session->destroy();
        if ($this->isDevBypass($request) || $this->config->keycloakClientId === '') {
            return '/';
        }
        $params = ['post_logout_redirect_uri' => $request->baseUrl() . '/', 'client_id' => $this->config->keycloakClientId];
        if (is_string($idToken) && $idToken !== '') {
            $params['id_token_hint'] = $idToken;
        }

        return $this->endpoint('logout') . '?' . http_build_query($params);
    }

    /**
     * Port of JobBoardAdminOpenIdConnectHelper.GetClaimsFromDatabase.
     *
     * @param array<string,mixed> $claims
     */
    private function resolveAdminUser(array $claims): ?int
    {
        $guid = (string) ($claims['idir_user_guid'] ?? $claims['idir_userid'] ?? '');
        if ($guid === '') {
            return null;
        }
        $tidyGuid = strtoupper(str_replace('-', '', $guid));
        $user = $this->db->first(
            'SELECT "Id", "AdminLevel", "DateLastLogin", "GivenName", "Surname", "SamAccountName"
               FROM "AdminUsers" WHERE "Guid" = :guid AND "Deleted" = false',
            ['guid' => $tidyGuid],
        );
        if ($user === null || Roles::fromLevel((int) $user['AdminLevel']) === null) {
            return null;
        }

        $lastLogin = $user['DateLastLogin'] === null ? null : strtotime((string) $user['DateLastLogin']);
        if ($lastLogin === null || $lastLogin < time() - 60) {
            $givenName = mb_substr((string) ($claims['given_name'] ?? $user['GivenName'] ?? ''), 0, 40);
            $surname = mb_substr((string) ($claims['family_name'] ?? $user['Surname'] ?? ''), 0, 40);
            $username = (string) ($claims['idir_username'] ?? '');
            if ($username === '') {
                $username = explode('@', (string) ($claims['preferred_username'] ?? ''))[0];
            }
            $username = $username === '' ? (string) $user['SamAccountName'] : mb_substr(strtoupper($username), 0, 20);

            $changed = $givenName !== (string) $user['GivenName']
                || $surname !== (string) $user['Surname']
                || $username !== (string) $user['SamAccountName'];
            $now = Database::now();
            $this->db->execute(
                'UPDATE "AdminUsers" SET "DateLastLogin" = :now, "GivenName" = :given, "Surname" = :surname,
                        "SamAccountName" = :sam, "DateUpdated" = CASE WHEN :changed = 1 THEN :now ELSE "DateUpdated" END
                  WHERE "Id" = :id',
                ['now' => $now, 'given' => $givenName, 'surname' => $surname, 'sam' => $username, 'changed' => $changed ? 1 : 0, 'id' => (int) $user['Id']],
            );
        }

        return (int) $user['Id'];
    }

    /**
     * The ID token comes straight from Keycloak's token endpoint over TLS using the client secret, so per
     * OpenID Connect Core §3.1.3.7 the TLS server validation stands in for checking the token signature.
     * Issuer, audience, expiry and nonce are still verified.
     *
     * @return array<string,mixed>
     */
    private function validatedIdTokenClaims(string $idToken, string $nonce): array
    {
        $parts = explode('.', $idToken);
        $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true) : null;
        if (!is_array($claims)) {
            throw new HttpException(401, 'Identity provider returned an unreadable token.');
        }
        $audience = (array) ($claims['aud'] ?? []);
        $valid = ($claims['iss'] ?? '') === $this->issuer()
            && in_array($this->config->keycloakClientId, $audience, true)
            && (int) ($claims['exp'] ?? 0) > time() - 60
            && hash_equals($nonce, (string) ($claims['nonce'] ?? ''));
        if (!$valid) {
            $this->logger->warning('Rejected ID token', ['iss' => $claims['iss'] ?? null, 'aud' => $audience]);
            throw new HttpException(401, 'Identity provider returned an invalid token.');
        }

        return $claims;
    }

    /** Renews the access token with the refresh token once it has expired (the .NET app renewed its cookie the same way). */
    private function ensureTokenFresh(): bool
    {
        $expiresAt = (int) $this->session->get('accessExpiresAt', 0);
        if ($expiresAt === 0 || $expiresAt > time() + 30) {
            return $expiresAt !== 0;
        }

        // One renewal per session at a time: Keycloak rejects a refresh token that a parallel request has just used.
        return $this->session->exclusive(function (): bool {
            $this->session->reload();
            if ((int) $this->session->get('accessExpiresAt', 0) > time() + 30) {
                return true; // another request renewed it while this one waited
            }
            $refreshToken = $this->session->get('refreshToken');
            if (!is_string($refreshToken) || $refreshToken === '') {
                return false;
            }
            $tokens = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
            if ($tokens === null || !isset($tokens['access_token'])) {
                return false;
            }
            $this->storeTokens($tokens);
            $this->session->flush();

            return true;
        });
    }

    /** @param array<string,mixed> $tokens */
    private function storeTokens(array $tokens): void
    {
        $this->session->set('accessExpiresAt', time() + max(60, (int) ($tokens['expires_in'] ?? 300)));
        $this->session->set('refreshToken', (string) ($tokens['refresh_token'] ?? ''));
        if (isset($tokens['id_token'])) {
            $this->session->set('idToken', (string) $tokens['id_token']);
        }
    }

    /**
     * @param array<string,string> $form
     * @return array<string,mixed>|null
     */
    private function tokenRequest(array $form): ?array
    {
        try {
            $response = $this->http->post($this->endpoint('token'), [
                'form_params' => $form + [
                    'client_id' => $this->config->keycloakClientId,
                    'client_secret' => $this->config->keycloakClientSecret,
                ],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Keycloak token request failed', ['error' => $e->getMessage()]);

            return null;
        }
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data)) {
            $this->logger->warning('Keycloak token request rejected', [
                'status' => $response->getStatusCode(),
                'error' => is_array($data) ? ($data['error'] ?? null) : null,
            ]);

            return null;
        }

        return $data;
    }

    private function issuer(): string
    {
        return "{$this->config->keycloakDomain}/auth/realms/{$this->config->keycloakRealm}";
    }

    private function endpoint(string $name): string
    {
        return $this->issuer() . '/protocol/openid-connect/' . $name;
    }

    private function redirectUri(Request $request): string
    {
        return $request->baseUrl() . '/signin-oidc';
    }

    /** Only same-site relative paths are accepted as a post-login destination. */
    private function safeReturnPath(string $returnTo): string
    {
        return preg_match('#^/(?!/)[A-Za-z0-9/_\-?=&%.]*$#', $returnTo) ? $returnTo : '/';
    }
}
