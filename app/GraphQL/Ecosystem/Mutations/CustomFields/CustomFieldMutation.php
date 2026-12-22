<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\CustomFields;

use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\Services\UserManagement;
use Kanvas\CustomFields\DataTransferObject\CustomFieldInput;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Users\Models\Users;
use Nuwave\Lighthouse\Exceptions\AuthorizationException;

class CustomFieldMutation
{
    /**
     * Set custom field
     */
    public function create(mixed $rootValue, array $request): bool
    {
        $customFieldInput = CustomFieldInput::viaRequest($request['input']);

        $user = auth()->user();
        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, $user);

        if ($entity instanceof Users
            && ! $user->isAppOwner()
            && in_array($customFieldInput->name, UserManagement::blockedCustomFields(app(Apps::class)), true)) {
            throw new AuthorizationException('This custom field is set by the server only.');
        }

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

        if (method_exists($entity, 'get')) {
            return $entity->get(
                $customFieldInput->name
            );
        }

        return null;
    }

    /**
     * @deprecated use query
     */
    public function getAll(mixed $rootValue, array $request): array
    {
        $customFieldInput = CustomFieldInput::viaRequest($request['input']);

        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, auth()->user());

        if (method_exists($entity, 'getAll')) {
            return $entity->getAll();
        }

        return [];
    }

    /**
     * Delete custom field
     */
    public function delete(mixed $rootValue, array $request): bool
    {
        $customFieldInput = CustomFieldInput::viaRequest($request['input']);

        $entity = SystemModulesRepository::getEntityFromInput($customFieldInput, auth()->user());

        if (method_exists($entity, 'del')) {
            return (bool) $entity->del(
                $customFieldInput->name
            );
        }

        return false;
    }
}
