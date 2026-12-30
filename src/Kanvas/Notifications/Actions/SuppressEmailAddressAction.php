<?php

declare(strict_types=1);

namespace Kanvas\Notifications\Actions;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Kanvas\Notifications\Enums\EmailSuppressionReasonEnum;
use Kanvas\Notifications\Models\EmailSuppression;

class SuppressEmailAddressAction
{
    public function __construct(
        private readonly AppInterface $app,
        private readonly string $email,
        private readonly EmailSuppressionReasonEnum $reason,
        private readonly string $source,
        private readonly ?Carbon $occurredAt = null,
        private readonly ?string $providerCode = null,
        private readonly ?string $detail = null,
        private readonly ?int $usersId = null,
        private readonly ?int $campaignRecipientId = null,
    ) {
    }

    public function execute(): EmailSuppression
    {
        $occurredAt = $this->occurredAt ?? Carbon::now();

        try {
            return $this->persist($occurredAt);
        } catch (UniqueConstraintViolationException) {
            return $this->persist($occurredAt);
        }
    }

    private function persist(Carbon $occurredAt): EmailSuppression
    {
        $suppression = EmailSuppression::query()->firstOrNew([
            'apps_id' => $this->app->getId(),
            'email' => EmailSuppression::normalizeEmail($this->email),
        ]);

        if ($this->isStale($suppression, $occurredAt)) {
            return $suppression;
        }

        $detail = Str::trimToNull($this->detail);

        $suppression->reason = $this->reason;
        $suppression->source = $this->source;
        $suppression->provider_code = Str::trimToNull($this->providerCode);
        $suppression->detail = $detail === null ? null : mb_substr($detail, 0, 255);
        $suppression->users_id = $this->usersId;
        $suppression->campaign_recipient_id = $this->campaignRecipientId;
        $suppression->suppressed_at = $occurredAt;
        $suppression->is_deleted = false;
        $suppression->saveOrFail();

        return $suppression;
    }

    private function isStale(EmailSuppression $suppression, Carbon $occurredAt): bool
    {
        if (! $suppression->exists) {
            return false;
        }

        if ($suppression->is_deleted) {
            return $suppression->lifted_at !== null && $occurredAt->lessThanOrEqualTo($suppression->lifted_at);
        }

        return $occurredAt->lessThan($suppression->suppressed_at);
    }
}
