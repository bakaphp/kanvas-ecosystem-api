<?php

declare(strict_types=1);

namespace Kanvas\Connectors\BrushCrazy\Concerns;

use Baka\Contracts\AppInterface;
use Baka\Enums\StateEnums;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Connectors\BrushCrazy\Enums\ConfigurationEnum;
use Kanvas\Connectors\BrushCrazy\Enums\CustomFieldEnum;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Filesystem\Repositories\FilesystemEntitiesRepository;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;

/**
 * For any model with HasFilesystemTrait and custom fields (Event themes and versions, Inventory
 * products); the attached-media record lives in a custom field on the entity itself.
 */
trait SyncsAttachedPhotos
{
    /**
     * Trimmed the way PaintingMapper::photos() trims it: a blank setting read as set would map no
     * photos and detach every one a previous run attached.
     */
    protected static function mediaBaseUrlOf(AppInterface $app): ?string
    {
        $url = $app->get(ConfigurationEnum::BRUSHCRAZY_MEDIA_BASE_URL->value);

        return is_string($url) ? Str::trimToNull($url) : null;
    }

    /**
     * Attaching through addFileFromUrl() records the URL only, but the link row fires its own
     * `created` workflow (and, on an EventVersion, a Lighthouse cache clear), so a photo is attached
     * only when its media id is new for that field, never on every re-sync.
     *
     * A changed or removed photo has only the link to the url the mirror attached soft-deleted, so a
     * photo someone uploaded in Kanvas under the same field name survives. What was attached is
     * recorded even when a later attach throws, so a retry does not attach the same photo twice.
     *
     * Kanvas wins a field: with FILESYSTEM_ALLOW_DUPLICATE_FILES_BY_NAME off (the default),
     * AttachFilesystemAction reuses the field's live link and repoints it, so attaching over a photo
     * uploaded in Kanvas would replace it. Such a field is left alone and not recorded, and the
     * mirror's photo is attached once the Kanvas one is gone. The field name stays `photo`: the site
     * reads `files` without filtering on it, and renaming would orphan every photo already attached.
     *
     * The record is checked against the live links: one whose link is gone is attached again, so a
     * lost link cannot keep a photo off the site for good. A photo is recorded before its link is
     * made or revived, so a worker that stops in between leaves a record the next sync checks, never
     * a live link the mirror does not know it owns. A recorded photo that ended up live next to a
     * Kanvas upload under the same field (an upload racing the attach) is detached, so Kanvas wins.
     *
     * The webhook and the incremental pull can sync the same entity at once; a record written ahead
     * of its link reads as stale to the other one, which would drop it and orphan the link. One sync
     * per entity runs at a time.
     *
     * @param  array<string, array{media_id: int, url: string}>  $files  field name => photo
     */
    protected function syncPhotos(Model $entity, array $files): void
    {
        Cache::lock('brushcrazy:photos:' . $entity->getTable() . ':' . $entity->getKey(), 120)
            ->block(30, fn () => $this->reconcilePhotos($entity, $files));
    }

    /**
     * @param  array<string, array{media_id: int, url: string}>  $files
     */
    private function reconcilePhotos(Model $entity, array $files): void
    {
        $attached = $this->attachedPhotos($entity);
        $live = $this->livePhotoLinks($entity);
        $stale = false;

        foreach ($attached as $field => $photo) {
            if ($photo['url'] === null) {
                continue;
            }

            if (! isset($live[$field][$photo['url']])) {
                unset($attached[$field]);
                $stale = true;
            } elseif (count($live[$field]) > 1) {
                if (method_exists($entity, 'disableWorkflows')) {
                    $entity->disableWorkflows();
                }

                $this->detachPhoto($entity, (string) $field, $photo['url']);
                unset($attached[$field]);
                $stale = true;
            }
        }

        $mediaIds = fn (array $photos) => array_map(fn (array $photo) => $photo['media_id'], $photos);

        if ($mediaIds($attached) == $mediaIds($files)) {
            // An entry whose link is gone or was just detached is still dropped from the record.
            if ($stale) {
                $this->rememberPhotos($entity, $attached);
            }

            return;
        }

        if (method_exists($entity, 'disableWorkflows')) {
            $entity->disableWorkflows();
        }

        // Legacy entries recorded no url, so their live link cannot be told from a Kanvas upload;
        // their field is taken over as before.
        $legacyFields = [];

        try {
            foreach ($attached as $field => $photo) {
                if (($files[$field]['media_id'] ?? null) !== $photo['media_id']) {
                    $this->detachPhoto($entity, (string) $field, $photo['url']);

                    if ($photo['url'] === null) {
                        $legacyFields[$field] = true;
                    }

                    unset($attached[$field]);
                }
            }

            foreach ($files as $field => $file) {
                if (isset($attached[$field])) {
                    continue;
                }

                if (! isset($legacyFields[$field]) && $this->hasKanvasPhoto($entity, (string) $field, $file['url'])) {
                    continue;
                }

                $attached[$field] = ['media_id' => $file['media_id'], 'url' => $file['url']];
                $this->rememberPhotos($entity, $attached);

                $entity->addFileFromUrl($file['url'], (string) $field, $entity->app);

                // Dropped from the record when it did not take, so the next sync tries again.
                if (! $this->hasLivePhoto($entity, (string) $field, $file['url'])
                    && ! $this->reviveDeletedLink($entity, (string) $field, $file['url'])) {
                    unset($attached[$field]);
                }
            }
        } finally {
            $this->rememberPhotos($entity, $attached);
        }
    }

    /**
     * An entry written before urls were recorded holds only the media id; its url is unknown, so it
     * is never detached by url — a replacement still takes over the field's link.
     *
     * @return array<string, array{media_id: int, url: string|null}>
     */
    protected function attachedPhotos(Model $entity): array
    {
        $stored = $entity->get(CustomFieldEnum::BRUSHCRAZY_ATTACHED_MEDIA->value);

        if (! is_array($stored)) {
            return [];
        }

        $attached = [];

        foreach ($stored as $field => $photo) {
            $attached[(string) $field] = is_array($photo)
                ? ['media_id' => (int) ($photo['media_id'] ?? 0), 'url' => $photo['url'] ?? null]
                : ['media_id' => (int) $photo, 'url' => null];
        }

        return $attached;
    }

    /**
     * The mirror's own previous link is already detached by the time this runs, so any other live
     * link under the field is one Kanvas made.
     */
    protected function hasKanvasPhoto(Model $entity, string $field, string $url): bool
    {
        return FilesystemEntitiesRepository::getFileFromEntityByNameBuilder($entity, $field)
            ->where('filesystem.url', '!=', $url)
            ->exists();
    }

    /**
     * Every live link of the entity, read once per sync.
     *
     * @return array<string, array<string, true>>  field name => url => true
     */
    protected function livePhotoLinks(Model $entity): array
    {
        $links = [];

        $this->linksOf($entity)
            ->where('filesystem_entities.is_deleted', StateEnums::NO->getValue())
            ->get(['filesystem_entities.field_name', 'filesystem.url'])
            ->each(function (FilesystemEntities $link) use (&$links) {
                $links[$link->field_name][$link->url] = true;
            });

        return $links;
    }

    protected function hasLivePhoto(Model $entity, string $field, string $url): bool
    {
        return FilesystemEntitiesRepository::getFileFromEntityByNameBuilder($entity, $field)
            ->where('filesystem.url', $url)
            ->exists();
    }

    /**
     * AttachFilesystemAction reuses a soft-deleted link to the same file but returns it without
     * saving it revived, so a photo that comes back (the newer one removed at the source, a lost
     * link) would stay off the site. The link is revived here instead.
     *
     * Kanvas still wins the field: an upload made since the earlier check is looked for again in the
     * transaction that revives. AttachFilesystemAction takes no lock this could share, so an upload
     * landing after that check can still end up live beside the revived link; the next sync sees
     * both and detaches the mirror's.
     */
    protected function reviveDeletedLink(Model $entity, string $field, string $url): bool
    {
        $revived = DB::connection('ecosystem')->transaction(function () use ($entity, $field, $url): bool {
            $link = $this->linksOf($entity)
                ->where('filesystem_entities.is_deleted', StateEnums::YES->getValue())
                ->where('filesystem.url', $url)
                ->orderByDesc('filesystem_entities.id')
                ->lockForUpdate()
                ->first(['filesystem_entities.*']);

            if ($link === null || $this->hasKanvasPhoto($entity, $field, $url)) {
                return false;
            }

            $link->is_deleted = StateEnums::NO->getValue();
            $link->field_name = $field;
            $link->saveOrFail();

            return true;
        });

        if ($revived) {
            $this->refreshAfterRevival($entity);
        }

        return $revived;
    }

    /**
     * The attach cleared the cached `files` and indexed the entity before this revival, and the link
     * observer refreshes neither when a link is revived; a photo-only change is never indexed again
     * by the import, so both run here as AttachFilesystemAction runs them.
     */
    protected function refreshAfterRevival(Model $entity): void
    {
        if (method_exists($entity, 'clearLightHouseCacheJob')) {
            $entity->clearLightHouseCacheJob();
        }

        if (method_exists($entity, 'searchable')) {
            $entity->shouldBeSearchable() ? $entity->searchable() : $entity->unsearchable();
        }
    }

    /**
     * The entity's links joined to their live files, deleted links included.
     *
     * @return Builder<FilesystemEntities>
     */
    protected function linksOf(Model $entity): Builder
    {
        $systemModule = SystemModulesRepository::getByModelName($entity::class, $entity->app);

        return FilesystemEntities::query()
            ->join('filesystem', 'filesystem.id', '=', 'filesystem_entities.filesystem_id')
            ->where('filesystem_entities.entity_id', $entity->getKey())
            ->where('filesystem_entities.system_modules_id', $systemModule->getKey())
            ->where('filesystem.is_deleted', StateEnums::NO->getValue());
    }

    protected function detachPhoto(Model $entity, string $field, ?string $url): void
    {
        if ($url === null) {
            return;
        }

        FilesystemEntitiesRepository::getFileFromEntityByNameBuilder($entity, $field)
            ->where('filesystem.url', $url)
            ->get()
            ->each(fn (FilesystemEntities $link) => $this->detachLink($link));
    }

    /**
     * A Kanvas upload repoints the field's live link at its own file, so the row is read again under
     * a lock and left alone once it no longer points at the mirror's file.
     */
    protected function detachLink(FilesystemEntities $link): void
    {
        DB::connection('ecosystem')->transaction(function () use ($link): void {
            FilesystemEntities::query()
                ->whereKey($link->getKey())
                ->where('filesystem_id', $link->filesystem_id)
                ->where('is_deleted', StateEnums::NO->getValue())
                ->lockForUpdate()
                ->first()
                ?->softDelete();
        });
    }

    /**
     * @param  array<string, array{media_id: int, url: string|null}>  $attached
     */
    protected function rememberPhotos(Model $entity, array $attached): void
    {
        $key = CustomFieldEnum::BRUSHCRAZY_ATTACHED_MEDIA->value;

        if ($attached === []) {
            $entity->del($key);

            return;
        }

        $entity->set($key, $attached);
    }
}
