<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\CRM\ReceptionistAgent;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesAgent;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\LeadRefTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An agent told to read the lead once per conversation answered days later from what its first message
 * said, after the team had changed the lead.
 */
class LeadContextInstructionTest extends TestCase
{
    /**
     * @return array<string, array{class-string}>
     */
    public static function customerFacingAgents(): array
    {
        return [
            'sales' => [SalesAgent::class],
            'receptionist' => [ReceptionistAgent::class],
        ];
    }

    #[DataProvider('customerFacingAgents')]
    public function testTheAgentIsToldToReadTheLeadBeforeEveryReply(string $handlerClass): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $company = $user->getCurrentCompany();
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create(['user_id' => $user->getId()]);
        $lead = Lead::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();

        $handler = new $handlerClass();
        $handler->setConfiguration(agent: $agent, user: $user);
        $handler->setCurrentLead($lead);
        $instructions = $handler->instructions();

        $this->assertStringContainsString("lead_id: {$lead->getId()}", $instructions);
        $this->assertStringContainsString('Call get_lead_ref with the lead_id above before EVERY reply', $instructions);
        $this->assertStringNotContainsString('once per conversation', $instructions);
    }

    public function testTheToolDoesNotForbidASecondCall(): void
    {
        $description = (string) new LeadRefTool()->getDescription();

        $this->assertStringContainsString('call it again', $description);
        $this->assertStringNotContainsString('Do not call it again', $description);
    }
}
