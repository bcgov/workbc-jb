<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Http;

final class Request
{
    /** @var array<string,mixed>|null */
    private ?array $json = null;

    /** @var array<string,string> */
    public array $routeParams = [];

    /**
     * @param array<string,mixed> $query
     * @param array<string,string> $headers lower-cased header names
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $headers,
        private readonly string $rawBody,
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            '/' . trim(rawurldecode($path), '/'),
            $_GET,
            $headers,
            (string) file_get_contents('php://input'),
        );
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /** Host as seen by the browser (the ALB / ingress forwards the original one). */
    public function host(): string
    {
        $forwarded = trim(explode(',', $this->header('x-forwarded-host'))[0]);

        return $forwarded !== '' ? $forwarded : $this->header('host');
    }

    /**
     * True only for a browser talking straight to this server on localhost. Anything that arrived through
     * a proxy or load balancer (they all add X-Forwarded-*) is never local, so the header cannot be used
     * to fake a local request and reach the development sign-in bypass.
     */
    public function isLocalhost(): bool
    {
        foreach (['x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'forwarded', 'via'] as $proxyHeader) {
            if ($this->header($proxyHeader) !== '') {
                return false;
            }
        }
        $host = strtolower(preg_replace('/:\d+$/', '', $this->header('host')) ?? '');

        return $host === 'localhost' || $host === '127.0.0.1';
    }

    /** Public base URL. Anything that is not localhost is always served over HTTPS. */
    public function baseUrl(): string
    {
        return ($this->isLocalhost() ? 'http' : 'https') . '://' . $this->host();
    }

    public function str(string $key, string $default = ''): string
    {
        $value = $this->query[$key] ?? $default;

        return is_scalar($value) ? trim((string) $value) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->str($key);

        return preg_match('/^-?\d+$/', $value) ? (int) $value : $default;
    }

    public function bool(string $key): bool
    {
        return in_array(strtolower($this->str($key)), ['1', 'true', 'yes', 'on'], true);
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        if ($this->json === null) {
            $decoded = $this->rawBody === '' ? [] : json_decode($this->rawBody, true);
            if (!is_array($decoded)) {
                throw new HttpException(400, 'Request body must be a JSON object');
            }
            $this->json = $decoded;
        }

        return $this->json;
    }

    public function bodyStr(string $key, string $default = ''): string
    {
        $value = $this->json()[$key] ?? $default;

        return is_scalar($value) ? trim((string) $value) : $default;
    }

    public function bodyInt(string $key): ?int
    {
        $value = $this->json()[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/^-?\d+$/', $value) ? (int) $value : null;
    }

    public function bodyBool(string $key): bool
    {
        $value = $this->json()[$key] ?? false;

        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    public function param(string $name): string
    {
        return $this->routeParams[$name] ?? '';
    }
}
