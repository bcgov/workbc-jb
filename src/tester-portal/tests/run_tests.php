<?php

declare(strict_types=1);

/**
 * Dependency-free test runner (no AWS, no Keycloak):  php tests/run_tests.php
 */

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as HttpResponse;
use WorkBC\TesterPortal\App;
use WorkBC\TesterPortal\Config;
use WorkBC\TesterPortal\Ip;
use WorkBC\TesterPortal\IpRegistrar;
use WorkBC\TesterPortal\IpSetStore;
use WorkBC\TesterPortal\LockConflictException;
use WorkBC\TesterPortal\Oidc;
use WorkBC\TesterPortal\Response;
use WorkBC\TesterPortal\Sealer;

require dirname(__DIR__) . '/vendor/autoload.php';
ini_set('error_log', '/dev/null'); // the audit lines would drown the results

$passed = 0;
$failed = 0;
$check = static function (string $name, mixed $expected, mixed $actual) use (&$passed, &$failed): void {
    if ($expected === $actual) {
        $passed++;

        return;
    }
    $failed++;
    echo "FAIL {$name}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
};

/** In-memory IP sets that can be told to report a lock conflict on the next N updates. */
final class FakeStore implements IpSetStore
{
    /** @var array<string,list<string>> */
    public array $sets = ['tester_ipv4' => ['198.51.100.7/32'], 'tester_ipv6' => ['2001:db8:4680:0c20:82df:5f1c:8a99:1442/128']];
    public int $conflicts = 0;
    public int $updates = 0;
    public bool $down = false;
    /** @var list<string> */
    public array $descriptions = [];

    public function get(string $name, string $id): array
    {
        if ($this->down) {
            throw new RuntimeException('AWS unreachable');
        }

        return ['addresses' => $this->sets[$name], 'lockToken' => 'lock-' . count($this->sets[$name]), 'description' => 'Tester IP'];
    }

    public function update(string $name, string $id, array $addresses, string $lockToken, string $description): void
    {
        if ($this->conflicts > 0) {
            $this->conflicts--;
            // Somebody else got in first.
            $this->sets[$name][] = $name === 'tester_ipv4' ? '192.0.2.' . (200 + $this->conflicts) . '/32' : '2001:db8:' . $this->conflicts . '::/64';
            throw new LockConflictException('stale lock token');
        }
        $this->updates++;
        $this->descriptions[] = $description;
        $this->sets[$name] = $addresses;
    }
}

// ---- Ip: where the caller's address comes from
$check('cf viewer v4', '203.0.113.9', Ip::fromRequest('cloudfront-viewer-address', ['cloudfront-viewer-address' => '203.0.113.9:46532'], '10.0.0.1'));
$check('cf viewer v6 unbracketed', '2001:db8:85a3::8a2e:370:7334', Ip::fromRequest('cloudfront-viewer-address', ['cloudfront-viewer-address' => '2001:0db8:85a3:0000:0000:8a2e:0370:7334:46532'], '10.0.0.1'));
$check('cf viewer v6 bracketed', '2001:db8::1', Ip::fromRequest('cloudfront-viewer-address', ['cloudfront-viewer-address' => '[2001:db8::1]:443'], '10.0.0.1'));
$check('cf viewer missing', null, Ip::fromRequest('cloudfront-viewer-address', ['x-forwarded-for' => '203.0.113.9'], '10.0.0.1'));
$check('cf viewer non-numeric port', null, Ip::fromRequest('cloudfront-viewer-address', ['cloudfront-viewer-address' => '203.0.113.9:abc'], '10.0.0.1'));
$check('cf viewer garbage', null, Ip::fromRequest('cloudfront-viewer-address', ['cloudfront-viewer-address' => '<script>:1'], '10.0.0.1'));
$check('family v4', 'ipv4', Ip::family('203.0.113.9'));
$check('family v6', 'ipv6', Ip::family('2001:db8::1'));
$check('xff default skips one proxy', '203.0.113.9', Ip::fromRequest('x-forwarded-for', ['x-forwarded-for' => '6.6.6.6, 203.0.113.9, 130.176.1.1'], '10.0.0.1'));
$check('xff:0 takes the last entry', '130.176.1.1', Ip::fromRequest('x-forwarded-for:0', ['x-forwarded-for' => '6.6.6.6, 203.0.113.9, 130.176.1.1'], '10.0.0.1'));
$check('xff:2', '6.6.6.6', Ip::fromRequest('x-forwarded-for:2', ['x-forwarded-for' => '6.6.6.6, 203.0.113.9, 130.176.1.1'], '10.0.0.1'));
$check('xff too short', null, Ip::fromRequest('x-forwarded-for:1', ['x-forwarded-for' => '203.0.113.9'], '10.0.0.1'));
$check('remote addr', '203.0.113.9', Ip::fromRequest('remote-addr', ['x-forwarded-for' => '6.6.6.6'], '203.0.113.9'));
$check('unknown source', null, Ip::fromRequest('x-real-ip', ['x-real-ip' => '203.0.113.9'], '203.0.113.9'));
$check('v4-mapped v6 becomes v4', '203.0.113.9', Ip::normalize('::ffff:203.0.113.9'));

// ---- Ip: public or not, CIDR arithmetic
$check('public v4', true, Ip::isPublic('203.0.113.21'));
$check('private v4', false, Ip::isPublic('10.1.2.3'));
$check('loopback', false, Ip::isPublic('127.0.0.1'));
$check('public v6', true, Ip::isPublic('2001:4860:4860::8888'));
$check('link-local v6', false, Ip::isPublic('fe80::1'));
$check('cidr v4', '203.0.113.21/32', Ip::toCidr('203.0.113.21'));
$check('cidr v6 /64', '2001:db8:4680:c20::/64', Ip::toCidr('2001:db8:4680:c20:82df:5f1c:8a99:1442', 64));
$check('cidr v6 /128', '2001:db8:4680:c20:82df:5f1c:8a99:1442/128', Ip::toCidr('2001:db8:4680:c20:82df:5f1c:8a99:1442', 128));
$check('cidr v6 /56', '2001:db8:4680:c00::/56', Ip::toCidr('2001:db8:4680:c20:82df:5f1c:8a99:1442', 56));
$check('contains same v4', true, Ip::cidrContains('203.0.113.21/32', '203.0.113.21/32'));
$check('contains wider v4', true, Ip::cidrContains('203.0.0.0/16', '203.0.113.21/32'));
$check('contains other v4', false, Ip::cidrContains('203.0.113.22/32', '203.0.113.21/32'));
$check('narrower does not contain wider', false, Ip::cidrContains('203.0.113.21/32', '203.0.0.0/16'));
$check('contains zero-padded v6', true, Ip::cidrContains('2001:db8:4680:0c20:0000:0000:0000:0000/64', '2001:db8:4680:c20::/64'));
$check('/128 does not cover its /64', false, Ip::cidrContains('2001:db8:4680:0c20:82df:5f1c:8a99:1442/128', '2001:db8:4680:c20::/64'));
$check('families never mix', false, Ip::cidrContains('0.0.0.0/0', '2001:db8::/64'));
$check('garbage cidr', false, Ip::cidrContains('not-an-ip/32', '203.0.113.21/32'));

// ---- Sealer
$sealer = new Sealer(str_repeat('s', 40));
$token = $sealer->seal('session', ['sub' => 'abc'], 60);
$check('seal round trip', ['sub' => 'abc'], $sealer->open('session', $token));
$check('other purpose rejected', null, $sealer->open('probe-result', $token));
$check('other secret rejected', null, (new Sealer(str_repeat('t', 40)))->open('session', $token));
$check('tampered rejected', null, $sealer->open('session', substr($token, 0, -2) . (str_ends_with($token, 'AA') ? 'BB' : 'AA')));
$check('expired rejected', null, $sealer->open('session', $sealer->seal('session', ['sub' => 'abc'], -1)));
$check('garbage rejected', null, $sealer->open('session', '!!not base64!!'));
$check('empty rejected', null, $sealer->open('session', ''));

// ---- IpRegistrar
$env = [
    'APP_ENV' => 'Development',
    'PUBLIC_URL' => 'https://dev-acl.workbc.ca',
    'APP_SECRET' => str_repeat('s', 40),
    'KEYCLOAK_CLIENT_ID' => 'tester-portal',
    'WAF_IPV4_SET_ID' => 'id4',
    'WAF_IPV6_SET_ID' => 'id6',
    'IPV4_PROBE_URL' => 'https://dev-acl-v4.workbc.ca',
    'IPV6_PROBE_URL' => 'https://dev-acl-v6.workbc.ca',
];
$config = new Config($env);
$check('config complete', [], $config->missing());
$check('config missing', ['APP_SECRET (32 characters or more)', 'KEYCLOAK_CLIENT_ID', 'WAF_IPV4_SET_ID', 'WAF_IPV6_SET_ID'], (new Config([]))->missing());

$store = new FakeStore();
$registrar = new IpRegistrar($config, $store);
$check('new v4 added', IpRegistrar::ADDED, $registrar->register('203.0.113.21'));
$check('v4 set appended, old entry kept', ['198.51.100.7/32', '203.0.113.21/32'], $store->sets['tester_ipv4']);
$check('description passed back', ['Tester IP'], $store->descriptions);
$check('same v4 again', IpRegistrar::ALREADY_PRESENT, $registrar->register('203.0.113.21'));
$check('no second write', 1, $store->updates);
$check('existing v6 /128 already present', IpRegistrar::ALREADY_PRESENT, $registrar->register('2001:db8:4680:c20:82df:5f1c:8a99:1442'));
$check('new v6 goes to the v6 set as /128', IpRegistrar::ADDED, $registrar->register('2001:db8:4680:c20::beef'));
$check('v6 set', ['2001:db8:4680:0c20:82df:5f1c:8a99:1442/128', '2001:db8:4680:c20::beef/128'], $store->sets['tester_ipv6']);
$check('same v6 /128 again', IpRegistrar::ALREADY_PRESENT, $registrar->register('2001:db8:4680:c20::beef'));
$check('cidr v6 default /128', '2001:db8:4680:c20::beef/128', Ip::toCidr('2001:db8:4680:c20::beef'));
$wide = new IpRegistrar(new Config($env + ['IPV6_PREFIX_LENGTH' => '64']), new FakeStore());
$check('IPV6_PREFIX_LENGTH=64 saves the network', '2001:db8:4680:c20::/64', $wide->cidrFor('2001:db8:4680:c20::beef'));
$check('IPV6_PREFIX_LENGTH=64 first address in a network', IpRegistrar::ADDED, $wide->register('2001:db8:4680:c20::beef'));
$check('IPV6_PREFIX_LENGTH=64 covers every other address in it', IpRegistrar::ALREADY_PRESENT, $wide->register('2001:db8:4680:c20:1:2:3:4'));
$check('isRegistered yes', true, $registrar->isRegistered('198.51.100.7'));
$check('isRegistered no', false, $registrar->isRegistered('198.51.100.8'));

$store->conflicts = 2;
$check('lock conflict retried', IpRegistrar::ADDED, $registrar->register('203.0.113.50'));
$check('entries written meanwhile by others survive', true, in_array('192.0.2.201/32', $store->sets['tester_ipv4'], true) && in_array('192.0.2.200/32', $store->sets['tester_ipv4'], true));
$check('own entry written once', 1, count(array_keys($store->sets['tester_ipv4'], '203.0.113.50/32', true)));
$store->conflicts = 99;
$gaveUp = false;
try {
    $registrar->register('203.0.113.51');
} catch (LockConflictException) {
    $gaveUp = true;
}
$check('gives up after repeated conflicts', true, $gaveUp);
$store->conflicts = 0;

// ---- App
$idToken = static function (array $claims): string {
    $b64 = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

    return $b64(['alg' => 'RS256']) . '.' . $b64($claims) . '.sig';
};
$keycloak = new MockHandler();
$app = new App($config, $sealer, new Oidc($config, new Client(['handler' => HandlerStack::create($keycloak)])), $registrar);
$cf = static fn (string $ip): array => ['host' => 'origin.internal', 'cloudfront-viewer-address' => "{$ip}:50000", 'x-forwarded-for' => "{$ip}, 130.176.1.1"];
$cookie = static function (Response $response, string $name): ?string {
    foreach ($response->cookies as $c) {
        if ($c['name'] === $name) {
            return $c['value'];
        }
    }

    return null;
};
$get = static fn (string $path, array $headers, array $cookies = [], array $query = []): Response => $app->handle('GET', $path, $headers, $query, [], $cookies, '10.0.0.5');
$post = static fn (string $path, array $headers, array $cookies, array $form): Response => $app->handle('POST', $path, $headers, [], $form, $cookies, '10.0.0.5');

$check('health', 200, $get('/health', [])->status);
$check('anonymous home redirects to login', '/login', $get('/', $cf('203.0.113.60'))->headers['Location'] ?? null);
$check('anonymous register refused', 401, $post('/register', $cf('203.0.113.60'), [], ['csrf' => 'x'])->status);
$check('anonymous register writes nothing', false, in_array('203.0.113.60/32', $store->sets['tester_ipv4'], true));

// Sign in
$login = $get('/login', $cf('203.0.113.60'));
$check('login redirects to Keycloak', true, str_starts_with($login->headers['Location'] ?? '', 'https://dev.loginproxy.gov.bc.ca/auth/realms/standard/protocol/openid-connect/auth?'));
parse_str((string) parse_url($login->headers['Location'], PHP_URL_QUERY), $authQuery);
$check('redirect uri uses PUBLIC_URL', 'https://dev-acl.workbc.ca/signin-oidc', $authQuery['redirect_uri']);
$check('idir hint', 'idir', $authQuery['kc_idp_hint']);
$oidcCookie = ['tp_oidc' => (string) $cookie($login, 'tp_oidc')];
$claims = [
    'iss' => 'https://dev.loginproxy.gov.bc.ca/auth/realms/standard',
    'aud' => 'tester-portal',
    'exp' => time() + 300,
    'nonce' => $authQuery['nonce'],
    'identity_provider' => 'idir',
    'idir_username' => 'bkumar',
    'idir_user_guid' => 'ABCDEF0123456789',
    'display_name' => 'Kumar, Bidyashish <b>',
];

$check('callback with wrong state', 401, $get('/signin-oidc', $cf('203.0.113.60'), $oidcCookie, ['state' => 'forged', 'code' => 'c'])->status);
$check('public client sends no client_secret', false, (function () use ($keycloak, $get, $cf, $oidcCookie, $authQuery): bool {
    $keycloak->append(new HttpResponse(400, [], '{}'));
    $get('/signin-oidc', $cf('203.0.113.60'), $oidcCookie, ['state' => $authQuery['state'], 'code' => 'c']);
    parse_str((string) $keycloak->getLastRequest()->getBody(), $sent);

    return array_key_exists('client_secret', $sent) || ($sent['code_verifier'] ?? '') === '';
})());
$check('callback without the pending cookie', 400, $get('/signin-oidc', $cf('203.0.113.60'), [], ['state' => $authQuery['state'], 'code' => 'c'])->status);

$keycloak->append(new HttpResponse(200, [], json_encode(['id_token' => $idToken(['nonce' => 'replayed'] + $claims)])));
$check('callback with wrong nonce', 401, $get('/signin-oidc', $cf('203.0.113.60'), $oidcCookie, ['state' => $authQuery['state'], 'code' => 'c'])->status);

$keycloak->append(new HttpResponse(200, [], json_encode(['id_token' => $idToken(['aud' => 'another-client'] + $claims)])));
$check('callback with a token for another client', 401, $get('/signin-oidc', $cf('203.0.113.60'), $oidcCookie, ['state' => $authQuery['state'], 'code' => 'c'])->status);

$keycloak->append(new HttpResponse(200, [], json_encode(['id_token' => $idToken(['identity_provider' => 'bceidbasic'] + $claims)])));
$denied = $get('/signin-oidc', $cf('203.0.113.60'), $oidcCookie, ['state' => $authQuery['state'], 'code' => 'c']);
$check('non-IDIR account denied', 403, $denied->status);
$check('denied account gets no session', null, $cookie($denied, 'tp_session'));

$keycloak->append(new HttpResponse(400, [], json_encode(['error' => 'invalid_grant'])));
$check('Keycloak rejects the code', 401, $get('/signin-oidc', $cf('203.0.113.60'), $oidcCookie, ['state' => $authQuery['state'], 'code' => 'c'])->status);

$keycloak->append(new HttpResponse(200, [], json_encode(['id_token' => $idToken($claims)])));
$signedIn = $get('/signin-oidc', $cf('203.0.113.60'), $oidcCookie, ['state' => $authQuery['state'], 'code' => 'c']);
$check('IDIR sign-in lands on home', '/', $signedIn->headers['Location'] ?? null);
$sessionCookie = ['tp_session' => (string) $cookie($signedIn, 'tp_session')];
$session = $sealer->open('session', $sessionCookie['tp_session']);
$check('session user', ['ABCDEF0123456789', 'BKUMAR'], [$session['sub'] ?? null, $session['username'] ?? null]);

// Home
$home = $get('/', $cf('203.0.113.60'), $sessionCookie);
$check('home ok', 200, $home->status);
$check('home shows detected address', true, str_contains($home->body, '<code>203.0.113.60</code>') && str_contains($home->body, 'not on the list yet'));
$check('home renders both IPv6 and IPv4 slots', true, str_contains($home->body, 'id="ip-ipv6"') && str_contains($home->body, 'id="ip-ipv4"') && str_contains($home->body, 'IPv6:') && str_contains($home->body, 'IPv4:'));
$check('home on IPv4 probes only IPv6 host', true, str_contains($home->body, '"probes":[{"family":"ipv6","url":"https:\/\/dev-acl-v6.workbc.ca"}]'));
$homeV6 = $get('/', $cf('2001:4860:4860::8844'), $sessionCookie);
$check('home on IPv6 probes only IPv4 host', true, str_contains($homeV6->body, '"probes":[{"family":"ipv4","url":"https:\/\/dev-acl-v4.workbc.ca"}]') && str_contains($homeV6->body, '<code>2001:4860:4860::8844</code> — not on the list yet'));
$check('home with no detected IP probes both hosts', true, str_contains($get('/', ['host' => 'origin.internal'], $sessionCookie)->body, '"probes":[{"family":"ipv6","url":"https:\/\/dev-acl-v6.workbc.ca"},{"family":"ipv4","url":"https:\/\/dev-acl-v4.workbc.ca"}]'));
$check('home escapes the display name', true, str_contains($home->body, 'Kumar, Bidyashish &lt;b&gt;') && !str_contains($home->body, 'Bidyashish <b>'));
$check('home ignores a forged X-Forwarded-For', false, str_contains($get('/', ['x-forwarded-for' => '6.6.6.6, 203.0.113.60, 130.176.1.1'] + $cf('203.0.113.61'), $sessionCookie)->body, '6.6.6.6'));
$check('home CSP allows only the probe hosts', true, str_contains($home->headers['Content-Security-Policy'], 'connect-src https://dev-acl-v4.workbc.ca https://dev-acl-v6.workbc.ca;'));
$check('home for a listed address', true, str_contains($get('/', $cf('198.51.100.7'), $sessionCookie)->body, 'already on the list'));
$store->down = true;
$check('home survives AWS being down', true, str_contains($get('/', $cf('203.0.113.60'), $sessionCookie)->body, 'could not check the list'));
$store->down = false;
$check('home with no detectable address', true, str_contains($get('/', ['host' => 'origin.internal'], $sessionCookie)->body, 'could not be detected'));
$check('unknown path', 404, $get('/nope', $cf('203.0.113.60'), $sessionCookie)->status);

// Register
$check('register without csrf', 400, $post('/register', $cf('203.0.113.60'), $sessionCookie, [])->status);
$check('register with wrong csrf', 400, $post('/register', $cf('203.0.113.60'), $sessionCookie, ['csrf' => 'nope'])->status);
$check('nothing written without csrf', false, in_array('203.0.113.60/32', $store->sets['tester_ipv4'], true));
$done = $post('/register', $cf('203.0.113.60'), $sessionCookie, ['csrf' => $session['csrf']]);
$check('register ok', 200, $done->status);
$check('register wrote the address', true, in_array('203.0.113.60/32', $store->sets['tester_ipv4'], true));
$check('register page says added', true, str_contains($done->body, '<code>203.0.113.60</code> added'));
$check('register again says already', true, str_contains($post('/register', $cf('203.0.113.60'), $sessionCookie, ['csrf' => $session['csrf']])->body, 'was already on the list'));
$check('a posted "ip" field is ignored', false, (function () use ($post, $cf, $sessionCookie, $session, $store): bool {
    $post('/register', $cf('203.0.113.60'), $sessionCookie, ['csrf' => $session['csrf'], 'ip' => '6.6.6.6', 'probe' => ['6.6.6.6']]);

    return in_array('6.6.6.6/32', $store->sets['tester_ipv4'], true);
})());
$check('private address refused', false, (function () use ($post, $cf, $sessionCookie, $session, $store): bool {
    $response = $post('/register', $cf('10.9.8.7'), $sessionCookie, ['csrf' => $session['csrf']]);

    return $response->status === 200 || in_array('10.9.8.7/32', $store->sets['tester_ipv4'], true);
})());
$store->down = true;
$check('register reports an AWS failure', 502, $post('/register', $cf('203.0.113.62'), $sessionCookie, ['csrf' => $session['csrf']])->status);
$store->down = false;

// Probe: the second address family
$preflight = $app->handle('OPTIONS', '/probe', $cf('203.0.113.60'), [], [], [], '10.0.0.5');
$check('probe preflight ok', [204, 'https://dev-acl.workbc.ca', 'GET, OPTIONS'], [$preflight->status, $preflight->headers['Access-Control-Allow-Origin'] ?? null, $preflight->headers['Access-Control-Allow-Methods'] ?? null]);
preg_match('/"ticket":"([^"]+)"/', $home->body, $m);
$ticket = $m[1] ?? '';
$check('probe without ticket', 401, $get('/probe', $cf('2001:4860:4860::8888'))->status);
$check('probe with a session cookie instead of a ticket', 401, $get('/probe', $cf('2001:4860:4860::8888'), [], ['ticket' => $sessionCookie['tp_session']])->status);
$probe = $get('/probe', $cf('2001:4860:4860::8888'), [], ['ticket' => $ticket]);
$probeData = json_decode($probe->body, true);
$check('probe ok', [200, '2001:4860:4860::8888', 'ipv6', '2001:4860:4860::8888/128', false], [$probe->status, $probeData['ip'] ?? null, $probeData['family'] ?? null, $probeData['cidr'] ?? null, $probeData['registered'] ?? null]);
$probeV4 = $get('/probe', $cf('203.0.113.64'), [], ['ticket' => $ticket]);
$probeV4Data = json_decode($probeV4->body, true);
$check('probe v4 ok', [200, '203.0.113.64', 'ipv4', '203.0.113.64/32', false], [$probeV4->status, $probeV4Data['ip'] ?? null, $probeV4Data['family'] ?? null, $probeV4Data['cidr'] ?? null, $probeV4Data['registered'] ?? null]);
$check('probe CORS limited to the portal', 'https://dev-acl.workbc.ca', $probe->headers['Access-Control-Allow-Origin'] ?? null);
$both = $post('/register', $cf('203.0.113.63'), $sessionCookie, ['csrf' => $session['csrf'], 'probe' => [$probeData['token']]]);
$check('register with probe adds both families', true, in_array('203.0.113.63/32', $store->sets['tester_ipv4'], true) && in_array('2001:4860:4860::8888/128', $store->sets['tester_ipv6'], true));
$check('both listed on the result page', true, str_contains($both->body, '203.0.113.63') && str_contains($both->body, '2001:4860:4860::8888') && str_contains($both->body, 'IPv6:') && str_contains($both->body, 'IPv4:'));

// Preserving GET / address if POST /register arrives over the other family
preg_match('/name="probe\[\]" value="([^"]+)"/', $homeV6->body, $homeTokenMatch);
$homeV6Token = $homeTokenMatch[1] ?? '';
$switched = $post('/register', $cf('203.0.113.65'), $sessionCookie, ['csrf' => $session['csrf'], 'probe' => [$homeV6Token]]);
$check('GET / IPv6 preserved when POST /register arrives over IPv4', true, $switched->status === 200 && in_array('2001:4860:4860::8844/128', $store->sets['tester_ipv6'], true) && in_array('203.0.113.65/32', $store->sets['tester_ipv4'], true));
$check('switched result lists both families', true, str_contains($switched->body, '2001:4860:4860::8844') && str_contains($switched->body, '203.0.113.65'));

// The page's own token names the address the POST also arrives from: one entry, not two
preg_match('/name="probe\[\]" value="([^"]+)"/', $get('/', $cf('203.0.113.66'), $sessionCookie)->body, $ownTokenMatch);
$own = $post('/register', $cf('203.0.113.66'), $sessionCookie, ['csrf' => $session['csrf'], 'probe' => [$ownTokenMatch[1] ?? '']]);
$check('own address listed once', [200, 1, 1], [$own->status, substr_count($own->body, '<code>203.0.113.66</code>'), count(array_keys($store->sets['tester_ipv4'], '203.0.113.66/32', true))]);
$check('IPv6 is listed before IPv4', true, strpos($both->body, 'IPv6:') < strpos($both->body, 'IPv4:'));

$otherUser = $sealer->seal('probe-result', ['sub' => 'someone-else', 'ip' => '203.0.113.99'], 300);
$post('/register', $cf('203.0.113.63'), $sessionCookie, ['csrf' => $session['csrf'], 'probe' => [$otherUser]]);
$check("another user's probe result is ignored", false, in_array('203.0.113.99/32', $store->sets['tester_ipv4'], true));

// Sign out, expiry
$back = $get('/signin-oidc', $cf('203.0.113.60'), $sessionCookie);
$check('return from Keycloak sign-out shows signed out', true, $back->status === 200 && str_contains($back->body, 'You have signed out') && $cookie($back, 'tp_session') === '');
$logout = $get('/logout', $cf('203.0.113.60'), $sessionCookie);
$check('logout clears the session and goes to Keycloak', true, $cookie($logout, 'tp_session') === '' && str_contains($logout->headers['Location'] ?? '', '/protocol/openid-connect/logout?post_logout_redirect_uri=' . rawurlencode('https://dev-acl.workbc.ca/signin-oidc')));
$check('expired session redirects to login', '/login', $get('/', $cf('203.0.113.60'), ['tp_session' => $sealer->seal('session', $session, -1)])->headers['Location'] ?? null);

// Allow list of users
$restricted = new Config($env + ['ALLOWED_USERS' => 'jsmith, BKUMAR']);
$check('allow list parsed', ['jsmith', 'bkumar'], $restricted->allowedUsers);

// Origin secret: requests that did not come through CloudFront
$guarded = new App(new Config($env + ['ORIGIN_VERIFY_SECRET' => 'cf-only']), $sealer, new Oidc($config, new Client()), $registrar);
$check('direct-to-origin request refused', 403, $guarded->handle('GET', '/', $cf('203.0.113.60'), [], [], $sessionCookie, '10.0.0.5')->status);
$check('direct-to-origin register refused', 403, $guarded->handle('POST', '/register', $cf('203.0.113.70'), [], ['csrf' => $session['csrf']], $sessionCookie, '10.0.0.5')->status);
$check('direct-to-origin probe preflight refused', 403, $guarded->handle('OPTIONS', '/probe', $cf('203.0.113.70'), [], [], [], '10.0.0.5')->status);
$check('CloudFront request accepted', 200, $guarded->handle('GET', '/', $cf('203.0.113.60') + ['x-origin-verify' => 'cf-only'], [], [], $sessionCookie, '10.0.0.5')->status);
$check('health needs no secret', 200, $guarded->handle('GET', '/health', [], [], [], [], '10.0.0.5')->status);

// Development bypass
$bypassEnv = $env + ['DEV_MODE_BYPASS_ENABLED' => 'true', 'DEV_CLIENT_IP' => '203.0.113.80'];
$bypass = new App(new Config($bypassEnv), $sealer, new Oidc($config, new Client()), $registrar);
$check('bypass on localhost', 200, $bypass->handle('GET', '/', ['host' => 'localhost:8082'], [], [], [], '127.0.0.1')->status);
$check('bypass never through a proxy', 302, $bypass->handle('GET', '/', ['host' => 'localhost:8082', 'x-forwarded-for' => '1.2.3.4'], [], [], [], '127.0.0.1')->status);
$check('bypass never through CloudFront', 302, $bypass->handle('GET', '/', ['host' => 'localhost', 'cloudfront-viewer-address' => '1.2.3.4:5'], [], [], [], '127.0.0.1')->status);
$check('bypass never on a real host name', 302, $bypass->handle('GET', '/', ['host' => 'dev-acl.workbc.ca'], [], [], [], '127.0.0.1')->status);
$production = new App(new Config(['APP_ENV' => 'Production'] + $bypassEnv), $sealer, new Oidc($config, new Client()), $registrar);
$check('bypass never outside Development', 302, $production->handle('GET', '/', ['host' => 'localhost:8082'], [], [], [], '127.0.0.1')->status);

// Half-configured pod
$broken = new App(new Config(['APP_SECRET' => 'short']), $sealer, new Oidc($config, new Client()), $registrar);
$check('misconfigured pod says so', 503, $broken->handle('GET', '/', [], [], [], [], '10.0.0.5')->status);
$check('misconfigured pod still healthy for the LB', 200, $broken->handle('GET', '/health', [], [], [], [], '10.0.0.5')->status);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
