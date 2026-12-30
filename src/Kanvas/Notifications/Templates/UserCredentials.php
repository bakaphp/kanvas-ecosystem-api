<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Templates;

use Kanvas\Notifications\Notification;
use Kanvas\Templates\Actions\EnsureGlobalTemplatesAction;
use Kanvas\Templates\Enums\EmailTemplateEnum;

/**
 * Carries a plain-text password: send it with notifyNow(), never queued, so the password is not
 * written to the queue payload.
 */
class UserCredentials extends Notification
{
    public const string TEMPLATE_PATH = 'views/emails/userCredentials.twig';

    public ?string $templateName = EmailTemplateEnum::USER_CREDENTIALS->value;

    /**
     * Run before the first send, so a deploy needs no seeder run for this template.
     */
    public static function ensureTemplate(): void
    {
        new EnsureGlobalTemplatesAction(
            [EmailTemplateEnum::USER_CREDENTIALS->value => self::TEMPLATE_PATH],
            EmailTemplateEnum::DEFAULT->value,
        )->execute();
    }
}
