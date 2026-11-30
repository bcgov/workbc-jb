<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Services;

use WorkBC\AdminV2\Auth\Roles;
use WorkBC\AdminV2\Config\AppConfig;
use WorkBC\AdminV2\Db\Database;
use WorkBC\AdminV2\Http\HttpException;
use WorkBC\AdminV2\Support\DisplayName;
use WorkBC\AdminV2\Support\GraphClient;

/** Admin accounts – port of AdminUserSearchController / AdminUserManagementController. */
final class AdminUserService
{
    private const COLUMNS = 'a."Id", a."SamAccountName", a."DisplayName", a."AdminLevel", a."Deleted", a."Guid",
        a."DateCreated", a."DateUpdated", a."DateLastLogin", a."DateLocked", a."LockedByAdminUserId",
        l."DisplayName" AS "LockedByDisplayName"';

    public function __construct(
        private readonly Database $db,
        private readonly AppConfig $config,
        private readonly GraphClient $graph,
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function list(int $currentAdminId): array
    {
        $rows = $this->db->select(
            'SELECT ' . self::COLUMNS . ' FROM "AdminUsers" a
               LEFT JOIN "AdminUsers" l ON l."Id" = a."LockedByAdminUserId"
              ORDER BY a."Deleted", a."DisplayName"',
        );

        return array_map(fn (array $row): array => $this->present($row, $currentAdminId), $rows);
    }

    /**
     * Opens an admin account for editing. Takes the edit lock unless another admin holds a fresh one
     * (then the record comes back read-only).
     *
     * @return array<string,mixed>
     */
    public function open(int $id, int $currentAdminId): array
    {
        $row = $this->find($id);
        $lockedByOther = $row['LockedByAdminUserId'] !== null
            && (int) $row['LockedByAdminUserId'] !== $currentAdminId
            && $this->lockIsFresh($row['DateLocked']);
        if (!$lockedByOther && !$row['Deleted'] && (int) ($row['LockedByAdminUserId'] ?? 0) !== $currentAdminId) {
            $this->db->execute(
                'UPDATE "AdminUsers" SET "LockedByAdminUserId" = :admin, "DateLocked" = :now WHERE "Id" = :id',
                ['admin' => $currentAdminId, 'now' => Database::now(), 'id' => $id],
            );
            $row = $this->find($id);
        }

        return $this->present($row, $currentAdminId) + ['readOnly' => $lockedByOther || (bool) $row['Deleted']];
    }

    /** @param array{samAccountName:string, displayName:string, guid:string, adminLevel:int} $input */
    public function create(array $input, int $currentAdminId): int
    {
        $sam = strtoupper(trim($input['samAccountName']));
        $displayName = trim($input['displayName']);
        $errors = [];
        if ($sam === '') {
            $errors['samAccountName'] = 'IDIR username is required';
        } elseif (mb_strlen($sam) > 20) {
            $errors['samAccountName'] = 'IDIR username cannot be longer than 20 characters';
        } elseif ($this->samExists($sam)) {
            $errors['samAccountName'] = 'User already exists';
        }
        if ($displayName === '' || trim($input['guid']) === '') {
            $errors['displayName'] = 'Look up the IDIR username before saving';
        }
        if (Roles::fromLevel($input['adminLevel']) === null) {
            $errors['adminLevel'] = 'Select an account type';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $now = Database::now();

        return (int) $this->db->value(
            'INSERT INTO "AdminUsers" ("AdminLevel", "DisplayName", "Guid", "SamAccountName", "GivenName", "Surname",
                                       "ModifiedByAdminUserId", "DateUpdated", "DateCreated", "Deleted")
             VALUES (:level, :display, :guid, :sam, :given, :surname, :admin, :now, :now, false)
             RETURNING "Id"',
            [
                'level' => $input['adminLevel'],
                'display' => mb_substr($displayName, 0, 60),
                'guid' => mb_substr(strtoupper(str_replace('-', '', trim($input['guid']))), 0, 40),
                'sam' => $sam,
                'given' => DisplayName::givenName($displayName),
                'surname' => DisplayName::surname($displayName),
                'admin' => $currentAdminId,
                'now' => $now,
            ],
        );
    }

    /** Only the account type can be changed. Saving releases the edit lock. */
    public function update(int $id, int $adminLevel, int $currentAdminId): void
    {
        $row = $this->find($id);
        if (Roles::fromLevel($adminLevel) === null) {
            throw HttpException::validation(['adminLevel' => 'Select an account type']);
        }
        $this->assertEditable($row, $currentAdminId);
        $this->db->execute(
            'UPDATE "AdminUsers" SET "AdminLevel" = :level, "DateUpdated" = :now, "ModifiedByAdminUserId" = :admin,
                    "DateLocked" = NULL, "LockedByAdminUserId" = NULL WHERE "Id" = :id',
            ['level' => $adminLevel, 'now' => Database::now(), 'admin' => $currentAdminId, 'id' => $id],
        );
    }

    public function delete(int $id, int $currentAdminId): void
    {
        $row = $this->find($id);
        if ($id === $currentAdminId) {
            throw new HttpException(409, 'You cannot delete your own account.');
        }
        $this->assertEditable($row, $currentAdminId);
        $this->db->execute(
            'UPDATE "AdminUsers" SET "Deleted" = true, "ModifiedByAdminUserId" = :admin, "DateUpdated" = :now,
                    "LockedByAdminUserId" = NULL, "DateLocked" = NULL WHERE "Id" = :id',
            ['admin' => $currentAdminId, 'now' => Database::now(), 'id' => $id],
        );
    }

    /** Force-unlock from the list (any super admin can clear someone else's lock). */
    public function unlock(int $id, int $currentAdminId): void
    {
        $this->db->execute(
            'UPDATE "AdminUsers" SET "DateLocked" = NULL, "LockedByAdminUserId" = NULL, "DateUpdated" = :now,
                    "ModifiedByAdminUserId" = :admin WHERE "Id" = :id',
            ['now' => Database::now(), 'admin' => $currentAdminId, 'id' => $id],
        );
    }

    /** Leaving the edit screen without saving: drop the lock if it is ours. */
    public function release(int $id, int $currentAdminId): void
    {
        $this->db->execute(
            'UPDATE "AdminUsers" SET "DateLocked" = NULL, "LockedByAdminUserId" = NULL
              WHERE "Id" = :id AND "LockedByAdminUserId" = :admin',
            ['id' => $id, 'admin' => $currentAdminId],
        );
    }

    /**
     * Resolves an IDIR username to its GUID and display name through Microsoft Graph.
     *
     * @return array{guid:string, samAccountName:string, displayName:string}
     */
    public function lookupIdir(string $username, bool $devBypass): array
    {
        $username = trim($username);
        if ($username === '' || !preg_match('/^[A-Za-z0-9._\-]{1,20}$/', $username)) {
            throw new HttpException(404, 'The IDIR entered is invalid. Please enter a valid Azure AD IDIR.');
        }
        if ($devBypass) {
            return [
                'guid' => DisplayName::fakeGuid($username),
                'samAccountName' => $username,
                'displayName' => 'XT:' . strtoupper($username) . ' AEST:EX',
            ];
        }

        $user = $this->graph->findIdirUser($username);
        if ($user === null) {
            throw new HttpException(404, 'The IDIR entered is invalid. Please enter a valid Azure AD IDIR.');
        }
        if ($this->samExists(strtoupper(trim($user['samAccountName'])))) {
            throw new HttpException(409, 'This IDIR username already exists.');
        }

        return $user;
    }

    private function samExists(string $upperSam): bool
    {
        return $this->db->value(
            'SELECT 1 FROM "AdminUsers" WHERE UPPER("SamAccountName") = :sam AND "Deleted" = false LIMIT 1',
            ['sam' => $upperSam],
        ) !== null;
    }

    /** @return array<string,mixed> */
    private function find(int $id): array
    {
        $row = $this->db->first(
            'SELECT ' . self::COLUMNS . ' FROM "AdminUsers" a
               LEFT JOIN "AdminUsers" l ON l."Id" = a."LockedByAdminUserId" WHERE a."Id" = :id',
            ['id' => $id],
        );
        if ($row === null) {
            throw HttpException::notFound('Admin account not found');
        }

        return $row;
    }

    /** @param array<string,mixed> $row */
    private function assertEditable(array $row, int $currentAdminId): void
    {
        if ($row['Deleted']) {
            throw new HttpException(409, 'This admin account has been deleted.');
        }
        if ($row['LockedByAdminUserId'] !== null
            && (int) $row['LockedByAdminUserId'] !== $currentAdminId
            && $this->lockIsFresh($row['DateLocked'])) {
            throw new HttpException(423, 'This user is locked by another administrator.');
        }
    }

    private function lockIsFresh(mixed $dateLocked): bool
    {
        return $dateLocked !== null && strtotime((string) $dateLocked) > time() - $this->config->adminLockHours * 3600;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function present(array $row, int $currentAdminId): array
    {
        $locked = $row['DateLocked'] !== null && $row['LockedByAdminUserId'] !== null;

        return [
            'id' => (int) $row['Id'],
            'samAccountName' => (string) ($row['SamAccountName'] ?? ''),
            'displayName' => (string) ($row['DisplayName'] ?? ''),
            'guid' => (string) ($row['Guid'] ?? ''),
            'adminLevel' => (int) $row['AdminLevel'],
            'adminLevelLabel' => Roles::LABELS[(int) $row['AdminLevel']] ?? 'Unknown',
            'deleted' => (bool) $row['Deleted'],
            'dateCreated' => $row['DateCreated'],
            'dateUpdated' => $row['DateUpdated'],
            'dateLastLogin' => $row['DateLastLogin'],
            'lock' => !$locked ? null : [
                'dateLocked' => $row['DateLocked'],
                'lockedBy' => $row['LockedByDisplayName'] ?? 'unknown admin user',
                'byCurrentAdmin' => (int) $row['LockedByAdminUserId'] === $currentAdminId,
                // Same admin, lock still fresh → "continue editing" instead of "unlock".
                'continueEditing' => (int) $row['LockedByAdminUserId'] === $currentAdminId && $this->lockIsFresh($row['DateLocked']),
            ],
        ];
    }
}
