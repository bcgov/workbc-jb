<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/** Settings read once from the environment. See .env.example for what each one means. */
final class Config
{
    public readonly string $appEnv;
    public readonly string $publicUrl;
    public readonly string $appSecret;
    public readonly int $sessionMinutes;

    public readonly string $keycloakDomain;
    public readonly string $keycloakRealm;
    public readonly string $keycloakClientId;
    public readonly string $keycloakClientSecret;
    /** @var list<string> lower-cased identity providers that may use the portal */
    public readonly array $allowedIdps;
    /** @var list<string> lower-cased IDIR usernames; empty = every IDIR user */
    public readonly array $allowedUsers;

    public readonly string $clientIpSource;
    public readonly string $originVerifySecret;
    public readonly string $ipv4ProbeUrl;
    public readonly string $ipv6ProbeUrl;

    public readonly string $wafScope;
    public readonly string $wafRegion;
    public readonly string $ipv4SetName;
    public readonly string $ipv4SetId;
    public readonly string $ipv6SetName;
    public readonly string $ipv6SetId;
    public readonly int $ipv6PrefixLength;
    public readonly bool $wafDryRun;

    public readonly bool $devModeBypassEnabled;
    public readonly string $devClientIp;
    public readonly int $httpTimeout;

    /** @param array<string,string>|null $env defaults to the process environment */
    public function __construct(?array $env = null)
    {
        $get = static function (string $key, string $default = '') use ($env): string {
            $value = $env === null ? getenv($key) : ($env[$key] ?? false);

            return $value === false || trim((string) $value) === '' ? $default : trim((string) $value);
        };
        $list = static fn (string $value): array => array_values(array_filter(array_map(
            static fn (string $item): string => strtolower(trim($item)),
            explode(',', $value),
        ), static fn (string $item): bool => $item !== ''));
        $bool = static fn (string $value): bool => in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);

        $this->appEnv = $get('APP_ENV', 'Production');
        $this->publicUrl = rtrim($get('PUBLIC_URL', 'http://localhost:8082'), '/');
        $this->appSecret = $get('APP_SECRET');
        $this->sessionMinutes = max(5, (int) $get('SESSION_MINUTES', '60'));

        $this->keycloakDomain = rtrim($get('KEYCLOAK_DOMAIN', 'https://dev.loginproxy.gov.bc.ca'), '/');
        $this->keycloakRealm = $get('KEYCLOAK_REALM', 'standard');
        $this->keycloakClientId = $get('KEYCLOAK_CLIENT_ID');
        $this->keycloakClientSecret = $get('KEYCLOAK_CLIENT_SECRET');
        $this->allowedIdps = $list($get('ALLOWED_IDPS', 'idir,azureidir'));
        $this->allowedUsers = $list($get('ALLOWED_USERS'));

        $this->clientIpSource = strtolower($get('CLIENT_IP_SOURCE', 'cloudfront-viewer-address'));
        $this->originVerifySecret = $get('ORIGIN_VERIFY_SECRET');
        $this->ipv4ProbeUrl = rtrim($get('IPV4_PROBE_URL'), '/');
        $this->ipv6ProbeUrl = rtrim($get('IPV6_PROBE_URL'), '/');

        $this->wafScope = strtoupper($get('WAF_SCOPE', 'CLOUDFRONT'));
        // CloudFront-scope WAF resources only exist in us-east-1, whatever region the pod runs in.
        $this->wafRegion = $get('WAF_REGION', 'us-east-1');
        $this->ipv4SetName = $get('WAF_IPV4_SET_NAME', 'tester_ipv4');
        $this->ipv4SetId = $get('WAF_IPV4_SET_ID');
        $this->ipv6SetName = $get('WAF_IPV6_SET_NAME', 'tester_ipv6');
        $this->ipv6SetId = $get('WAF_IPV6_SET_ID');
        $this->ipv6PrefixLength = min(128, max(48, (int) $get('IPV6_PREFIX_LENGTH', '64')));
        $this->wafDryRun = $bool($get('WAF_DRY_RUN', 'false'));

        $this->devModeBypassEnabled = $bool($get('DEV_MODE_BYPASS_ENABLED', 'false'));
        $this->devClientIp = $get('DEV_CLIENT_IP');
        $this->httpTimeout = max(5, (int) $get('HTTP_TIMEOUT', '20'));
    }

    public function isDevelopment(): bool
    {
        return strcasecmp($this->appEnv, 'Development') === 0;
    }

    /**
     * Settings the portal cannot run without. Checked on every request so a half-configured pod
     * answers with a clear message instead of failing somewhere inside the sign-in.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = [];
        if (strlen($this->appSecret) < 32) {
            $missing[] = 'APP_SECRET (32 characters or more)';
        }
        foreach (['KEYCLOAK_CLIENT_ID' => $this->keycloakClientId, 'KEYCLOAK_CLIENT_SECRET' => $this->keycloakClientSecret] as $name => $value) {
            if ($value === '' && !$this->devModeBypassEnabled) {
                $missing[] = $name;
            }
        }
        foreach (['WAF_IPV4_SET_ID' => $this->ipv4SetId, 'WAF_IPV6_SET_ID' => $this->ipv6SetId] as $name => $value) {
            if ($value === '' && !$this->wafDryRun) {
                $missing[] = $name;
            }
        }

        return $missing;
    }
}
