<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead;

use Illuminate\Support\Carbon;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\SingleActiveLead\Enums\LeadContextEnum;

/**
 * Which lead, in which situation, the person's AI settings were last set for. The defaults apply
 * again only when that changes, so a manual change lasts until the current lead changes or closes.
 * A manual change never writes the stamp.
 */
final readonly class AiSettingsStamp
{
    /**
     * @param list<int> $heldLeadIds the held leads already announced, so each is announced once
     */
    public function __construct(
        public ?int $leadId,
        public LeadContextEnum $context,
        public string $setAt,
        public array $heldLeadIds = [],
    ) {
    }

    public static function of(People $people): ?self
    {
        $raw = $people->get(ConfigurationEnum::AI_SETTINGS_STAMP->value);
        $context = is_array($raw) ? LeadContextEnum::tryFrom((string) ($raw['context'] ?? '')) : null;

        if ($context === null) {
            return null;
        }

        return new self(
            leadId: isset($raw['lead_id']) ? (int) $raw['lead_id'] : null,
            context: $context,
            setAt: (string) ($raw['set_at'] ?? ''),
            heldLeadIds: array_values(array_map('intval', (array) ($raw['held_lead_ids'] ?? []))),
        );
    }

    public static function for(CurrentLead $current): self
    {
        return new self(
            leadId: $current->lead?->getId(),
            context: $current->context,
            setAt: Carbon::now()->toDateTimeString(),
        );
    }

    public function isFor(CurrentLead $current): bool
    {
        return $this->leadId === $current->lead?->getId() && $this->context === $current->context;
    }

    public function lead(People $people): ?Lead
    {
        return $this->leadId === null
            ? null
            : Lead::query()->where('id', $this->leadId)->where('people_id', $people->getId())->first();
    }

    /**
     * @param list<int> $heldLeadIds
     */
    public function withHeld(array $heldLeadIds): self
    {
        return new self(
            $this->leadId,
            $this->context,
            $this->setAt,
            $heldLeadIds
        );
    }

    public function save(People $people): void
    {
        $people->set(ConfigurationEnum::AI_SETTINGS_STAMP->value, [
            'lead_id' => $this->leadId,
            'context' => $this->context->value,
            'set_at' => $this->setAt,
            'held_lead_ids' => $this->heldLeadIds,
        ]);
    }
}
