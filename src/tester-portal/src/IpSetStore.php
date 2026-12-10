<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/** One WAF IP set, read and written whole (that is the only way the WAF API offers). */
interface IpSetStore
{
    /** @return array{addresses:list<string>,lockToken:string,description:string} */
    public function get(string $name, string $id): array;

    /**
     * Replaces the set's addresses.
     *
     * @param list<string> $addresses
     * @throws LockConflictException when the set changed since $lockToken was read
     */
    public function update(string $name, string $id, array $addresses, string $lockToken, string $description): void;
}
