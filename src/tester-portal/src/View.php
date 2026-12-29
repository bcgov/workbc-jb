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
     * @param array{ip:string,family:'ipv4'|'ipv6',cidr:string,registered:?bool,token:string}|null $current the address this request arrived from
     */
    public function home(array $session, ?array $current, string $probeTicket): Response
    {
        $ipv6Row = $current !== null && $current['family'] === 'ipv6'
            ? $this->addressLine('IPv6', $current['ip'], $current['cidr'], $current['registered'])
            : $this->missingLine('IPv6');
        $ipv4Row = $current !== null && $current['family'] === 'ipv4'
            ? $this->addressLine('IPv4', $current['ip'], $current['cidr'], $current['registered'])
            : $this->missingLine('IPv4');
        $problem = $current === null
            ? '<p id="ip-problem" class="error">Your public IP address could not be detected on this connection. Please report this to the WorkBC development team.</p>'
            : '';
        $currentTokenInput = $current === null
            ? ''
            : '<input type="hidden" name="probe[]" value="' . $this->e($current['token']) . '">';

        $probeOrigins = array_values(array_filter([$this->config->ipv4ProbeUrl, $this->config->ipv6ProbeUrl]));
        $probesToRun = [];
        if ($this->config->ipv6ProbeUrl !== '' && ($current === null || $current['family'] !== 'ipv6')) {
            $probesToRun[] = ['family' => 'ipv6', 'url' => $this->config->ipv6ProbeUrl];
        }
        if ($this->config->ipv4ProbeUrl !== '' && ($current === null || $current['family'] !== 'ipv4')) {
            $probesToRun[] = ['family' => 'ipv4', 'url' => $this->config->ipv4ProbeUrl];
        }
        $probeJson = json_encode(
            [
                'probes' => $probesToRun,
                'ticket' => $probeTicket,
                'knownFamily' => $current['family'] ?? null,
            ],
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );

        $body = <<<HTML
            <p>Signed in as <strong>{$this->e($session['name'])}</strong> ({$this->e($session['username'])}). <a href="/logout">Sign out</a></p>
            <p>The WorkBC Test site is only accessible from approved IP addresses. Click the button below to add your current IP address.</p>
            <h2>Your public IP addresses</h2>
            {$problem}
            <ul id="addresses" class="ip-list" aria-live="polite">
                <li id="ip-ipv6">{$ipv6Row}</li>
                <li id="ip-ipv4">{$ipv4Row}</li>
            </ul>
            <p id="probing" hidden>Checking for a second address (IPv4 / IPv6)…</p>
            <form method="post" action="/register" id="register">
                <input type="hidden" name="csrf" value="{$this->e($session['csrf'])}">
                {$currentTokenInput}
                <button type="submit" id="submit-btn">Add my IP address</button>
            </form>
            <script nonce="%NONCE%">
            (function () {
                var cfg = {$probeJson};
                if (!cfg.probes.length || !window.fetch || !window.AbortController) { return; }
                var form = document.getElementById('register');
                var button = document.getElementById('submit-btn');
                var note = document.getElementById('probing');
                var problem = document.getElementById('ip-problem');
                var detected = {};
                if (cfg.knownFamily) { detected[cfg.knownFamily] = true; }
                var count = cfg.knownFamily ? 1 : 0;

                function labelFor(family) {
                    return family === 'ipv6' ? 'IPv6' : 'IPv4';
                }

                function setRowStatus(family, text) {
                    var row = document.getElementById('ip-' + family);
                    if (!row) { return; }
                    row.textContent = '';
                    var strong = document.createElement('strong');
                    strong.className = 'ip-label';
                    strong.textContent = labelFor(family) + ':';
                    row.appendChild(strong);
                    row.appendChild(document.createTextNode(' '));
                    var span = document.createElement('span');
                    span.className = 'muted';
                    span.textContent = text;
                    row.appendChild(span);
                }

                function renderAddress(data) {
                    var family = data.family === 'ipv6' ? 'ipv6' : 'ipv4';
                    var row = document.getElementById('ip-' + family);
                    if (!row) { return; }
                    row.textContent = '';
                    var strong = document.createElement('strong');
                    strong.className = 'ip-label';
                    strong.textContent = labelFor(family) + ':';
                    row.appendChild(strong);
                    row.appendChild(document.createTextNode(' '));
                    var code = document.createElement('code');
                    code.textContent = data.ip;
                    row.appendChild(code);
                    if (typeof data.cidr === 'string' && !data.cidr.endsWith('/32') && !data.cidr.endsWith('/128')) {
                        row.appendChild(document.createTextNode(' '));
                        var net = document.createElement('span');
                        net.className = 'muted';
                        net.textContent = '(saved as ' + data.cidr + ')';
                        row.appendChild(net);
                    }
                    row.appendChild(document.createTextNode(' — '));
                    if (data.registered === true) {
                        var ok = document.createElement('span');
                        ok.className = 'ok';
                        ok.textContent = 'already on the list';
                        row.appendChild(ok);
                    } else if (data.registered === false) {
                        row.appendChild(document.createTextNode('not on the list yet'));
                    } else {
                        var unknown = document.createElement('span');
                        unknown.className = 'muted';
                        unknown.textContent = 'could not check the list';
                        row.appendChild(unknown);
                    }
                }

                note.hidden = false;
                button.disabled = true;
                button.textContent = 'Checking IP addresses…';
                var pending = cfg.probes.length;
                function finish() {
                    if (--pending > 0) { return; }
                    note.hidden = true;
                    button.disabled = false;
                    button.textContent = count > 1 ? 'Add my IP addresses' : 'Add my IP address';
                }

                cfg.probes.forEach(function (probe) {
                    setRowStatus(probe.family, 'Detecting…');
                    var abort = new AbortController();
                    var timer = setTimeout(function () { abort.abort(); }, 6000);
                    fetch(probe.url + '/probe?ticket=' + encodeURIComponent(cfg.ticket), { cache: 'no-store', signal: abort.signal })
                        .then(function (r) { return r.ok ? r.json() : null; })
                        .then(function (data) {
                            var family = data && (data.family === 'ipv6' || data.family === 'ipv4')
                                ? data.family
                                : (data && typeof data.ip === 'string' && data.ip.indexOf(':') !== -1 ? 'ipv6' : 'ipv4');
                            if (!data || !data.ip || !data.token || detected[family]) {
                                if (!detected[probe.family]) {
                                    setRowStatus(probe.family, 'Not detected');
                                }
                                return;
                            }
                            detected[family] = true;
                            count++;
                            renderAddress({ ip: data.ip, family: family, cidr: data.cidr, registered: data.registered });
                            if (problem) { problem.hidden = true; }
                            var input = document.createElement('input');
                            input.type = 'hidden';
                            input.name = 'probe[]';
                            input.value = data.token;
                            form.appendChild(input);
                            if (family !== probe.family && !detected[probe.family]) {
                                setRowStatus(probe.family, 'Not detected');
                            }
                        })
                        .catch(function () {
                            if (!detected[probe.family]) {
                                setRowStatus(probe.family, 'Not detected');
                            }
                        })
                        .then(function () {
                            clearTimeout(timer);
                            finish();
                        });
                });
            })();
            </script>
            HTML;

        return $this->page('Add my IP address', $body, 200, $probeOrigins);
    }

    /** @param list<array{ip:string,family?:string,cidr:string,set:string,result:string}> $results */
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
            $label = ($r['family'] ?? Ip::family($r['ip'])) === 'ipv6' ? 'IPv6' : 'IPv4';
            $network = str_ends_with($r['cidr'], '/32') || str_ends_with($r['cidr'], '/128')
                ? ''
                : ' <span class="muted">(saved as ' . $this->e($r['cidr']) . ')</span>';
            $items .= "<li class=\"{$class}\"><strong class=\"ip-label\">{$label}:</strong> <code>{$this->e($r['ip'])}</code> {$text}{$network}</li>";
        }
        $summary = $failed
            ? '<p class="error">Something went wrong with at least one address. Please try again, and if it keeps failing report it to the WorkBC development team.</p>'
            : '<p>All set. It can take a minute or two before the test sites let you in. If a site still shows the “offline” page after that, reload it.</p>';
        $body = "<h2>Result</h2><ul class=\"ip-list\">{$items}</ul>{$summary}<p><a href=\"/\">Back</a> · <a href=\"/logout\">Sign out</a></p>";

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
                .ip-list { list-style: none; padding-left: 0; }
                .ip-list li { margin: 8px 0; }
                .ip-label { display: inline-block; min-width: 48px; }
                code { font-size: 1.05rem; background: #f2f2f2; padding: 2px 6px; border-radius: 3px; }
                button { font: inherit; font-weight: 700; color: #fff; background: #003366; border: 0; border-radius: 4px; padding: 12px 28px; cursor: pointer; }
                button:hover, button:focus { background: #1a5a96; }
                button:disabled { opacity: .65; cursor: wait; }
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

    private function addressLine(string $label, string $ip, string $cidr, ?bool $registered): string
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

        return '<strong class="ip-label">' . $this->e($label) . ':</strong> <code>' . $this->e($ip) . '</code>' . $network . $state;
    }

    private function missingLine(string $label): string
    {
        return '<strong class="ip-label">' . $this->e($label) . ':</strong> <span class="muted">Not detected</span>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
