<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/** Adds an address to the tester IP set of its family (IPv4 → tester_ipv4, IPv6 → tester_ipv6). */
final class IpRegistrar
{
    public const ADDED = 'added';
    public const ALREADY_PRESENT = 'already_present';

    private const MAX_ATTEMPTS = 5;

    public function __construct(private readonly Config $config, private readonly IpSetStore $store)
    {
    }

    /** The IP set entry this address would be stored as. */
    public function cidrFor(string $ip): string
    {
        return Ip::toCidr($ip, $this->config->ipv6PrefixLength);
    }

    /** @return array{name:string,id:string} */
    public function setFor(string $ip): array
    {
        return Ip::isV6($ip)
            ? ['name' => $this->config->ipv6SetName, 'id' => $this->config->ipv6SetId]
            : ['name' => $this->config->ipv4SetName, 'id' => $this->config->ipv4SetId];
    }

    public function isRegistered(string $ip): bool
    {
        $set = $this->setFor($ip);

        return $this->covered($this->store->get($set['name'], $set['id'])['addresses'], $this->cidrFor($ip));
    }

    /**
     * Appends the address unless an existing entry already covers it. The WAF API replaces the whole
     * list under an optimistic lock, so two people registering at the same moment collide; the loser
     * re-reads the list and tries again.
     *
     * @return self::ADDED|self::ALREADY_PRESENT
     */
    public function register(string $ip): string
    {
        $set = $this->setFor($ip);
        $cidr = $this->cidrFor($ip);
        for ($attempt = 1; ; $attempt++) {
            $current = $this->store->get($set['name'], $set['id']);
            if ($this->covered($current['addresses'], $cidr)) {
                return self::ALREADY_PRESENT;
            }
            try {
                $this->store->update($set['name'], $set['id'], [...$current['addresses'], $cidr], $current['lockToken'], $current['description']);

                return self::ADDED;
            } catch (LockConflictException $e) {
                if ($attempt >= self::MAX_ATTEMPTS) {
                    throw $e;
                }
                usleep(random_int(50_000, 250_000) * $attempt);
            }
        }
    }

    /** @param list<string> $addresses */
    private function covered(array $addresses, string $cidr): bool
    {
        foreach ($addresses as $existing) {
            if (Ip::cidrContains($existing, $cidr)) {
                return true;
            }
        }

        return false;
    }
}
