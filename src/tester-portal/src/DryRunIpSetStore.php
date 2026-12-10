<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/** WAF_DRY_RUN=true: nothing is sent to AWS; sets start empty and updates are only logged. */
final class DryRunIpSetStore implements IpSetStore
{
    public function get(string $name, string $id): array
    {
        return ['addresses' => [], 'lockToken' => 'dry-run', 'description' => ''];
    }

    public function update(string $name, string $id, array $addresses, string $lockToken, string $description): void
    {
        error_log(json_encode(['event' => 'dry_run_update_ip_set', 'set' => $name, 'addresses' => $addresses]));
    }
}
