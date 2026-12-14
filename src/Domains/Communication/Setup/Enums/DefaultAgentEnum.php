<?php

declare(strict_types=1);

namespace Kanvas\Communication\Setup\Enums;

use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Enums\ConversationAgentEnum;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Enums\AgentEnum;

/**
 * The agents every company needs to converse, by the name the code looks them up with. A company
 * missing one gets a copy of the app's onboarding template of that name: an `agents` row with
 * `companies_id = 0`, which is only ever copied and never acts for a company.
 */
enum DefaultAgentEnum: string
{
    case SALLY = ConversationAgentEnum::DEFAULT_NAME->value;
    case POLLY = 'Polly';
    case FOLLOW_UP_ENGAGER = AgentEnum::FOLLOW_UP_ENGAGER->value;
    case FIRST_MESSAGE_ENGAGER = AgentEnum::FIRST_MESSAGE_ENGAGER->value;

    public function of(Apps $app, Companies $company): ?Agent
    {
        return self::named($app, $company, $this->value);
    }

    /**
     * An app with no template for any of them, whose company has none of its own either (an ERP, a
     * storefront), does not talk to people through agents: its channels only carry the mail and texts
     * it sends, so setup gives the company no agents, lead types, follow-up, AI switches or rules.
     */
    public static function inUseBy(Apps $app, Companies $company): bool
    {
        return Agent::query()
            ->fromApp($app)
            ->whereIn('companies_id', [0, $company->getId()])
            ->whereIn('name', array_column(self::cases(), 'value'))
            ->notDeleted()
            ->exists();
    }

    /**
     * The company's own agent of that name, never the app's template.
     */
    public static function named(Apps $app, Companies $company, string $name): ?Agent
    {
        return Agent::query()
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->where('name', $name)
            ->notDeleted()
            ->orderBy('id')
            ->first();
    }
}
