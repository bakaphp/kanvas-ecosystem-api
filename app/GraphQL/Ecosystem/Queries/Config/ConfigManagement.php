<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Queries\Config;

use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Contracts\HashTableInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;

class ConfigManagement
{
    use ResolvesActingContext;

    public function getAppSetting(mixed $root, array $request): array
    {
        return $this->parseSettings(app(Apps::class), auth()->user());
    }

    public function getAppSettingByKey(mixed $root, array $request): mixed
    {
        return $this->readableSetting(app(Apps::class), $request['key']);
    }

    public function getCompanySetting(mixed $root, array $request): array
    {
        return $this->parseSettings(CompaniesRepository::getByUuid($request['entity_uuid'], app(Apps::class)), auth()->user());
    }

    public function getCompanySettingByKey(mixed $root, array $request): mixed
    {
        $company = CompaniesRepository::getByUuid($request['entity_uuid'], app(Apps::class));

        return $this->readableSetting($company, $request['key']);
    }

    public function getUserSetting(mixed $root, array $request): array
    {
        $user = Users::getByUuid($request['entity_uuid']);
        UsersRepository::belongsToThisApp($user, app(Apps::class));

        return $this->parseSettings($user, auth()->user());
    }

    private function readableSetting(HashTableInterface $entity, string $key): mixed
    {
        if (! $this->mayReadCredentials()) {
            return $entity->getReadableSetting($key);
        }

        return $entity->isSecret($key) ? null : $entity->get($key);
    }

    private function parseSettings(HashTableInterface $entity, UserInterface $user): array
    {
        $isAdmin = $user->isAdmin();
        $mayReadCredentials = $this->mayReadCredentials();
        $settings = [];
        foreach ($entity->getAll(publicFormat: true) as $key => $value) {
            $settings[] = [
                'key' => $key,
                'value' => match (true) {
                    $entity::isEncryptedValue($value['value']) => null,
                    ! $mayReadCredentials && $entity::isHiddenSetting(
                        (string) $key,
                        $value['value'],
                        (bool) $value['public']
                    ) => null,
                    is_array($value['value']) => $value['value'],
                    default => (string) $value['value'],
                },
                'public' => $isAdmin && $value['public'],
                'secret' => $entity::isEncryptedValue($value['value']),
            ];
        }

        return $settings;
    }
}
