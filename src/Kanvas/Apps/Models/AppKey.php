<?php

declare(strict_types=1);

namespace Kanvas\Apps\Models;

use Baka\Casts\Json;
use Baka\Support\Str;
use Baka\Traits\UuidTrait;
use GeneaLabs\LaravelModelCaching\Traits\Cachable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Apps\Enums\AppKeyOperationsModeEnum;
use Kanvas\Models\BaseModel;
use Kanvas\Users\Models\Users;
use Override;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * AppPlan Model.
 *
 * @property string $client_id
 * @property string $name
 * @property string $client_secret_id
 * @property int $apps_id
 * @property int $users_id
 * @property string $scope
 * @property string|null $last_used_date
 * @property ?string $expires_at = null
 * @property bool $alert_on_new_source
 * @property ?array<int, string> $allowed_ips IPs or CIDR ranges, none for anywhere
 * @property ?AppKeyOperationsModeEnum $operations_mode
 * @property ?array<string, bool> $allowed_operations operation => whether it needs a signed-in person
 * @property string $created_at
 * @property ?string $updated_at = null
 * @property int $is_deleted
 */
class AppKey extends BaseModel
{
    use Cachable;
    use UuidTrait;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'apps_keys';

    /**
     * The attributes that should not be mass assignable.
     *
     * @var array
     */
    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'alert_on_new_source' => 'boolean',
            'allowed_ips' => Json::class,
            'operations_mode' => AppKeyOperationsModeEnum::class,
            'allowed_operations' => Json::class,
        ];
    }

    protected $primaryKey = 'client_id';
    public $incrementing = false;
    protected $keyType = 'string';

    /**
     * Boot function from laravel.
     *
     * @return void
     */
    public static function bootUuidTrait()
    {
        static::creating(function ($model) {
            $model->client_id = $model->client_id ?? (string) Str::uuid();
        });
    }

    #[Override]
    public function user(): BelongsTo
    {
        return $this->belongsTo(Users::class, 'users_id', 'id');
    }

    public function isHeldBy(int $userId): bool
    {
        return (int) $this->users_id === $userId;
    }

    /**
     * The secret as the API may answer it: enough to recognise the key by, unless keys are readable.
     */
    public function readableSecret(): string
    {
        return config('kanvas.app_key.secret_readable')
            ? $this->client_secret_id
            : '****' . substr($this->client_secret_id, -4);
    }

    public function hasExpired(): bool
    {
        return ! empty($this->expires_at) && $this->expires_at < date('Y-m-d H:i:s');
    }

    public function allowsIp(string $ip): bool
    {
        return empty($this->allowed_ips) || IpUtils::checkIp($ip, $this->allowed_ips);
    }

    public function hasOpenOperations(): bool
    {
        return in_array($this->operations_mode, [null, AppKeyOperationsModeEnum::OPEN], true);
    }

    public function enforcesOperations(): bool
    {
        return $this->operations_mode === AppKeyOperationsModeEnum::ENFORCE;
    }

    public function allowsOperation(string $operation, bool $signedIn): bool
    {
        $needsSignIn = $this->allowed_operations[$operation] ?? null;

        return $needsSignIn !== null && ($signedIn || ! $needsSignIn);
    }
}
