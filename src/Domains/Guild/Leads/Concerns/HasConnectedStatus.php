<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Concerns;

use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadGroupStatusEnum;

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
     */
    public function markConnectedOnEngage(): void
    {
        $this->rememberConnection(ConfigurationEnum::CONNECTED_ENGAGE, true);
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
    private function rememberConnection(ConfigurationEnum $field, bool $connected): void
    {
        $current = $this->get($field->value);

        if ($current === null || (bool) $current !== $connected) {
            $this->set($field->value, $connected);
        }
    }
}
