<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Auth;

/** Same three levels as WorkBC.Admin (AdminUsers.AdminLevel: 1 = Reporting, 2 = Admin, 3 = SuperAdmin). */
final class Roles
{
    public const REPORTING = 'Reporting';
    public const ADMIN = 'Admin';
    public const SUPER_ADMIN = 'SuperAdmin';

    public const LEVELS = [1 => self::REPORTING, 2 => self::ADMIN, 3 => self::SUPER_ADMIN];

    public const LABELS = [1 => 'Reporting', 2 => 'Regular administrator', 3 => 'Super administrator'];

    public static function fromLevel(int $level): ?string
    {
        return self::LEVELS[$level] ?? null;
    }

    public static function level(string $role): int
    {
        return (int) array_search($role, self::LEVELS, true);
    }

    /** True when $role is at least $minRole (SuperAdmin ⊃ Admin ⊃ Reporting). */
    public static function satisfies(string $role, string $minRole): bool
    {
        return self::level($role) >= self::level($minRole) && self::level($role) > 0;
    }
}
