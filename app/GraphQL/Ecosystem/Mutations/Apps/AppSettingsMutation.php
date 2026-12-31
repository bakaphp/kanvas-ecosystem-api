<?php

declare(strict_types=1);

namespace App\GraphQL\Ecosystem\Mutations\Apps;

use App\GraphQL\Ecosystem\Concerns\ProtectsSettings;
use Baka\Enums\StateEnums;
use Kanvas\Apps\DataTransferObject\AppSettingsInput;
use Kanvas\Apps\Repositories\AppsRepository;
use Kanvas\Users\Repositories\UsersRepository;

class AppSettingsMutation
{
    use ProtectsSettings;

    /**
     * Save app setting.
     */
    public function saveSettings(mixed $root, array $req): mixed
    {
        $app = AppsRepository::findFirstByKey($req['id']);

        UsersRepository::userOwnsThisApp(auth()->user(), $app);

        $appSetting = AppSettingsInput::from($req['input']);

        $this->assertMaySaveSecrets($app, [$appSetting->name => $appSetting->value]);
        $app->set(
            $appSetting->name,
            $appSetting->value,
            (int) StateEnums::YES->getValue()
        );

        return $app->isSecret($appSetting->name) ? null : $app->get($appSetting->name);
    }
}
