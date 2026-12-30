<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Actions;

use Baka\Enums\StateEnums;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Filesystem\Repositories\FilesystemEntitiesRepository;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Workflow\Enums\WorkflowEnum;

class AttachFilesystemAction
{
    // Parallel attaches to one entity deadlock on the link table's unique index; the loser can simply run again.
    private const int DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        protected Filesystem $filesystem,
        protected EloquentModel $entity
    ) {
    }

    public function execute(string $fieldName, ?int $id = null, ?float $weight = 0): FilesystemEntities
    {
        return DB::connection('ecosystem')->transaction(function () use ($fieldName, $id, $weight) {
            $systemModule = SystemModulesRepository::getByModelName($this->entity::class, $this->filesystem->app);
            $update = (int) $id > 0;
            $allowDuplicateFiles = $this->filesystem->app->get(AppSettingsEnums::FILESYSTEM_ALLOW_DUPLICATE_FILES_BY_NAME->getValue());

            if ($update) {
                // If we're updating an existing record, get it by ID
                $fileEntity = FilesystemEntitiesRepository::getByIdAndEntity((int) $id, $this->entity);
            } else {
                // Based on the DB structure, we know the uniqueentityfilesytem constraint is on:
                // filesystem_id, entity_id, companies_id, system_modules_id

                // First, we'll look for an existing record with the same unique constraint
                // This will prevent any duplication for this filesystem and entity
                $existingEntity = FilesystemEntities::where([
                    'filesystem_id' => $this->filesystem->getKey(),
                    'entity_id' => $this->entity->getKey(),
                    'companies_id' => $this->entityCompanyId(),
                    'system_modules_id' => $systemModule->getKey(),
                ])->first();

                if ($existingEntity) {
                    // If we found a record with the same unique constraint, use it
                    $fileEntity = $existingEntity;
                } else {
                    // If we're not allowing duplicate files by name, check if there's
                    // already a file for this entity with the same field_name
                    if (! $allowDuplicateFiles) {
                        $existingByFieldName = FilesystemEntities::where([
                            'entity_id' => $this->entity->getKey(),
                            'system_modules_id' => $systemModule->getKey(),
                            'field_name' => $fieldName,
                            'is_deleted' => StateEnums::NO->getValue(),
                        ])->first();

                        if ($existingByFieldName) {
                            // If we found a record with the same field name, use it
                            // and update its filesystem_id
                            $fileEntity = $existingByFieldName;
                            $fileEntity->filesystem_id = $this->filesystem->getKey();
                            $fileEntity->weight = $weight ?? $fileEntity->weight;
                            $fileEntity->saveOrFail();
                        } else {
                            // No existing record found, create a new one
                            $fileEntity = $this->createFileEntity($fieldName, $systemModule, $weight);
                        }
                    } else {
                        // We allow duplicate files by name, so create a new one
                        $fileEntity = $this->createFileEntity($fieldName, $systemModule, $weight);
                    }
                }
            }

            // Check if we need to update the record
            if ($fileEntity->filesystem_id != $this->filesystem->getKey()) {
                $fileEntity->filesystem_id = $this->filesystem->getKey();
                $runUpdate = true;
            }

            if ($fileEntity->field_name != $fieldName) {
                $fileEntity->field_name = $fieldName;
                $runUpdate = true;
            }

            if ($fileEntity->is_deleted == StateEnums::YES->getValue()) {
                $fileEntity->is_deleted = StateEnums::NO->getValue();
                $runUpdate = true;
            }

            // Now update fields if necessary
            $needsUpdate = false;

            // Update field_name if needed
            if ($fileEntity->field_name != $fieldName) {
                $fileEntity->field_name = $fieldName;
                $needsUpdate = true;
            }

            if ($fileEntity->weight != $weight) {
                $fileEntity->weight = $weight;
                $needsUpdate = true;
            }

            // Ensure it's not marked as deleted
            if ($fileEntity->is_deleted == StateEnums::YES->getValue()) {
                $fileEntity->is_deleted = StateEnums::NO->getValue();
                $needsUpdate = true;
            }

            // Save changes if needed
            if ($needsUpdate) {
                $fileEntity->saveOrFail();
            }

            // Flush cache if method exists
            if (method_exists($fileEntity, 'flushCache')) {
                //   $fileEntity->flushCache();
            }

            // Fire events after successful database operations. $entity is typed as a bare
            // EloquentModel, and hasWorkflow() comes from KanvasModelTrait — a model without it
            // (FiscalPeriod) reaches here and fatals, so probe it the way clearLightHouseCache is.
            if (method_exists($this->entity, 'hasWorkflow') && $this->entity->hasWorkflow()) {
                $this->entity->fireWorkflow(
                    WorkflowEnum::ATTACH_FILE->value,
                    true,
                    [
                        'app' => $this->filesystem->app,
                        'company' => $this->filesystem->company,
                    ]
                );
            }

            if ($fileEntity->hasWorkflow()) {
                $fileEntity->fireWorkflow(
                    WorkflowEnum::CREATED->value,
                    true,
                    [
                        'app' => $this->filesystem->app,
                        'company' => $this->filesystem->company,
                    ]
                );
            }

            if (method_exists($this->entity, 'clearLightHouseCache')) {
                $this->entity->clearLightHouseCacheJob();
            }

            if (method_exists($this->entity, 'searchable')) {
                if ($this->entity->shouldBeSearchable()) {
                    $this->entity->searchable();
                } else {
                    $this->entity->unsearchable();
                }
            }

            return $fileEntity;
        }, self::DEADLOCK_ATTEMPTS);
    }

    /**
     * The link row must carry the entity's tenant, not the file's. The entity's `files` query filters
     * on `filesystem_entities.companies_id`, so a file uploaded by a user whose current company differs
     * from the record's (staff, an agent user) would otherwise attach fine and never show up.
     */
    private function entityCompanyId(): int
    {
        return (int) ($this->entity->companies_id ?? $this->filesystem->companies_id);
    }

    /**
     * Helper method to create a new file entity with proper error handling
     */
    private function createFileEntity(
        string $fieldName,
        SystemModules $systemModule,
        ?float $weight = 0
    ): FilesystemEntities {
        try {
            // Try to create the entity
            return FilesystemEntities::firstOrCreate([
                'entity_id' => $this->entity->getKey(),
                'system_modules_id' => $systemModule->getKey(),
                'companies_id' => $this->entityCompanyId(),
                'filesystem_id' => $this->filesystem->getKey(),
                'field_name' => $fieldName,
            ], [
                'weight' => $weight,
                'is_deleted' => StateEnums::NO->getValue(),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Someone else created this record between our check and our insert
            // Find the record that was created
            $existingEntity = FilesystemEntities::where([
                'filesystem_id' => $this->filesystem->getKey(),
                'entity_id' => $this->entity->getKey(),
                'companies_id' => $this->entityCompanyId(),
                'field_name' => $fieldName,
                'system_modules_id' => $systemModule->getKey(),
            ])->first();

            if ($existingEntity) {
                // Return the existing entity
                return $existingEntity;
            }

            // If it's not a duplicate key error or we couldn't find the record, rethrow
            throw $e;
        }
    }
}
