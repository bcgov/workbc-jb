<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use WorkBC\TesterPortal\App;
use WorkBC\TesterPortal\AwsIpSetStore;
use WorkBC\TesterPortal\Config;
use WorkBC\TesterPortal\DryRunIpSetStore;
use WorkBC\TesterPortal\IpRegistrar;
use WorkBC\TesterPortal\Oidc;
use WorkBC\TesterPortal\Sealer;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = new Config();
$store = $config->wafDryRun
    ? new DryRunIpSetStore()
    : new AwsIpSetStore($config->wafScope, $config->wafRegion, $config->httpTimeout);
$app = new App(
    $config,
    new Sealer($config->appSecret),
    new Oidc($config, new Client(['timeout' => $config->httpTimeout, 'connect_timeout' => 5])),
    new IpRegistrar($config, $store),
);

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
    }
}
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

$app->handle(
    strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
    '/' . trim($path, '/'),
    $headers,
    $_GET,
    $_POST,
    array_filter($_COOKIE, 'is_string'),
    (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
)->send(str_starts_with($config->publicUrl, 'https://'));
