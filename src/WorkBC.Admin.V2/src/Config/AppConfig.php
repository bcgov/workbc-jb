<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Config;

/**
 * Environment-driven configuration.
 *
 * Mapping from the .NET WorkBC.Admin appsettings.json keys:
 *   - ConnectionStrings:DefaultConnection   → DB_HOST / DB_PORT / DB_NAME / DB_USER / DB_PASSWORD
 *   - ConnectionStrings:ElasticSearchServer → ELASTIC_URL
 *   - IndexSettings:ElasticUser/Password    → ELASTIC_USER / ELASTIC_PASSWORD
 *   - ConnectionStrings:Redis               → REDIS_URL (tcp://host:6379 or rediss://host:6379)
 *   - AppSettings:UseRedisCache             → USE_REDIS_CACHE
 *   - AppSettings:JbSearchUrl/JbAccountUrl  → JB_SEARCH_URL / JB_ACCOUNT_URL
 *   - AppSettings:AdminLockHours            → ADMIN_LOCK_HOURS
 *   - Keycloak:*                            → KEYCLOAK_DOMAIN / KEYCLOAK_REALM / KEYCLOAK_CLIENT_ID /
 *                                             KEYCLOAK_CLIENT_SECRET / DEV_MODE_BYPASS_ENABLED
 *   - ASPNETCORE_ENVIRONMENT                → APP_ENV
 *   - AzureAdSettings:*                     → AZURE_TENANT_ID / AZURE_CLIENT_ID / AZURE_CLIENT_CERTIFICATE
 *   - ProxySettings:*                       → PROXY_*
 */
final class AppConfig
{
    public readonly string $appEnv;
    public readonly string $dbDsn;
    public readonly string $dbUser;
    public readonly string $dbPassword;

    public readonly string $elasticUrl;
    public readonly string $elasticUser;
    public readonly string $elasticPassword;
    public readonly string $indexEn;

    public readonly bool $useRedisCache;
    public readonly string $redisUrl;

    public readonly string $jbSearchUrl;
    public readonly string $jbAccountUrl;
    public readonly int $adminLockHours;

    public readonly string $keycloakDomain;
    public readonly string $keycloakRealm;
    public readonly string $keycloakClientId;
    public readonly string $keycloakClientSecret;
    public readonly bool $devModeBypassEnabled;

    public readonly string $azureTenantId;
    public readonly string $azureClientId;
    public readonly string $azureClientCertificate;
    public readonly string $azureClientCertificatePassword;

    public readonly bool $proxyUse;
    public readonly string $proxyHost;
    public readonly int $proxyPort;
    public readonly bool $proxyIgnoreSslErrors;

    public readonly int $httpTimeout;
    public readonly int $sessionHours;
    public readonly string $logLevel;

    public function __construct()
    {
        $this->appEnv = $this->env('APP_ENV', 'Production');

        $host = $this->env('DB_HOST', 'postgres');
        $port = $this->env('DB_PORT', '5432');
        $name = $this->env('DB_NAME', 'jobboard');
        $this->dbDsn = "pgsql:host={$host};port={$port};dbname={$name}";
        $this->dbUser = $this->env('DB_USER', 'workbc');
        $this->dbPassword = $this->env('DB_PASSWORD', 'workbc');

        $this->elasticUrl = rtrim($this->env('ELASTIC_URL', 'http://elasticsearch:9200'), '/');
        $this->elasticUser = $this->env('ELASTIC_USER', '');
        $this->elasticPassword = $this->env('ELASTIC_PASSWORD', '');
        $this->indexEn = $this->env('INDEX_EN', 'jobs_en');

        $this->useRedisCache = $this->boolEnv('USE_REDIS_CACHE', false);
        $this->redisUrl = $this->env('REDIS_URL', '');

        $this->jbSearchUrl = rtrim($this->env('JB_SEARCH_URL', ''), '/');
        $this->jbAccountUrl = rtrim($this->env('JB_ACCOUNT_URL', ''), '/');
        $this->adminLockHours = max(1, (int) $this->env('ADMIN_LOCK_HOURS', '168'));

        $this->keycloakDomain = rtrim($this->env('KEYCLOAK_DOMAIN', 'https://dev.loginproxy.gov.bc.ca'), '/');
        $this->keycloakRealm = $this->env('KEYCLOAK_REALM', 'standard');
        $this->keycloakClientId = $this->env('KEYCLOAK_CLIENT_ID', '');
        $this->keycloakClientSecret = $this->env('KEYCLOAK_CLIENT_SECRET', '');
        $this->devModeBypassEnabled = $this->boolEnv('DEV_MODE_BYPASS_ENABLED', false);

        $this->azureTenantId = $this->env('AZURE_TENANT_ID', '6fdb5200-3d0d-4a8a-b036-d3685e359adc');
        $this->azureClientId = $this->env('AZURE_CLIENT_ID', '59ce22cd-6f8a-4588-98b3-c58fbd528ec5');
        $this->azureClientCertificate = $this->env('AZURE_CLIENT_CERTIFICATE', '');
        $this->azureClientCertificatePassword = $this->env('AZURE_CLIENT_CERTIFICATE_PASSWORD', '');

        $this->proxyUse = $this->boolEnv('PROXY_USE', false);
        $this->proxyHost = $this->env('PROXY_HOST', '');
        $this->proxyPort = (int) $this->env('PROXY_PORT', '80');
        $this->proxyIgnoreSslErrors = $this->boolEnv('PROXY_IGNORE_SSL_ERRORS', false);

        $this->httpTimeout = max(5, (int) $this->env('HTTP_TIMEOUT', '60'));
        $this->sessionHours = max(1, (int) $this->env('SESSION_HOURS', '8'));
        $this->logLevel = strtoupper($this->env('LOG_LEVEL', 'INFO'));
    }

    public function isDevelopment(): bool
    {
        return strcasecmp($this->appEnv, 'Development') === 0;
    }

    /** Guzzle options shared by every outbound HTTP client (Keycloak, Microsoft Graph). */
    public function outboundHttpOptions(): array
    {
        $options = ['timeout' => $this->httpTimeout, 'connect_timeout' => 10, 'http_errors' => false];
        if ($this->proxyUse && $this->proxyHost !== '') {
            $options['proxy'] = "http://{$this->proxyHost}:{$this->proxyPort}";
            if ($this->proxyIgnoreSslErrors) {
                $options['verify'] = false;
            }
        }

        return $options;
    }

    private function env(string $key, string $default = ''): string
    {
        $value = $_ENV[$key] ?? getenv($key);
        if ($value === false || $value === null || $value === '') {
            return $default;
        }

        return (string) $value;
    }

    private function boolEnv(string $key, bool $default): bool
    {
        $value = strtolower($this->env($key, $default ? 'true' : 'false'));

        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}
