<?php

declare(strict_types=1);

namespace Tests\Guild\Customers;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Actions\Communication\ApplyDoNotContactAction;
use Kanvas\Guild\Customers\Actions\Communication\ProcessInboundConsentAction;
use Kanvas\Guild\Customers\DataTransferObject\ConsentOutcome;
use Kanvas\Guild\Customers\Enums\ConsentConfigurationEnum;
use Kanvas\Guild\Customers\Enums\ConsentMatchEnum;
use Kanvas\Guild\Customers\Enums\ConsentSignalEnum;
use Kanvas\Guild\Customers\Enums\ContactTypeEnum;
use Kanvas\Guild\Customers\Models\Contact;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Observers\ContactObserver;
use Kanvas\Guild\Leads\Actions\Communication\SendMessageToLeadAction;
use Kanvas\Guild\Leads\Enums\LeadCommunicationChannelEnum;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Factories\LeadFactory;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Actions\Outreach\ResolveLeadChannelPreferencesAction;
use Kanvas\Intelligence\Enums\IntelligenceModeEnum;
use Kanvas\Intelligence\FollowUp\DataTransferObject\ChannelConfig;
use Kanvas\Intelligence\FollowUp\DataTransferObject\FollowUpConfig;
use Kanvas\Intelligence\FollowUp\Enums\ChannelSelectionEnum;
use Kanvas\Intelligence\FollowUp\Enums\ExhaustedActionEnum;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpModeEnum;
use Kanvas\Intelligence\FollowUp\Services\LeadOutboundChannelResolver;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Kanvas\Intelligence\Triggers\Actions\ApplyAiModeAction;
use Kanvas\Intelligence\Triggers\Enums\TriggersEnum;
use Kanvas\SystemModules\Models\SystemModules;
use RuntimeException;
use Tests\TestCase;
use Workflow\WorkflowStub;

final class ApplyDoNotContactActionTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence'];

    private Apps $kanvasApp;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kanvasApp = app(Apps::class);
        $this->company = static::$cachedUser->getCurrentCompany();

        SystemModules::firstOrCreate(
            ['model_name' => Lead::class],
            ['name' => 'Leads', 'slug' => 'leads', 'description' => 'Leads system module']
        );
    }

    public function test_opts_out_every_contact_and_flags_every_lead_of_the_person(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550111');
        $this->seedContact($people, ContactTypeEnum::EMAIL, 'prospect@example.com');
        $leadOne = $this->seedLead($people);
        $leadTwo = $this->seedLead($people);

        $outcome = new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            lead: $leadOne,
            reason: 'STOP',
        )->execute();

        $this->assertTrue($outcome->applied);
        $this->assertTrue($outcome->isStop());
        $this->assertSame(2, $outcome->contactsOptedOut);
        $this->assertSame(2, $outcome->leadsFlagged);

        $this->assertSame(
            0,
            $people->contacts()->where('is_opt_out', 0)->count(),
            'do-not-contact is person-wide: no contact of any type may remain deliverable.',
        );

        $this->assertTrue((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertTrue((bool) $leadOne->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertTrue(
            (bool) $leadTwo->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value),
            'the lead they were NOT talking on must be flagged too.',
        );
    }

    public function test_is_idempotent(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550112');
        $lead = $this->seedLead($people);

        new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            lead: $lead,
        )->execute();

        $second = new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            lead: $lead,
        )->execute();

        $this->assertTrue($second->alreadyOptedOut);
        $this->assertFalse($second->applied);
        $this->assertSame(0, $second->contactsOptedOut);
    }

    public function test_every_flagged_lead_gets_an_opt_out_ai_control_note(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550122');
        $lead = $this->seedLead($people);

        new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: 'manual',
        )->execute();

        $this->assertSame(1, $this->optOutControlNotes($lead));
    }

    /**
     * A contact opted back in by hand, or a lead turned back on, leaves the person flag standing — so
     * marking the contact again has to re-silence them rather than return early.
     */
    public function test_an_already_opted_out_person_is_silenced_again(): void
    {
        $people = $this->seedPeople();
        $phone = $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550123');
        $lead = $this->seedLead($people);

        new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: 'manual',
        )->execute();

        $phone->refresh()->optIn();
        new ApplyAiModeAction($lead, TriggersEnum::MANUAL_FON->value)->execute();

        $outcome = new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: 'manual',
        )->execute();

        $this->assertTrue($outcome->alreadyOptedOut);
        $this->assertFalse($outcome->applied, 'a repeat must not send a second acknowledgement.');
        $this->assertSame(1, $outcome->contactsOptedOut);
        $this->assertTrue($phone->refresh()->isOptedOut());

        $lead->refresh();
        $this->assertSame(
            IntelligenceModeEnum::IDLE->value,
            $lead->get(new LeadConfigurationService()->getAiModeKey($lead)),
        );
        $this->assertSame(2, $this->optOutControlNotes($lead));
    }

    /**
     * The per-address guard used to normalize the destination with each contact row's OWN type, so
     * an email was compared under phone normalization — which strips a value to its last 10 digits.
     * An address carrying the same digits as an opted-out number therefore blocked itself.
     */
    public function test_an_opted_out_phone_does_not_block_an_email_with_the_same_digits(): void
    {
        $people = $this->seedPeople();
        $phone = $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550147');
        $phone->is_opt_out = 1;
        $phone->saveOrFail();
        $this->seedContact($people, ContactTypeEnum::EMAIL, 'contact8095550147@example.com');
        $lead = $this->seedLead($people);

        // The guard is what this asserts on, and it runs before delivery. Faking keeps the test off
        // the mail template, which is seeded by other suites rather than by this one.
        Notification::fake();

        $result = new SendMessageToLeadAction($lead)->execute(
            LeadCommunicationChannelEnum::EMAIL->value,
            'Your quote is ready.',
        );

        $this->assertNotSame(
            'opted_out',
            $result['classification'] ?? null,
            'An opted-out phone must not block email to an address that merely contains its digits.',
        );
    }

    /**
     * "cancel" is an FCC keyword and is honored, but it is also how someone cancels an appointment.
     * The tier — and the review prompt it puts on the lead note — is the only way a wrong call gets
     * found.
     */
    public function test_an_ambiguous_keyword_stops_but_is_recorded_for_review(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550151');
        $lead = $this->seedLead($people);

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::WHATSAPP->value,
            body: 'cancel',
            lead: $lead,
        )->execute();

        $this->assertTrue($outcome->applied, 'an FCC keyword must still be honored.');
        $this->assertSame(ConsentMatchEnum::AMBIGUOUS_KEYWORD, $outcome->match);
        $this->assertSame(
            ConsentMatchEnum::AMBIGUOUS_KEYWORD->value,
            $lead->refresh()->get(ConsentConfigurationEnum::DO_NOT_CONTACT_MATCH->value),
        );
        $this->assertNotNull(ConsentMatchEnum::AMBIGUOUS_KEYWORD->reviewNote());
    }

    public function test_an_unambiguous_keyword_is_not_flagged_for_review(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550152');
        $lead = $this->seedLead($people);

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: 'STOP',
            lead: $lead,
        )->execute();

        $this->assertSame(ConsentMatchEnum::EXACT, $outcome->match);
        $this->assertNull(ConsentMatchEnum::EXACT->reviewNote());
    }

    /**
     * Twilio's OptOutType means the carrier already unsubscribed the number — an act, not a reading
     * of the text — so it stays EXACT even when the body is one of the ambiguous words.
     */
    public function test_a_provider_classification_is_exact_even_for_an_ambiguous_word(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550153');
        $lead = $this->seedLead($people);

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: 'cancel',
            lead: $lead,
            detectedSignal: ConsentSignalEnum::STOP,
        )->execute();

        $this->assertSame(ConsentMatchEnum::EXACT, $outcome->match);
    }

    /**
     * The number is saved twice, as it often is, and both rows have to go. The email carries the same
     * digits, which must not be read as that number.
     */
    public function test_stop_on_sms_opts_out_that_number_and_nothing_else(): void
    {
        Notification::fake();
        $people = $this->seedPeople();
        $cellphone = $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550113');
        $sameNumber = $this->seedContact($people, ContactTypeEnum::PHONE, '8095550113');
        $otherNumber = $this->seedContact($people, ContactTypeEnum::PHONE, '+18095550199');
        $email = $this->seedContact($people, ContactTypeEnum::EMAIL, 'open8095550113@example.com');
        $lead = $this->seedLead($people);

        $outcome = $this->receive(
            $people,
            $lead,
            'STOP',
            '+18095550113'
        );

        $this->assertTrue($outcome->applied);
        $this->assertTrue($outcome->shouldHaltAgentTurn());
        $this->assertSame(2, $outcome->contactsOptedOut);
        $this->assertTrue($cellphone->refresh()->isOptedOut());
        $this->assertTrue($sameNumber->refresh()->isOptedOut());
        $this->assertFalse($otherNumber->refresh()->isOptedOut());
        $this->assertFalse($email->refresh()->isOptedOut());
        $this->assertFalse((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertFalse((bool) $lead->refresh()->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));

        foreach ([
            LeadCommunicationChannelEnum::SMS->value,
            LeadCommunicationChannelEnum::WHATSAPP->value,
        ] as $channel) {
            $result = new SendMessageToLeadAction($lead)->execute($channel, 'Still there?');

            $this->assertSame('opted_out', $result['classification'], $channel . ' goes to the stopped number.');
        }

        $result = new SendMessageToLeadAction($lead)->execute(
            LeadCommunicationChannelEnum::EMAIL->value,
            'Your quote is ready.',
        );
        $this->assertNotSame('opted_out', $result['classification'] ?? null, 'email was never stopped.');
    }

    public function test_an_email_unsubscribe_leaves_the_phone_open(): void
    {
        $people = $this->seedPeople();
        $phone = $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550124');
        $email = $this->seedContact($people, ContactTypeEnum::EMAIL, 'leaving@example.com');

        new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::EMAIL->value,
            body: 'Unsubscribe',
            contactValue: 'Leaving@Example.com',
        )->execute();

        $this->assertTrue($email->refresh()->isOptedOut());
        $this->assertFalse($phone->refresh()->isOptedOut());
    }

    public function test_a_second_stop_from_the_same_number_is_not_applied_again(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550125');
        $lead = $this->seedLead($people);

        $this->receive(
            $people,
            $lead,
            'STOP',
            '+18095550125'
        );
        $second = $this->receive(
            $people,
            $lead,
            'STOP',
            '+18095550125'
        );

        $this->assertTrue($second->alreadyOptedOut);
        $this->assertFalse($second->applied, 'a repeat must not send a second acknowledgement.');
        $this->assertTrue($second->shouldHaltAgentTurn());
    }

    /**
     * A stop request is never dropped: with no contact to narrow it to, the person is silenced.
     */
    public function test_a_stop_from_an_unknown_address_is_person_wide(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550126');
        $lead = $this->seedLead($people);

        $this->receive(
            $people,
            $lead,
            'STOP',
            '+18095550127'
        );

        $this->assertTrue((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertSame(0, $people->contacts()->where('is_opt_out', 0)->count());
    }

    public function test_start_reopens_the_number_that_stopped(): void
    {
        $people = $this->seedPeople();
        $phone = $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550128');
        $email = $this->seedContact($people, ContactTypeEnum::EMAIL, 'crm-opt-out@example.com');
        $email->opOut();
        $lead = $this->seedLead($people);

        $this->receive(
            $people,
            $lead,
            'STOP',
            '+18095550128'
        );
        $lead->set(ConsentConfigurationEnum::CONFIRMATION_SENT_AT->value, 'sent');
        $outcome = $this->receive(
            $people,
            $lead,
            'START',
            '+18095550128'
        );

        $this->assertTrue($outcome->applied);
        $this->assertFalse($phone->refresh()->isOptedOut());
        $this->assertTrue($email->refresh()->isOptedOut(), 'they never reopened the email.');
        $this->assertNull($lead->refresh()->get(ConsentConfigurationEnum::CONFIRMATION_SENT_AT->value));
    }

    public function test_a_voice_call_never_dials_the_number_that_stopped(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550130');
        $lead = $this->seedLead($people);

        $this->receive(
            $people,
            $lead,
            'STOP',
            '+18095550130'
        );

        $result = new SendMessageToLeadAction($lead->refresh())->execute(
            LeadCommunicationChannelEnum::VOICE->value,
            'Ask about the visit',
        );
        $this->assertSame('validation_failed', $result['classification']);

        $this->seedContact($people, ContactTypeEnum::PHONE, '+18095550131');
        $this->assertSame('18095550131', $people->phoneToCall(), 'their other number is still open.');
    }

    /** A new lead can add the stopped number again under the other phone type, as an open row. */
    public function test_a_stopped_number_saved_again_as_an_open_row_is_not_dialed(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550132');

        $this->receive(
            $people,
            $this->seedLead($people),
            'STOP',
            '+18095550132'
        );
        $this->seedContact($people, ContactTypeEnum::PHONE, '8095550132');

        $this->assertNull($people->phoneToCall());
    }

    public function test_first_outreach_skips_the_channel_they_stopped(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550129');
        $this->seedContact($people, ContactTypeEnum::EMAIL, 'reachable@example.com');
        $lead = $this->seedLead($people);
        $offered = fn (): array => array_column(
            new ResolveLeadChannelPreferencesAction($lead->refresh())->execute(),
            'channel_type'
        );
        $this->assertSame(['sms', 'email'], $offered());

        $this->receive(
            $people,
            $lead,
            'STOP',
            '+18095550129'
        );

        $this->assertSame(['email'], $offered());
    }

    public function test_a_contact_saved_rule_that_throws_does_not_break_the_save(): void
    {
        Exceptions::fake();
        $wasEnabled = $this->company->get('ai');
        $this->company->set('ai', 1);
        $contact = new class () extends Contact {
            public function fireWorkflow(
                string $event,
                bool $async = true,
                array $params = []
            ): ?WorkflowStub {
                throw new RuntimeException('rule failed');
            }
        };
        $contact->setRelation('people', $this->seedPeople());

        try {
            new ContactObserver()->updated($contact);
        } finally {
            $wasEnabled === null ? $this->company->del('ai') : $this->company->set('ai', $wasEnabled);
        }

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_stop_for_every_channel_is_person_wide_even_from_a_known_number(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550133');
        $email = $this->seedContact($people, ContactTypeEnum::EMAIL, 'everything@example.com');

        $this->receive(
            $people,
            $this->seedLead($people),
            'Do not contact me on any channel',
            '+18095550133'
        );

        $this->assertTrue((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertTrue($email->refresh()->isOptedOut());
    }

    /**
     * The person-level flag exists for exactly this: a connector sync creating a fresh lead after the
     * opt-out would otherwise hand the guards a lead with no flag on it.
     */
    public function test_a_lead_created_after_the_opt_out_is_still_blocked(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550114');
        $originalLead = $this->seedLead($people);

        new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            lead: $originalLead,
        )->execute();

        $newLead = $this->seedLead($people);

        $result = new SendMessageToLeadAction($newLead)->execute(
            LeadCommunicationChannelEnum::SMS->value,
            'Fresh lead, same human',
        );

        $this->assertFalse($result['success']);
        $this->assertSame('opted_out', $result['classification']);
    }

    /**
     * Tier two. No exact keyword anywhere in this message, and no agent involved — the deterministic
     * phrase pass is what has to catch it.
     */
    public function test_a_phrased_stop_request_is_applied_without_the_agent(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550116');
        $lead = $this->seedLead($people);

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: 'please take me off your list, I am not interested',
            lead: $lead,
        )->execute();

        $this->assertTrue($outcome->applied);
        $this->assertTrue($outcome->shouldHaltAgentTurn());
        $this->assertSame(ConsentMatchEnum::PHRASE, $outcome->match);
        $this->assertTrue((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertSame(
            ConsentMatchEnum::PHRASE->value,
            $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT_MATCH->value),
            'the flag records that this was inferred, so a human can reverse a wrong call.',
        );
    }

    /**
     * The expensive false positive: a channel preference must not silence a customer who is still
     * talking to us. Nothing is flagged, and the agent is still allowed to answer.
     */
    public function test_a_channel_preference_is_not_treated_as_an_opt_out(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550117');
        $this->seedContact($people, ContactTypeEnum::EMAIL, 'prefers-sms@example.com');
        $lead = $this->seedLead($people);

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::EMAIL->value,
            body: "don't email me, text me instead",
            lead: $lead,
        )->execute();

        $this->assertFalse($outcome->applied);
        $this->assertTrue($outcome->narrowedRequest);
        $this->assertFalse($outcome->shouldHaltAgentTurn(), 'the agent must still answer them.');

        $this->assertFalse((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
        $this->assertSame(
            2,
            $people->contacts()->where('is_opt_out', 0)->count(),
            'no contact may be opted out by a preference change.',
        );

        $result = new SendMessageToLeadAction($lead->refresh())->execute(
            LeadCommunicationChannelEnum::SMS->value,
            'Sure — texting you from now on.',
        );
        $this->assertNotSame('opted_out', $result['classification'] ?? null);
    }

    public function test_a_time_window_is_not_treated_as_an_opt_out(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550118');
        $lead = $this->seedLead($people);

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: "don't call me before 5pm",
            lead: $lead,
        )->execute();

        $this->assertFalse($outcome->applied);
        $this->assertTrue($outcome->narrowedRequest);
        $this->assertFalse((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
    }

    /**
     * "YES" is in Twilio's START set, so it used to register as a consent event for everyone and
     * suppress the agent turn — on the single most engaged reply a prospect can send.
     */
    public function test_yes_from_someone_who_never_opted_out_is_not_a_consent_event(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550120');
        $lead = $this->seedLead($people);

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: 'YES',
            lead: $lead,
        )->execute();

        $this->assertNull($outcome->signal, 'a bare yes from an engaged prospect is just a reply.');
        $this->assertFalse($outcome->shouldHaltAgentTurn(), 'the agent must be allowed to answer it.');
    }

    public function test_yes_from_someone_opted_out_still_re_subscribes_them(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550121');
        $lead = $this->seedLead($people);

        new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            lead: $lead,
        )->execute();

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: 'YES',
            lead: $lead,
            contactValue: '+18095550121',
        )->execute();

        $this->assertTrue($outcome->applied);
        $this->assertFalse((bool) $people->refresh()->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
    }

    public function test_an_ordinary_message_touches_nothing(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550119');
        $lead = $this->seedLead($people);

        $outcome = new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: 'Can I stop by the dealership tomorrow to see the Civic?',
            lead: $lead,
        )->execute();

        $this->assertNull($outcome->signal);
        $this->assertFalse($outcome->applied);
        $this->assertFalse($outcome->narrowedRequest);
        $this->assertFalse($outcome->shouldHaltAgentTurn());
        $this->assertFalse((bool) $people->get(ConsentConfigurationEnum::DO_NOT_CONTACT->value));
    }

    public function test_follow_up_resolver_offers_no_channels_for_a_flagged_lead(): void
    {
        $people = $this->seedPeople();
        $this->seedContact($people, ContactTypeEnum::CELLPHONE, '+18095550115');
        $this->seedContact($people, ContactTypeEnum::EMAIL, 'followup@example.com');
        $lead = $this->seedLead($people);

        $config = $this->followUpConfig();

        $this->assertNotEmpty(
            new LeadOutboundChannelResolver()->resolve($lead, $config),
            'sanity: the lead is reachable before the opt-out.',
        );

        new ApplyDoNotContactAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            lead: $lead,
        )->execute();

        $this->assertSame(
            [],
            new LeadOutboundChannelResolver()->resolve($lead->refresh(), $config),
            'follow-up must not schedule a nudge on a do-not-contact lead.',
        );
    }

    private function followUpConfig(): FollowUpConfig
    {
        return new FollowUpConfig(
            enabled: true,
            mode: FollowUpModeEnum::TIME_BASED,
            timeBased: null,
            goalBased: null,
            maxRetries: 3,
            exhaustedAction: ExhaustedActionEnum::STOP,
            agentName: null,
            promptTemplate: null,
            channels: [
                new ChannelConfig(type: LeadCommunicationChannelEnum::SMS->value, enabled: true),
                new ChannelConfig(type: LeadCommunicationChannelEnum::EMAIL->value, enabled: true),
            ],
            channelSelection: ChannelSelectionEnum::PRIORITY_ONLY,
            respectWorkHours: false,
            respectLeadOptOuts: true,
            writeSystemMessageOnStageChange: false,
        );
    }

    private function receive(
        People $people,
        Lead $lead,
        string $body,
        string $from
    ): ConsentOutcome {
        return new ProcessInboundConsentAction(
            people: $people,
            sourceChannel: LeadCommunicationChannelEnum::SMS->value,
            body: $body,
            lead: $lead,
            contactValue: $from,
        )->execute();
    }

    private function optOutControlNotes(Lead $lead): int
    {
        return $lead->systemNotes()->firstOrFail()->messages()->get()
            ->filter(fn ($message): bool => $message->hasTag([LeadMessageTypeEnum::AI_CONTROL->value])
                && $message->messageType->verb === LeadMessageTypeEnum::AI_CONTROL->value
                && $message->message['content'] === 'Opt Out')
            ->count();
    }

    private function seedPeople(): People
    {
        return People::create([
            'apps_id' => $this->kanvasApp->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => static::$cachedUser->getId(),
            'firstname' => 'Consent',
            'lastname' => 'Tester',
            'name' => 'Consent Tester',
        ]);
    }

    private function seedContact(People $people, ContactTypeEnum $type, string $value): Contact
    {
        return Contact::create([
            'peoples_id' => $people->getId(),
            'contacts_types_id' => $type->value,
            'value' => $value,
            'is_opt_out' => 0,
            'weight' => 0,
        ]);
    }

    private function seedLead(People $people): Lead
    {
        return new LeadFactory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId(static::$cachedUser->getId())
            ->withPeopleId($people->getId())
            ->create();
    }
}
