<?php

declare(strict_types=1);

namespace WorkBC\Admin\Services;

use WorkBC\Admin\Config\AppConfig;
use WorkBC\Admin\Db\Database;
use WorkBC\Admin\Http\HttpException;
use WorkBC\Admin\Support\DisplayName;
use WorkBC\Admin\Support\IdentityPasswordHasher;

/**
 * Job seeker accounts – port of JobSeekers/UserSearchController, UserManagementController and
 * JobSeekerAdminRepository (change log, event log and version history rules included).
 */
final class JobSeekerService
{
    public const STATUS_ACTIVE = 1;
    public const STATUS_DEACTIVATED = 3;
    public const STATUS_PENDING = 4;
    public const STATUS_DELETED = 99;

    /** Enum names, as written to the change log by the .NET admin. */
    public const STATUS_NAMES = [0 => 'InvalidStatusZero', 1 => 'Active', 3 => 'Deactivated', 4 => 'Pending', 99 => 'Deleted'];

    private const EVENT_REGISTER = 2;
    private const EVENT_CONFIRM_EMAIL = 3;
    private const EVENT_ADMIN_DEACTIVATE = 4;
    private const EVENT_ADMIN_ACTIVATE = 5;
    private const EVENT_DELETE_ACCOUNT = 6;

    /** Flag column => change-log label. */
    public const FLAGS = [
        'IsApprentice' => 'Apprentice edited',
        'IsIndigenousPerson' => 'Indigenous person edited',
        'IsMatureWorker' => 'Mature edited',
        'IsNewImmigrant' => 'Newcomer to B.C. edited',
        'IsPersonWithDisability' => 'Person with a disability edited',
        'IsStudent' => 'Student edited',
        'IsVeteran' => 'Veteran of the Canadian Armed Forces edited',
        'IsVisibleMinority' => 'Visible minority edited',
        'IsYouth' => 'Youth edited',
    ];

    private const SORT_COLUMNS = [
        'firstName' => 'u."FirstName"',
        'lastName' => 'u."LastName"',
        'email' => 'u."Email"',
        'accountStatus' => 'u."AccountStatus"',
        'city' => 'l."City"',
        'province' => 'p."ShortName"',
        'country' => 'c."Name"',
        'lastModified' => 'u."LastModified"',
        'dateRegistered' => 'u."DateRegistered"',
    ];

    public function __construct(private readonly Database $db, private readonly AppConfig $config)
    {
    }

    // ---------------------------------------------------------------- search

    /**
     * @return array<string,mixed>
     */
    public function search(string $query, string $status, string $sort, string $dir, int $page, int $pageSize, int $currentAdminId): array
    {
        $params = [];
        $where = self::searchPredicate($query, $params);

        $counts = ['Active' => 0, 'Deactivated' => 0, 'Pending' => 0, 'Deleted' => 0];
        $matching = 0;
        foreach ($this->db->select("SELECT u.\"AccountStatus\" AS s, COUNT(*) AS n FROM \"AspNetUsers\" u WHERE {$where} GROUP BY u.\"AccountStatus\"", $params) as $row) {
            $matching += (int) $row['n'];
            $name = self::STATUS_NAMES[(int) $row['s']] ?? null;
            if ($name !== null && isset($counts[$name])) {
                $counts[$name] = (int) $row['n'];
            }
        }

        $statusId = array_search($status, self::STATUS_NAMES, true);
        if ($status !== '' && $statusId !== false && $statusId !== 0) {
            $where .= ' AND u."AccountStatus" = :status';
            $params['status'] = $statusId;
            $total = $counts[$status];
        } else {
            // Same number as COUNT(*) over the search, without reading the table a second time.
            $total = $matching;
        }

        $orderBy = (self::SORT_COLUMNS[$sort] ?? self::SORT_COLUMNS['firstName']) . (strtolower($dir) === 'desc' ? ' DESC' : ' ASC');
        $pageSize = max(1, min(200, $pageSize));
        $page = max(1, $page);

        $rows = $this->db->select(
            "SELECT u.\"Id\", u.\"FirstName\", u.\"LastName\", u.\"Email\", u.\"AccountStatus\", u.\"LastModified\", u.\"DateRegistered\",
                    u.\"LockedByAdminUserId\", u.\"DateLocked\",
                    l.\"City\" AS \"LocationCity\", p.\"ShortName\" AS \"Province\", c.\"Name\" AS \"Country\", a.\"DisplayName\" AS \"LockedByDisplayName\"
               FROM \"AspNetUsers\" u
               LEFT JOIN \"Locations\" l ON l.\"LocationId\" = u.\"LocationId\"
               LEFT JOIN \"Provinces\" p ON p.\"ProvinceId\" = u.\"ProvinceId\"
               LEFT JOIN \"Countries\" c ON c.\"Id\" = u.\"CountryId\"
               LEFT JOIN \"AdminUsers\" a ON a.\"Id\" = u.\"LockedByAdminUserId\"
              WHERE {$where}
              ORDER BY {$orderBy}, u.\"Id\"
              LIMIT :limit OFFSET :offset",
            $params + ['limit' => $pageSize, 'offset' => ($page - 1) * $pageSize],
        );

        return [
            'total' => $total,
            'counts' => [
                // Every matching account, including the odd one whose status is none of the four below.
                'all' => $matching,
                'active' => $counts['Active'],
                'deactivated' => $counts['Deactivated'],
                'pending' => $counts['Pending'],
                'deleted' => $counts['Deleted'],
            ],
            'data' => array_map(fn (array $row): array => [
                'id' => (string) $row['Id'],
                'firstName' => (string) ($row['FirstName'] ?? ''),
                'lastName' => (string) ($row['LastName'] ?? ''),
                'email' => self::displayEmail((string) ($row['Email'] ?? ''), (int) $row['AccountStatus']),
                'accountStatus' => self::STATUS_NAMES[(int) $row['AccountStatus']] ?? 'Unknown',
                'city' => (string) ($row['LocationCity'] ?? ''),
                'province' => (string) ($row['Province'] ?? ''),
                'country' => (string) ($row['Country'] ?? ''),
                'lastModified' => $row['LastModified'],
                'dateRegistered' => $row['DateRegistered'],
                'lock' => $this->lockInfo($row, $currentAdminId),
            ], $rows),
        ];
    }

    /**
     * "smith" matches first name, last name or email starting with it. "jane smith" additionally matches
     * users where every word matches one of the three fields.
     *
     * @param array<string,mixed> $params
     */
    public static function searchPredicate(string $query, array &$params): string
    {
        $query = trim($query);
        if ($query === '') {
            return 'TRUE';
        }
        $any = static fn (string $p): string => "(u.\"FirstName\" ILIKE :{$p} OR u.\"LastName\" ILIKE :{$p} OR u.\"Email\" ILIKE :{$p})";
        $params['s'] = JobService::escapeLike($query) . '%';
        $predicate = $any('s');

        if (str_contains($query, ' ')) {
            $parts = preg_split('/ +/', $query) ?: [];
            $params['s1'] = JobService::escapeLike($parts[0] ?? '') . '%';
            $params['s2'] = JobService::escapeLike($parts[1] ?? '') . '%';
            $params['s3'] = isset($parts[2]) ? JobService::escapeLike($parts[2]) . '%' : '%';
            $predicate = "({$predicate} OR ({$any('s1')} AND {$any('s2')} AND {$any('s3')}))";
        }

        return $predicate;
    }

    /** Deleted accounts carry a ".0001" style suffix on the email; hide it. */
    public static function displayEmail(string $email, int $status): string
    {
        if ($status !== self::STATUS_DELETED) {
            return $email;
        }
        $segments = explode('.', $email);

        return count($segments) > 2 ? implode('.', array_slice($segments, 0, -1)) : $email;
    }

    // ------------------------------------------------------------------ read

    /**
     * Opens a job seeker. Unless $viewOnly, takes the edit lock when no other admin holds a fresh one.
     *
     * @return array<string,mixed>
     */
    public function open(string $id, int $currentAdminId, bool $viewOnly = false): array
    {
        $user = $this->find($id);
        $deleted = (int) $user['AccountStatus'] === self::STATUS_DELETED;
        $lock = $this->lockInfo($user, $currentAdminId);
        $lockedByOther = $lock !== null && !$lock['byCurrentAdmin'];

        if (!$viewOnly && !$deleted && !$lockedByOther) {
            $this->db->execute(
                'UPDATE "AspNetUsers" SET "LockedByAdminUserId" = :admin, "DateLocked" = :now WHERE "Id" = :id',
                ['admin' => $currentAdminId, 'now' => Database::now(), 'id' => $id],
            );
        }

        $location = $user['LocationId'] === null ? null : $this->db->first(
            'SELECT "City", "RegionId", "IsDuplicate" FROM "Locations" WHERE "LocationId" = :id',
            ['id' => (int) $user['LocationId']],
        );
        $flags = $this->flags($id) ?? array_fill_keys(array_keys(self::FLAGS), false);

        return [
            'id' => $id,
            'firstName' => (string) ($user['FirstName'] ?? ''),
            'lastName' => (string) ($user['LastName'] ?? ''),
            'email' => (string) ($user['Email'] ?? ''),
            'userName' => (string) ($user['UserName'] ?? ''),
            'countryId' => $user['CountryId'] === null ? null : (int) $user['CountryId'],
            'provinceId' => $user['ProvinceId'] === null ? null : (int) $user['ProvinceId'],
            'locationId' => $user['LocationId'] === null ? null : (int) $user['LocationId'],
            'city' => (string) ($user['City'] ?? ''),
            'isDuplicateLocation' => (bool) ($location['IsDuplicate'] ?? false),
            'regionId' => ($location['IsDuplicate'] ?? false) && $location['RegionId'] !== null ? (int) $location['RegionId'] : null,
            'securityQuestionId' => $user['SecurityQuestionId'] === null ? null : (int) $user['SecurityQuestionId'],
            'securityAnswer' => (string) ($user['SecurityAnswer'] ?? ''),
            'accountStatus' => self::STATUS_NAMES[(int) $user['AccountStatus']] ?? 'Unknown',
            'accountStatusLabel' => self::statusLabel((int) $user['AccountStatus']),
            'emailConfirmed' => (bool) $user['EmailConfirmed'],
            'dateRegistered' => $user['DateRegistered'],
            'lastModified' => $user['LastModified'],
            'lastLogon' => $user['LastLogon'],
            'flags' => self::flagsOut($flags),
            'readOnly' => $viewOnly || $deleted || $lockedByOther,
            'lock' => $lockedByOther ? $lock : null,
        ];
    }

    // ---------------------------------------------------------------- create

    /** @param array<string,mixed> $input */
    public function create(array $input, int $currentAdminId): string
    {
        $data = $this->normalise($input);
        $errors = $this->validateProfile($data);
        $password = (string) ($input['password'] ?? '');
        if (trim($password) === '') {
            $errors['password'] = 'Password is required';
        } elseif (($message = IdentityPasswordHasher::validate($password)) !== null) {
            $errors['password'] = $message;
        }
        if (!isset($errors['email'])) {
            if ($this->db->value('SELECT 1 FROM "AspNetUsers" WHERE "Email" = :e OR "NormalizedEmail" = :n LIMIT 1', ['e' => $data['Email'], 'n' => mb_strtoupper($data['Email'])]) !== null) {
                $errors['email'] = "Email [{$data['Email']}] is already taken";
            } elseif ($this->db->value('SELECT 1 FROM "AspNetUsers" WHERE "UserName" = :e OR "NormalizedUserName" = :n LIMIT 1', ['e' => $data['Email'], 'n' => mb_strtoupper($data['Email'])]) !== null) {
                $errors['email'] = "Username[{$data['Email']}] is already taken";
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $id = self::guid();

        $this->db->transaction(function () use ($id, $data, $password, $currentAdminId): void {
            $now = Database::now();
            $city = $data['LocationId'] === null
                ? ''
                : (string) $this->db->value('SELECT "City" FROM "Locations" WHERE "LocationId" = :id', ['id' => $data['LocationId']]);

            $this->db->execute(
                'INSERT INTO "AspNetUsers" ("Id", "UserName", "NormalizedUserName", "Email", "NormalizedEmail", "EmailConfirmed",
                        "PasswordHash", "SecurityStamp", "ConcurrencyStamp", "PhoneNumberConfirmed", "TwoFactorEnabled",
                        "LockoutEnabled", "AccessFailedCount", "FirstName", "LastName", "City", "CountryId", "ProvinceId",
                        "LocationId", "AccountStatus", "SecurityQuestionId", "SecurityAnswer", "DateRegistered", "LastModified")
                 VALUES (:id, :email, :nemail, :email, :nemail, true, :hash, :sstamp, :cstamp, false, false, true, 0,
                        :first, :last, :city, :country, :province, :location, :status, :question, :answer, :now, :now)',
                [
                    'id' => $id,
                    'email' => $data['Email'],
                    'nemail' => mb_strtoupper($data['Email']),
                    'hash' => IdentityPasswordHasher::hash($password),
                    'sstamp' => strtoupper(bin2hex(random_bytes(16))),
                    'cstamp' => self::guid(),
                    'first' => $data['FirstName'],
                    'last' => $data['LastName'],
                    'city' => $city,
                    'country' => $data['CountryId'],
                    'province' => $data['ProvinceId'],
                    'location' => $data['LocationId'],
                    'status' => self::STATUS_ACTIVE,
                    'question' => $data['SecurityQuestionId'],
                    'answer' => $data['SecurityAnswer'],
                    'now' => $now,
                ],
            );
            $this->saveFlags($id, $data['Flags']);
            $this->db->execute(
                'INSERT INTO "JobSeekerEventLog" ("AspNetUserId", "EventTypeId", "DateLogged") VALUES (:id, :type, :now)',
                ['id' => $id, 'type' => self::EVENT_REGISTER, 'now' => $now],
            );
            $this->logChange($id, 'Job seeker created', '-', '-', $currentAdminId, $now);
            $this->createVersionIfNeeded($id, $now);
        });

        return $id;
    }

    // ---------------------------------------------------------------- update

    /** @param array<string,mixed> $input */
    public function update(string $id, array $input, int $currentAdminId): void
    {
        $user = $this->find($id);
        $this->assertEditable($user, $currentAdminId);
        $data = $this->normalise($input);
        $errors = $this->validateProfile($data);
        if (!isset($errors['email']) && mb_strtoupper($data['Email']) !== mb_strtoupper((string) $user['Email'])) {
            $taken = $this->db->value(
                'SELECT 1 FROM "AspNetUsers" WHERE ("NormalizedEmail" = :n OR "NormalizedUserName" = :n) AND "Id" <> :id LIMIT 1',
                ['n' => mb_strtoupper($data['Email']), 'id' => $id],
            );
            if ($taken !== null) {
                $errors['email'] = "Email [{$data['Email']}] is already taken";
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $data['AccountStatus'] = (int) $user['AccountStatus'];
        $data['EmailConfirmed'] = (bool) $user['EmailConfirmed'];

        $this->db->transaction(function () use ($user, $data, $currentAdminId, $id): void {
            $this->applyChanges($user, $data, $data['Flags'], $currentAdminId);
            $this->db->execute('UPDATE "AspNetUsers" SET "LockedByAdminUserId" = NULL, "DateLocked" = NULL WHERE "Id" = :id', ['id' => $id]);
        });
    }

    public function activate(string $id, int $currentAdminId): void
    {
        $this->changeStatus($id, self::STATUS_ACTIVE, true, $currentAdminId);
    }

    public function deactivate(string $id, int $currentAdminId): void
    {
        $this->changeStatus($id, self::STATUS_DEACTIVATED, null, $currentAdminId);
    }

    /** Soft delete: the account is anonymised just enough to free the email address for a new registration. */
    public function delete(string $id, int $currentAdminId): void
    {
        $user = $this->find($id);
        if ((int) $user['AccountStatus'] === self::STATUS_DELETED) {
            return;
        }
        $this->assertEditable($user, $currentAdminId);

        $this->db->transaction(function () use ($user, $id, $currentAdminId): void {
            $now = Database::now();
            $email = (string) $user['Email'];
            $prefix = mb_strtolower($email) . '.';
            $used = array_column(
                $this->db->select('SELECT LOWER("Email") AS e FROM "AspNetUsers" WHERE LOWER("Email") LIKE :p', ['p' => JobService::escapeLike($prefix) . '%']),
                'e',
            );
            $n = 1;
            while (in_array($prefix . sprintf('%04d', $n), $used, true)) {
                $n++;
            }
            $suffix = sprintf('.%04d', $n);
            $newEmail = $email . $suffix;
            $newUserName = mb_strtolower((string) $user['UserName']) . $suffix;

            $this->db->execute(
                'UPDATE "AspNetUsers" SET "UserName" = :uname, "NormalizedUserName" = :nuname, "Email" = :email, "NormalizedEmail" = :nemail,
                        "SecurityAnswer" = NULL, "SecurityQuestionId" = NULL, "AccountStatus" = :status, "LockoutEnabled" = true,
                        "LockoutEnd" = \'9999-12-31 23:59:59+00\', "EmailConfirmed" = false, "LastModified" = :now,
                        "LockedByAdminUserId" = NULL, "DateLocked" = NULL
                  WHERE "Id" = :id',
                [
                    'uname' => $newUserName,
                    'nuname' => mb_strtoupper($newUserName),
                    'email' => $newEmail,
                    'nemail' => mb_strtoupper($newEmail),
                    'status' => self::STATUS_DELETED,
                    'now' => $now,
                    'id' => $id,
                ],
            );
            $this->logChange($id, 'Job seeker deleted', '-', '-', $currentAdminId, $now);
            $this->db->execute(
                'INSERT INTO "JobSeekerEventLog" ("AspNetUserId", "EventTypeId", "DateLogged") VALUES (:id, :type, :now)',
                ['id' => $id, 'type' => self::EVENT_DELETE_ACCOUNT, 'now' => $now],
            );
            $this->createVersionIfNeeded($id, $now);
        });
    }

    // ----------------------------------------------------------------- locks

    public function unlock(string $id): void
    {
        $this->db->execute('UPDATE "AspNetUsers" SET "LockedByAdminUserId" = NULL, "DateLocked" = NULL WHERE "Id" = :id', ['id' => $id]);
    }

    public function release(string $id, int $currentAdminId): void
    {
        $this->db->execute(
            'UPDATE "AspNetUsers" SET "LockedByAdminUserId" = NULL, "DateLocked" = NULL WHERE "Id" = :id AND "LockedByAdminUserId" = :admin',
            ['id' => $id, 'admin' => $currentAdminId],
        );
    }

    // -------------------------------------------------------------- comments

    /** @return array<string,mixed> */
    public function comments(string $id): array
    {
        $user = $this->find($id);
        $rows = $this->db->select(
            'SELECT c."Id", c."Comment", c."DateEntered", c."IsPinned", a."DisplayName"
               FROM "JobSeekerAdminComments" c
               LEFT JOIN "AdminUsers" a ON a."Id" = c."EnteredByAdminUserId"
              WHERE c."AspNetUserId" = :id
              ORDER BY c."IsPinned" DESC, c."DateEntered" DESC',
            ['id' => $id],
        );

        return [
            'header' => $this->header($user),
            'comments' => array_map(static fn (array $row): array => [
                'id' => (int) $row['Id'],
                'comment' => (string) $row['Comment'],
                'dateCreated' => $row['DateEntered'],
                'madeBy' => DisplayName::clean((string) ($row['DisplayName'] ?? '')),
                'isPinned' => (bool) $row['IsPinned'],
            ], $rows),
        ];
    }

    public function addComment(string $id, string $comment, int $currentAdminId): void
    {
        $this->find($id);
        $comment = trim($comment);
        if ($comment === '') {
            throw HttpException::validation(['comment' => 'Please enter a comment']);
        }
        $this->db->execute(
            'INSERT INTO "JobSeekerAdminComments" ("AspNetUserId", "Comment", "IsPinned", "EnteredByAdminUserId", "DateEntered")
             VALUES (:id, :comment, false, :admin, :now)',
            ['id' => $id, 'comment' => $comment, 'admin' => $currentAdminId, 'now' => Database::now()],
        );
    }

    public function togglePin(int $commentId): void
    {
        if ($this->db->execute('UPDATE "JobSeekerAdminComments" SET "IsPinned" = NOT "IsPinned" WHERE "Id" = :id', ['id' => $commentId]) === 0) {
            throw HttpException::notFound('Comment not found');
        }
    }

    // --------------------------------------------------------------- history

    /** @return array<string,mixed> */
    public function history(string $id): array
    {
        $user = $this->find($id);
        $items = [];
        $changes = $this->db->select(
            'SELECT l."Field", l."OldValue", l."NewValue", l."DateUpdated", l."ModifiedByAdminUserId", a."DisplayName"
               FROM "JobSeekerChangeLog" l
               LEFT JOIN "AdminUsers" a ON a."Id" = l."ModifiedByAdminUserId"
              WHERE l."AspNetUserId" = :id',
            ['id' => $id],
        );
        foreach ($changes as $row) {
            $items[] = [
                'activity' => (string) $row['Field'],
                'date' => $row['DateUpdated'],
                'editor' => $row['ModifiedByAdminUserId'] === null
                    ? self::displayEmail((string) $user['Email'], (int) $user['AccountStatus'])
                    : DisplayName::clean((string) ($row['DisplayName'] ?? '')),
                'byAdmin' => $row['ModifiedByAdminUserId'] !== null,
                'from' => (string) ($row['OldValue'] ?? ''),
                'to' => (string) ($row['NewValue'] ?? ''),
            ];
        }
        $logins = $this->db->select(
            'SELECT i."DateTokenCreated", a."DisplayName" FROM "ImpersonationLog" i
               LEFT JOIN "AdminUsers" a ON a."Id" = i."AdminUserId" WHERE i."AspNetUserId" = :id',
            ['id' => $id],
        );
        foreach ($logins as $row) {
            $items[] = [
                'activity' => 'Admin logged into job seeker account',
                'date' => $row['DateTokenCreated'],
                'editor' => DisplayName::clean((string) ($row['DisplayName'] ?? '')),
                'byAdmin' => true,
                'from' => '-',
                'to' => '-',
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $b['date'], (string) $a['date']));

        return ['header' => $this->header($user), 'items' => $items];
    }

    // ----------------------------------------------------------- impersonate

    /** Issues a one-time token and returns the job-board URL that signs the admin in as the job seeker. */
    public function impersonate(string $id, int $currentAdminId, string $returnUrl): string
    {
        $user = $this->find($id);
        if ((int) $user['AccountStatus'] !== self::STATUS_ACTIVE) {
            throw new HttpException(409, 'Only active job seekers can be logged into.');
        }
        if ($this->config->jbAccountUrl === '') {
            throw new HttpException(500, 'JB_ACCOUNT_URL is not configured.');
        }
        $token = substr(strtr(rtrim(base64_encode(random_bytes(1200)), '='), '+/', '-_'), 0, 200);
        // UTC: the job board API accepts the token for 60 seconds measured on its own (UTC) clock.
        $this->db->execute(
            'INSERT INTO "ImpersonationLog" ("Token", "AdminUserId", "AspNetUserId", "DateTokenCreated") VALUES (:token, :admin, :id, :now)',
            ['token' => $token, 'admin' => $currentAdminId, 'id' => $id, 'now' => Database::utcNow()],
        );

        return $this->config->jbAccountUrl . '#/impersonate/' . $token . '/' . rawurlencode($returnUrl);
    }

    // ============================================================= internals

    private function changeStatus(string $id, int $status, ?bool $emailConfirmed, int $currentAdminId): void
    {
        $user = $this->find($id);
        $this->assertEditable($user, $currentAdminId);
        $data = [
            'FirstName' => (string) ($user['FirstName'] ?? ''),
            'LastName' => (string) ($user['LastName'] ?? ''),
            'Email' => (string) $user['Email'],
            'CountryId' => $user['CountryId'] === null ? null : (int) $user['CountryId'],
            'ProvinceId' => $user['ProvinceId'] === null ? null : (int) $user['ProvinceId'],
            'LocationId' => $user['LocationId'] === null ? null : (int) $user['LocationId'],
            'SecurityQuestionId' => $user['SecurityQuestionId'] === null ? null : (int) $user['SecurityQuestionId'],
            'SecurityAnswer' => (string) ($user['SecurityAnswer'] ?? ''),
            'AccountStatus' => $status,
            'EmailConfirmed' => $emailConfirmed ?? (bool) $user['EmailConfirmed'],
        ];
        $this->db->transaction(fn () => $this->applyChanges($user, $data, null, $currentAdminId));
    }

    /**
     * Applies a profile update, writing one merged change-log row, the matching event-log rows and a new
     * version row when a reported attribute changed.
     *
     * @param array<string,mixed> $user current AspNetUsers row
     * @param array<string,mixed> $data new values
     * @param array<string,bool>|null $flags new employment-group flags (null = leave untouched)
     */
    private function applyChanges(array $user, array $data, ?array $flags, int $currentAdminId): void
    {
        if ((int) $user['AccountStatus'] === self::STATUS_DELETED) {
            throw new HttpException(409, 'Cannot complete the update operation. The user has been deleted.');
        }
        $id = (string) $user['Id'];
        $now = Database::now();
        $changes = [];
        $set = [];
        $events = [];

        if ($data['ProvinceId'] !== LookupService::BC_PROVINCE_ID) {
            $data['LocationId'] = null;
        }

        foreach (['FirstName' => 'First name edited', 'LastName' => 'Last name edited'] as $column => $label) {
            if ((string) ($user[$column] ?? '') !== $data[$column]) {
                $changes[] = [$label, (string) ($user[$column] ?? ''), $data[$column]];
                $set[$column] = $data[$column];
            }
        }
        if ((string) ($user['Email'] ?? '') !== $data['Email']) {
            $changes[] = ['Email edited', (string) ($user['Email'] ?? ''), $data['Email']];
            $set['Email'] = $data['Email'];
            $set['NormalizedEmail'] = mb_strtoupper($data['Email']);
            $set['ConcurrencyStamp'] = self::guid();
        }

        $oldCountry = self::nullableInt($user['CountryId']);
        if ($oldCountry !== $data['CountryId']) {
            $changes[] = ['Country edited', $this->lookupName('Countries', 'Id', 'Name', $oldCountry) ?? '-', $this->lookupName('Countries', 'Id', 'Name', $data['CountryId']) ?? '-'];
            $set['CountryId'] = $data['CountryId'];
        }
        $oldProvince = self::nullableInt($user['ProvinceId']);
        if ($oldProvince !== $data['ProvinceId']) {
            $from = $this->lookupName('Provinces', 'ProvinceId', 'Name', $oldProvince);
            $to = $this->lookupName('Provinces', 'ProvinceId', 'Name', $data['ProvinceId']);
            if ($from !== null || $to !== null) {
                $changes[] = ['Province edited', $from ?? '-', $to ?? '-'];
            }
            $set['ProvinceId'] = $data['ProvinceId'];
        }
        $oldLocation = self::nullableInt($user['LocationId']);
        if ($oldLocation !== $data['LocationId']) {
            $changes[] = ['City edited', $this->lookupName('Locations', 'LocationId', 'Label', $oldLocation) ?? '-', $this->lookupName('Locations', 'LocationId', 'Label', $data['LocationId']) ?? '-'];
            $set['LocationId'] = $data['LocationId'];
            $set['City'] = $this->lookupName('Locations', 'LocationId', 'City', $data['LocationId']) ?? '';
        }
        $oldQuestion = self::nullableInt($user['SecurityQuestionId']);
        if ($oldQuestion !== $data['SecurityQuestionId']) {
            $from = $this->lookupName('SecurityQuestions', 'Id', 'QuestionText', $oldQuestion);
            $to = $this->lookupName('SecurityQuestions', 'Id', 'QuestionText', $data['SecurityQuestionId']);
            if ($from !== null || $to !== null) {
                $changes[] = ['Security question edited', $from ?? '-', $to ?? '-'];
            }
            $set['SecurityQuestionId'] = $data['SecurityQuestionId'];
        }
        $oldAnswer = (string) ($user['SecurityAnswer'] ?? '');
        if ($oldAnswer !== $data['SecurityAnswer']) {
            // The answers themselves never go into the log.
            $changes[] = ['Security answer edited', str_repeat('*', mb_strlen($oldAnswer)), str_repeat('*', mb_strlen($data['SecurityAnswer']))];
            $set['SecurityAnswer'] = $data['SecurityAnswer'];
        }

        $oldStatus = (int) $user['AccountStatus'];
        $newStatus = (int) $data['AccountStatus'];
        if ($newStatus !== 0 && $newStatus !== $oldStatus) {
            $changes[] = ['Account status modified', self::STATUS_NAMES[$oldStatus] ?? (string) $oldStatus, self::STATUS_NAMES[$newStatus] ?? (string) $newStatus];
            $set['AccountStatus'] = $newStatus;
            if ($oldStatus === self::STATUS_ACTIVE && $newStatus === self::STATUS_DEACTIVATED) {
                $events[] = self::EVENT_ADMIN_DEACTIVATE;
            } elseif (in_array($oldStatus, [self::STATUS_DEACTIVATED, 0], true) && $newStatus === self::STATUS_ACTIVE) {
                $events[] = self::EVENT_ADMIN_ACTIVATE;
            } elseif ($oldStatus === self::STATUS_PENDING && $newStatus === self::STATUS_ACTIVE) {
                $events[] = self::EVENT_CONFIRM_EMAIL;
            }
        }
        if ((bool) $user['EmailConfirmed'] !== (bool) $data['EmailConfirmed']) {
            $set['EmailConfirmed'] = (bool) $data['EmailConfirmed'];
        }

        if ($flags !== null) {
            $oldFlags = $this->flags($id);
            $flagsChanged = $oldFlags === null;
            foreach (self::FLAGS as $column => $label) {
                $before = (bool) ($oldFlags[$column] ?? false);
                if ($before !== $flags[$column]) {
                    $changes[] = [$label, $before ? 'Yes' : 'No', $flags[$column] ? 'Yes' : 'No'];
                    $flagsChanged = true;
                }
            }
            if ($flagsChanged) {
                $this->saveFlags($id, $flags);
            }
        }

        if ($changes !== []) {
            $set['LastModified'] = $now;
        }
        if ($set !== []) {
            $assignments = implode(', ', array_map(static fn (string $column): string => "\"{$column}\" = :{$column}", array_keys($set)));
            $this->db->execute("UPDATE \"AspNetUsers\" SET {$assignments} WHERE \"Id\" = :RowId", $set + ['RowId' => $id]);
        }
        foreach ($events as $eventType) {
            $this->db->execute(
                'INSERT INTO "JobSeekerEventLog" ("AspNetUserId", "EventTypeId", "DateLogged") VALUES (:id, :type, :now)',
                ['id' => $id, 'type' => $eventType, 'now' => $now],
            );
        }
        if ($changes !== []) {
            $this->logChange(
                $id,
                implode(', ', array_column($changes, 0)),
                implode(', ', array_column($changes, 1)),
                implode(', ', array_column($changes, 2)),
                $currentAdminId,
                $now,
            );
        }
        $this->createVersionIfNeeded($id, $now);
    }

    /** Starts a new JobSeekerVersions row when any attribute the reports depend on has changed. */
    private function createVersionIfNeeded(string $id, string $now): void
    {
        $user = $this->find($id);
        $current = $this->db->first(
            'SELECT * FROM "JobSeekerVersions" WHERE "AspNetUserId" = :id AND ("IsCurrentVersion" = true OR "DateVersionEnd" IS NULL)
              ORDER BY "VersionNumber" DESC LIMIT 1',
            ['id' => $id],
        );
        $flags = $this->flags($id);
        if ($flags === null) {
            $flags = [];
            foreach (array_keys(self::FLAGS) as $column) {
                $flags[$column] = (bool) ($current[$column] ?? false);
            }
        }

        if ($current !== null) {
            $same = (string) $current['Email'] === (string) $user['Email']
                && self::nullableInt($current['CountryId']) === self::nullableInt($user['CountryId'])
                && self::nullableInt($current['ProvinceId']) === self::nullableInt($user['ProvinceId'])
                && self::nullableInt($current['LocationId']) === self::nullableInt($user['LocationId'])
                && strtotime((string) $current['DateRegistered']) === strtotime((string) $user['DateRegistered'])
                && (int) $current['AccountStatus'] === (int) $user['AccountStatus']
                && (bool) $current['EmailConfirmed'] === (bool) $user['EmailConfirmed'];
            foreach (array_keys(self::FLAGS) as $column) {
                $same = $same && (bool) $current[$column] === (bool) $flags[$column];
            }
            if ($same) {
                return;
            }
            $this->db->execute(
                'UPDATE "JobSeekerVersions" SET "IsCurrentVersion" = false, "DateVersionEnd" = :now WHERE "Id" = :vid',
                ['now' => $now, 'vid' => (int) $current['Id']],
            );
        }

        $flagColumns = array_keys(self::FLAGS);
        $params = [
            'id' => $id,
            'email' => (string) $user['Email'],
            'country' => self::nullableInt($user['CountryId']),
            'province' => self::nullableInt($user['ProvinceId']),
            'location' => self::nullableInt($user['LocationId']),
            'registered' => (string) $user['DateRegistered'],
            'status' => (int) $user['AccountStatus'],
            'confirmed' => (bool) $user['EmailConfirmed'],
            'now' => $now,
            'version' => $current === null ? 1 : (int) $current['VersionNumber'] + 1,
        ];
        foreach ($flagColumns as $column) {
            $params[$column] = (bool) $flags[$column];
        }
        $this->db->execute(
            'INSERT INTO "JobSeekerVersions" ("AspNetUserId", "Email", "CountryId", "ProvinceId", "LocationId", "DateRegistered",
                    "AccountStatus", "EmailConfirmed", "DateVersionStart", "IsCurrentVersion", "VersionNumber", '
                . implode(', ', array_map(static fn (string $c): string => "\"{$c}\"", $flagColumns)) . ')
             VALUES (:id, :email, :country, :province, :location, :registered, :status, :confirmed, :now, true, :version, '
                . implode(', ', array_map(static fn (string $c): string => ":{$c}", $flagColumns)) . ')',
            $params,
        );
    }

    /**
     * Trims the request body into column-keyed values (0 / -1 ids become null, as in the .NET admin) and
     * resolves the real LocationId when the chosen city name exists in more than one region.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function normalise(array $input): array
    {
        $id = static function (mixed $value): ?int {
            $int = is_numeric($value) ? (int) $value : 0;

            return $int > 0 ? $int : null;
        };
        $flags = [];
        $flagInput = is_array($input['flags'] ?? null) ? $input['flags'] : [];
        foreach (array_keys(self::FLAGS) as $column) {
            $flags[$column] = (bool) ($flagInput[lcfirst($column)] ?? false);
        }

        return [
            'FirstName' => trim((string) ($input['firstName'] ?? '')),
            'LastName' => trim((string) ($input['lastName'] ?? '')),
            'Email' => trim((string) ($input['email'] ?? '')),
            'CountryId' => $id($input['countryId'] ?? null),
            'ProvinceId' => $id($input['provinceId'] ?? null),
            'LocationId' => $id($input['locationId'] ?? null),
            'RegionId' => $id($input['regionId'] ?? null),
            'SecurityQuestionId' => $id($input['securityQuestionId'] ?? null),
            'SecurityAnswer' => trim((string) ($input['securityAnswer'] ?? '')),
            'Flags' => $flags,
        ];
    }

    /**
     * @param array<string,mixed> $data normalised values; LocationId is rewritten for duplicate city names
     * @return array<string,string> field errors
     */
    private function validateProfile(array &$data): array
    {
        $errors = [];
        if ($data['FirstName'] === '') {
            $errors['firstName'] = 'Please complete the firstname';
        }
        if ($data['LastName'] === '') {
            $errors['lastName'] = 'Please complete the lastname';
        }
        if ($data['Email'] === '' || mb_strlen($data['Email']) > 256 || filter_var($data['Email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Please enter a valid email address';
        }
        foreach (['FirstName' => 'firstName', 'LastName' => 'lastName', 'SecurityAnswer' => 'securityAnswer'] as $column => $field) {
            if (mb_strlen($data[$column]) > 50 && !isset($errors[$field])) {
                $errors[$field] = 'Cannot be longer than 50 characters';
            }
        }
        if ($data['CountryId'] !== LookupService::CANADA_COUNTRY_ID) {
            $data['ProvinceId'] = null;
        }
        if ($data['ProvinceId'] !== LookupService::BC_PROVINCE_ID) {
            $data['LocationId'] = null;
        } elseif ($data['LocationId'] === null) {
            $errors['locationId'] = 'Please select a city';
        } else {
            $location = $this->db->first('SELECT "City", "IsDuplicate" FROM "Locations" WHERE "LocationId" = :id', ['id' => $data['LocationId']]);
            if ($location === null) {
                $errors['locationId'] = 'Please select a city';
            } elseif ($location['IsDuplicate']) {
                $resolved = $data['RegionId'] === null ? null : $this->db->value(
                    'SELECT "LocationId" FROM "Locations" WHERE LOWER("City") = LOWER(:city) AND "RegionId" = :region LIMIT 1',
                    ['city' => (string) $location['City'], 'region' => $data['RegionId']],
                );
                if ($resolved === null) {
                    $errors['regionId'] = 'Please select a region';
                } else {
                    $data['LocationId'] = (int) $resolved;
                }
            }
        }

        return $errors;
    }

    /** @return array<string,mixed> */
    private function find(string $id): array
    {
        $user = $this->db->first('SELECT * FROM "AspNetUsers" WHERE "Id" = :id', ['id' => $id]);
        if ($user === null) {
            throw HttpException::notFound('Job seeker not found');
        }

        return $user;
    }

    /** @param array<string,mixed> $user */
    private function assertEditable(array $user, int $currentAdminId): void
    {
        if ((int) $user['AccountStatus'] === self::STATUS_DELETED) {
            throw new HttpException(409, 'Cannot complete the update operation. The user has been deleted.');
        }
        $lock = $this->lockInfo($user, $currentAdminId);
        if ($lock !== null && !$lock['byCurrentAdmin']) {
            throw new HttpException(423, "This user was locked by {$lock['lockedBy']}.");
        }
    }

    /**
     * @param array<string,mixed> $row needs LockedByAdminUserId and DateLocked (LockedByDisplayName optional)
     * @return array{dateLocked:string, lockedBy:string, byCurrentAdmin:bool}|null null when unlocked or the lock has gone stale
     */
    private function lockInfo(array $row, int $currentAdminId): ?array
    {
        if ($row['LockedByAdminUserId'] === null || $row['DateLocked'] === null
            || strtotime((string) $row['DateLocked']) <= time() - $this->config->adminLockHours * 3600) {
            return null;
        }
        $name = array_key_exists('LockedByDisplayName', $row)
            ? $row['LockedByDisplayName']
            : $this->db->value('SELECT "DisplayName" FROM "AdminUsers" WHERE "Id" = :id', ['id' => (int) $row['LockedByAdminUserId']]);

        return [
            'dateLocked' => (string) $row['DateLocked'],
            'lockedBy' => $name === null ? 'unknown admin user' : DisplayName::clean((string) $name),
            'byCurrentAdmin' => (int) $row['LockedByAdminUserId'] === $currentAdminId,
        ];
    }

    /** @return array<string,bool>|null */
    private function flags(string $id): ?array
    {
        $row = $this->db->first('SELECT * FROM "JobSeekerFlags" WHERE "AspNetUserId" = :id ORDER BY "Id" LIMIT 1', ['id' => $id]);
        if ($row === null) {
            return null;
        }
        $flags = [];
        foreach (array_keys(self::FLAGS) as $column) {
            $flags[$column] = (bool) $row[$column];
        }

        return $flags;
    }

    /** @param array<string,bool> $flags */
    private function saveFlags(string $id, array $flags): void
    {
        $columns = array_keys(self::FLAGS);
        $params = ['id' => $id];
        foreach ($columns as $column) {
            $params[$column] = (bool) $flags[$column];
        }
        $assignments = implode(', ', array_map(static fn (string $c): string => "\"{$c}\" = :{$c}", $columns));
        if ($this->db->execute("UPDATE \"JobSeekerFlags\" SET {$assignments} WHERE \"AspNetUserId\" = :id", $params) === 0) {
            $this->db->execute(
                'INSERT INTO "JobSeekerFlags" ("AspNetUserId", ' . implode(', ', array_map(static fn (string $c): string => "\"{$c}\"", $columns)) . ')
                 VALUES (:id, ' . implode(', ', array_map(static fn (string $c): string => ":{$c}", $columns)) . ')',
                $params,
            );
        }
    }

    private function logChange(string $id, string $field, string $old, string $new, int $currentAdminId, string $now): void
    {
        $this->db->execute(
            'INSERT INTO "JobSeekerChangeLog" ("AspNetUserId", "Field", "OldValue", "NewValue", "ModifiedByAdminUserId", "DateUpdated")
             VALUES (:id, :field, :old, :new, :admin, :now)',
            // Field is varchar(100); several edits at once are merged into one row and can exceed it.
            ['id' => $id, 'field' => mb_substr($field, 0, 100), 'old' => $old, 'new' => $new, 'admin' => $currentAdminId, 'now' => $now],
        );
    }

    private function lookupName(string $table, string $keyColumn, string $nameColumn, ?int $id): ?string
    {
        if ($id === null) {
            return null;
        }
        $name = $this->db->value("SELECT \"{$nameColumn}\" FROM \"{$table}\" WHERE \"{$keyColumn}\" = :id", ['id' => $id]);

        return $name === null ? null : (string) $name;
    }

    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function header(array $user): array
    {
        return [
            'id' => (string) $user['Id'],
            'firstName' => (string) ($user['FirstName'] ?? ''),
            'lastName' => (string) ($user['LastName'] ?? ''),
            'accountStatus' => self::STATUS_NAMES[(int) $user['AccountStatus']] ?? 'Unknown',
            'accountStatusLabel' => self::statusLabel((int) $user['AccountStatus']),
        ];
    }

    private static function statusLabel(int $status): string
    {
        return $status === self::STATUS_PENDING ? 'Pending activation' : (self::STATUS_NAMES[$status] ?? 'Unknown');
    }

    /**
     * @param array<string,bool> $flags
     * @return array<string,bool>
     */
    private static function flagsOut(array $flags): array
    {
        $out = [];
        foreach ($flags as $column => $value) {
            $out[lcfirst($column)] = $value;
        }

        return $out;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function guid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
