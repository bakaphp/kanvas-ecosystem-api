<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Concerns;

use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadGroupStatusEnum;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\WorkflowEnum;

/**
 * Whether the dealer got through to the customer, kept as two answers that used to share one field:
 * what the CRM says (`connected_crm`) and whether the customer wrote back through Engage
 * (`connected_engage`). Both are booleans; a lead that has neither field reads as false.
 */
trait HasConnectedStatus
{
    public function isConnectedOnCrm(): bool
    {
        return (bool) $this->get(ConfigurationEnum::CONNECTED_CRM->value);
    }

    /**
     * The CRM's own answer, written as it is read: false is stored too, so "the CRM says no" can be
     * told from "never asked".
     */
    public function setConnectedOnCrm(bool $connected): void
    {
        $this->rememberConnection(ConfigurationEnum::CONNECTED_CRM, $connected);
    }

    public function isConnectedOnEngage(): bool
    {
        return (bool) $this->get(ConfigurationEnum::CONNECTED_ENGAGE->value);
    }

    /**
     * The customer wrote to us on a channel Engage listens on. It never goes back to false: a reply
     * happened, whatever came after.
     *
     * @return bool true only when this call is the customer's first reply on the lead
     */
    public function markConnectedOnEngage(): bool
    {
        return $this->rememberConnection(ConfigurationEnum::CONNECTED_ENGAGE, true);
    }

    /**
     * `customer-responded` on the lead, for a CRM that records the customer's first reply (a
     * contacted call on VinSolutions). Called once the message is filed, and only when
     * markConnectedOnEngage() said it was the first.
     */
    public function announceCustomerResponded(Message $message): void
    {
        $this->fireWorkflow(
            WorkflowEnum::CUSTOMER_RESPONDED->value,
            true,
            [
                'app' => $this->app,
                'company' => $this->company,
                'message_id' => $message->getId(),
            ]
        );
    }

    /**
     * @deprecated one field for two different facts; read isConnectedOnCrm() or isConnectedOnEngage().
     */
    public function hasBeenContacted(): bool
    {
        return $this->get(ConfigurationEnum::CONTACTED->value) === LeadGroupStatusEnum::CONTACTED->value;
    }

    /**
     * @deprecated still written so what reads `guild_lead_contacted` keeps working; new code writes
     *             setConnectedOnCrm() or markConnectedOnEngage().
     */
    public function setContactStatus(LeadGroupStatusEnum $status): void
    {
        $this->set(ConfigurationEnum::CONTACTED->value, $status->value);
    }

    /**
     * These run on every CRM pull and every inbound message; set() is a Redis write plus a
     * custom-field upsert, so only a value that changed is written.
     */
    private function rememberConnection(ConfigurationEnum $field, bool $connected): bool
    {
        $current = $this->get($field->value);

        if ($current !== null && (bool) $current === $connected) {
            return false;
        }

        $this->set($field->value, $connected);

        return true;
    }
}
