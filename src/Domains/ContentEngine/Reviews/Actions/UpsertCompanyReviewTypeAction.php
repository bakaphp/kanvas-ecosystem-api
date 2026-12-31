<?php

declare(strict_types=1);

namespace Kanvas\ContentEngine\Reviews\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Kanvas\ContentEngine\Reviews\DataTransferObject\CompanyReviewType as CompanyReviewTypeData;
use Kanvas\ContentEngine\Reviews\Models\CompanyReviewType;
use LogicException;

class UpsertCompanyReviewTypeAction
{
    public function __construct(private readonly CompanyReviewTypeData $data)
    {
    }

    public function execute(): CompanyReviewType
    {
        $connection = $this->data->type->getConnection();
        $schema = $connection->getSchemaBuilder();
        $table = new CompanyReviewType()->getTable();
        $columns = array_column($schema->getColumns($table), null, 'name');
        $identity = [
            'companies_id' => $this->data->company->getId(),
            'companies_branches_id' => $this->data->branch->getId(),
            'review_types_id' => $this->data->type->getId(),
        ];

        // Fail closed until the external ContentEngine schema has active-row uniqueness.
        $keys = [...array_keys($identity), 'active_unique_key'];
        if (! $schema->hasIndex($table, $keys, 'unique') || ! ($columns['config']['nullable'] ?? false)) {
            throw new LogicException('ContentEngine requires active review uniqueness and nullable config.');
        }

        if (preg_match('/^(?:var)?char\((\d+)\)/i', $columns['link']['type'], $length)
            && mb_strlen($this->data->link) > (int) $length[1]) {
            throw ValidationException::withMessages(['link' => 'The review link is too long.']);
        }

        $query = CompanyReviewType::on($connection->getName())->where($identity)->notDeleted();
        if (isset($columns['apps_id'])) {
            $query->fromApp($this->data->app);
            $identity['apps_id'] = $this->data->app->getId();
        }

        $query->lockForUpdate();

        return $connection->transaction(function () use ($query, $identity, $columns) {
            $row = $query->first();
            if ($row !== null) {
                return $this->save($row);
            }

            $row = $query->newModelInstance($identity);
            if (isset($columns['users_id'])) {
                $row->users_id = $this->data->user->getId();
            }

            try {
                return $this->save($row);
            } catch (UniqueConstraintViolationException $exception) {
                // A locking read sees the winner even under MySQL REPEATABLE READ.
                return $this->save($query->first() ?? throw $exception);
            }
        }, 3);
    }

    private function save(CompanyReviewType $row): CompanyReviewType
    {
        $row->link = $this->data->link;
        if (! $row->exists || $this->data->hasConfig) {
            // Baka's JSON cast only encodes arrays; scalars also need JSON encoding.
            $config = $this->data->config;
            $row->config = is_scalar($config) ? json_encode($config, JSON_THROW_ON_ERROR) : $config;
        }
        $row->saveOrFail();

        return $row->setRelation('type', $this->data->type);
    }
}
