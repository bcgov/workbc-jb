<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Support;

use GuzzleHttp\Client;
use WorkBC\AdminV2\Config\AppConfig;

final class ElasticClient
{
    public function __construct(private readonly AppConfig $config, private readonly Client $http)
    {
    }

    /**
     * Removes a job from the English index (external jobs are never in the French one).
     * A missing document (404) counts as success. Retries once after a pause, like the .NET admin did.
     */
    public function deleteJob(string $jobId, int $retryDelaySeconds = 15): void
    {
        $url = "{$this->config->elasticUrl}/{$this->config->indexEn}/_doc/" . rawurlencode($jobId);
        // The search cluster is inside the network: always a direct, verified connection, never through the forward proxy.
        $options = ['http_errors' => false, 'timeout' => $this->config->httpTimeout, 'connect_timeout' => 10, 'proxy' => '', 'verify' => true];
        if ($this->config->elasticUser !== '') {
            $options['auth'] = [$this->config->elasticUser, $this->config->elasticPassword];
        }

        $lastError = '';
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $status = $this->http->delete($url, $options)->getStatusCode();
                if ($status < 300 || $status === 404) {
                    return;
                }
                $lastError = "HTTP {$status}";
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
            if ($attempt === 1) {
                sleep($retryDelaySeconds);
            }
        }
        throw new \RuntimeException("Could not remove job {$jobId} from the search index: {$lastError}");
    }
}
