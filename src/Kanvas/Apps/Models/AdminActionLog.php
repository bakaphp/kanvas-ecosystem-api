<?php

declare(strict_types=1);

namespace Kanvas\Apps\Models;

use Baka\Casts\Json;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Enums\AdminCredentialEnum;
use Override;

/**
 * @property int $id
 * @property int $apps_id
 * @property ?int $users_id
 * @property ?string $client_id
 * @property AdminCredentialEnum $credential
 * @property string $action
 * @property ?array $arguments
 * @property string $ip
 * @property ?string $user_agent
 * @property bool $succeeded
 * @property ?string $error
 * @property string $created_at
 */
class AdminActionLog extends Model
{
    use MassPrunable;

    public const int RETENTION_DAYS = 365;

    protected $table = 'admin_action_logs';
    protected $connection = 'ecosystem';
    protected $guarded = [];
    public $timestamps = false;

    #[Override]
    protected function casts(): array
    {
        return [
            'credential' => AdminCredentialEnum::class,
            'arguments' => Json::class,
            'succeeded' => 'boolean',
        ];
    }

    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
