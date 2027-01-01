<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\CustomFields;

use App\GraphQL\Ecosystem\Concerns\HidesCredentialFields;
use App\GraphQL\Ecosystem\Concerns\ProtectsSettings;
use Kanvas\CustomFields\DataTransferObject\CustomFieldInput;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;

class CustomFieldMutation
{
    use HidesCredentialFields;
    use ProtectsSettings;

    /**
     * Set custom field
     */
    public function create(mixed $rootValue, array $request): bool
    {
        $customFieldInput = CustomFieldInput::viaRequest($request['input']);

        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, auth()->user());

        $this->assertMayChangeSettings($entity);
        $this->assertMaySaveSecrets($entity, [$customFieldInput->name => $customFieldInput->data]);

        if (method_exists($entity, 'set')) {
            $customField = $entity->set(
                $customFieldInput->name,
                $customFieldInput->data
            );

            return $customField instanceof AppsCustomFields || $customField === true;
        }

        return false;
    }

    /**
     * @deprecated use query
     */
    public function get(mixed $rootValue, array $request): mixed
    {
        $customFieldInput = CustomFieldInput::viaRequest($request['input']);

        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, auth()->user());

        return $this->readableField($entity, $customFieldInput->name);
    }

    /**
     * @deprecated use query
     */
    public function getAll(mixed $rootValue, array $request): array
    {
        $customFieldInput = CustomFieldInput::viaRequest($request['input']);

        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, auth()->user());

        return $this->readableFields($entity);
    }

    /**
     * Delete custom field
     */
    public function delete(mixed $rootValue, array $request): bool
    {
        $customFieldInput = CustomFieldInput::viaRequest($request['input']);

        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, auth()->user());

        $this->assertMayChangeSettings($entity);
        $this->assertMayChangeSecrets($entity, $customFieldInput->name);

        if (method_exists($entity, 'del')) {
            return (bool) $entity->del(
                $customFieldInput->name
            );
        }

        return false;
    }
}
