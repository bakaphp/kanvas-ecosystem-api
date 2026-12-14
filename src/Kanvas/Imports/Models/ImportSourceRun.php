<?php

declare(strict_types=1);

namespace Kanvas\Imports\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Kanvas\Filesystem\Models\FilesystemImports;
use Kanvas\Imports\DataTransferObject\ImportRunResult;
use Kanvas\Imports\Enums\ImportRunStatusEnum;
use Kanvas\Imports\Enums\ImportRunTriggerEnum;
use Kanvas\Models\BaseModel;
use Kanvas\Users\Models\Users;
use Override;

/**
 * One run of an import source, kept so a skipped or failed night stays visible after the next run
 * overwrites the source's `last_*` columns. Dry runs are not recorded.
 *
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property int $import_sources_id
 * @property int|null $filesystem_imports_id
 * @property int|null $users_id
 * @property ImportRunTriggerEnum $trigger
 * @property ImportRunStatusEnum $status
 * @property string|null $message
 * @property list<array{pattern: string, matched: string|null, downloaded: bool}> $files
 * @property int $rows
 * @property int $skipped_rows
 * @property int|null $unpublished_count
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 */
class ImportSourceRun extends BaseModel
{
    use UuidTrait;

    protected $table = 'import_source_runs';

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'files' => Json::class,
            'trigger' => ImportRunTriggerEnum::class,
            'status' => ImportRunStatusEnum::class,
            'is_deleted' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public static function queue(ImportSource $source, ?Users $requestedBy = null): self
    {
        return self::create([
            'apps_id' => $source->apps_id,
            'companies_id' => $source->companies_id,
            'import_sources_id' => $source->getId(),
            'users_id' => $requestedBy?->getId(),
            'trigger' => $requestedBy === null ? ImportRunTriggerEnum::SCHEDULE : ImportRunTriggerEnum::MANUAL,
            'status' => ImportRunStatusEnum::QUEUED,
            'files' => [],
        ]);
    }

    public function importSource(): BelongsTo
    {
        return $this->belongsTo(ImportSource::class, 'import_sources_id', 'id');
    }

    public function filesystemImport(): BelongsTo
    {
        return $this->belongsTo(FilesystemImports::class, 'filesystem_imports_id', 'id');
    }

    public function isUnfinished(): bool
    {
        return in_array($this->status, [ImportRunStatusEnum::QUEUED, ImportRunStatusEnum::RUNNING], true);
    }

    public function start(): void
    {
        $this->forceFill([
            'status' => ImportRunStatusEnum::RUNNING,
            'started_at' => now(),
        ])->save();
    }

    public function finish(ImportRunResult $result): void
    {
        $this->close($result->status, $result->message, [
            'files' => $result->files,
            'rows' => $result->rows,
            'skipped_rows' => $result->skippedRows,
            'unpublished_count' => $result->unpublishedCount,
            'filesystem_imports_id' => $result->filesystemImport?->getId(),
        ]);
    }

    public function fail(string $message): void
    {
        $this->close(ImportRunStatusEnum::FAILED, $message);
    }

    private function close(ImportRunStatusEnum $status, string $message, array $attributes = []): void
    {
        $this->forceFill([
            ...$attributes,
            'status' => $status,
            'message' => mb_substr($message, 0, 1000),
            'finished_at' => now(),
        ])->save();
    }
}
