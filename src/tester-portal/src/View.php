<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/** The portal's few HTML pages. Styles and script are inline and allowed by a per-response CSP nonce. */
final class View
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array{name:string,username:string,csrf:string} $session
     * @param array{ip:string,cidr:string,registered:?bool}|null $current the address this request arrived from
     */
    public function home(array $session, ?array $current, string $probeTicket): Response
    {
        $rows = $current === null
            ? ''
            : '<li>' . $this->addressLine($current['ip'], $current['cidr'], $current['registered']) . '</li>';
        $problem = $current === null
            ? '<p class="error">Your public IP address could not be detected on this connection. Please report this to the WorkBC development team.</p>'
            : '';
        $probes = array_values(array_filter([$this->config->ipv4ProbeUrl, $this->config->ipv6ProbeUrl]));
        $probeJson = json_encode(
            ['urls' => $probes, 'ticket' => $probeTicket, 'known' => $current['ip'] ?? null],
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );

        $body = <<<HTML
            <p>Signed in as <strong>{$this->e($session['name'])}</strong> ({$this->e($session['username'])}). <a href="/logout">Sign out</a></p>
            <p>The WorkBC Test site is only accessible from approved IP addresses. Click the button below to add your current IP address.</p>
            <h2>Your public IP address</h2>
            {$problem}
            <ul id="addresses">{$rows}</ul>
            <p id="probing" hidden>Checking for a second address (IPv4 / IPv6)…</p>
            <form method="post" action="/register" id="register">
                <input type="hidden" name="csrf" value="{$this->e($session['csrf'])}">
                <button type="submit">Add my IP address</button>
            </form>
            <script nonce="%NONCE%">
            (function () {
                var cfg = {$probeJson};
                if (!cfg.urls.length) { return; }
                var list = document.getElementById('addresses');
                var form = document.getElementById('register');
                var note = document.getElementById('probing');
                var seen = {};
                if (cfg.known) { seen[cfg.known] = true; }
                note.hidden = false;
                var pending = cfg.urls.length;
                function done() { if (--pending === 0) { note.hidden = true; } }
                cfg.urls.forEach(function (url) {
                    var abort = new AbortController();
                    var timer = setTimeout(function () { abort.abort(); }, 6000);
                    fetch(url + '/probe?ticket=' + encodeURIComponent(cfg.ticket), { cache: 'no-store', signal: abort.signal })
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (data) {
                            if (!data || !data.ip || !data.token || seen[data.ip]) { return; }
                            seen[data.ip] = true;
                            var item = document.createElement('li');
                            var code = document.createElement('code');
                            code.textContent = data.ip;
                            item.appendChild(code);
                            item.appendChild(document.createTextNode(data.registered === true ? ' — already on the list'
                                : data.registered === false ? ' — not on the list yet' : ''));
                            list.appendChild(item);
                            var input = document.createElement('input');
                            input.type = 'hidden';
                            input.name = 'probe[]';
                            input.value = data.token;
                            form.appendChild(input);
                            form.querySelector('button').textContent = 'Add my IP addresses';
                        })
                        .catch(function () { /* this device has no address of that family */ })
                        .then(function () { clearTimeout(timer); done(); });
                });
            })();
            </script>
            HTML;

        return $this->page('Add my IP address', $body, 200, $probes);
    }

    /** @param list<array{ip:string,cidr:string,set:string,result:string}> $results */
    public function registered(array $results): Response
    {
        $items = '';
        $failed = false;
        foreach ($results as $r) {
            [$class, $text] = match ($r['result']) {
                IpRegistrar::ADDED => ['ok', 'added'],
                IpRegistrar::ALREADY_PRESENT => ['ok', 'was already on the list'],
                'not_public' => ['error', 'is not a public address, so it was not added'],
                default => ['error', 'could not be added'],
            };
            $failed = $failed || $class === 'error';
            $items .= "<li class=\"{$class}\"><code>{$this->e($r['ip'])}</code> {$text}</li>";
        }
        $summary = $failed
            ? '<p class="error">Something went wrong with at least one address. Please try again, and if it keeps failing report it to the WorkBC development team.</p>'
            : '<p>All set. It can take a minute or two before the test sites let you in. If a site still shows the “offline” page after that, reload it.</p>';
        $body = "<h2>Result</h2><ul>{$items}</ul>{$summary}<p><a href=\"/\">Back</a> · <a href=\"/logout\">Sign out</a></p>";

        return $this->page('Add my IP address', $body, $failed ? 502 : 200);
    }

    public function message(int $status, string $heading, string $text, bool $signInLink = false): Response
    {
        $link = $signInLink ? '<p><a href="/login">Sign in with IDIR</a></p>' : '';

        return $this->page($heading, "<p>{$this->e($text)}</p>{$link}", $status);
    }

    /** @param list<string> $connectOrigins origins the page script may call (the IP probe hosts) */
    private function page(string $title, string $body, int $status, array $connectOrigins = []): Response
    {
        $nonce = base64_encode(random_bytes(16));
        $banner = strcasecmp($this->config->appEnv, 'Production') === 0
            ? ''
            : '<span class="env">' . $this->e($this->config->appEnv) . '</span>';
        $html = <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex">
            <title>{$this->e($title)} – WorkBC tester access</title>
            <style nonce="{$nonce}">
                body { margin: 0; font-family: "BC Sans", "Noto Sans", Verdana, Arial, sans-serif; color: #2d2d2d; background: #f2f2f2; line-height: 1.5; }
                header { background: #003366; color: #fff; padding: 16px 24px; border-bottom: 3px solid #fcba19; font-size: 1.15rem; font-weight: 700; }
                .env { margin-left: 12px; padding: 2px 8px; border-radius: 3px; background: #fcba19; color: #2d2d2d; font-size: .8rem; }
                main { max-width: 640px; margin: 32px auto; padding: 24px 32px; background: #fff; border-radius: 4px; box-shadow: 0 1px 3px rgba(0, 0, 0, .15); }
                h1 { font-size: 1.5rem; margin-top: 0; }
                h2 { font-size: 1.1rem; margin-bottom: 4px; }
                ul { padding-left: 20px; }
                code { font-size: 1.05rem; background: #f2f2f2; padding: 2px 6px; border-radius: 3px; }
                button { font: inherit; font-weight: 700; color: #fff; background: #003366; border: 0; border-radius: 4px; padding: 12px 28px; cursor: pointer; }
                button:hover, button:focus { background: #1a5a96; }
                a { color: #1a5a96; }
                .error { color: #a12622; }
                .ok { color: #2e8540; }
                .muted { color: #606060; }
            </style>
            </head>
            <body>
            <header>WorkBC tester access{$banner}</header>
            <main>
            <h1>{$this->e($title)}</h1>
            {$body}
            </main>
            </body>
            </html>
            HTML;
        $connect = $connectOrigins === [] ? "'none'" : implode(' ', $connectOrigins);

        return new Response($status, str_replace('%NONCE%', $nonce, $html), [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; "
                . "connect-src {$connect}; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
            'X-Frame-Options' => 'DENY',
        ]);
    }

    private function addressLine(string $ip, string $cidr, ?bool $registered): string
    {
        $state = match ($registered) {
            true => ' — <span class="ok">already on the list</span>',
            false => ' — not on the list yet',
            null => ' — <span class="muted">could not check the list</span>',
        };
        // An IPv6 address is stored as its whole network, so say so rather than surprise anyone reading the IP set.
        $network = str_ends_with($cidr, '/32') || str_ends_with($cidr, '/128')
            ? ''
            : ' <span class="muted">(saved as ' . $this->e($cidr) . ')</span>';

        return '<code>' . $this->e($ip) . '</code>' . $network . $state;
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
