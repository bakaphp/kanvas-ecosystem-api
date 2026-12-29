<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Connectors\Elead\Enums\CustomFieldEnum as EleadCustomFieldEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum as VinSolutionCustomFieldEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Social\Messages\Models\AppModuleMessage;

class LeadFields extends FieldSection
{
    /**
     * The message type of a refer-me message, as the legacy app stored it.
     */
    private const int REFERRAL_MESSAGE_TYPE_ID = 651;

    public function fields(): array
    {
        $lead = $this->source->lead;
        $coBuyer = $this->coBuyer();

        return [
            'lead.salesman' => $this->salesman(),
            'lead.deal.date' => now()->format('m/d/Y H:i:s'),
            'lead.manager' => $lead->get(VinSolutionCustomFieldEnum::LEAD_MANAGER->value),
            // Blank, never null: a null keeps the name saved before.
            'lead.owner' => $this->owner(),
            'lead.bd-agent' => (string) $lead->get(VinSolutionCustomFieldEnum::LEAD_BD_AGENT->value),
            'lead.referral' => $this->referral(),
            'lead.external.id' => (string) (
                $lead->get(VinSolutionCustomFieldEnum::LEADS->value)
                    ?: ($lead->get(EleadCustomFieldEnum::OPPORTUNITY_ID->value) ?? '')
            ),
            'lead.co-buyer.name' => $coBuyer?->name,
            'cobuyer.name' => $coBuyer?->name,
            'lead.participants.firstname' => $this->filledOrNull($coBuyer?->firstname),
            'lead.participants.lastname' => $this->filledOrNull($coBuyer?->lastname),
            'lead.participants.dob' => $this->formatDate($coBuyer?->dob, 'm/d/Y'),
            'lead.participants.phone' => $this->filledOrNull(
                $coBuyer?->getPriorityContact(ContactTypeEnum::CELLPHONE, ContactTypeEnum::PHONE)?->value
            ),
        ];
    }

    private function salesman(): string
    {
        $lead = $this->source->lead;
        $user = $lead->owner ?? $lead->user;

        return $user !== null ? ($user->fullName() ?: (string) $lead->user?->fullName()) : 'N/A';
    }

    /**
     * The sales rep the CRM pull saved, blank included: the owner of a pulled lead can be whoever pulled it.
     * Without one, the lead's owner.
     */
    private function owner(): string
    {
        $lead = $this->source->lead;

        return (string) ($lead->get(VinSolutionCustomFieldEnum::LEAD_SALES_REP->value)
            ?? $lead->owner?->fullName());
    }

    private function coBuyer(): ?People
    {
        return $this->source->lead->participants()
            ->whereHas('type', fn (Builder $query) => $query->where('name', 'Co-buyer'))
            ->first()
            ?->people;
    }

    private function referral(): ?string
    {
        $lead = $this->source->lead;

        $referral = AppModuleMessage::query()
            ->forEntity($lead)
            ->fromApp($lead->app)
            ->fromCompany($lead->company)
            ->notDeleted()
            ->whereHas(
                'message',
                fn (Builder $query) => $query->where('message_types_id', self::REFERRAL_MESSAGE_TYPE_ID)
            )
            ->first();

        $referrer = $referral?->message?->user;

        return $referrer !== null ? 'Referral - ' . $referrer->firstname . ' ' . $referrer->lastname : null;
    }
}
