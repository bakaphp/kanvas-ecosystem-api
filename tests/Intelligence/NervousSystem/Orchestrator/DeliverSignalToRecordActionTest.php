<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Guild\Organizations\Models\Organization;
use Kanvas\Intelligence\Agents\Jobs\WakeAgentInSessionJob;
use Kanvas\Intelligence\Agents\Neuron\CRM\SalesManagerAgent;
use Kanvas\Intelligence\Agents\Neuron\ProjectManagement\ProjectManagerAgent;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\DeliverSignalToRecordAction;
use Kanvas\NervousSystem\Orchestrator\Routing\DataTransferObject\RoutingCandidate;
use Kanvas\NervousSystem\Orchestrator\Routing\Enums\SignalDeliveryStatusEnum;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Kanvas\Social\Messages\Models\Message;
use Tests\Intelligence\NervousSystem\Orchestrator\Concerns\MakesMeetingRoutingFixtures;
use Tests\TestCase;

class DeliverSignalToRecordActionTest extends TestCase
{
    use DatabaseTransactions;
    use MakesMeetingRoutingFixtures;

    protected array $connectionsToTransact = ['mysql', 'crm', 'intelligence', 'social', 'workflow'];

    /**
     * @return list<Message>
     */
    private function accountNotes(InboundSignal $signal, Organization $organization): array
    {
        $prefix = 'meeting-' . $signal->source->value . '-organization-' . $organization->getId() . '-';

        return Message::query()
            ->where('slug', 'like', $prefix . '%')
            ->get()
            ->all();
    }

    public function testALeadMeetingIsWrittenAsANoteAndWakesTheSalesManager(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $salesManager = $this->agentOfType($company, SalesManagerAgent::class);
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $signal = $this->meetingSignal([]);

        $result = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();

        $this->assertSame(SignalDeliveryStatusEnum::DELIVERED, $result->status);
        $this->assertSame($salesManager->getId(), $result->agent?->getId());

        $note = Message::query()->find($result->messageId);
        $this->assertNotNull($note);
        $this->assertStringContainsString('we need the pro plan by March', (string) $note->message['content']);
        $this->assertStringContainsString('Send quote Friday', (string) $note->message['content']);

        $this->assertStringStartsWith('meeting-' . $signal->source->value . '-lead-' . $lead->getId() . '-', (string) $note->slug);

        Bus::assertDispatched(
            WakeAgentInSessionJob::class,
            fn (WakeAgentInSessionJob $job): bool => $job->agent->getId() === $salesManager->getId()
                && str_contains($job->instruction, 'read_message_content(message_id: ' . $result->messageId . ')')
                && str_contains($job->instruction, 'add_lead_note')
        );
    }

    public function testADealMeetingIsWrittenOnTheDealAndWakesTheSalesManagerWithTheDealNoteTool(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $salesManager = $this->agentOfType($company, SalesManagerAgent::class);
        $deal = $this->deal($company, $this->person($company, $this->uniqueEmail()));
        $signal = $this->meetingSignal([]);

        $result = new DeliverSignalToRecordAction(RoutingCandidate::forDeal($deal), $signal)->execute();

        $this->assertSame(SignalDeliveryStatusEnum::DELIVERED, $result->status);
        $this->assertSame($salesManager->getId(), $result->agent?->getId());

        $note = Message::query()->find($result->messageId);
        $this->assertNotNull($note);
        $this->assertStringContainsString('we need the pro plan by March', (string) $note->message['content']);
        $this->assertStringStartsWith(
            'meeting-' . $signal->source->value . '-deal-' . $deal->getId() . '-',
            (string) $note->slug
        );
        $this->assertSame(Deal::class, $note->channels()->first()?->entity_namespace);

        Bus::assertDispatched(
            WakeAgentInSessionJob::class,
            fn (WakeAgentInSessionJob $job): bool => $job->agent->getId() === $salesManager->getId()
                && str_starts_with($job->instruction, 'A new meeting was just routed to the deal')
                && str_contains($job->instruction, '(deal_id ' . $deal->getId() . ')')
                && str_contains($job->instruction, 'add_deal_note')
                && ! str_contains($job->instruction, 'add_lead_note')
        );
    }

    public function testTheAgentIsToldToSaveItsSummaryOnALeadsAccount(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $organization = $this->organization($company, 'Acme');
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $lead->organization_id = $organization->getId();
        $lead->saveQuietly();

        new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $this->meetingSignal([]))->execute();

        $accountStep = '3. Save that same summary on the account "Acme" with '
            . 'add_organization_note(organization_id: ' . $organization->getId() . ')';

        Bus::assertDispatched(
            WakeAgentInSessionJob::class,
            fn (WakeAgentInSessionJob $job): bool => str_contains($job->instruction, $accountStep)
                && str_contains($job->instruction, '2. Write ONE note with add_lead_note')
                && str_contains($job->instruction, '4. Update the lead')
        );
    }

    public function testTheAgentIsToldToSaveItsSummaryOnADealsAccount(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $organization = $this->organization($company, 'Globex');
        $deal = $this->deal($company, $this->person($company, $this->uniqueEmail()));
        $deal->organization_id = $organization->getId();
        $deal->saveQuietly();

        new DeliverSignalToRecordAction(RoutingCandidate::forDeal($deal), $this->meetingSignal([]))->execute();

        Bus::assertDispatched(
            WakeAgentInSessionJob::class,
            fn (WakeAgentInSessionJob $job): bool => str_contains(
                $job->instruction,
                'add_organization_note(organization_id: ' . $organization->getId() . '), opening with the deal'
            )
        );
    }

    public function testARecordWithNoAccountKeepsTheThreeSteps(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));

        new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $this->meetingSignal([]))->execute();

        Bus::assertDispatched(
            WakeAgentInSessionJob::class,
            fn (WakeAgentInSessionJob $job): bool => ! str_contains($job->instruction, 'add_organization_note')
                && str_contains($job->instruction, '3. Update the lead')
                && ! str_contains($job->instruction, '4. ')
        );
    }

    public function testAnAccountOfAnotherCompanyIsNeverNamedToTheAgent(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $foreign = $this->organization($this->freshCompany(), 'Someone Else');
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $lead->organization_id = $foreign->getId();
        $lead->saveQuietly();

        new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $this->meetingSignal([]))->execute();

        Bus::assertDispatched(
            WakeAgentInSessionJob::class,
            fn (WakeAgentInSessionJob $job): bool => ! str_contains($job->instruction, 'add_organization_note')
                && ! str_contains($job->instruction, 'Someone Else')
        );
    }

    public function testALeadMeetingIsAlsoWrittenOnItsAccount(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $organization = $this->organization($company, 'Acme');
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $lead->organization_id = $organization->getId();
        $lead->saveQuietly();
        $signal = $this->meetingSignal([]);

        $result = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();

        $this->assertStringContainsString('Also noted on organization:' . $organization->getId(), $result->reason);

        $copies = $this->accountNotes($signal, $organization);
        $this->assertCount(1, $copies);

        $content = (string) $copies[0]->message['content'];
        $this->assertStringStartsWith('From the lead "Acme pro plan" (lead_id ' . $lead->getId() . ').', $content);
        $this->assertStringContainsString('we need the pro plan by March', $content);
        $this->assertSame(Organization::class, $copies[0]->channels()->first()?->entity_namespace);
    }

    public function testADealMeetingIsAlsoWrittenOnItsAccount(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $organization = $this->organization($company, 'Globex');
        $deal = $this->deal($company, $this->person($company, $this->uniqueEmail()));
        $deal->organization_id = $organization->getId();
        $deal->saveQuietly();
        $signal = $this->meetingSignal([]);

        new DeliverSignalToRecordAction(RoutingCandidate::forDeal($deal), $signal)->execute();

        $copies = $this->accountNotes($signal, $organization);
        $this->assertCount(1, $copies);
        $this->assertStringStartsWith(
            'From the deal "Acme pro plan contract" (deal_id ' . $deal->getId() . ').',
            (string) $copies[0]->message['content']
        );
    }

    public function testAMeetingAlreadyOnTheAccountIsNotWrittenThereAgain(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $this->agentOfType($company, ProjectManagerAgent::class);
        $organization = $this->organization($company, 'Initech');
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $lead->organization_id = $organization->getId();
        $lead->saveQuietly();
        $signal = $this->meetingSignal([]);

        new DeliverSignalToRecordAction(RoutingCandidate::forOrganization($organization), $signal)->execute();
        $result = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();

        $this->assertSame(SignalDeliveryStatusEnum::DELIVERED, $result->status);
        $this->assertStringNotContainsString('Also noted', $result->reason);
        $this->assertCount(1, $this->accountNotes($signal, $organization));
    }

    public function testResendingAMeetingWritesAnAccountCopyThatWasMissing(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $organization = $this->organization($company, 'Hooli');
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $signal = $this->meetingSignal([]);

        new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();
        $this->assertCount(0, $this->accountNotes($signal, $organization));

        $lead->organization_id = $organization->getId();
        $lead->saveQuietly();

        $again = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead->refresh()), $signal)->execute();

        $this->assertSame(SignalDeliveryStatusEnum::DUPLICATE, $again->status);
        $this->assertStringContainsString('Also noted on organization:' . $organization->getId(), $again->reason);
        $this->assertCount(1, $this->accountNotes($signal, $organization));
        Bus::assertDispatchedTimes(WakeAgentInSessionJob::class, 1);
    }

    public function testAnAccountOfAnotherCompanyGetsNoCopy(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $foreign = $this->organization($this->freshCompany(), 'Someone Else');
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $lead->organization_id = $foreign->getId();
        $lead->saveQuietly();
        $signal = $this->meetingSignal([]);

        $result = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();

        $this->assertSame(SignalDeliveryStatusEnum::DELIVERED, $result->status);
        $this->assertStringNotContainsString('Also noted', $result->reason);
        $this->assertCount(0, $this->accountNotes($signal, $foreign));
    }

    public function testTheSameMeetingTwiceIsDeliveredOnce(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $signal = $this->meetingSignal([]);

        $first = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();
        $again = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();

        $this->assertSame(SignalDeliveryStatusEnum::DUPLICATE, $again->status);
        Bus::assertDispatchedTimes(WakeAgentInSessionJob::class, 1);
        $this->assertNull($again->messageId);
        $this->assertSame(1, Message::query()->where('slug', Message::query()->find($first->messageId)->slug)->count());
    }

    public function testADeletedTranscriptNoteStillBlocksARedelivery(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));
        $signal = $this->meetingSignal([]);

        $first = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();
        Message::query()->find($first->messageId)->delete();

        $again = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $signal)->execute();

        $this->assertSame(SignalDeliveryStatusEnum::DUPLICATE, $again->status);
        Bus::assertDispatchedTimes(WakeAgentInSessionJob::class, 1);
    }

    public function testTheWordingFollowsTheSignalKind(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $this->agentOfType($company, SalesManagerAgent::class);
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));

        $email = new InboundSignal(
            source: SignalSourceEnum::PLAIN_TRANSCRIPT,
            kind: ProjectIngestTypeEnum::EMAIL,
            externalId: 'msg_' . uniqid(),
            title: 'Re: quote',
            content: 'Can you resend the quote?',
            occurredAt: null,
            actors: [],
        );

        $result = new DeliverSignalToRecordAction(RoutingCandidate::forLead($lead), $email)->execute();

        $note = Message::query()->find($result->messageId);
        $this->assertStringStartsWith('email-', (string) $note->slug);
        $this->assertStringContainsString('Email: "Re: quote"', (string) $note->message['content']);
        $this->assertStringContainsString("Body:\nCan you resend the quote?", (string) $note->message['content']);

        Bus::assertDispatched(
            WakeAgentInSessionJob::class,
            fn (WakeAgentInSessionJob $job): bool => str_starts_with($job->instruction, 'A new email was just routed to the lead')
                && str_contains($job->instruction, 'Its full body is message_id ' . $result->messageId)
        );
    }

    public function testMissingAgentsStillSaveOneNotePerRecord(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $lead = $this->lead($company, $this->person($company, $this->uniqueEmail()));

        $signal = $this->meetingSignal([]);
        $targets = [
            RoutingCandidate::forLead($lead),
            RoutingCandidate::forDeal($this->deal($company, $this->person($company, $this->uniqueEmail()))),
            RoutingCandidate::forOrganization($this->organization($company, 'Account')),
        ];
        foreach ($targets as $target) {
            $result = new DeliverSignalToRecordAction($target, $signal)->execute();
            $this->assertSame(SignalDeliveryStatusEnum::SAVED, $result->status);
            $this->assertNotNull(Message::find($result->messageId));
            $retry = new DeliverSignalToRecordAction($target, $signal)->execute();
            $this->assertSame(SignalDeliveryStatusEnum::DUPLICATE, $retry->status);
        }
        Bus::assertNotDispatched(WakeAgentInSessionJob::class);
    }

    public function testAnOrganizationMeetingGoesToThePmWithTheOrganizationNoteTool(): void
    {
        Bus::fake([WakeAgentInSessionJob::class]);

        $company = $this->freshCompany();
        $pm = $this->agentOfType($company, ProjectManagerAgent::class);
        $organization = $this->organization($company, 'Acme');

        $result = new DeliverSignalToRecordAction(RoutingCandidate::forOrganization($organization), $this->meetingSignal([]))->execute();

        $this->assertSame(SignalDeliveryStatusEnum::DELIVERED, $result->status);
        Bus::assertDispatched(
            WakeAgentInSessionJob::class,
            fn (WakeAgentInSessionJob $job): bool => $job->agent->getId() === $pm->getId()
                && str_contains($job->instruction, 'add_organization_note')
        );
    }
}
