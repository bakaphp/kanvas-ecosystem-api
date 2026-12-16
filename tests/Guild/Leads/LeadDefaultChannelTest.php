<?php

declare(strict_types=1);

namespace Tests\Guild\Leads;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Actions\CreateMessageAction;
use Kanvas\Social\Messages\DataTransferObject\MessageInput;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\SystemModules\Models\SystemModules;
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

    public function testTheLeadReturnsTheChannelItWasCreatedWith(): void
    {
        $lead = $this->makeLead();
        $createdWithTheLead = $this->defaultChannels($lead)->firstOrFail();

        $channel = $lead->findOrCreateDefaultChannel();

        $this->assertSame($createdWithTheLead->getId(), $channel->getId());
        $this->assertSame(ChannelNameEnum::DEFAULT->value, $channel->name);
        $this->assertSame(1, $this->defaultChannels($lead)->count());
    }

    public function testAReportLandsOnTheDefaultChannelNotTheLeadsFirstChannel(): void
    {
        $lead = $this->makeLead();
        $this->removeChannels($lead);
        $contactChannel = $this->makeChannel($lead);
        $message = $this->makeMessage($lead);

        $channel = $lead->addToDefaultChannel($message, $lead->user);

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

        $lead->addToDefaultChannel($message);
        $channel = $lead->addToDefaultChannel($message);

        $this->assertSame(1, $channel->messages()->whereKey($message->getId())->count());
        $this->assertSame(1, $this->defaultChannels($lead)->count());
    }

    /** A lead kept from the legacy app has its channel under app 0, and its files screen reads that one. */
    public function testALegacyDefaultChannelIsReusedNotDuplicated(): void
    {
        $lead = $this->makeLead();
        $this->removeChannels($lead);
        $legacyChannel = $this->makeChannel($lead, [
            'apps_id' => AppEnums::LEGACY_APP_ID->getValue(),
            'entity_namespace' => SystemModules::getLegacyNamespace(Lead::class),
            'slug' => (string) $lead->uuid,
        ]);

        $channel = $lead->addToDefaultChannel($this->makeMessage($lead));

        $this->assertSame($legacyChannel->getId(), $channel->getId());
        $this->assertSame(1, $this->defaultChannels($lead)->count());
    }

    /** Deleting a lead soft-deletes its channels and restoring it does not bring them back. */
    public function testASoftDeletedDefaultChannelComesBackLive(): void
    {
        $lead = $this->makeLead();
        $original = $this->defaultChannels($lead)->firstOrFail();
        $lead->socialChannels()->update(['is_deleted' => 1]);

        $channel = $lead->addToDefaultChannel($this->makeMessage($lead));

        $this->assertSame($original->getId(), $channel->getId());
        $this->assertSame($original->getId(), $lead->findDefaultChannel()?->getId());
    }

    public function testALiveDefaultChannelWinsOverADeletedOne(): void
    {
        $lead = $this->makeLead();
        $deleted = $this->defaultChannels($lead)->firstOrFail();
        $lead->socialChannels()->update(['is_deleted' => 1]);
        $live = $this->makeChannel($lead, ['slug' => (string) $lead->uuid]);

        $channel = $lead->addToDefaultChannel($this->makeMessage($lead));

        $this->assertSame($live->getId(), $channel->getId());
        $this->assertSame(1, (int) $deleted->fresh()->is_deleted);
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

    private function removeChannels(Lead $lead): void
    {
        DB::connection('social')
            ->table('channels')
            ->where('entity_namespace', Lead::class)
            ->where('entity_id', (string) $lead->getId())
            ->delete();
    }

    /** A contact channel unless the attributes say otherwise. */
    private function makeChannel(Lead $lead, array $attributes = []): Channel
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
            ...$attributes,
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
