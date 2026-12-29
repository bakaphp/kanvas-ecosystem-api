<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Enums;

enum CustomFieldEnum: string
{
    case COMPANY = 'VIN_SOLUTION_COMPANY';
    case USER = 'VIN_SOLUTION_USER';
    case LEADS = 'VIN_SOLUTION_LEADS';
    case CONTACT = 'VIN_SOLUTION_CONTACT';
    /** On the person: opted out or not, per number and email, as last read from VinSolutions. */
    case CONSENT_LAST_READ = 'VIN_SOLUTION_CONSENT_LAST_READ';
    /**
     * The lead manager's name from the customer's dealer team. The key is the one the legacy app wrote,
     * so the names it already saved stay readable.
     */
    case LEAD_MANAGER = 'VIN_LEAD_MANAGER_TEMP';
    /**
     * The BD Agent's name from the customer's dealer team.
     */
    case LEAD_BD_AGENT = 'VIN_SOLUTION_LEAD_BD_AGENT';
    case LEAD_BD_AGENT_USER_ID = 'VIN_SOLUTION_LEAD_BD_AGENT_USER_ID';
    /**
     * The Sales Rep's name from the same team; the lead's owner can be whoever pulled it.
     */
    case LEAD_SALES_REP = 'VIN_SOLUTION_LEAD_SALES_REP';
    case LEADS_SOURCE_ID = 'VIN_SOLUTION_LEADS_SOURCE_ID';
    case LEADS_PAGINATION = 'VIN_SOLUTION_LEADS_PAGINATION';
    case OVERDUE_KEYWORD = 'overdue';
    case OVERDUE_TASKS = 'VIN_SOLUTIONS_OVER_DUE_TASKS';
    case CREDIT_APP_SUBMITS = 'VIN_SOLUTIONS_CREDIT_APP_SUBMITS';
    case DEFAULT_STATE = 'FL';
    case DEFAULT_STATE_KEY = 'VIN_SOLUTIONS_DEFAULT_STATE';
    case LEADS_STATUS_ACTIVE = '1';
    case VEHICLE_INFO_KEY = 'vehicle-info';
    case TRADE_IN_INFO_KEY = 'trade-in';
    case PAY_OFF_INFO = 'payoff';
    case DOC_INSURANCE_INFO = 'docs-insurance';
    case DOC_VALID_INFO = 'valid-info';
    case ESIGN_INFO_KEY = 'esign-docs';
    case LEAD_CO_BUYER_PROCESSED = 'processCoBuyer';
    case VEHICLE_OF_INTEREST = 'vehicle_of_interest';
    case APPOINTMENT_ID = 'VIN_SOLUTION_APPOINTMENT_ID';
    case RESPONSE_CLOCK_STOPPED_AT = 'VIN_SOLUTION_RESPONSE_CLOCK_STOPPED_AT';
    case CUSTOMER_RESPONSE_LOGGED_AT = 'VIN_SOLUTION_CUSTOMER_RESPONSE_LOGGED_AT';
}
