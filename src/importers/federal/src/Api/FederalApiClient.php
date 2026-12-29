<?php

declare(strict_types=1);

namespace WorkBC\FederalJobImporter\Api;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use WorkBC\FederalJobImporter\Config\AppConfig;

/**
 * HTTP / XML client for the Government of Canada Job Bank feed.
 *
 *  Endpoints used (all under {@see AppConfig::$federalXmlRoot}, default
 *  https://www.jobbank.gc.ca/xmlfeed):
 *
 *      GET /en/bc?includevirtual=true   — list every BC + virtual job
 *      GET /en/{jobId}.xml              — full English posting
 *      GET /fr/{jobId}.xml              — full French posting
 *
 * Feature parity with the legacy C# `XmlImportService`:
 *   - Optional outbound proxy (PROXY_*).
 *   - Optional `IgnoreSslErrors` (matches legacy ProxySettings flag).
 *   - `Cookie` header from FEDERAL_AUTH_COOKIE (the IP-whitelisted feed
 *     requires this cookie value).
 *   - Retry once with a configurable backoff if the first request fails
 *     (the C# importer waits 5s and retries — same default here).
 *   - The job index request gets up to six attempts with growing waits,
 *     because a failed index skips the whole run.
 *   - GZip / Deflate decompression.
 *   - Concurrent EN/FR fetches via Guzzle's Pool — equivalent to
 *     `Task.WhenAll(GetWebResponse(en), GetWebResponse(fr))` in C#.
 */
final class FederalApiClient
{
    /** Waits before the 2nd, 3rd, ... attempt at the job index request. */
    private const INDEX_RETRY_WAITS_SECONDS = [5, 15, 30, 60, 120];

    private Client $http;
    private AppConfig $cfg;
    private Logger $log;

    public function __construct(AppConfig $cfg, Logger $logger)
    {
        $this->cfg = $cfg;
        $this->log = $logger;

        $headers = [
            'Accept'          => 'application/xml,text/xml;q=0.9,*/*;q=0.8',
            'Accept-Encoding' => 'gzip, deflate',
            'User-Agent'      => 'WorkBC-FederalImporter/2.0 (+https://www.workbc.ca)',
        ];
        if ($cfg->federalAuthCookie !== '') {
            $headers['Cookie'] = $cfg->federalAuthCookie;
        }

        $clientOptions = [
            'base_uri'        => $cfg->federalXmlRoot . '/',
            'timeout'         => $cfg->httpTimeout,
            'connect_timeout' => max(5, (int) ($cfg->httpTimeout / 3)),
            'headers'         => $headers,
            'http_errors'     => true,
            'decode_content'  => true,
            'handler'         => HandlerStack::create(),

            // jobbank.gc.ca sits behind a FortiWeb that only negotiates P-256 and intermittently
            // drops the 2-segment hybrid-PQ ClientHello that OpenSSL >= 3.5 sends by default.
            // Offering classic groups only (P-256 first, so no HelloRetryRequest) keeps the
            // handshake in a single segment. CURLOPT_SSL_EC_CURVES requires PHP >= 8.2 / libcurl >= 7.73.
            'curl' => [CURLOPT_SSL_EC_CURVES => 'P-256:X25519:P-384'],
        ];

        if ($cfg->proxyUse && $cfg->proxyHost !== '' && $cfg->proxyPort > 0) {
            $clientOptions['proxy'] = [
                'http'  => sprintf('http://%s:%d', $cfg->proxyHost, $cfg->proxyPort),
                'https' => sprintf('http://%s:%d', $cfg->proxyHost, $cfg->proxyPort),
                'no'    => ['localhost', '127.0.0.1'],
            ];
        }

        if ($cfg->proxyIgnoreSslErrors) {
            $clientOptions['verify'] = false;
        }

        $this->http = new Client($clientOptions);
    }

    /**
     * Fetches every job advertised in the configured province (default: BC).
     *
     * @return array<int, array{id:string, fileUpdateDate:string}>
     */
    public function fetchJobIndex(): array
    {
        $path = ltrim($this->cfg->federalProvincePath, '/');
        $url = $path . ($this->cfg->federalIncludeVirtual ? '?includevirtual=true' : '');
        $fullUrl = $this->cfg->federalXmlRoot . '/' . $url;
        $this->log->info("GET {$fullUrl}");

        $body = $this->getIndexBody($url);
        if ($body === null) {
            $this->log->error('Failed to load federal job index');
            return [];
        }

        $doc = $this->loadXml($body);
        if ($doc === null) {
            return [];
        }

        $xpath = new DOMXPath($doc);
        $found = (int) ($xpath->evaluate('string(/SolrResponse/Header/numFound)') ?: '0');
        if ($found <= 0) {
            $this->log->info('Federal feed returned 0 jobs');
            return [];
        }

        $jobs = [];
        foreach ($xpath->query('/SolrResponse/Documents/Document') ?: [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $id = $this->childText($node, 'jobs_id');
            $updated = $this->childText($node, 'file_update_date');
            if ($id === '' || $updated === '') {
                continue;
            }
            $jobs[] = [
                'id'             => $id,
                'fileUpdateDate' => $updated,
            ];
        }

        $this->log->info(count($jobs) . ' federal jobs found in BC or virtual');
        return $jobs;
    }

    /**
     * Fetches the EN + FR XML for a single job.
     *
     * @return array{english:?string, french:?string}
     */
    public function fetchJobXml(string $jobId): array
    {
        $jobId = trim($jobId);
        if ($jobId === '') {
            return ['english' => null, 'french' => null];
        }

        $results = [];
        foreach (['english' => 'en', 'french' => 'fr'] as $key => $lang) {
            $body = $this->getWithRetry($lang . '/' . rawurlencode($jobId) . '.xml');
            // A 502 / HTML error page must not be persisted.
            $results[$key] = ($body !== null && $this->isWellFormedJobXml($body)) ? $body : null;
        }
        return $results;
    }

    /**
     * Reads `display_until` from a single job-posting XML body (used by the
     * importer to decide whether to bother persisting the row).
     */
    public function extractDisplayUntil(string $xml): ?string
    {
        $doc = $this->loadXml($xml);
        if ($doc === null) {
            return null;
        }
        $xpath = new DOMXPath($doc);
        $found = (int) ($xpath->evaluate('string(/SolrResponse/Header/numFound)') ?: '0');
        if ($found !== 1) {
            return null;
        }
        $value = trim((string) ($xpath->evaluate('string(/SolrResponse/Documents/Document/display_until)') ?: ''));
        return $value === '' ? null : $value;
    }

    /**
     * Fetches the job index, retrying with growing waits.
     *
     * Without the index the whole run imports nothing, and Job Bank drops
     * the occasional request (empty reply / connect timeout), so this one
     * request gets far more patience than the per-job fetches.
     */
    private function getIndexBody(string $relativeUrl): ?string
    {
        $attempts = count(self::INDEX_RETRY_WAITS_SECONDS) + 1;
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->http->get($relativeUrl);
                return (string) $response->getBody();
            } catch (GuzzleException $e) {
                if ($attempt >= $attempts) {
                    $this->log->error("HTTP failure for {$relativeUrl} after {$attempts} attempts: " . $e->getMessage());
                    return null;
                }
                $wait = self::INDEX_RETRY_WAITS_SECONDS[$attempt - 1];
                $this->log->warning("Job index request failed (attempt {$attempt} of {$attempts}), retrying in {$wait}s: " . $e->getMessage());
                sleep($wait);
            }
        }
    }

    private function getWithRetry(string $relativeUrl, bool $logBody = true): ?string
    {
        try {
            $response = $this->http->get($relativeUrl);
            return (string) $response->getBody();
        } catch (GuzzleException $first) {
            if ($this->cfg->retryDelayMs > 0) {
                $this->log->info('Retrying after ' . $this->cfg->retryDelayMs . 'ms: ' . $first->getMessage());
                usleep($this->cfg->retryDelayMs * 1000);
            }
            try {
                $response = $this->http->get($relativeUrl);
                return (string) $response->getBody();
            } catch (GuzzleException $second) {
                if ($logBody) {
                    $this->log->error("HTTP failure for {$relativeUrl}: " . $second->getMessage());
                }
                return null;
            }
        }
    }

    private function loadXml(string $body): ?DOMDocument
    {
        if ($body === '') {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = false;
        $loaded = $doc->loadXML($body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $loaded ? $doc : null;
    }

    private function isWellFormedJobXml(string $body): bool
    {
        $doc = $this->loadXml($body);
        if ($doc === null) {
            return false;
        }
        $xpath = new DOMXPath($doc);
        return $xpath->query('/SolrResponse/Documents/Document')->length > 0;
    }

    private function childText(DOMElement $parent, string $name): string
    {
        $children = $parent->getElementsByTagName($name);
        if ($children->length === 0) {
            return '';
        }
        return trim((string) $children->item(0)?->textContent);
    }
}
