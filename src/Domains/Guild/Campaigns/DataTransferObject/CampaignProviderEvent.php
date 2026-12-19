<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Baka\Contracts\AppInterface;
use Illuminate\Support\Carbon;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignEffectEventEnum;
use Spatie\LaravelData\Data;

class CampaignProviderEvent extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly string $provider,
        public readonly string $providerEventId,
        public readonly DeliveryStatusEnum $status,
        public readonly array $variables,
        public readonly string $recipientEmail,
        public readonly Carbon $occurredAt,
        public readonly ?CampaignEffectEventEnum $effect = null,
        public readonly ?string $providerCode = null,
        public readonly ?string $providerMessage = null,
    ) {
    }
}
