<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Notifications\Enums\NotificationTypesEnum;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

class UserCampaign extends Data
{
    public const array BUTTON_SETTINGS = ['cta_url', 'cta_label', 'preheader'];

    public function __construct(
        public readonly Apps $app,
        public readonly Companies $company,
        public readonly Users $user,
        public readonly string $templateName,
        public readonly string $subject,
        public readonly AudienceCriteria $criteria,
        public readonly ?Carbon $scheduledAt = null,
        public readonly ?string $ctaUrl = null,
        public readonly ?string $ctaLabel = null,
        public readonly ?string $preheader = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data  template_name, subject, filters, scheduled_at, cta_url, cta_label, preheader
     */
    public static function fromMultiple(
        Apps $app,
        Users $user,
        Companies $company,
        array $data,
    ): self {
        $scheduledAt = CampaignDraft::scheduledAt($data['scheduled_at'] ?? null);

        if ($scheduledAt?->isPast()) {
            throw new ValidationException('The send time must be in the future.');
        }

        return self::assemble($app, $user, $company, $data, $scheduledAt);
    }

    /**
     * Only the keys present in $data change. The send time already on the campaign is not checked again: one
     * that passed while it waited for approval just means "as soon as it is approved".
     *
     * @param array<string, mixed> $data
     */
    public static function forUpdate(Campaign $campaign, array $data): self
    {
        $merged = [
            'template_name' => $campaign->template_name,
            'subject' => $campaign->subject,
            'filters' => AudienceCriteria::from($campaign->criteria ?? []),
            ...array_intersect_key($campaign->settings ?? [], array_flip(self::BUTTON_SETTINGS)),
            ...$data,
        ];
        $app = $campaign->app;
        $company = $campaign->company;

        return array_key_exists('scheduled_at', $data)
            ? self::fromMultiple($app, $campaign->user, $company, $merged)
            : self::assemble($app, $campaign->user, $company, $merged, $campaign->scheduled_at);
    }

    private static function assemble(
        Apps $app,
        Users $user,
        Companies $company,
        array $data,
        ?Carbon $scheduledAt,
    ): self {
        $templateName = Str::trimToNull($data['template_name'] ?? null);
        $subject = Str::trimToNull($data['subject'] ?? null);

        if ($templateName === null || $subject === null) {
            throw new ValidationException('A template and a subject are both required.');
        }

        $filters = $data['filters'] ?? [];

        return new self(
            app: $app,
            company: $company,
            user: $user,
            templateName: $templateName,
            subject: $subject,
            criteria: $filters instanceof AudienceCriteria ? $filters : AudienceCriteria::forFilters($filters),
            scheduledAt: $scheduledAt,
            ctaUrl: self::webLink(Str::trimToNull($data['cta_url'] ?? null)),
            ctaLabel: Str::trimToNull($data['cta_label'] ?? null),
            preheader: Str::trimToNull($data['preheader'] ?? null),
        );
    }

    private static function webLink(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array($scheme, ['http', 'https'], true)) {
            throw new ValidationException('cta_url must be a full http or https link.');
        }

        return $url;
    }

    public function toCampaign(): Campaign
    {
        $campaign = new Campaign();
        $campaign->apps_id = $this->app->getId();
        $campaign->companies_id = $this->company->getId();
        $campaign->users_id = $this->user->getId();
        $campaign->channel = 'email';
        $campaign->recipient_type = RecipientTypeEnum::USER;
        $campaign->notification_type = NotificationTypesEnum::MARKETING->value;
        $campaign->subject = $this->subject;
        $campaign->message = '';
        $campaign->template_name = $this->templateName;
        $campaign->criteria = $this->criteria->toArray();
        $campaign->settings = array_filter([
            'cta_url' => $this->ctaUrl,
            'cta_label' => $this->ctaLabel,
            'preheader' => $this->preheader,
        ]);
        $campaign->scheduled_at = $this->scheduledAt;
        $campaign->status = CampaignStatusEnum::BUILDING->value;
        $campaign->total_recipients = 0;
        $campaign->setRelation('app', $this->app);

        return $campaign;
    }
}
