<?php

declare(strict_types=1);

namespace WorkBC\AdminV2\Services;

use WorkBC\AdminV2\Db\Database;
use WorkBC\AdminV2\Http\HttpException;
use WorkBC\AdminV2\Support\DisplayName;
use WorkBC\AdminV2\Support\SettingsCacheInvalidator;

/** System settings – port of SystemSettings/SettingsController. */
final class SystemSettingService
{
    public const FIELD_TYPES = [0 => 'Unknown', 1 => 'SingleLineText', 2 => 'MultiLineText', 3 => 'Number', 4 => 'Boolean', 5 => 'Html'];

    /** Settings that may be saved empty. */
    private const OPTIONAL_VALUES = [
        'jbAccount.dashboard.notification1Body',
        'jbAccount.dashboard.notification1Title',
        'jbAccount.dashboard.notification2Body',
        'jbAccount.dashboard.notification2Title',
    ];

    private const SELECT = 'SELECT s."Name", s."Value", s."Description", s."FieldType", s."DefaultValue", s."DateUpdated",
                                   a."DisplayName" AS "ModifiedBy"
                              FROM "SystemSettings" s
                              LEFT JOIN "AdminUsers" a ON a."Id" = s."ModifiedByAdminUserId"';

    public function __construct(private readonly Database $db, private readonly SettingsCacheInvalidator $cache)
    {
    }

    /** @return list<array<string,mixed>> */
    public function list(): array
    {
        return array_map($this->present(...), $this->db->select(self::SELECT . ' ORDER BY s."Name"'));
    }

    /** @return array<string,mixed> */
    public function get(string $name): array
    {
        $row = $this->db->first(self::SELECT . ' WHERE s."Name" = :name', ['name' => $name]);
        if ($row === null) {
            throw HttpException::notFound('Setting not found');
        }

        return $this->present($row);
    }

    /**
     * @return array{setting: array<string,mixed>, cacheInvalidated: bool}
     */
    public function update(string $name, ?string $value, int $currentAdminId): array
    {
        $current = $this->get($name);
        $valueIsOptional = in_array($name, self::OPTIONAL_VALUES, true);
        $type = $current['fieldType'];
        $value ??= '';

        if ($type === 'Boolean') {
            // Stored as "1" / "0", the values the .NET admin's Yes/No radio buttons posted.
            if (!in_array($value, ['1', '0'], true)) {
                throw HttpException::validation(['value' => 'Please complete all fields']);
            }
        } elseif ($type === 'Number') {
            if (trim($value) === '') {
                throw HttpException::validation(['value' => 'Please complete all fields']);
            }
            if (!is_numeric(trim($value))) {
                throw HttpException::validation(['value' => 'Enter a number']);
            }
            $value = trim($value);
        } elseif (in_array($type, ['SingleLineText', 'MultiLineText', 'Html'], true)) {
            if ($value === '' && !$valueIsOptional) {
                throw HttpException::validation(['value' => 'Please complete all fields']);
            }
        } else {
            throw new HttpException(409, 'This setting has an unknown field type and cannot be edited here.');
        }

        if ($value !== (string) $current['value']) {
            $this->db->execute(
                'UPDATE "SystemSettings" SET "Value" = :value, "DateUpdated" = :now, "ModifiedByAdminUserId" = :admin WHERE "Name" = :name',
                ['value' => $value, 'now' => Database::now(), 'admin' => $currentAdminId, 'name' => $name],
            );
        }

        return ['setting' => $this->get($name), 'cacheInvalidated' => $this->cache->invalidate()];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function present(array $row): array
    {
        return [
            'name' => (string) $row['Name'],
            'value' => (string) ($row['Value'] ?? ''),
            'description' => (string) ($row['Description'] ?? ''),
            'fieldType' => self::FIELD_TYPES[(int) $row['FieldType']] ?? 'Unknown',
            'defaultValue' => (string) ($row['DefaultValue'] ?? ''),
            'dateUpdated' => $row['DateUpdated'],
            'valueIsOptional' => in_array((string) $row['Name'], self::OPTIONAL_VALUES, true),
            'modifiedBy' => $row['ModifiedBy'] === null ? null : DisplayName::clean((string) $row['ModifiedBy']),
        ];
    }
}
