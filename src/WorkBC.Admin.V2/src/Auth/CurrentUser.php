<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Auth;

final class CurrentUser
{
    public function __construct(
        public readonly int $id,
        public readonly string $role,
        public readonly string $givenName,
        public readonly string $username,
        public readonly bool $isDevBypass = false,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'givenName' => $this->givenName,
            'username' => $this->username,
            'isDevBypass' => $this->isDevBypass,
        ];
    }
}
