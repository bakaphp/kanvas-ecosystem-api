<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesManagerAgent;
use ReflectionMethod;
use Tests\TestCase;

class SalesManagerAgentTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function toolNames(SalesManagerAgent $handler): array
    {
        /** @var array<int, object> $tools */
        $tools = new ReflectionMethod($handler, 'tools')->invoke($handler);

        return array_map(
            static fn (object $tool): string => method_exists($tool, 'getName') ? (string) $tool->getName() : (string) ($tool->name ?? ''),
            $tools,
        );
    }

    public function testExposesThePollyToolset(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        // Typed as Polly, as in production: the company-wide CRM reads are held only by an agent
        // whose type says it is internal.
        $type = AgentType::factory()
            ->withAppId($app->getId())
            ->create(['provider' => 'neuron', 'handler' => SalesManagerAgent::class]);
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create(['agent_type_id' => $type->getId()]);

        $handler = new SalesManagerAgent();
        $handler->setConfiguration(agent: $agent, user: $user);

        $names = $this->toolNames($handler);

        foreach ([
            'get_message_usage_report',
            'get_lead_analytics',
            'get_sales_summary',
            'search_leads',
            'list_handoffs',
            'list_leads_without_first_message',
            // Four of Polly's own write tools tell the model to source lead_id from get_lead_ref;
            // without it the model calls a tool it doesn't have (KANVAS-ECOSYSTEM-675).
            'get_lead_ref',
            'find_leads_by_traits',
            'get_batch_history',
            'reassign_lead_owner',
            'send_batch_message',
            'add_lead_note',
            'tag_lead',
            // The person-note chain has to be granted whole: add_person_note points the model at
            // find_person, which in turn points at get_person and find_people_bulk. A missing name
            // kills the turn in findTool() (KANVAS-ECOSYSTEM-675), and dropping find_people_bulk
            // specifically sends a pasted list of names down the per-row path that exhausts the run
            // budget (KANVAS-ECOSYSTEM-64Q).
            'find_person',
            'find_people_bulk',
            'get_person',
            'add_person_note',
            'add_organization_note',
            // A meeting routed to a deal tells the model to write its note with this tool.
            'add_deal_note',
            'upload_file_to_lead',
            'upload_file_to_message',
            // A sales manager keeps the CRM itself: full create/update/delete over leads, people,
            // deals and organizations. Deletes and merges stay admin-gated in the tools.
            'create_lead',
            'update_lead',
            'convert_lead_to_deal',
            'merge_lead',
            'delete_lead',
            'create_person',
            'update_person',
            'merge_people',
            'link_person_to_organization',
            'create_deal',
            'update_deal',
            'delete_deal',
            'search_deals',
            'list_recent_activity',
            'create_organization',
            'update_organization',
            'get_organization',
        ] as $expected) {
            $this->assertContains($expected, $names, "Polly should expose {$expected}");
        }
    }

    /**
     * The lot decides whose details a customer is given, so the tool that moves a lead between lots
     * is held only by an agent whose type says it talks to staff. So is the one that writes to customers.
     */
    public function testOnlyAStaffFacingPollyCanMoveALeadToAnotherLot(): void
    {
        $app = app(Apps::class);
        $user = auth()->user();
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create();

        $handler = new SalesManagerAgent();
        $handler->setConfiguration(agent: $agent, user: $user);
        $this->assertNotContains('set_lead_lot', $this->toolNames($handler));
        $this->assertNotContains('send_first_message', $this->toolNames($handler));

        $type = AgentType::factory()
            ->withAppId($app->getId())
            ->create(['provider' => 'neuron', 'handler' => SalesManagerAgent::class]);
        $agent->forceFill(['agent_type_id' => $type->getId()])->saveOrFail();

        $handler = new SalesManagerAgent();
        $handler->setConfiguration(agent: $agent->refresh(), user: $user);
        $this->assertContains('set_lead_lot', $this->toolNames($handler));
        $this->assertContains('send_first_message', $this->toolNames($handler));
    }

    public function testReturnsNoToolsWhenUnconfigured(): void
    {
        $this->assertSame([], $this->toolNames(new SalesManagerAgent()));
    }
}
