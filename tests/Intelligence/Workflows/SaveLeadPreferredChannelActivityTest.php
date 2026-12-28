<?php

declare(strict_types=1);

namespace Tests\Intelligence\Workflows;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Communication\Messages\Actions\FindOrCreateConversationChannelAction;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Sessions\Services\SessionChannelService;
use Kanvas\Intelligence\Workflows\SaveLeadPreferredChannelActivity;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\SystemModules\Models\SystemModules;
use Kanvas\Workflow\Models\StoredWorkflow;
use Tests\Connectors\Traits\RegistersInternalIntegration;
use Tests\Guild\Customers\Concerns\AssertsContactUsed;
use Tests\TestCase;

final class SaveLeadPreferredChannelActivityTest extends TestCase
{
    use AssertsContactUsed;
    use DatabaseTransactions;
    use RegistersInternalIntegration;

    protected $connectionsToTransact = [null, 'ecosystem', 'crm', 'social', 'workflow'];

    protected function setUp(): void
    {
        parent::setUp();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );
        $this->registerInternalIntegration();
    }

    public function testAReplyOnALeadIsRememberedOnTheLeadAndItsPerson(): void
    {
        $person = $this->person();
        $lead = Lead::factory()
            ->withAppAndCompany($person->apps_id, $person->companies_id)
            ->withPeopleId($person->getId())
            ->create();
        $message = new RecordLeadNoteAction($lead)->execute('Is it still available?', fromIa: false);
        $channel = $this->conversationOf($person);

        $result = $this->save($channel, $message);

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertSame($lead->getId(), $result['lead_id']);
        $this->assertSame($person->getId(), $result['people_id']);

        $this->assertSame($channel->uuid, $person->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertSame(
            $lead->socialChannels()->where('slug', $channel->slug)->sole()->uuid,
            $lead->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value),
            'the lead\'s own channel, never the person\'s conversation'
        );

        foreach ([$lead, $person] as $entity) {
            $this->assertContactUsed($entity, $this->phoneOf($person));
        }
    }

    /**
     * A person's own conversation carries no lead, and it is still their preference to remember.
     */
    public function testAReplyOnAPersonWithoutALeadIsRememberedOnThePerson(): void
    {
        $person = $this->person();
        $message = new RecordPeopleNoteAction($person)->execute('Is it still available?', fromIa: false);
        $this->assertInstanceOf(People::class, $message?->entity());
        $channel = $this->conversationOf($person);

        $result = $this->save($channel, $message);

        $this->assertTrue($result['success'] ?? false, json_encode($result));
        $this->assertNull($result['lead_id']);
        $this->assertSame($person->getId(), $result['people_id']);
        $this->assertSame($channel->uuid, $person->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertContactUsed($person, $this->phoneOf($person));
    }

    private function person(): People
    {
        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
        $person->contacts()->create([
            'contacts_types_id' => ContactTypeEnum::CELLPHONE->value,
            'value' => $this->phoneOf($person),
            'weight' => 0,
        ]);

        return $person;
    }

    private function phoneOf(People $person): string
    {
        return '+1' . str_pad((string) $person->getId(), 10, '8095550000', STR_PAD_LEFT);
    }

    /**
     * The fixture message is a note, whose own channel is staff's and is never remembered.
     */
    private function conversationOf(People $person): Channel
    {
        return new FindOrCreateConversationChannelAction(
            app(Apps::class),
            $person->company,
            SessionChannelService::createChannelSlug('sms', $this->phoneOf($person))
        )->forOutbound(
            $this->phoneOf($person),
            auth()->user(),
            (int) $person->getId(),
            null
        );
    }

    public function testAMessageOnAStaffChannelIsNobodysPreference(): void
    {
        $person = $this->person();
        $message = new RecordPeopleNoteAction($person)->execute('Called, no answer', fromIa: false);
        $this->assertNotNull($message, 'fixture must produce a message');

        $result = $this->save($message->channels()->firstOrFail(), $message);

        $this->assertTrue($result['skipped'] ?? false, json_encode($result));
        $this->assertSame('Channel is not a customer conversation', $result['message']);
        $this->assertNull($person->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertNull($person->get(ConfigurationEnum::LAST_CONTACT_USED->value));
    }

    private function save(Channel $channel, Message $message): array
    {
        return new SaveLeadPreferredChannelActivity(
            0,
            now()->toDateTimeString(),
            new StoredWorkflow(),
            []
        )->execute($channel, app(Apps::class), ['message' => $message]);
    }
}
