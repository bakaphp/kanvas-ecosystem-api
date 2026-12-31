<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\CustomFields;

use Baka\Contracts\HashTableInterface;
use Baka\Enums\StateEnums;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesSettings;
use Kanvas\CustomFields\DataTransferObject\CustomFieldInput;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Users\Models\UserConfig;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class CustomFieldQuery
{
    /**
     * Get all file from a entity tied to the graph
     */
    public function getAllByGraphType(
        mixed $root,
        array $args,
        GraphQLContext $context,
        ResolveInfo $resolveInfo
    ): LengthAwarePaginator {
        $limit = $args['first'] ?? 25;
        $page = $args['page'] ?? 1;

        //for now to support legacy custom fields we need to revalidate it the apps is still using old infra
        $app = $root->app ?? null;

        $canRun = $root instanceof Lead || $root instanceof People;
        if ($app !== null && $app instanceof Apps && $canRun && $app->get('recache-custom-fields', false)) {
            $root->reGenerateRedisCustomFields();
        }

        $results = $root->getAllCustomFieldsFromRedisPaginated($limit, $page);

        //...apply your logic
        return new LengthAwarePaginator(
            $results['results'],
            $results['total'],
            $results['per_page'],
            $page
        );

        /**
         * @todo remove when we validate its performance
         */
        /*         $customFields = AppsCustomFields::where('entity_id', '=', $root->getKey())
                    ->where('model_name', '=', $root::class)
                    ->where('is_deleted', '=', StateEnums::NO->getValue());

                //@todo allow to share media between company only of it the apps specifies it
                $customFields->when(isset($root->companies_id), function ($query) use ($root) {
                    $query->where('companies_id', $root->companies_id);
                });

                return $customFields; */
    }

    /**
     * Rows come from two shapes: Redis arrays (getAllByGraphType) and the users/companies
     * settings models (HashFieldsQuery). Neither carries a systemModule relation.
     */
    public function systemModule(array|Model $root): SystemModules
    {
        $modelName = match (true) {
            $root instanceof UserConfig => Users::class,
            $root instanceof CompaniesSettings => Companies::class,
            default => $root['model_name'],
        };

        return SystemModulesRepository::getByModelName($modelName, app(Apps::class));
    }

    /**
     * The settings of a user or a company are listed as its custom fields.
     */
    public function value(array|Model $root): mixed
    {
        $value = $root['value'] ?? null;

        return match (true) {
            $root instanceof UserConfig => Users::isHiddenSetting($root->name, $value, true) ? null : $value,
            $root instanceof CompaniesSettings => Companies::isHiddenSetting($root->name, $value, true) ? null : $value,
            default => $value,
        };
    }

    /**
    * Get custom field
    */
    public function get(mixed $rootValue, array $request): mixed
    {
        $customFieldInput = new CustomFieldInput(
            $request['name'],
            $request['system_module_uuid'],
            $request['entity_id']
        );

        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, auth()->user());

        if ($entity instanceof HashTableInterface) {
            return $entity->getReadableSetting($customFieldInput->name);
        }

        if (method_exists($entity, 'get')) {
            return $entity->get(
                $customFieldInput->name
            );
        }

        return null;
    }

    /**
     * Get custom field
     */
    public function getAll(mixed $rootValue, array $request): array
    {
        $customFieldInput = new CustomFieldInput(
            $request['name'],
            $request['system_module_uuid'],
            $request['entity_id']
        );
        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, auth()->user());

        if ($entity instanceof HashTableInterface) {
            return $entity->getReadableSettings();
        }

        if (method_exists($entity, 'getAll')) {
            return $entity->getAll();
        }

        return [];
    }
}
