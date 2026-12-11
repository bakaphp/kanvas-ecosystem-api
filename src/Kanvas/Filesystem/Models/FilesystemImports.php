<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\CustomFields\Traits\HasCustomFields;
use Kanvas\Filesystem\Enums\FilesystemImportOriginEnum;
use Kanvas\Filesystem\Observers\FilesystemImportObserver;
use Kanvas\Imports\Models\ImportSource;
use Kanvas\Models\BaseModel;
use Kanvas\Regions\Models\Regions;
use Kanvas\Users\Models\Users;
use Override;

/**
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $users_id
 * @property int $regions_id
 * @property int $companies_id
 * @property int $companies_branches_id
 * @property int $filesystem_id
 * @property int|null $filesystem_mapper_id
 * @property int|null $import_sources_id
 * @property FilesystemImportOriginEnum|null $origin
 * @property string|null $results
 * @property string|null $exception
 * @property string $status
 * @property int $is_deleted
 * @property array<string, mixed>|null $extra
 * @property string $created_at
 * @property string|null $updated_at
 * @property string|null $finished_at
 */
#[ObservedBy([FilesystemImportObserver::class])]
class FilesystemImports extends BaseModel
{
    use UuidTrait;
    use HasCustomFields;

    public const int STUCK_AFTER_HOURS = 2;

    public $table = 'filesystem_imports';
    protected $guarded = [];

    #[Override]
    public function casts(): array
    {
        return [
            'results' => Json::class,
            'exception' => Json::class,
            'extra' => Json::class,
            'origin' => FilesystemImportOriginEnum::class,
        ];
    }

    public function importSource(): BelongsTo
    {
        return $this->belongsTo(ImportSource::class, 'import_sources_id', 'id');
    }

    /**
     * @return array{total_items: int, succeeded: int, failed: int}|null
     */
    public function summary(): ?array
    {
        $summary = $this->results['summary'] ?? null;
        if (! is_array($summary)) {
            return null;
        }

        return [
            'total_items' => (int) ($summary['total_items'] ?? 0),
            'succeeded' => (int) ($summary['total_process_successfully'] ?? 0),
            'failed' => (int) ($summary['total_process_failed'] ?? 0),
        ];
    }

    /**
     * A finished import stores its per-row errors as a list; a failed one stores a single
     * {message} object.
     */
    public function errorsCount(): int
    {
        $exception = $this->exception;
        if (! is_array($exception) || $exception === []) {
            return 0;
        }

        return array_is_list($exception) ? count($exception) : 1;
    }

    /**
     * A mapper-driven or inline import is started by the observer, so it can be started again. A JSONL
     * spool sent through the API is dispatched by its own resolver: its caller resends it instead.
     */
    public function isRestartable(): bool
    {
        return $this->filesystem_mapper_id !== null || isset($this->extra['inline_product_import']);
    }

    public function isRetryable(): bool
    {
        if (! $this->isRestartable()) {
            return false;
        }

        if ($this->status === 'failed') {
            return true;
        }

        $lastTouched = Carbon::parse($this->updated_at ?? $this->created_at);

        return in_array($this->status, ['pending', 'processing'], true)
            && $lastTouched->lt(now()->subHours(self::STUCK_AFTER_HOURS));
    }

    public function markFailed(string $message): void
    {
        $this->update([
            'status' => 'failed',
            'exception' => ['message' => $message],
            'finished_at' => now(),
        ]);
    }

    public function regions(): BelongsTo
    {
        return $this->belongsTo(Regions::class, 'regions_id', 'id');
    }

    public function filesystemMapper(): BelongsTo
    {
        return $this->belongsTo(FilesystemMapper::class, 'filesystem_mapper_id', 'id');
    }

    public function filesystem(): BelongsTo
    {
        return $this->belongsTo(Filesystem::class, 'filesystem_id', 'id');
    }

    public function companiesBranches(): BelongsTo
    {
        return $this->belongsTo(CompaniesBranches::class, 'companies_branches_id', 'id');
    }

    public function users(): BelongsTo
    {
        return $this->belongsTo(
            Users::class,
            'users_id',
            'id'
        );
    }
}
