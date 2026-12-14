<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Models;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Kanvas\Models\BaseModel;
use Kanvas\Notifications\Enums\EmailSuppressionReasonEnum;
use Override;

class EmailSuppression extends BaseModel
{
    protected $table = 'notification_email_suppressions';
    protected $guarded = ['id'];

    #[Override]
    protected function casts(): array
    {
        return [
            'reason' => EmailSuppressionReasonEnum::class,
            'suppressed_at' => 'datetime',
            'lifted_at' => 'datetime',
            'is_deleted' => 'boolean',
        ];
    }

    public static function normalizeEmail(string $email): string
    {
        return Str::lowerTrim($email);
    }

    public static function isSuppressed(AppInterface $app, string $email): bool
    {
        return self::suppressedAmong($app, [$email]) !== [];
    }

    public static function suppressedAmong(AppInterface $app, array $emails): array
    {
        return self::query()
            ->fromApp($app->getId())
            ->whereIn('email', array_map(self::normalizeEmail(...), $emails))
            ->notDeleted()
            ->pluck('email')
            ->all();
    }
}
