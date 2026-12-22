<?php

declare(strict_types=1);

namespace Tests\Guild\Customers;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ChannelPreferenceService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ChannelPreferenceServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social'];

    public function testAMediumRememberedOnALeadLandsOnItsPersonToo(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);

        new ChannelPreferenceService($lead)->rememberMedium('sms');

        $this->assertSame('sms', $lead->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        $this->assertSame('sms', $person->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
    }

    public function testAPersonWithoutALeadKeepsThePreferenceOnTheirOwnRecord(): void
    {
        $person = $this->person();

        new ChannelPreferenceService($person)->rememberMedium('email');

        $this->assertSame('email', $person->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
    }

    public function testAPersonStandsForTheirActiveLead(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $channel = $this->conversation('twilio-18095550100');

        $this->assertTrue(new ChannelPreferenceService($person)->rememberChannelUsed($channel));

        foreach ([$person, $lead] as $entity) {
            $this->assertSame($channel->uuid, $entity->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
            $this->assertSame($channel->uuid, $entity->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
            $this->assertNull(
                $entity->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value),
                'a message of ours leaves the medium alone'
            );
        }
    }

    public function testACustomersMessageRemembersItsMediumAndItsChannelTogether(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $channel = $this->conversation('twilio-18095550101');

        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($channel, 'sms');

        foreach ([$person, $lead] as $entity) {
            $this->assertSame('sms', $entity->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
            $this->assertSame($channel->uuid, $entity->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
            $this->assertSame($channel->uuid, $entity->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
        }
    }

    public function testAPreferredChannelIsNotRecordedAsTheLastOneUsed(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $channel = $this->conversation('twilio-18095550102');

        new ChannelPreferenceService($lead)->rememberPreferredChannel($channel);

        foreach ([$person, $lead] as $entity) {
            $this->assertSame($channel->uuid, $entity->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
            $this->assertNull($entity->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
        }
    }

    /**
     * A person with two open leads: the message is about the older one, and the person's active
     * lead is the newer.
     */
    public function testAMessageAboutALeadIsRememberedOnThatLeadAndOnThePerson(): void
    {
        $person = $this->person();
        $older = $this->leadOf($person);
        $newer = $this->leadOf($person);
        $this->assertTrue($newer->is(LeadsRepository::getPeopleActiveLead($person)));
        $channel = $this->conversation('twilio-18095550103');

        new ChannelPreferenceService($person, $older)->rememberChannelUsed($channel);

        $this->assertSame($channel->uuid, $person->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
        $this->assertSame($channel->uuid, $older->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
        $this->assertNull($newer->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
    }

    public function testAMessageAboutALeadThatIsNotActiveIsStillRememberedOnIt(): void
    {
        $person = $this->person();
        $lead = $this->lostLeadOf($person);
        $this->assertNull(LeadsRepository::getPeopleActiveLead($person));
        $channel = $this->conversation('twilio-18095550104');

        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($channel);

        $this->assertSame($channel->uuid, $person->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
        $this->assertSame($channel->uuid, $lead->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
    }

    public function testALeadOfAnotherPersonIsNeverWritten(): void
    {
        $person = $this->person();
        $strangersLead = $this->leadOf($this->person());
        $channel = $this->conversation('twilio-18095550105');

        new ChannelPreferenceService($person, $strangersLead)->rememberChannelUsed($channel);

        $this->assertSame($channel->uuid, $person->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
        $this->assertNull($strangersLead->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
    }

    /**
     * A new lead's default channel and a medium guessed from the contacts a CRM sent.
     */
    public function testASuggestionFillsThePersonOnlyWhereTheyHaveNothing(): void
    {
        $person = $this->person();
        $used = $this->conversation('email-someone@example.com');
        new ChannelPreferenceService($person)->rememberChannelUsed($used, 'email');
        $newLead = $this->leadOf($person);
        $default = $this->conversation('twilio-18095550106');

        new ChannelPreferenceService($newLead)->suggestMedium('sms');
        new ChannelPreferenceService($newLead)->suggestPreferredChannel($default);

        $this->assertSame('sms', $newLead->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        $this->assertSame($default->uuid, $newLead->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertSame('email', $person->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        $this->assertSame($used->uuid, $person->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
    }

    public function testASuggestionIsThePersonsWhenTheyHaveNoneYet(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);

        new ChannelPreferenceService($lead)->suggestMedium('sms');

        $this->assertSame('sms', $lead->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        $this->assertSame('sms', $person->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
    }

    #[DataProvider('channelsThatAreNotAConversation')]
    public function testAChannelThatIsNotACustomerConversationIsNeverRemembered(array $attributes): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $channel = $this->conversation(...$attributes);

        $this->assertFalse(new ChannelPreferenceService($lead)->rememberChannelUsed($channel, 'sms'));
        $this->assertFalse(new ChannelPreferenceService($lead)->rememberPreferredChannel($channel));
        $this->assertFalse(new ChannelPreferenceService($lead)->suggestPreferredChannel($channel));

        foreach ([$person, $lead] as $entity) {
            $this->assertNull($entity->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
            $this->assertNull($entity->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
            $this->assertNull($entity->get(ConfigurationEnum::LAST_CHANNEL_USED->value));
        }
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function channelsThatAreNotAConversation(): array
    {
        return [
            'AI Assist of a lead' => [['slug' => 'ai-assist-10', 'name' => ChannelNameEnum::AI_ASSIST->value]],
            'AI Assist of a person' => [['slug' => 'ai-assist-people-10', 'name' => ChannelNameEnum::AI_ASSIST->value]],
            'notes' => [['slug' => 'people-notes-10', 'name' => ChannelNameEnum::NOTES->value]],
            'default channel' => [['slug' => 'default-10', 'name' => ChannelNameEnum::DEFAULT->value]],
            'lead history' => [['slug' => 'lead-channel-10', 'name' => 'Lead 10']],
            'people history' => [['slug' => 'people-channel-10', 'name' => 'People 10']],
            'a removed conversation' => [['slug' => 'twilio-18095550107', 'name' => '+18095550107', 'deleted' => true]],
        ];
    }

    public function testAnUnchangedPreferenceIsNotWrittenAgain(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $channel = $this->conversation('twilio-18095550108');
        new ChannelPreferenceService($lead)->rememberChannelUsed($channel, 'sms');

        $writes = 0;
        DB::listen(function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $writes++;
            }
        });

        new ChannelPreferenceService($lead)->rememberChannelUsed($channel, 'sms');
        new ChannelPreferenceService($person)->rememberChannelUsed($channel, 'sms');

        $this->assertSame(0, $writes, 'the same conversation on the same medium writes nothing');
    }

    /**
     * Two deliveries of one send finish together: the second does not wait on the first, and the
     * lead's own write is still made, because a pull reads the lead's medium as "already started".
     */
    public function testAWriteThatFindsThePersonBusySkipsThePersonAndStillWritesTheLead(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $held = Cache::lock('guild:channel-preference:people-' . $person->getId(), 30);
        $this->assertTrue($held->get());

        try {
            $remembered = new ChannelPreferenceService($lead)->suggestMedium('sms');
        } finally {
            $held->release();
        }

        $this->assertFalse($remembered, 'the caller is told the person was not written');
        $this->assertNull($person->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
        $this->assertSame('sms', $lead->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
    }

    private function person(): People
    {
        return People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create();
    }

    private function leadOf(People $person): Lead
    {
        return Lead::factory()
            ->withAppAndCompany($person->apps_id, $person->companies_id)
            ->withPeopleId($person->getId())
            ->create();
    }

    private function lostLeadOf(People $person): Lead
    {
        $lead = $this->leadOf($person);
        $lead->leads_status_id = LeadStatus::firstOrCreate(
            [
                'name' => 'Lost',
                'apps_id' => $lead->apps_id,
                'companies_id' => $lead->companies_id,
            ],
            ['is_default' => 0]
        )->getId();
        $lead->saveOrFail();

        return $lead;
    }

    private function conversation(string $slug, ?string $name = null, bool $deleted = false): Channel
    {
        $channel = new Channel()->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'users_id' => auth()->user()->getId(),
            'name' => $name ?? 'Conversation ' . $slug,
            'description' => 'Conversation ' . $slug,
            'slug' => $slug,
            'is_deleted' => $deleted ? 1 : 0,
        ]);
        $channel->saveOrFail();

        return $channel;
    }
}
