<?php

declare(strict_types=1);

namespace Kanvas\Apps\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Enums\AppKeyOperationResultEnum;
use Override;

/**
 * @property int $id
 * @property string $client_id
 * @property int $apps_id
 * @property string $operation
 * @property bool $signed_in
 * @property string $client product name at the start of the user agent
 * @property string $ip the last one seen
 * @property ?AppKeyOperationResultEnum $result the last one; null on rows older than the column
 * @property string $first_seen_at
 * @property string $last_seen_at
 */
class AppKeyOperation extends Model
{
    use MassPrunable;

    public const int RETENTION_DAYS = 90;

    protected $table = 'apps_keys_operations';
    protected $connection = 'ecosystem';
    protected $guarded = [];
    public $timestamps = false;

    #[Override]
    protected function casts(): array
    {
        return [
            'signed_in' => 'boolean',
            'result' => AppKeyOperationResultEnum::class,
        ];
    }

    public function prunable(): Builder
    {
        return static::query()->where('last_seen_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
