<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Carbon;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum as LeadConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\Leads\Enums\AgentReachOutConfigEnum;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Users\Models\Users;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\Stubs\Intelligence\SalesNeuronAgentStub;

/**
 * A dealer of its own, so what another test leaves on the shared company never lands in a report.
 */
trait SeedsUnsentFirstMessages
{
    protected Apps $kanvasApp;
    protected Companies $dealer;
    protected LeadType $internet;

    protected function seedFirstMessageDealer(): void
    {
        $this->kanvasApp = app(Apps::class);
        $this->dealer = $this->newDealer();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );

        $this->internet = LeadType::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->dealer->getId(),
            'name' => 'Internet ' . uniqid(),
            'description' => 'Internet',
            'is_active' => 1,
        ]);
    }

    protected function newDealer(): Companies
    {
        $dealer = Companies::factory()->create(['users_id' => auth()->user()->getId()]);
        $dealer->associateApp($this->kanvasApp);
        $dealer->set(ConfigurationEnum::AI_AGENT_USER_ID->value, auth()->user()->getId());
        $dealer->set(ConfigurationEnum::AI_ENABLE->value, 1);

        return $dealer;
    }

    protected function firstMessageAgent(bool $newLeads = true, ?Companies $dealer = null): Agent
    {
        $type = AgentType::factory()
            ->withAppId($this->kanvasApp->getId())
            ->create(['provider' => 'neuron', 'handler' => SalesNeuronAgentStub::class]);

        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId(($dealer ?? $this->dealer)->getId())
            ->create([
                'agent_type_id' => $type->getId(),
                'instructions' => 'Always respond Hola Mundo',
                'is_active' => 1,
            ]);

        if ($newLeads) {
            $agent->switchReachOut();
        }

        return $agent;
    }

    /**
     * An active internet lead with a cell phone that reached Kanvas two hours after the CRM got it.
     *
     * @param array<string, mixed> $fields custom fields
     */
    protected function unsentLead(
        array $fields = [],
        ?Companies $dealer = null,
        string $status = 'Active',
        ?Carbon $crmCreatedAt = null,
        ?Users $owner = null,
    ): Lead {
        $dealer ??= $this->dealer;
        $lead = Lead::factory()
            ->withAppAndCompany($this->kanvasApp->getId(), $dealer->getId())
            ->create([
                'leads_types_id' => $this->internet->getId(),
                'leads_status_id' => LeadStatus::firstOrCreate(
                    ['name' => $status, 'apps_id' => $this->kanvasApp->getId(), 'companies_id' => 0],
                    ['is_open' => $status === 'Active']
                )->getId(),
                'leads_owner_id' => ($owner ?? auth()->user())->getId(),
                'description' => null,
            ]);
        Lead::query()->whereKey($lead->getId())->update(['created_at' => now()->subHours(3)]);

        $lead->people->contacts()->delete();
        $lead->people->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
            'value' => '+15551234567',
            'weight' => 1,
        ]);

        LeadAttempt::query()->insert([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $dealer->getId(),
            'leads_id' => $lead->getId(),
            'request' => json_encode(['received_at' => ($crmCreatedAt ?? now()->subHours(5))->toIso8601String()]),
            'header' => '[]',
            'ip' => '127.0.0.1',
            'source' => 'test',
            'created_at' => now(),
        ]);

        foreach ($fields as $name => $value) {
            $lead->set($name, $value);
        }

        return $lead->refresh();
    }

    /**
     * A VinSolutions lead that got its first message an hour ago, from the AI unless told otherwise.
     *
     * @param array<string, int|string> $answer
     */
    protected function answeredVinLead(array $answer = []): Lead
    {
        return $this->unsentLead([
            CustomFieldEnum::LEADS->value => '700200300',
            LeadConfigurationEnum::FIRST_ANSWER->value => [
                'at' => now()->subHour()->toIso8601String(),
                'message_id' => 1,
                'agent_id' => null,
                'user_id' => null,
                ...$answer,
            ],
        ]);
    }

    protected function reachOutStatusOf(Lead $lead): string
    {
        return (string) $lead->fresh()->get(AgentReachOutConfigEnum::STATUS->value);
    }

    protected function staff(?string $role = null): Users
    {
        $user = Users::factory()->create();

        if ($role !== null) {
            Bouncer::scope()->onceTo(RolesEnums::getScope($this->kanvasApp), function () use ($user, $role): void {
                $user->assign($role);
                Bouncer::refreshFor($user);
            });
        }

        return $user;
    }
}
