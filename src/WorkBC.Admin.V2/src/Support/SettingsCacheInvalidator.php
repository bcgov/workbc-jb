<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Support;

use Predis\Client;
use Psr\Log\LoggerInterface;

/**
 * Tells the public job board (WorkBC.Web) that system settings changed.
 *
 * WorkBC.Web keeps its settings in memory and reloads them when the SETTINGS_DT timestamp in the
 * shared distributed cache differs from the one it loaded with. The entry is written in the exact
 * shape Microsoft.Extensions.Caching.StackExchangeRedis uses (a hash with absexp / sldexp / data),
 * with the value being the Newtonsoft JSON of a DateTime encoded as UTF-16LE.
 */
final class SettingsCacheInvalidator
{
    public const CACHE_KEY = 'SETTINGS_DT';
    private const SLIDING_SECONDS = 3600;

    public function __construct(private readonly ?Client $redis, private readonly LoggerInterface $logger)
    {
    }

    public function invalidate(): bool
    {
        if ($this->redis === null) {
            return false;
        }
        try {
            $this->redis->hmset(self::CACHE_KEY, [
                'absexp' => '-1',
                'sldexp' => (string) (self::SLIDING_SECONDS * 10_000_000),
                'data' => self::encodeTimestamp(new \DateTimeImmutable()),
            ]);
            $this->redis->expire(self::CACHE_KEY, self::SLIDING_SECONDS);

            return true;
        } catch (\Throwable $e) {
            // The setting is already saved; the job board will pick it up when its cache entry expires.
            $this->logger->warning('Could not invalidate the cached system settings', ['error' => $e->getMessage()]);

            return false;
        }
    }

    public static function encodeTimestamp(\DateTimeImmutable $when): string
    {
        $json = '"' . $when->format('Y-m-d\TH:i:s.u') . '0' . $when->format('P') . '"';

        return mb_convert_encoding($json, 'UTF-16LE', 'UTF-8');
    }
}
