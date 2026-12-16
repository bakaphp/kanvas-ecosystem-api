<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\LeadChannelService;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Tests\TestCase;

final class LeadDefaultChannelTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social'];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function testTheServiceReturnsTheChannelTheLeadWasCreatedWith(): void
    {
        $lead = $this->makeLead();
        $createdWithTheLead = $this->defaultChannels($lead)->firstOrFail();

        $channel = new LeadChannelService()->findOrCreateDefaultChannel($lead);

        $this->assertSame($createdWithTheLead->getId(), $channel->getId());
        $this->assertSame(ChannelNameEnum::DEFAULT->value, $channel->name);
        $this->assertSame(1, $this->defaultChannels($lead)->count());
    }

    public function testAReportLandsOnTheDefaultChannelNotTheLeadsFirstChannel(): void
    {
        $lead = $this->makeLead();
        DB::connection('social')
            ->table('channels')
            ->where('entity_namespace', Lead::class)
            ->where('entity_id', (string) $lead->getId())
            ->delete();
        $contactChannel = $this->makeContactChannel($lead);
        $message = $this->makeMessage($lead);

        $channel = new LeadChannelService()->addToDefaultChannel($message, $lead, $lead->user);

        $this->assertSame((string) $lead->uuid, $channel->slug);
        $this->assertNotSame($contactChannel->getId(), $channel->getId());
        $this->assertTrue($channel->messages()->whereKey($message->getId())->exists());
        $this->assertFalse($contactChannel->messages()->whereKey($message->getId())->exists());
        $this->assertSame($message->getId(), (int) $channel->fresh()->last_message_id);
    }

    public function testAddingTheSameReportTwiceKeepsOneRow(): void
    {
        $lead = $this->makeLead();
        $message = $this->makeMessage($lead);
        $service = new LeadChannelService();

        $service->addToDefaultChannel($message, $lead);
        $channel = $service->addToDefaultChannel($message, $lead);

        $this->assertSame(1, $channel->messages()->whereKey($message->getId())->count());
        $this->assertSame(1, $this->defaultChannels($lead)->count());
    }

    private function makeLead(): Lead
    {
        $user = auth()->user();

        return Lead::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create();
    }

    private function defaultChannels(Lead $lead): HasMany
    {
        return $lead->socialChannels()->where('slug', (string) $lead->uuid);
    }

    private function makeContactChannel(Lead $lead): Channel
    {
        return Channel::create([
            'apps_id' => (int) $lead->apps_id,
            'companies_id' => (int) $lead->companies_id,
            'users_id' => (int) $lead->users_id,
            'slug' => 'email-lead-' . $lead->getId(),
            'entity_id' => (string) $lead->getId(),
            'entity_namespace' => Lead::class,
            'name' => 'email',
            'description' => 'email',
        ]);
    }

    private function makeMessage(Lead $lead): Message
    {
        $app = app(Apps::class);

        $messageType = MessageType::firstOrCreate([
            'apps_id' => $app->getId(),
            'languages_id' => 1,
            'verb' => 'comment',
        ], [
            'name' => 'comment',
        ]);

        return new CreateMessageAction(
            new MessageInput(
                app: $app,
                company: $lead->company,
                user: auth()->user(),
                type: $messageType,
                message: ['text' => 'report'],
            ),
            SystemModulesRepository::getByModelName(Lead::class, $app),
            $lead->getId()
        )->execute();
    }
}
