<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Kanvas\Communication\Communication;
use Kanvas\Communication\Messages\Actions\RecordFirstAnswerAction;
use Kanvas\Communication\Messages\DataTransferObject\Sender;
use Kanvas\Communication\Messages\DataTransferObject\TransportResult;
use Kanvas\Communication\Messages\Enums\ChannelTypeEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Rules\Models\Rule;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Communication\Fixtures\FakeTransport;
use Tests\TestCase;
use Tests\Workflow\Support\WatchesWorkflowEvents;

final class RecordFirstAnswerActionTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use WatchesWorkflowEvents;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow', 'crm', 'social', 'intelligence'];

    private FakeTransport $transport;
    private Rule $answered;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = $this->useFakeProvider();
        $this->defaultSmsConnection();
        $this->answered = $this->watchWorkflowEvent(WorkflowEnum::LEAD_FIRST_ANSWERED->value, Lead::class);
    }

    public function testTheAgentsFirstMessageAnswersTheLeadOnce(): void
    {
        $lead = $this->newLead('+18095550201');
        $agent = $this->agent();

        $first = $this->text($lead, Sender::agent($agent));
        $this->text($lead, Sender::user(auth()->user()));

        $fired = $this->firedWith($this->answered)->sole();
        $this->assertSame($agent->getId(), $fired['agent_id']);
        $this->assertNull($fired['user_id']);
        $this->assertSame((int) $first->message_id, $fired['message_id']);

        $saved = $lead->get(ConfigurationEnum::FIRST_ANSWER->value);
        $this->assertSame($agent->getId(), $saved['agent_id']);
        $this->assertSame((int) $first->message_id, $saved['message_id']);
        $this->assertNotEmpty($saved['at']);
    }

    public function testAPersonsFirstMessageAnswersTheLeadUnderTheirName(): void
    {
        $lead = $this->newLead('+18095550202');

        $this->text($lead, Sender::user(auth()->user()));
        $this->text($lead, Sender::agent($this->agent()));

        $fired = $this->firedWith($this->answered)->sole();
        $this->assertSame((int) auth()->user()->getId(), $fired['user_id']);
        $this->assertNull($fired['agent_id']);
    }

    public function testARefusedMessageLeavesTheLeadToWhoeverGetsThroughNext(): void
    {
        $lead = $this->newLead('+18095550203');
        $this->transport->sendResult = TransportResult::failed('30003', 'Unreachable');
        $this->text($lead, Sender::agent($this->agent()));
        $this->assertNull($lead->get(ConfigurationEnum::FIRST_ANSWER->value));

        $this->transport->sendResult = null;
        $this->text($lead, Sender::user(auth()->user()));

        $this->assertNull($this->firedWith($this->answered)->sole()['agent_id']);
    }

    /**
     * Held until opening time, a reach-out is sent with no sender: its message says who wrote it.
     */
    public function testAMessageSentLaterIsTheAgentsWhoWroteIt(): void
    {
        $lead = $this->newLead('+18095550204');
        $agent = $this->agent();
        [$delivery, $message] = $this->unansweredSend($lead, Sender::system());
        $message->message = [...$message->message, 'from_ia' => true, 'agent_id' => $agent->getId()];

        new RecordFirstAnswerAction($delivery)->execute($message);

        $this->assertSame($agent->getId(), $this->firedWith($this->answered)->last()['agent_id']);
    }

    /**
     * @param array<string, mixed> $request
     */
    #[DataProvider('sendsThatAnswerNobody')]
    public function testASendThatIsNotAnAnswerLeavesTheLeadUnanswered(array $request): void
    {
        $lead = $this->newLead('+18095550205');
        [$delivery, $message] = $this->unansweredSend($lead, Sender::agent($this->agent()));
        $before = $this->firedWith($this->answered)->count();
        $delivery->request->forceFill($request);

        new RecordFirstAnswerAction($delivery)->execute($message);

        $this->assertNull($lead->get(ConfigurationEnum::FIRST_ANSWER->value));
        $this->assertCount($before, $this->firedWith($this->answered));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function sendsThatAnswerNobody(): array
    {
        return [
            'a campaign recipient' => [['campaign_recipient_id' => 7]],
            'a campaign' => [['lead_campaigns_id' => 7]],
            'the acknowledgement of a stop' => [['tag' => Communication::OPT_OUT_CONFIRMATION]],
            'an address that is no person\'s' => [['people_id' => null]],
        ];
    }

    public function testALeadFromBeforeThisWasRecordedIsLeftAlone(): void
    {
        $lead = $this->newLead('+18095550206', Carbon::parse(RecordFirstAnswerAction::LEADS_SINCE)->subSecond());

        $this->text($lead, Sender::agent($this->agent()));

        $this->assertNull($lead->get(ConfigurationEnum::FIRST_ANSWER->value));
        $this->assertCount(0, $this->firedWith($this->answered));
    }

    private function newLead(string $phone, ?Carbon $createdAt = null): Lead
    {
        $lead = $this->leadOf($this->personWithCellphone($phone));
        $lead->created_at = $createdAt ?? Carbon::parse(RecordFirstAnswerAction::LEADS_SINCE)->addDay();
        $lead->saveOrFail();

        return $lead;
    }

    private function agent(): Agent
    {
        return Agent::factory()
            ->withAppId($this->currentApp()->getId())
            ->withCompanyId($this->currentCompany()->getId())
            ->create();
    }

    private function text(Lead $lead, Sender $from): Delivery
    {
        return $this->communication()
            ->send($lead->people, 'Thanks for asking', channels: ['sms'], from: $from)
            ->delivery(ChannelTypeEnum::SMS);
    }

    /**
     * An accepted send with the lead put back to unanswered, to run the action on it by hand.
     *
     * @return array{Delivery, Message}
     */
    private function unansweredSend(Lead $lead, Sender $from): array
    {
        $delivery = $this->text($lead, $from);
        $lead->del(ConfigurationEnum::FIRST_ANSWER->value);

        return [$delivery, Message::query()->findOrFail($delivery->message_id)];
    }
}
