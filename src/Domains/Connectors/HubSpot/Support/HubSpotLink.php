<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Support;

use Baka\Traits\SoftDeletesTrait;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;

/**
 * The links between one company's Kanvas records and its HubSpot account. A link is a custom field
 * whose value carries the account (`{hub_id}:{object_id}`), so a link made with one HubSpot account
 * never matches under another and a company that connects a different account needs no clean-up.
 *
 * A record HubSpot deleted keeps its link and gets a marker beside it: clearing the link would let the
 * next push create it again.
 */
final readonly class HubSpotLink
{
    public function __construct(
        public int $hubId,
        public Companies $company,
    ) {
    }

    /**
     * The HubSpot id the record is linked to in this account, or null.
     */
    public function objectId(Model $model, CustomFieldEnum $field): ?string
    {
        $value = (string) $model->get($field->value);
        $prefix = $this->hubId . ':';

        return str_starts_with($value, $prefix) && strlen($value) > strlen($prefix)
            ? substr($value, strlen($prefix))
            : null;
    }

    public function set(Model $model, CustomFieldEnum $field, string $objectId): void
    {
        $model->set($field->value, $this->value($objectId));
    }

    /**
     * The company's record linked to this HubSpot record, soft-deleted or not: a restore in HubSpot
     * has to find the record its deletion soft-deleted. Callers that want only live records check
     * isLive().
     *
     * Some models hide deleted rows with a global scope (People) and some don't (Lead), so the scope is
     * lifted where it exists. The lookup is the transaction-safe one: a sync writes a link and reads it
     * back on another connection, and the plain join can miss a link newer than the reader's snapshot.
     *
     * @template T of Model
     * @param class-string<T> $modelClass
     * @return T|null
     */
    public function find(string $modelClass, CustomFieldEnum $field, string $objectId): ?Model
    {
        $query = $modelClass::getByCustomFieldBuilderTransactionSafe(
            $field->value,
            $this->value($objectId),
            $this->company
        );

        if (in_array(SoftDeletesTrait::class, class_uses_recursive($modelClass), true)) {
            $query->withTrashed();
        }

        return $query->orderBy('id')->first();
    }

    /**
     * A merge leaves one HubSpot record. A survivor already linked keeps its own Kanvas record;
     * otherwise the first record linked to a merged-away one moves onto it. Either way one HubSpot id
     * never ends up on two records.
     *
     * @template T of Model
     * @param class-string<T> $modelClass
     * @param list<array<string, mixed>> $events
     * @return T|null the record linked to the survivor
     */
    public function repointMerged(
        string $modelClass,
        CustomFieldEnum $field,
        array $events,
        string $survivorId
    ): ?Model {
        $survivor = $this->find($modelClass, $field, $survivorId);
        $merge = HubSpotEvents::first($events, 'merge');

        if ($merge === null || $survivor !== null) {
            return $survivor;
        }

        foreach ((array) ($merge['mergedObjectIds'] ?? []) as $mergedId) {
            $record = $this->find($modelClass, $field, (string) $mergedId);

            if ($record !== null) {
                $this->set($record, $field, $survivorId);

                return $record;
            }
        }

        return null;
    }

    public static function isLive(?Model $model): bool
    {
        return $model !== null && ! (bool) $model->is_deleted;
    }

    public static function isDeleted(Model $model, CustomFieldEnum $field): bool
    {
        $marker = $field->deletedMarker();

        return $marker !== null && (string) $model->get($marker->value) !== '';
    }

    public static function markDeleted(Model $model, CustomFieldEnum $field): void
    {
        $marker = $field->deletedMarker();

        if ($marker !== null) {
            $model->set($marker->value, now()->toIso8601String());
        }
    }

    public static function clearDeleted(Model $model, CustomFieldEnum $field): void
    {
        $marker = $field->deletedMarker();

        if ($marker !== null) {
            $model->del($marker->value);
        }
    }

    private function value(string $objectId): string
    {
        return $this->hubId . ':' . $objectId;
    }
}
