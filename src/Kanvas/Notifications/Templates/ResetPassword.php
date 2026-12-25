<?php

namespace Kanvas\Notifications\Templates;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Notifications\Notification;
use Kanvas\Templates\Enums\EmailTemplateEnum;
use Override;

/**
 * Encrypted because the queued copy holds the token itself, while the profile only keeps its hash.
 */
class ResetPassword extends Notification implements ShouldBeEncrypted
{
    public ?string $templateName = EmailTemplateEnum::RESET_PASSWORD->value;

    #[Override]
    public function getData(): array
    {
        //replace url for app link
        $resetUrl = $this->app->get(AppSettingsEnums::RESET_LINK_URL->getValue()) ?? $this->app->url . '/reset-password';

        return [
           ...parent::getData(),
            'resetUrl' => $resetUrl . '/' . $this->data['options']['reset_token'],
        ];
    }
}
