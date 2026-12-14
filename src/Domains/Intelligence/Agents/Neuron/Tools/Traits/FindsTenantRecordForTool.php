<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Traits;

use Illuminate\Database\Eloquent\Model;

/**
 * Look up a single tenant-scoped record by one column and return either the model OR a structured
 * found=false array the LLM can act on. Requires HasKanvasContext ($this->app / $this->company) on
 * the same tool. Mirrors ResolvesLeadForTool's shape for Find{Invoice,Bill,PurchaseOrder,SalesOrder}Tool.
 * Numeric tenant ids keep a bound app key from widening the lookup beyond the tool's company.
 */
trait FindsTenantRecordForTool
{
    /**
     * @param class-string<Model> $modelClass
     * @return Model|array{found: bool, message: string}
     */
    protected function findTenantRecordOrNotFound(
        string $modelClass,
        string $column,
        string $value,
        string $label
    ): Model|array {
        $record = $this->findTenantRecordByColumn($modelClass, $column, $value);

        if ($record === null) {
            return [
                'found' => false,
                $column => $value,
                'message' => "No {$label} with that number in the synced data — it may not have been synced yet.",
            ];
        }

        return $record;
    }

    /**
     * By primary key, inside the tool's own company, for an id the model handed back. Null on a miss: the caller
     * words the refusal for its own noun.
     *
     * @template TModel of Model
     *
     * @param class-string<TModel> $modelClass
     *
     * @return TModel|null
     */
    protected function findTenantRecordById(string $modelClass, int $id): ?Model
    {
        return $modelClass::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->whereKey($id)
            ->first();
    }

    /**
     * By id when one is given, else by number. A draft has no number, so a numeric "number" that
     * matches nothing is the id the person was shown.
     *
     * @template TModel of Model
     *
     * @param class-string<TModel> $modelClass
     *
     * @return TModel|null
     */
    protected function findTenantRecordByIdOrNumber(
        string $modelClass,
        string $numberColumn,
        ?int $id,
        string $number
    ): ?Model {
        if ($id !== null) {
            return $this->findTenantRecordById($modelClass, $id);
        }

        $record = $this->findTenantRecordByColumn($modelClass, $numberColumn, $number);

        if ($record !== null || ! ctype_digit($number)) {
            return $record;
        }

        return $this->findTenantRecordById($modelClass, (int) $number);
    }

    /**
     * @template TModel of Model
     *
     * @param class-string<TModel> $modelClass
     *
     * @return TModel|null
     */
    private function findTenantRecordByColumn(string $modelClass, string $column, string $value): ?Model
    {
        return $modelClass::query()
            ->fromApp($this->app->getId())
            ->fromCompany($this->company->getId())
            ->where($column, trim($value))
            ->notDeleted()
            ->first();
    }
}
