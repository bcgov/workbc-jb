<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Support;

use GuzzleHttp\Client;
use WorkBC\AdminV2\Config\AppConfig;

/**
 * Microsoft Graph lookup of an IDIR account (used when adding an admin user).
 *
 * Authenticates with the same app registration and client certificate as the .NET admin
 * (ClientCertificateCredential): an RS256-signed client assertion exchanged for an app token.
 * AZURE_CLIENT_CERTIFICATE is the base64 PKCS#12 (.pfx) bundle from AzureAdSettings:ClientCertificate.
 */
final class GraphClient
{
    public function __construct(private readonly AppConfig $config, private readonly Client $http)
    {
    }

    /** @return array{guid:string, samAccountName:string, displayName:string}|null null when no such IDIR exists */
    public function findIdirUser(string $username): ?array
    {
        $escaped = str_replace("'", "''", $username);
        $response = $this->http->get('https://graph.microsoft.com/v1.0/users', [
            'headers' => ['Authorization' => 'Bearer ' . $this->accessToken(), 'ConsistencyLevel' => 'eventual'],
            'query' => [
                '$count' => 'true',
                '$filter' => "onPremisesSamAccountName eq '{$escaped}' or userPrincipalName eq '{$escaped}@gov.bc.ca'",
                '$select' => 'onPremisesImmutableId,onPremisesSamAccountName,displayName',
            ],
        ]);
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data)) {
            throw new \RuntimeException('Microsoft Graph user lookup failed (HTTP ' . $response->getStatusCode() . ')');
        }
        $user = $data['value'][0] ?? null;
        if (!is_array($user)) {
            return null;
        }

        return [
            'guid' => self::immutableIdToGuid((string) ($user['onPremisesImmutableId'] ?? '')),
            'samAccountName' => (string) ($user['onPremisesSamAccountName'] ?? ''),
            'displayName' => (string) ($user['displayName'] ?? ''),
        ];
    }

    /**
     * onPremisesImmutableId is the base64 of the AD objectGUID bytes. Formats it the way .NET's
     * new Guid(byte[]) does: the first three groups are little-endian.
     */
    public static function immutableIdToGuid(string $immutableId): string
    {
        $bytes = base64_decode($immutableId, true);
        if ($bytes === false || strlen($bytes) !== 16) {
            return '';
        }
        $hex = bin2hex(strrev(substr($bytes, 0, 4)) . strrev(substr($bytes, 4, 2)) . strrev(substr($bytes, 6, 2)) . substr($bytes, 8));

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }

    private function accessToken(): string
    {
        $pkcs12 = base64_decode($this->config->azureClientCertificate, true);
        $bundle = [];
        if ($pkcs12 === false || $pkcs12 === '' || !openssl_pkcs12_read($pkcs12, $bundle, $this->config->azureClientCertificatePassword)) {
            throw new \RuntimeException('AZURE_CLIENT_CERTIFICATE is missing or is not a readable PKCS#12 bundle');
        }
        $tokenUrl = "https://login.microsoftonline.com/{$this->config->azureTenantId}/oauth2/v2.0/token";

        $der = base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s+/', '', (string) $bundle['cert']), true);
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'x5t' => self::base64Url(sha1((string) $der, true))];
        $now = time();
        $claims = [
            'aud' => $tokenUrl,
            'iss' => $this->config->azureClientId,
            'sub' => $this->config->azureClientId,
            'jti' => bin2hex(random_bytes(16)),
            'nbf' => $now - 60,
            'exp' => $now + 540,
        ];
        $signingInput = self::base64Url((string) json_encode($header)) . '.' . self::base64Url((string) json_encode($claims));
        $signature = '';
        if (!openssl_sign($signingInput, $signature, $bundle['pkey'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the Azure AD client assertion');
        }

        $response = $this->http->post($tokenUrl, ['form_params' => [
            'client_id' => $this->config->azureClientId,
            'scope' => 'https://graph.microsoft.com/.default',
            'grant_type' => 'client_credentials',
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $signingInput . '.' . self::base64Url($signature),
        ]]);
        $data = json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() !== 200 || !is_array($data) || !isset($data['access_token'])) {
            throw new \RuntimeException('Azure AD token request failed (HTTP ' . $response->getStatusCode() . ')');
        }

        return (string) $data['access_token'];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
