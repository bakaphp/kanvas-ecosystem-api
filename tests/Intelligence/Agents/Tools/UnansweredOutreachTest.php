<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendEmailTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\SendSmsTool;
use Kanvas\Intelligence\Agents\Traits\MergesRegisteredTools;
use Kanvas\Intelligence\Notifications\LeadNotification;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UnansweredOutreachTest extends TestCase
{
    use DatabaseTransactions;

    private const string PHONE = '15551234567';

    protected $connectionsToTransact = [null, 'crm', 'social', 'ecosystem'];

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->freezeTime();
    }

    #[DataProvider('ownerDays')]
    public function testTheOwnerIsToldOnceOnTheDaysThatCount(int $day, bool $told): void
    {
        $lead = $this->leadWrittenToOn($day - 1);

        $this->assertSame('success', $this->text($lead, 'Message for today')['status']);
        $this->assertSame('success', $this->text($lead, 'A second message today')['status']);

        $told
            ? Notification::assertSentToTimes($lead->owner, LeadNotification::class, 1)
            : Notification::assertNotSentTo($lead->owner, LeadNotification::class);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function ownerDays(): array
    {
        return [
            'day 6' => [6, false],
            'day 7' => [7, true],
            'day 14' => [14, true],
            'day 20' => [20, true],
        ];
    }

    public function testNothingGoesOutAfterTheLastDay(): void
    {
        $lead = $this->leadWrittenToOn(20);
        $before = $this->sent;

        $result = $this->text($lead, 'One more try');

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('Cancel the scheduled task', $result['message']);
        $this->assertSame('error', $this->text($lead, 'And another')['status']);
        $this->assertSame($before, $this->sent);
        // Nobody was told on day 20 here, as for a customer already past it when the limit arrived.
        Notification::assertSentToTimes($lead->owner, LeadNotification::class, 1);
    }

    public function testEmailStopsOnTheSameDay(): void
    {
        $lead = $this->leadWrittenToOn(20);
        $lead->people->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::EMAIL->value,
            'value' => 'customer@example.test',
            'is_opt_out' => 0,
            'weight' => 10,
        ]);

        $result = $this->withTenant(new SendEmailTool())
            ->onUnattendedTurn(true)
            ->__invoke($lead->getId(), 'Hello', 'One more try');

        $this->assertStringContainsString('never replied', $result['message']);
    }

    public function testTheSameTextIsNotSentTwice(): void
    {
        $lead = $this->leadWrittenToOn(1);

        $this->assertStringContainsString('exact message', $this->text($lead, ' message of DAY 1')['message']);
        $this->assertSame('success', $this->text($lead, 'Something new')['status']);
    }

    public function testAPlainTextMessageInTheConversationDoesNotBreakTheCount(): void
    {
        $lead = $this->leadWrittenToOn(20);
        $lastSent = Message::getById($this->text($lead, 'Asked by a person', unattended: false)['message_id']);
        $plainText = $lastSent->replicate(['uuid', 'slug']);
        $plainText->saveOrFail();
        new LeadChannelService()->recordOnLeadAndPerson($plainText, $lead);
        Message::query()->whereKey($plainText->getId())->toBase()->update(['message' => 'An old message, not JSON']);

        $this->assertStringContainsString('never replied', $this->text($lead, 'One more try')['message']);
    }

    public function testTheAgentsOwnToolResultIsNotAReply(): void
    {
        $lead = $this->leadWrittenToOn(20);
        $lastSent = Message::getById($this->text($lead, 'Asked by a person', unattended: false)['message_id']);
        $toolResult = $lastSent->replicate(['uuid', 'slug']);
        $toolResult->message = [
            'content' => '',
            'from_me' => false,
            'from_ia' => false,
            'tool_results' => [['name' => 'send_lead_sms', 'result' => 'sent']],
        ];
        $toolResult->is_public = 0;
        $toolResult->saveOrFail();
        new LeadChannelService()->recordOnLeadAndPerson($toolResult, $lead);

        $this->assertStringContainsString('never replied', $this->text($lead, 'One more try')['message']);
    }

    public function testAReplyStartsTheCountAgain(): void
    {
        $lead = $this->leadWrittenToOn(20);
        $lastSent = Message::getById($this->text($lead, 'Asked by a person', unattended: false)['message_id']);
        $reply = $lastSent->replicate(['uuid', 'slug']);
        $reply->message = [...$reply->message, 'from_me' => false, 'from_ia' => false, 'content' => 'Still interested'];
        $reply->saveOrFail();
        new LeadChannelService()->recordOnLeadAndPerson($reply, $lead);

        $this->assertSame('success', $this->text($lead, 'Great to hear from you')['status']);
    }

    public function testAPersonAskingInTheChatIsNotLimited(): void
    {
        $lead = $this->leadWrittenToOn(20);

        $this->assertSame('success', $this->text($lead, 'Message of day 1', unattended: false)['status']);
    }

    public function testTheAgentTellsTheToolNobodyIsThere(): void
    {
        $lead = $this->leadWrittenToOn(20);
        $host = new class () {
            use MergesRegisteredTools;

            public function isUnattendedTurn(): bool
            {
                return true;
            }

            public function fill(object $tool): object
            {
                return $this->fillKanvasContext($tool);
            }
        };

        $tool = $host->fill($this->smsTool());

        $this->assertSame('error', $tool->__invoke($lead->getId(), 'One more try')['status']);
    }

    private function leadWrittenToOn(int $days): Lead
    {
        $lead = Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create();
        $lead->leads_owner_id = auth()->id();
        $lead->saveOrFail();
        $lead->people->contacts()->delete();
        $lead->people->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
            'value' => self::PHONE,
            'is_opt_out' => 0,
            'weight' => 10,
        ]);

        $today = now();
        for ($day = 1; $day <= $days; $day++) {
            $this->travelTo($today->copy()->subDays($days - $day + 1));
            $this->text($lead, 'Message of day ' . $day, unattended: false);
        }
        $this->travelTo($today);

        return $lead->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function text(Lead $lead, string $message, bool $unattended = true): array
    {
        return $this->smsTool()->onUnattendedTurn($unattended)->__invoke($lead->getId(), $message);
    }

    private function smsTool(): SendSmsTool
    {
        return $this->withTenant(new SendSmsTool(function (): array {
            $this->sent++;

            return ['sid' => 'SM_TEST_' . $this->sent];
        }));
    }

    /**
     * @template T of object
     *
     * @param T $tool
     *
     * @return T
     */
    private function withTenant(object $tool): object
    {
        $user = auth()->user();

        return $tool->withContext(app(Apps::class), $user->getCurrentCompany(), $user);
    }
}
