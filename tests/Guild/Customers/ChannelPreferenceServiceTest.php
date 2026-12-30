<?php

declare(strict_types=1);

namespace Tests\Guild\Customers;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ChannelPreferenceService;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Kanvas\Social\Channels\Models\Channel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Guild\Customers\Concerns\AssertsContactUsed;
use Tests\TestCase;

final class ChannelPreferenceServiceTest extends TestCase
{
    use AssertsContactUsed;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'crm', 'social'];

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
        $this->contact($person, '+18095550100');
        $lead = $this->leadOf($person);
        $channel = $this->conversation('twilio-8095550100');

        $this->assertTrue(new ChannelPreferenceService($person)->rememberChannelUsed($channel));

        $this->assertSame($channel->uuid, $person->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));

        foreach ([$person, $lead] as $entity) {
            $this->assertContactUsed($entity, '+18095550100');
            $this->assertNull(
                $entity->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value),
                'a message of ours leaves the medium alone'
            );
        }
    }

    public function testACustomersMessageRemembersItsMediumAndItsChannelTogether(): void
    {
        $person = $this->person();
        $this->contact($person, '+18095550101');
        $lead = $this->leadOf($person);
        $channel = $this->conversation('twilio-8095550101', owner: $lead);

        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($channel, 'sms');

        foreach ([$person, $lead] as $entity) {
            $this->assertSame('sms', $entity->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
            $this->assertSame($channel->uuid, $entity->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
            $this->assertContactUsed($entity, '+18095550101');
        }
    }

    /**
     * The reply box selects among the lead's own channels, so the person's conversation is never
     * what the lead keeps.
     */
    public function testALeadKeepsItsOwnChannelOfTheMediumAndNeverThePersonsConversation(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $email = $this->conversation('email-buyer-example-com', owner: $lead);
        $otherNumber = $this->conversation('twilio-8095550120', owner: $lead);
        $sameNumber = $this->conversation('twilio-8095550121', owner: $lead);
        $remembered = fn (): ?string => $lead->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value);

        $text = $this->conversation('twilio-8095550121', owner: $person);
        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($text);
        $this->assertSame($sameNumber->uuid, $remembered(), 'the lead\'s channel for the same number');
        $this->assertSame($text->uuid, $person->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));

        $mail = $this->conversation('email-other-example-com', owner: $person);
        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($mail);
        $this->assertSame($email->uuid, $remembered(), 'the lead\'s email channel');

        $newNumber = $this->conversation('twilio-8095550122', owner: $person);
        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($newNumber);
        $this->assertSame($otherNumber->uuid, $remembered(), 'the lead\'s first SMS channel');
    }

    public function testAHiddenChannelIsNeverTheLeadsPreference(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $hidden = $this->conversation('twilio-8095550124', owner: $lead);
        $hidden->forceFill(['is_public' => 0])->saveOrFail();
        $visible = $this->conversation('twilio-8095550125', owner: $lead);

        new ChannelPreferenceService($person, $lead)
            ->rememberChannelUsed($this->conversation('twilio-8095550124', owner: $person));

        $this->assertSame($visible->uuid, $lead->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
    }

    public function testALeadThatLostItsSmsChannelToThePersonGetsOneAndItIsSelected(): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $email = $this->conversation('email-buyer-at-example-dot-com', owner: $lead);
        $sms = $this->conversation('twilio-8095550126', owner: $lead);
        new ChannelPreferenceService($lead)->rememberChannelUsed($email);
        $sms->forceFill(['entity_namespace' => People::class, 'entity_id' => (string) $person->getId()])->saveOrFail();

        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($sms, 'sms');

        $own = $lead->socialChannels()->where('slug', $sms->slug)->sole();
        $this->assertNotSame($sms->uuid, $own->uuid);
        $this->assertSame($own->uuid, $lead->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertSame($sms->uuid, $person->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
    }

    #[TestWith([['is_public' => 0]])]
    #[TestWith([['is_deleted' => 1]])]
    public function testAChannelStaffHidOrRemovedIsNotOpenedAgain(array $attributes): void
    {
        $person = $this->person();
        $lead = $this->leadOf($person);
        $this->conversation('twilio-8095550127', owner: $lead)->forceFill($attributes)->saveOrFail();

        new ChannelPreferenceService($person, $lead)
            ->rememberChannelUsed($this->conversation('twilio-8095550127', owner: $person));

        $this->assertNull($lead->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
        $this->assertSame(1, Channel::query()->where('entity_id', (string) $lead->getId())->where('slug', 'twilio-8095550127')->count());
    }

    public function testALeadWithoutAChannelOfTheMediumKeepsThePreferenceItHad(): void
    {
        $person = $this->person();
        $this->contact($person, '+18095550123');
        $lead = $this->leadOf($person);
        $sms = $this->conversation('twilio-8095550123', owner: $lead);
        $this->conversation('unknown-1', owner: $lead);
        new ChannelPreferenceService($lead)->rememberChannelUsed($sms);

        foreach (['wa-chat-8095550123-at-swhatsappnet', 'unknown-2'] as $slug) {
            $conversation = $this->conversation($slug, owner: $person);
            new ChannelPreferenceService($person, $lead)->rememberChannelUsed($conversation);

            $this->assertSame($sms->uuid, $lead->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
            $this->assertContactUsed($lead, '+18095550123');
        }
    }

    /**
     * @param list<string> $addresses the person's contacts
     */
    #[DataProvider('conversationsAndTheContactTheyAreHeldOn')]
    public function testTheContactRememberedIsTheOneTheConversationIsHeldOn(
        array $addresses,
        string $slug,
        string $expected
    ): void {
        $person = $this->person();
        $lead = $this->leadOf($person);
        array_walk($addresses, fn (string $address): Contact => $this->contact($person, $address));

        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($this->conversation($slug, owner: $person));

        foreach ([$person, $lead] as $entity) {
            $this->assertContactUsed($entity, $expected);
        }
    }

    /**
     * @return array<string, array{list<string>, string, string}>
     */
    public static function conversationsAndTheContactTheyAreHeldOn(): array
    {
        $contacts = ['+18095550130', '+18095550131', 'Buyer@Example.com', 'büyer@example.com', '+442079460958'];

        return [
            'a text to the second phone' => [$contacts, 'twilio-8095550131', '+18095550131'],
            'a WhatsApp on that same phone' => [$contacts, 'wa-chat-8095550131-at-swhatsappnet', '+18095550131'],
            'a WhatsApp through Respond.io' => [$contacts, 'respondio-8095550130', '+18095550130'],
            'an email' => [$contacts, 'email-buyer-at-example-dot-com', 'buyer@example.com'],
            'an email slug in the case the address was typed' => [
                $contacts, 'email-Buyer-at-Example-dot-com', 'buyer@example.com',
            ],
            'an email slug with an accented capital' => [
                $contacts, 'email-BÜYER-at-example-dot-com', 'büyer@example.com',
            ],
            'an email to an agent\'s own mailbox' => [
                $contacts, 'agent-12-email-buyer-at-example-dot-com', 'buyer@example.com',
            ],
            'a number outside +1' => [$contacts, 'twilio-+442079460958', '+442079460958'],
        ];
    }

    public function testAConversationOnNoContactOfThePersonLeavesTheLastOneKnown(): void
    {
        $person = $this->person();
        $this->contact($person, '+18095550132');
        new ChannelPreferenceService($person)->rememberChannelUsed($this->conversation('twilio-8095550132'));
        $group = $this->conversation('wa-group-18095550132-1600000000-at-gus');

        new ChannelPreferenceService($person)->rememberChannelUsed($group);

        $this->assertContactUsed($person, '+18095550132');
        $this->assertSame($group->uuid, $person->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
    }

    public function testARemovedContactIsNotRemembered(): void
    {
        $person = $this->person();
        $this->contact($person, '+18095550133')->delete();

        new ChannelPreferenceService($person)->rememberChannelUsed($this->conversation('twilio-8095550133'));

        $this->assertNull($person->get(ConfigurationEnum::LAST_CONTACT_USED->value));
    }

    /**
     * A person with two open leads: the message is about the older one, and the person's active
     * lead is the newer.
     */
    public function testAMessageAboutALeadIsRememberedOnThatLeadAndOnThePerson(): void
    {
        $person = $this->person();
        $this->contact($person, '+18095550103');
        $older = $this->leadOf($person);
        $newer = $this->leadOf($person);
        $this->assertTrue($newer->is(LeadsRepository::getPeopleActiveLead($person)));
        $channel = $this->conversation('twilio-8095550103');

        new ChannelPreferenceService($person, $older)->rememberChannelUsed($channel);

        $this->assertContactUsed($person, '+18095550103');
        $this->assertContactUsed($older, '+18095550103');
        $this->assertNull($newer->get(ConfigurationEnum::LAST_CONTACT_USED->value));
    }

    public function testAMessageAboutALeadThatIsNotActiveIsStillRememberedOnIt(): void
    {
        $person = $this->person();
        $this->contact($person, '+18095550104');
        $lead = $this->lostLeadOf($person);
        $this->assertNull(LeadsRepository::getPeopleActiveLead($person));
        $channel = $this->conversation('twilio-8095550104');

        new ChannelPreferenceService($person, $lead)->rememberChannelUsed($channel);

        $this->assertContactUsed($person, '+18095550104');
        $this->assertContactUsed($lead, '+18095550104');
    }

    public function testALeadOfAnotherPersonIsNeverWritten(): void
    {
        $person = $this->person();
        $this->contact($person, '+18095550105');
        $strangersLead = $this->leadOf($this->person());
        $channel = $this->conversation('twilio-8095550105');

        new ChannelPreferenceService($person, $strangersLead)->rememberChannelUsed($channel);

        $this->assertContactUsed($person, '+18095550105');
        $this->assertNull($strangersLead->get(ConfigurationEnum::LAST_CONTACT_USED->value));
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
        $default = $this->conversation('twilio-8095550106', owner: $newLead);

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
        $this->assertFalse(new ChannelPreferenceService($lead)->suggestPreferredChannel($channel));

        foreach ([$person, $lead] as $entity) {
            $this->assertNull($entity->get(ConfigurationEnum::AGENT_COMMUNICATION_CHANNEL->value));
            $this->assertNull($entity->get(ConfigurationEnum::GUILD_PREFERRED_CHANNEL_UUID->value));
            $this->assertNull($entity->get(ConfigurationEnum::LAST_CONTACT_USED->value));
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
            'a removed conversation' => [['slug' => 'twilio-8095550107', 'name' => '+18095550107', 'deleted' => true]],
        ];
    }

    public function testAnUnchangedPreferenceIsNotWrittenAgain(): void
    {
        $person = $this->person();
        $this->contact($person, '+18095550108');
        $lead = $this->leadOf($person);
        $channel = $this->conversation('twilio-8095550108', owner: $lead);
        new ChannelPreferenceService($lead)->rememberChannelUsed($channel, 'sms');

        $this->assertContactUsed($lead, '+18095550108');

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

    private function contact(People $person, string $address): Contact
    {
        return $person->contacts()->create([
            'contacts_types_id' => str_contains($address, '@')
                ? ContactTypeEnum::EMAIL->value
                : ContactTypeEnum::CELLPHONE->value,
            'value' => $address,
            'weight' => 0,
        ]);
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

    private function conversation(
        string $slug,
        ?string $name = null,
        bool $deleted = false,
        Lead|People|null $owner = null
    ): Channel {
        $channel = new Channel()->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'users_id' => auth()->user()->getId(),
            'name' => $name ?? 'Conversation ' . $slug,
            'description' => 'Conversation ' . $slug,
            'slug' => $slug,
            ...($owner !== null
                ? ['entity_id' => (string) $owner->getId(), 'entity_namespace' => $owner::class]
                : []),
            'is_deleted' => $deleted ? 1 : 0,
        ]);
        $channel->saveOrFail();

        return $channel;
    }
}
