<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Config;

/**
 * Environment-driven configuration.
 *
 * Each setting is read from its own variable first and falls back to the .NET admin's variable
 * (ConnectionStrings__DefaultConnection, Keycloak__ClientId, ...), so this image can run in the
 * existing admin container with the configmap and secret it already has.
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
        $this->appEnv = $this->env('APP_ENV', $this->env('ASPNETCORE_ENVIRONMENT', 'Production'));

        $legacyDb = self::parseNpgsql($this->env('ConnectionStrings__DefaultConnection'));
        $host = $this->env('DB_HOST', $legacyDb['host'] ?? 'postgres');
        $port = $this->env('DB_PORT', $legacyDb['port'] ?? '5432');
        $name = $this->env('DB_NAME', $legacyDb['database'] ?? 'jobboard');
        $this->dbDsn = "pgsql:host={$host};port={$port};dbname={$name}";
        $this->dbUser = $this->env('DB_USER', $legacyDb['user'] ?? 'workbc');
        $this->dbPassword = $this->env('DB_PASSWORD', $legacyDb['password'] ?? 'workbc');

        $this->elasticUrl = rtrim($this->env('ELASTIC_URL', $this->env('ConnectionStrings__ElasticSearchServer', 'http://elasticsearch:9200')), '/');
        $this->elasticUser = $this->env('ELASTIC_USER', $this->env('IndexSettings__ElasticUser'));
        $this->elasticPassword = $this->env('ELASTIC_PASSWORD', $this->env('IndexSettings__ElasticPassword'));
        $this->indexEn = $this->env('INDEX_EN', $this->env('IndexSettings__DefaultIndex', 'jobs_en'));

        $this->useRedisCache = $this->boolEnv('USE_REDIS_CACHE', $this->boolEnv('AppSettings__UseRedisCache', false));
        $this->redisUrl = $this->env('REDIS_URL', self::redisUrlFromStackExchange($this->env('ConnectionStrings__Redis')));

        $this->jbSearchUrl = rtrim($this->env('JB_SEARCH_URL', $this->env('AppSettings__JbSearchUrl')), '/');
        $this->jbAccountUrl = rtrim($this->env('JB_ACCOUNT_URL', $this->env('AppSettings__JbAccountUrl')), '/');
        $this->adminLockHours = max(1, (int) $this->env('ADMIN_LOCK_HOURS', $this->env('AppSettings__AdminLockHours', '168')));

        $this->keycloakDomain = rtrim($this->env('KEYCLOAK_DOMAIN', $this->env('Keycloak__Domain', 'https://dev.loginproxy.gov.bc.ca')), '/');
        $this->keycloakRealm = $this->env('KEYCLOAK_REALM', $this->env('Keycloak__Realm', 'standard'));
        $this->keycloakClientId = $this->env('KEYCLOAK_CLIENT_ID', $this->env('Keycloak__ClientId'));
        $this->keycloakClientSecret = $this->env('KEYCLOAK_CLIENT_SECRET', $this->env('Keycloak__ClientSecret'));
        $this->devModeBypassEnabled = $this->boolEnv('DEV_MODE_BYPASS_ENABLED', $this->boolEnv('Keycloak__DevModeBypassEnabled', false));

        $this->azureTenantId = $this->env('AZURE_TENANT_ID', $this->env('AzureAdSettings__TenantId', '6fdb5200-3d0d-4a8a-b036-d3685e359adc'));
        $this->azureClientId = $this->env('AZURE_CLIENT_ID', $this->env('AzureAdSettings__ClientId', '59ce22cd-6f8a-4588-98b3-c58fbd528ec5'));
        $this->azureClientCertificate = $this->env('AZURE_CLIENT_CERTIFICATE', $this->env('AzureAdSettings__ClientCertificate'));
        $this->azureClientCertificatePassword = $this->env('AZURE_CLIENT_CERTIFICATE_PASSWORD', '');

        // The .NET admin never verified certificates on calls made through the forward proxy, so a pod that
        // is still configured with ProxySettings__* keeps that behaviour unless PROXY_IGNORE_SSL_ERRORS says otherwise.
        $legacyProxy = $this->boolEnv('ProxySettings__UseProxy', false);
        $this->proxyUse = $this->boolEnv('PROXY_USE', $legacyProxy);
        $this->proxyHost = $this->env('PROXY_HOST', $this->env('ProxySettings__ProxyHost'));
        $this->proxyPort = (int) $this->env('PROXY_PORT', $this->env('ProxySettings__ProxyPort', '80'));
        $this->proxyIgnoreSslErrors = $this->boolEnv('PROXY_IGNORE_SSL_ERRORS', $legacyProxy && $this->env('PROXY_USE') === '');

        $this->httpTimeout = max(5, (int) $this->env('HTTP_TIMEOUT', '60'));
        $this->sessionHours = max(1, (int) $this->env('SESSION_HOURS', '8'));
        $this->logLevel = strtoupper($this->env('LOG_LEVEL', 'INFO'));
    }

    /**
     * Reads an Npgsql connection string ("Host=..;Port=..;Database=..;Username=..;Password=..").
     *
     * @return array{host?:string, port?:string, database?:string, user?:string, password?:string}
     */
    public static function parseNpgsql(string $connectionString): array
    {
        $aliases = [
            'host' => 'host', 'server' => 'host',
            'port' => 'port',
            'database' => 'database', 'db' => 'database',
            'username' => 'user', 'user name' => 'user', 'userid' => 'user', 'user id' => 'user', 'uid' => 'user',
            'password' => 'password', 'pwd' => 'password', 'passfile' => null,
        ];
        $result = [];
        // Values may be quoted ("..." or '...') so that they can contain a semicolon.
        preg_match_all('/\\s*([^=;]+?)\\s*=\\s*("(?:[^"]|"")*"|\'(?:[^\']|\'\')*\'|[^;]*)(?:;|$)/', $connectionString, $pairs, PREG_SET_ORDER);
        foreach ($pairs as [, $key, $value]) {
            $field = $aliases[strtolower($key)] ?? null;
            $value = trim($value);
            $quote = $value[0] ?? '';
            if (($quote === '"' || $quote === "'") && strlen($value) >= 2 && str_ends_with($value, $quote)) {
                $value = str_replace($quote . $quote, $quote, substr($value, 1, -1));
            }
            if ($field === null || $value === '') {
                continue;
            }
            if ($field === 'host' && preg_match('/^(.+?)[:,](\\d+)$/', $value, $m) === 1) {
                $value = $m[1];
                $result['port'] ??= $m[2];
            }
            $result[$field] = $value;
        }

        return $result;
    }

    /** Turns a StackExchange.Redis string ("host:6379,password=..,ssl=True") into a Predis URL. */
    public static function redisUrlFromStackExchange(string $configuration): string
    {
        $endpoint = '';
        $options = [];
        foreach (explode(',', $configuration) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (str_contains($part, '=')) {
                [$key, $value] = explode('=', $part, 2);
                $options[strtolower(trim($key))] = trim($value);
            } elseif ($endpoint === '') {
                $endpoint = $part;
            }
        }
        if ($endpoint === '') {
            return '';
        }
        if (preg_match('/:\d+$/', $endpoint) !== 1) {
            $endpoint .= ':6379';
        }
        $tls = in_array(strtolower($options['ssl'] ?? ''), ['true', '1'], true);
        $query = array_filter(['username' => $options['user'] ?? '', 'password' => $options['password'] ?? ''], static fn (string $v): bool => $v !== '');

        return ($tls ? 'rediss' : 'tcp') . '://' . $endpoint . ($query === [] ? '' : '?' . http_build_query($query));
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
