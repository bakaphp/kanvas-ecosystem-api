<?php

declare(strict_types=1);

namespace Kanvas\Communication\Messages\Enums;

/**
 * The sales agent setup gives a company: the name it is created under, and the company setting its
 * id is recorded in. Who answers a conversation is the connection's owner, never this setting.
 */
enum ConversationAgentEnum: string
{
    case SETTING = 'sales_agent_id';

    case DEFAULT_NAME = 'Sally';

    /**
     * A company whose agent is not called Sally names it here. A name that matches nobody is
     * skipped. Read through CompanySalesAgentLocatorService, never by hand.
     */
    case NAME_SETTING = 'sales_assist_agent_name';
}
