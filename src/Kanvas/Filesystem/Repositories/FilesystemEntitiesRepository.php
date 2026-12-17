<?php

declare(strict_types=1);

namespace Kanvas\Filesystem\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\StateEnums;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;

class FilesystemEntitiesRepository
{
    /**
     * Get a filesystem entity.
     *
     * @psalm-suppress MixedReturnStatement
     */
    public static function getByIdAndEntity(int $id, Model $entity, bool $isDeleted = false): FilesystemEntities
    {
        $app = $entity->app ?? app(Apps::class);
        $systemModule = SystemModulesRepository::getByModelName($entity::class);
        $addCompanySql = null;

        // if (!(bool) $app->get('public_images')) {
        //     $companyId = Di::getDefault()->get('userData')->currentCompanyId();
        //     $addCompanySql = 'AND companies_id = :companies_id:';
        //     $bind['companies_id'] = $companyId;
        // }

        return FilesystemEntities::where('id', $id)
            ->where('system_modules_id', $systemModule->getKey())
            ->where('is_deleted', StateEnums::NO->getValue())
            ->whereRaw(
                "filesystem_id in (SELECT s.id from filesystem s WHERE s.apps_id = {$app->getKey()})"
            )
            ->firstOrFail();
    }

    public static function getFilesByEntity(Model $entity): Collection
    {
        return self::filesQuery(self::systemModuleIdsFor($entity))
            ->where('filesystem_entities.entity_id', '=', $entity->getKey())
            ->get();
    }

    /**
     * Files of many entities of one class in one query, grouped by entity id — for a list that
     * would otherwise run getFilesByEntity() (three queries) once per row.
     *
     * @param Collection<int, Model> $entities all of the same class
     *
     * @return SupportCollection<int|string, Collection<int, FilesystemEntities>>
     */
    public static function getFilesByEntities(Collection $entities): SupportCollection
    {
        if ($entities->isEmpty()) {
            return collect();
        }

        return self::filesQuery(self::systemModuleIdsFor($entities->first()))
            ->whereIn('filesystem_entities.entity_id', $entities->modelKeys())
            ->get()
            ->groupBy('entity_id');
    }

    /**
     * @return list<int|string>
     */
    private static function systemModuleIdsFor(Model $entity): array
    {
        $app = $entity->app ?? app(Apps::class);
        $systemModule = SystemModulesRepository::getByModelName($entity::class, $app);
        $legacySystemModule = SystemModulesRepository::getByModelName(
            SystemModules::getLegacyNamespace($entity::class),
            $app
        );

        $systemModuleIds = [$systemModule->getKey(), $legacySystemModule->getKey()];

        if ($entity instanceof Message) {
            $messageSystemModule = SystemModulesRepository::getByModelName(
                'Kanvas\Social\Models\Messages',
                $app
            );
            $systemModuleIds[] = $messageSystemModule->getKey();
        }

        return $systemModuleIds;
    }

    /**
     * @param list<int|string> $systemModuleIds
     */
    private static function filesQuery(array $systemModuleIds): Builder
    {
        $query = FilesystemEntities::join('filesystem', 'filesystem.id', '=', 'filesystem_entities.filesystem_id')
            ->whereIn('filesystem_entities.system_modules_id', $systemModuleIds)
            ->where('filesystem_entities.is_deleted', '=', StateEnums::NO->getValue())
            ->where('filesystem.is_deleted', '=', StateEnums::NO->getValue())
            ->select(
                'filesystem_entities.*',
                'filesystem.url',
                'filesystem.path',
                'filesystem.name',
                'filesystem.apps_id',
                'filesystem.users_id',
                'filesystem.size',
                'filesystem.file_type'
            );

        return FilesystemEntities::orderForDisplay($query);
    }

    /**
     * Get file from entity by name.
     *
     * @psalm-suppress MixedReturnStatement
     */
    public static function getFileFromEntityByNameBuilder(Model $entity, string $name): Builder
    {
        $app = $entity->app ?? app(Apps::class);
        $systemModule = SystemModulesRepository::getByModelName($entity::class, $app);

        return self::entityFileByNameBuilder($entity, $name, [$systemModule->getKey()]);
    }

    public static function getFileFromEntityByName(Model $entity, string $name): ?FilesystemEntities
    {
        return self::getFileFromEntityByNameBuilder($entity, $name)->orderBy('filesystem_entities.id', 'DESC')->first();
    }

    /**
     * For rows every app shares (a global catalog like integrations), where the file may hang off any
     * app's system module for the entity's class.
     */
    public static function getFileFromEntityByNameFromAnyApp(Model $entity, string $name): ?FilesystemEntities
    {
        return self::entityFileByNameBuilder(
            $entity,
            $name,
            SystemModulesRepository::getIdsByModelNameFromAnyAppQuery($entity::class)
        )->orderBy('filesystem_entities.id', 'DESC')->first();
    }

    /**
     * Get file from entity by ID.
     */
    public static function getFileFromEntityByIdBuilder(int $id): ?FilesystemEntities
    {
        return FilesystemEntities::join('filesystem', 'filesystem.id', '=', 'filesystem_entities.filesystem_id')
            ->where('filesystem_entities.id', '=', $id)
            ->where('filesystem_entities.is_deleted', '=', StateEnums::NO->getValue())
            ->where('filesystem.is_deleted', '=', StateEnums::NO->getValue())
            ->select(
                'filesystem_entities.*',
                'filesystem.url',
                'filesystem.path',
                'filesystem.name',
                'filesystem.apps_id',
                'filesystem.users_id',
                'filesystem.size',
                'filesystem.file_type'
            )->first();
    }

    /**
     * Get file from entity by ID.
     */
    public static function getFileFromEntityById(int $id): ?FilesystemEntities
    {
        return FilesystemEntities::join('filesystem', 'filesystem.id', '=', 'filesystem_entities.filesystem_id')
            ->where('filesystem_entities.id', '=', $id)
            ->where('filesystem_entities.is_deleted', '=', StateEnums::NO->getValue())
            ->where('filesystem.is_deleted', '=', StateEnums::NO->getValue())
            ->select(
                'filesystem_entities.*',
                'filesystem.url',
                'filesystem.path',
                'filesystem.name',
                'filesystem.apps_id',
                'filesystem.users_id',
                'filesystem.size',
                'filesystem.file_type'
            )->first();
    }

    /**
     * Given the entity delete all related files.
     *
     * @psalm-suppress MixedReturnStatement
     */
    public static function deleteAllFilesFromEntity(Model $entity): int
    {
        $app = $entity->app ?? app(Apps::class);
        $systemModule = SystemModulesRepository::getByModelName($entity::class, $app);

        return FilesystemEntities::where('entity_id', '=', $entity->getKey())
            ->where('filesystem_entities.system_modules_id', '=', $systemModule->getKey())
            ->delete();
    }

    /**
     * @param list<int>|Builder $systemModuleIds
     */
    private static function entityFileByNameBuilder(
        Model $entity,
        string $name,
        array|Builder $systemModuleIds
    ): Builder {
        return FilesystemEntities::join('filesystem', 'filesystem.id', '=', 'filesystem_entities.filesystem_id')
            ->where('filesystem_entities.entity_id', '=', $entity->getKey())
            ->whereIn('filesystem_entities.system_modules_id', $systemModuleIds)
            ->where('filesystem_entities.is_deleted', '=', StateEnums::NO->getValue())
            ->where('filesystem_entities.field_name', '=', $name)
            ->where('filesystem.is_deleted', '=', StateEnums::NO->getValue())
            ->select(
                'filesystem_entities.*',
                'filesystem.url',
                'filesystem.path',
                'filesystem.name',
                'filesystem.apps_id',
                'filesystem.users_id',
                'filesystem.size',
                'filesystem.file_type'
            );
    }
}
