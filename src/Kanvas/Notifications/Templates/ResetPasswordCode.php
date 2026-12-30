<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Templates;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Kanvas\Notifications\Notification;
use Kanvas\Templates\Enums\EmailTemplateEnum;
use Override;

/**
 * Encrypted because the queued copy holds the code itself, while the cache only keeps its hash.
 */
class ResetPasswordCode extends Notification implements ShouldBeEncrypted
{
    public ?string $templateName = EmailTemplateEnum::RESET_PASSWORD_CODE->value;

    #[Override]
    public function getData(): array
    {
        return [
            ...parent::getData(),
            'code' => $this->data['options']['code'],
        ];
    }

    /**
     * Only the contact the user picked; the default adds their alternative email.
     */
    #[Override]
    protected function resolveRecipientEmail(object $notifiable): string
    {
        return $this->data['options']['email'];
    }
}
