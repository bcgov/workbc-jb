<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/**
 * The whole portal:
 *
 *   GET  /             the caller's IPv6 and IPv4 addresses and the button that adds them (IDIR sign-in first)
 *   POST /register     adds the address(es) to the tester_ipv4 / tester_ipv6 WAF IP sets
 *   GET  /probe        reports the caller's address on a single-family host name (see README, "IPv4 and IPv6")
 *   GET  /login, /signin-oidc, /logout, /signed-out
 *   GET  /health       load balancer health check
 */
final class App
{
    private const SESSION_COOKIE = 'tp_session';
    private const OIDC_COOKIE = 'tp_oidc';
    /** The ticket is only used while the page loads. */
    private const PROBE_TICKET_TTL = 300;

    private readonly View $view;

    public function __construct(
        private readonly Config $config,
        private readonly Sealer $sealer,
        private readonly Oidc $oidc,
        private readonly IpRegistrar $registrar,
    ) {
        $this->view = new View($config);
    }

    /**
     * @param array<string,string> $headers lower-cased header names
     * @param array<string,mixed> $query
     * @param array<string,mixed> $form
     * @param array<string,string> $cookies
     */
    public function handle(string $method, string $path, array $headers, array $query, array $form, array $cookies, string $remoteAddr): Response
    {
        if ($path === '/health') {
            return new Response(200, 'ok', ['Content-Type' => 'text/plain']);
        }
        // The load balancer is reachable without CloudFront; there, the address header could be forged.
        // CloudFront adds this shared secret to every request it forwards, so anything without it is refused.
        if ($this->config->originVerifySecret !== ''
            && !hash_equals($this->config->originVerifySecret, $headers['x-origin-verify'] ?? '')) {
            return $this->view->message(403, 'Not available', 'This address is not the way in. Use the portal link you were given.');
        }
        $missing = $this->config->missing();
        if ($missing !== []) {
            error_log(json_encode(['event' => 'portal_misconfigured', 'missing' => $missing]));

            return $this->view->message(503, 'Not set up yet', 'The portal is missing some of its settings. Please tell the WorkBC development team.');
        }

        $bypass = $this->isDevBypass($headers);
        $clientIp = $bypass && $this->config->devClientIp !== ''
            ? Ip::normalize($this->config->devClientIp)
            : Ip::fromRequest($this->config->clientIpSource, $headers, $remoteAddr);
        $session = $bypass
            ? ['sub' => 'dev-bypass', 'username' => 'FAKEUSER', 'name' => 'Local Developer', 'csrf' => 'dev-bypass']
            : $this->sealer->open('session', $cookies[self::SESSION_COOKIE] ?? '');

        return match (true) {
            $method === 'OPTIONS' && $path === '/probe' => $this->probePreflight(),
            $method === 'GET' && $path === '/probe' => $this->probe($query, $clientIp),
            $method === 'GET' && $path === '/login' => $this->login(),
            $method === 'GET' && $path === '/signin-oidc' => $this->signinCallback($query, $cookies),
            $method === 'GET' && $path === '/logout' => $this->logout($bypass),
            $method === 'GET' && $path === '/signed-out' => $this->view->message(200, 'Signed out', 'You have signed out.', true),
            $session === null => $method === 'GET' && $path === '/'
                ? Response::redirect('/login')
                : $this->view->message(401, 'Please sign in', 'Your sign-in has expired.', true),
            $method === 'GET' && $path === '/' => $this->home($session, $clientIp),
            $method === 'POST' && $path === '/register' => $this->register($session, $form, $clientIp),
            default => $this->view->message(404, 'Page not found', 'There is nothing at this address.'),
        };
    }

    /** @param array<string,mixed> $session */
    private function home(array $session, ?string $clientIp): Response
    {
        $current = null;
        if ($clientIp !== null && Ip::isPublic($clientIp)) {
            $current = [
                'ip' => $clientIp,
                'family' => Ip::family($clientIp),
                'cidr' => $this->registrar->cidrFor($clientIp),
                'registered' => $this->isRegistered($clientIp),
                'token' => $this->sealer->seal('probe-result', ['sub' => $session['sub'], 'ip' => $clientIp], $this->addressTokenTtl()),
            ];
        }
        $ticket = $this->sealer->seal('probe-ticket', ['sub' => $session['sub']], self::PROBE_TICKET_TTL);

        return $this->view->home($session, $current, $ticket);
    }

    /**
     * @param array<string,mixed> $session
     * @param array<string,mixed> $form
     */
    private function register(array $session, array $form, ?string $clientIp): Response
    {
        if (!is_string($form['csrf'] ?? null) || !hash_equals((string) $session['csrf'], $form['csrf'])) {
            return $this->view->message(400, 'Please try again', 'The form had expired. Go back and press the button again.');
        }

        // The address this request came from, plus any sealed tokens from the initial page load or the
        // single-family probe hosts. Every token is sealed for this user, so the browser cannot invent an address.
        $ips = $clientIp === null ? [] : [$clientIp];
        foreach (array_slice((array) ($form['probe'] ?? []), 0, 4) as $token) {
            $probe = is_string($token) ? $this->sealer->open('probe-result', $token) : null;
            if ($probe !== null && ($probe['sub'] ?? null) === $session['sub'] && is_string($probe['ip'] ?? null)) {
                $normalized = Ip::normalize($probe['ip']);
                if ($normalized !== null) {
                    $ips[] = $normalized;
                }
            }
        }
        $ips = array_values(array_unique($ips));
        usort($ips, static fn (string $a, string $b): int => (int) Ip::isV6($b) <=> (int) Ip::isV6($a));
        if ($ips === []) {
            return $this->view->message(400, 'No address found', 'Your public IP address could not be detected, so nothing was added.');
        }

        $results = [];
        foreach ($ips as $ip) {
            $entry = [
                'ip' => $ip,
                'family' => Ip::family($ip),
                'cidr' => $this->registrar->cidrFor($ip),
                'set' => $this->registrar->setFor($ip)['name'],
            ];
            if (!Ip::isPublic($ip)) {
                $entry['result'] = 'not_public';
            } else {
                try {
                    $entry['result'] = $this->registrar->register($ip);
                } catch (\Throwable $e) {
                    $entry['result'] = 'failed';
                    $entry['error'] = $e->getMessage();
                }
            }
            // The IP set itself records no owner, so this log line is the only trace of who added what.
            error_log(json_encode(['event' => 'tester_ip_register', 'user' => $session['username'], 'sub' => $session['sub']] + $entry));
            $results[] = $entry;
        }

        return $this->view->registered($results);
    }

    private function probePreflight(): Response
    {
        return new Response(204, '', [
            'Access-Control-Allow-Origin' => $this->config->publicUrl,
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
        ]);
    }

    /** @param array<string,mixed> $query */
    private function probe(array $query, ?string $clientIp): Response
    {
        $ticket = $this->sealer->open('probe-ticket', is_string($query['ticket'] ?? null) ? $query['ticket'] : '');
        $cors = ['Access-Control-Allow-Origin' => $this->config->publicUrl, 'Vary' => 'Origin'];
        if ($ticket === null) {
            $response = Response::json(401, ['error' => 'ticket']);
        } elseif ($clientIp === null || !Ip::isPublic($clientIp)) {
            $response = Response::json(400, ['error' => 'address']);
        } else {
            $response = Response::json(200, [
                'ip' => $clientIp,
                'family' => Ip::family($clientIp),
                'cidr' => $this->registrar->cidrFor($clientIp),
                'registered' => $this->isRegistered($clientIp),
                'token' => $this->sealer->seal('probe-result', ['sub' => $ticket['sub'], 'ip' => $clientIp], $this->addressTokenTtl()),
            ]);
        }
        $response->headers += $cors;

        return $response;
    }

    /**
     * An address token sits in the page until the button is pressed, which can be any time before the
     * sign-in ends. A shorter life would drop the second address of a page left open, without a word.
     */
    private function addressTokenTtl(): int
    {
        return $this->config->sessionMinutes * 60;
    }

    private function login(): Response
    {
        $start = $this->oidc->begin();

        return Response::redirect($start['url'])->withCookie(self::OIDC_COOKIE, $this->sealer->seal('oidc', $start['pending'], 600), 600);
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,string> $cookies
     */
    private function signinCallback(array $query, array $cookies): Response
    {
        $str = static fn (string $key): string => is_string($query[$key] ?? null) ? $query[$key] : '';
        // Keycloak's sign-out lands here as well (see Oidc::logoutUrl), with nothing in the query string.
        if ($str('state') === '' && $str('code') === '' && $str('error') === '') {
            return $this->view->message(200, 'Signed out', 'You have signed out.', true)
                ->withCookie(self::OIDC_COOKIE, '', 0)
                ->withCookie(self::SESSION_COOKIE, '', 0);
        }
        $pending = $this->sealer->open('oidc', $cookies[self::OIDC_COOKIE] ?? '');
        if ($pending === null) {
            return $this->view->message(400, 'Please try again', 'The sign-in took too long or was started in another browser.', true)
                ->withCookie(self::OIDC_COOKIE, '', 0);
        }
        try {
            $claims = $this->oidc->complete($pending, $str('state'), $str('error') !== '' ? '' : $str('code'));
        } catch (\RuntimeException $e) {
            return $this->view->message(401, 'Sign-in failed', $e->getMessage(), true)->withCookie(self::OIDC_COOKIE, '', 0);
        }

        $idp = strtolower((string) ($claims['identity_provider'] ?? ''));
        $username = (string) ($claims['idir_username'] ?? '');
        if ($username === '') {
            $username = explode('@', (string) ($claims['preferred_username'] ?? ''))[0];
        }
        $allowed = in_array($idp, $this->config->allowedIdps, true)
            && ($this->config->allowedUsers === [] || in_array(strtolower($username), $this->config->allowedUsers, true));
        if (!$allowed) {
            error_log(json_encode(['event' => 'tester_portal_denied', 'user' => $username, 'idp' => $idp]));

            return $this->view->message(403, 'Not authorized', 'You signed in, but this account may not use the portal. An IDIR account is required.')
                ->withCookie(self::OIDC_COOKIE, '', 0);
        }

        $ttl = $this->config->sessionMinutes * 60;
        $session = [
            'sub' => (string) ($claims['idir_user_guid'] ?? $claims['sub'] ?? ''),
            'username' => strtoupper($username),
            'name' => (string) ($claims['display_name'] ?? $claims['name'] ?? $username),
            'csrf' => bin2hex(random_bytes(16)),
        ];

        return Response::redirect('/')
            ->withCookie(self::OIDC_COOKIE, '', 0)
            ->withCookie(self::SESSION_COOKIE, $this->sealer->seal('session', $session, $ttl), $ttl);
    }

    private function logout(bool $bypass): Response
    {
        return Response::redirect($bypass ? '/signed-out' : $this->oidc->logoutUrl())->withCookie(self::SESSION_COOKIE, '', 0);
    }

    /** Null when AWS could not be asked; the page then just does not say either way. */
    private function isRegistered(string $ip): ?bool
    {
        try {
            return $this->registrar->isRegistered($ip);
        } catch (\Throwable $e) {
            error_log(json_encode(['event' => 'ip_set_read_failed', 'error' => $e->getMessage()]));

            return null;
        }
    }

    /**
     * Local development only: flag on + Development environment + a browser talking straight to this
     * server on localhost. Anything that came through a proxy or load balancer carries X-Forwarded-* /
     * Via / CloudFront headers and is never treated as local, so the bypass cannot be reached remotely.
     *
     * @param array<string,string> $headers
     */
    private function isDevBypass(array $headers): bool
    {
        if (!$this->config->devModeBypassEnabled || !$this->config->isDevelopment()) {
            return false;
        }
        foreach (['x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto', 'forwarded', 'via', 'cloudfront-viewer-address', 'x-amz-cf-id'] as $proxyHeader) {
            if (($headers[$proxyHeader] ?? '') !== '') {
                return false;
            }
        }
        $host = strtolower(preg_replace('/:\d+$/', '', $headers['host'] ?? '') ?? '');

        return $host === 'localhost' || $host === '127.0.0.1';
    }
}
