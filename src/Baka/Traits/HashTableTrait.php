<?php

declare(strict_types=1);

namespace Baka\Traits;

use Baka\Contracts\HashTableInterface;
use Baka\Support\SecretSetting;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Redis;
use Kanvas\Exceptions\ConfigurationException;

trait HashTableTrait
{
    private const string REDIS_NULL_MARKER = '__NULL__';

    protected ?Model $settingsModel = null;

    /**
     * Get the primary key of this model, this will only work on model with just 1 primary key.
     */
    protected function getSettingsPrimaryKey(): string
    {
        return $this->table . '_' . $this->getKeyName();
    }

    /**
     * Get the settings primary key for faster Redis access.
     */
    public function getSettingsRedisPrimaryKey(): string
    {
        return Str::simpleSlug(get_class($this) . '_settings_' . $this->getKey());
    }

    /**
     * Set the setting model.
     */
    protected function createSettingsModel(): void
    {
        $class = get_class($this) . 'Settings';

        $this->settingsModel = new $class();
    }

    /**
     * Get the foreign key used in the settings table for this model.
     */
    protected function getSettingsForeignKey(): string
    {
        return $this->getTable() === 'companies' ? 'companies_id' : 'apps_id';
    }

    protected function getSettingsTable(): string
    {
        return $this->getTable() . '_settings';
    }

    /**
     * A secret stays one: whoever writes over it does not have to know that it is.
     */
    public function set(string $key, mixed $value, bool|int $isPublic = 0): bool
    {
        if ($value === null) {
            return false;
        }

        return ! self::isEncryptedValue($value) && $this->isSecret($key)
            ? $this->setEncrypted($key, $value)
            : $this->writeSetting($key, $value, $isPublic);
    }

    private function writeSetting(string $key, mixed $value, bool|int $isPublic = 0): bool
    {
        $this->createSettingsModel();

        if (! is_object($this->settingsModel)) {
            throw new ConfigurationException(
                'ModelSettingsTrait need to have a settings model configure, check the model setting exists for this class' . get_class($this)
            );
        }

        $isAudited = $this->isAuditedSetting($key);
        $previousValue = $isAudited ? $this->getRawValue($key) : null;

        // Set in Redis first
        $this->setInRedis($key, $value);

        $settingsModelClass = get_class($this->settingsModel);
        $primaryKey = $this->getSettingsPrimaryKey();

        $value = Str::jsonToArray($value);
        $isPublic = $isPublic && ! self::isEncryptedValue($value) && ! SecretSetting::isCredential($key, $value);

        // Use upsert for atomic insert/update
        $settingsModelClass::upsert(
            [
                [
                    $primaryKey => $this->getKey(),
                    'name' => $key,
                    'value' => is_array($value) ? json_encode($value) : $value,
                    'is_public' => (int) $isPublic,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ],
            [$primaryKey, 'name'], // unique columns
            ['value', 'is_public', 'updated_at'] // columns to update on conflict
        );

        if ($isAudited) {
            $this->auditSettingChange($key, $previousValue, $this->getRawValue($key));
        }

        return true;
    }

    /**
     * Never public: public settings are served to unauthenticated clients.
     */
    public function setEncrypted(string $key, mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        $plain = is_array($value) ? json_encode($value) : (string) $value;

        return $this->writeSetting($key, HashTableInterface::SECRET_PREFIX . Crypt::encryptString($plain));
    }

    /**
     * Encrypts the value a setting already has. False when there is nothing to encrypt.
     * Goes by the row, because the cached value can differ from it after a rolled-back write.
     */
    public function markAsSecret(string $key): bool
    {
        $this->createSettingsModel();
        $value = $this->getSettingsByKey($key)?->value;

        return ! self::isEncryptedValue($value) && $this->setEncrypted($key, $value);
    }

    /**
     * The way back from markAsSecret(). The setting stays private.
     */
    public function unmarkAsSecret(string $key): bool
    {
        return $this->isSecret($key) && $this->writeSetting($key, $this->decrypt($this->getRawValue($key)));
    }

    /**
     * Unlike get(), it does not cache that a setting is missing: del() would then report it as deleted.
     */
    public function isSecret(string $key): bool
    {
        $value = Redis::hGet($this->getSettingsRedisPrimaryKey(), $key);

        if ($value === false) {
            $this->createSettingsModel();
            $value = $this->getSettingsByKey($key)?->value;
        }

        return self::isEncryptedValue($value);
    }

    public static function isEncryptedValue(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, HashTableInterface::SECRET_PREFIX);
    }

    /**
     * @param array<array-key, array{name: string, data: mixed}> $settings
     * @throws ConfigurationException
     */
    public function setAll(array $settings, bool|int $isPublic = false): bool
    {
        if (empty($settings)) {
            return false;
        }

        foreach ($settings as $setting) {
            $isPublic = $setting['public'] ?? $isPublic;
            $value = $setting['data'] ?? $setting['value'] ?? null;
            if ($value === null) {
                continue;
            }

            $this->set($setting['name'], $value, $isPublic);
        }

        return true;
    }

    /**
     * Get the settings by its key.
     */
    protected function getSettingsByKey(string $key): mixed
    {
        return $this->settingsModel
            ->where($this->getSettingsPrimaryKey(), $this->getKey())
            ->where('name', $key)->first();
    }

    /**
     * Get all the setting of a given record.
     */
    public function getAllSettings(
        bool $onlyPublicSettings = false,
        bool $publicFormat = false,
        bool $fromRedis = true
    ): array {
        if ($fromRedis && ! empty($listOfSettings = $this->getAllFromRedis())) {
            return $this->formatSettingsOutput($listOfSettings, $onlyPublicSettings, $publicFormat);
        }

        $this->createSettingsModel();

        $allSettings = [];
        if ($onlyPublicSettings) {
            $settings = $this->settingsModel::where($this->getSettingsPrimaryKey(), $this->getId())
                ->isPublic()
                ->get();
        } else {
            $settings = $this->settingsModel::where($this->getSettingsPrimaryKey(), $this->getId())->get();
        }

        foreach ($settings as $setting) {
            // A row keeps the flag it was saved with.
            if ($onlyPublicSettings && self::isHiddenSetting($setting->name, $setting->value, true)) {
                continue;
            }

            if (! $publicFormat) {
                $allSettings[$setting->name] = $setting->value;
            } else {
                $allSettings[$setting->name] = [
                    'value' => $setting->value,
                    'public' => (bool) $setting->is_public,
                ];
            }
        }

        return $allSettings;
    }

    public function getAll(bool $onlyPublicSettings = false, bool $publicFormat = false, bool $fromRedis = true): array
    {
        return $this->getAllSettings($onlyPublicSettings, $publicFormat, $fromRedis);
    }

    /**
     * The settings a signed-in user may read: everything that is not a credential.
     */
    public function getReadableSettings(): array
    {
        $settings = array_filter(
            $this->getAllSettings(publicFormat: true, fromRedis: false),
            static fn (array $setting, string|int $name): bool => ! self::isHiddenSetting(
                (string) $name,
                $setting['value'],
                $setting['public']
            ),
            ARRAY_FILTER_USE_BOTH
        );

        return array_map(static fn (array $setting): mixed => $setting['value'], $settings);
    }

    public function getReadableSetting(string $key): mixed
    {
        $value = $this->get($key);

        if (! $this->isSecret($key) && ! SecretSetting::isHidden($key, $value, isPublic: false)) {
            return $value;
        }

        return $this->getReadableSettings()[$key] ?? null;
    }

    public static function isHiddenSetting(string $name, mixed $value, bool $isPublic): bool
    {
        return self::isEncryptedValue($value) || SecretSetting::isHidden($name, $value, $isPublic);
    }

    /**
     * Get all the settings from Redis.
     */
    public function getAllFromRedis(): array
    {
        $fields = Redis::hGetAll(
            $this->getSettingsRedisPrimaryKey(),
        );

        $result = [];
        foreach ($fields as $key => $value) {
            if ($value === self::REDIS_NULL_MARKER) {
                continue;
            }
            $result[$key] = Str::jsonToArray($value);
        }

        return $result;
    }

    /**
     * Get all settings from Redis with pagination.
     */
    public function getAllSettingsFromRedisPaginated(int $limit = 25, int $page = 1): array
    {
        $keys = Redis::hKeys($this->getSettingsRedisPrimaryKey());

        if (empty($keys)) {
            return [
                'results' => [],
                'total' => 0,
                'per_page' => $limit,
            ];
        }

        $perPage = $limit;
        $total = count($keys);

        // Calculate start and end indexes for slicing
        $start = ($page - 1) * $perPage;
        $end = $start + $perPage - 1;

        // Slice the keys to get the current page's keys
        $paginatedKeys = array_slice($keys, $start, $perPage);

        // Fetch the values for the paginated keys using hMGet
        $values = Redis::hMGet($this->getSettingsRedisPrimaryKey(), $paginatedKeys);

        // Combine keys and values into the final paginated result
        $paginatedResult = [];
        foreach ($paginatedKeys as $index => $key) {
            $paginatedResult[] = [
                'name' => $key,
                'value' => Str::jsonToArray($values[$index]),
                'entity_id' => $this->getKey(),
            ];
        }

        return [
            'results' => $paginatedResult,
            'total' => $total,
            'per_page' => $perPage,
        ];
    }

    /**
     * Format settings output based on requirements.
     */
    protected function formatSettingsOutput(
        array $settings,
        bool $onlyPublicSettings = false,
        bool $publicFormat = false
    ): array {
        // If no filtering or formatting is needed, return as-is
        if (! $onlyPublicSettings && ! $publicFormat) {
            return $settings;
        }

        // Since Redis doesn't currently store is_public info, we need to fallback to DB
        // for public filtering. This keeps the existing Redis format intact.
        return $this->getAllSettings($onlyPublicSettings, $publicFormat, false);
    }

    public function get(string $key, mixed $defaultValue = null): mixed
    {
        $value = $this->getRawValue($key);

        return $value === null ? $defaultValue : $this->decodeSettingValue($value);
    }

    public function getBool(string $key, bool $default = false): bool
    {
        return filter_var($this->get($key, $default), FILTER_VALIDATE_BOOL);
    }

    private function getRawValue(string $key): mixed
    {
        $redisKey = $this->getSettingsRedisPrimaryKey();
        $value = Redis::hGet($redisKey, $key);

        if ($value !== false) {
            return $value === self::REDIS_NULL_MARKER ? null : $value;
        }

        $this->createSettingsModel();
        $setting = $this->getSettingsByKey($key);

        if (is_object($setting)) {
            $this->setInRedis($key, $setting->value);

            return $setting->value;
        }

        // Cache the "not found" state to prevent future database queries
        Redis::hSet($redisKey, $key, self::REDIS_NULL_MARKER);

        return null;
    }

    private function decodeSettingValue(mixed $value): mixed
    {
        return Str::jsonToArray(self::isEncryptedValue($value) ? $this->decrypt($value) : $value);
    }

    private function decrypt(string $value): string
    {
        return Crypt::decryptString(substr($value, strlen(HashTableInterface::SECRET_PREFIX)));
    }

    /**
     * Set setting in Redis.
     */
    protected function setInRedis(string $key, mixed $value): bool
    {
        return (bool) Redis::hSet(
            $this->getSettingsRedisPrimaryKey(),
            $key,
            ! is_array($value) ? $value : json_encode($value)
        );
    }

    protected function isAuditedSetting(string $key): bool
    {
        return false;
    }

    protected function auditSettingChange(string $key, mixed $previousValue, mixed $currentValue): void
    {
    }

    /**
     * Delete element.
     */
    public function deleteHash(string $key): bool
    {
        $isAudited = $this->isAuditedSetting($key);
        $previousValue = $isAudited ? $this->getRawValue($key) : null;

        // Redis first and regardless of the row: a value cached without one (a rolled-back write)
        // would otherwise be read back forever.
        $cached = (bool) Redis::hDel(
            $this->getSettingsRedisPrimaryKey(),
            $key
        );

        $this->createSettingsModel();
        $record = $this->getSettingsByKey($key);
        $isDeleted = $record ? (bool) $record->delete() : $cached;

        if ($isAudited) {
            $this->auditSettingChange($key, $previousValue, null);
        }

        return $isDeleted;
    }

    public function del(string $key): bool
    {
        return $this->deleteHash($key);
    }

    /**
     * Delete all settings from Redis.
     */
    protected function deleteAllSettingsFromRedis(): bool
    {
        return (bool) Redis::del(
            $this->getSettingsRedisPrimaryKey(),
        );
    }

    /**
     * Remove all the settings from the entity.
     */
    public function deleteAllSettings(): bool
    {
        $this->deleteAllSettingsFromRedis();

        $this->createSettingsModel();
        $settings = $this->settingsModel::where($this->getSettingsPrimaryKey(), $this->getId())->get();

        foreach ($settings as $setting) {
            $setting->delete();

            if ($this->isAuditedSetting($setting->name)) {
                $this->auditSettingChange($setting->name, $setting->value, null);
            }
        }

        return true;
    }

    /**
     * If something happened to Redis and we need to re-insert all the settings
     * for this entity, we run this method.
     */
    public function reGenerateRedisSettings(): void
    {
        foreach ($this->getAllSettings(fromRedis: false) as $key => $value) {
            $this->setInRedis((string) $key, $value);
        }
    }

    /**
     * Re-cache settings (alias for reGenerateRedisSettings).
     */
    public function reCacheSettings(): void
    {
        $this->reGenerateRedisSettings();
    }

    public static function getByCustomFieldBuilder(string $name, mixed $value): Builder
    {
        $instance = new static();
        $settingsTable = $instance->getSettingsTable();
        $foreignKey = $instance->getSettingsForeignKey();

        return self::join($settingsTable, $instance->getTable() . '.id', '=', $settingsTable . '.' . $foreignKey)
            ->where($settingsTable . '.name', $name)
            ->when($value !== null, function ($query) use ($settingsTable, $value) {
                $query->where($settingsTable . '.value', $value);
            })
            ->where($instance->getTable() . '.is_deleted', 0)
            ->select($instance->getTable() . '.*');
    }

    public static function getByCustomField(string $name, mixed $value): ?Model
    {
        return self::getByCustomFieldBuilder($name, $value)
            ->first();
    }
}
