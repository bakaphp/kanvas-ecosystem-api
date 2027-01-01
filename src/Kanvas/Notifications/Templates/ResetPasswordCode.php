<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Templates;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Kanvas\Notifications\Notification;
use Kanvas\Templates\Actions\EnsureGlobalTemplatesAction;
use Kanvas\Templates\Enums\EmailTemplateEnum;
use Override;

/**
 * Encrypted because the queued copy holds the code itself, while the cache only keeps its hash.
 */
class ResetPasswordCode extends Notification implements ShouldBeEncrypted
{
    public ?string $templateName = EmailTemplateEnum::RESET_PASSWORD_CODE->value;

    /**
     * Run before the first send, so a deploy needs no seeder run for this template.
     */
    public static function ensureTemplate(): void
    {
        new EnsureGlobalTemplatesAction(
            [EmailTemplateEnum::RESET_PASSWORD_CODE->value => 'views/emails/resetPasswordCode.twig'],
            EmailTemplateEnum::DEFAULT->value,
        )->execute();
    }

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
