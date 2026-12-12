<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\HandOffTemplateEnum;
use Kanvas\Intelligence\Notifications\HandOffNotification;
use Kanvas\Notifications\Models\Notifications;
use Kanvas\Notifications\Services\CompanyNameNotificationService;
use Kanvas\Templates\Actions\CreateTemplateAction;
use Kanvas\Templates\DataTransferObject\TemplateInput;
use Kanvas\Users\Models\Users;
use Laravel\Ai\Embeddings;
use Mockery;
use Mockery\MockInterface;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Connectors\Integration\Twilio\Concerns\FakesTwilioSmsTransport;
use Tests\TestCase;

/**
 * The hand-off as its recipients get it: the real notification through the real channel and the
 * company's Twilio connection, with only the Twilio client and the Lookup faked.
 */
final class HandOffNotificationSmsTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use FakesTwilioSmsTransport;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow', 'crm', 'social'];

    private const string OUR_NUMBER = '+18095550100';

    private const string OWNER_LANDLINE = '+18295550111';

    private const string MANAGER_MOBILE = '+18295550122';

    private MockInterface $messages;

    /** @var array<int, string> */
    private array $lookedUp = [];

    protected function setUp(): void
    {
        parent::setUp();

        Embeddings::fake();

        $this->messages = Mockery::mock();
        $this->defaultSmsConnection('twilio', self::OUR_NUMBER);

        foreach ([
            HandOffTemplateEnum::EMAIL->value => '<p>Hand-off of {{ lead_name }}</p>',
            HandOffTemplateEnum::SMS->value => 'Hand-off of {{ lead_name }}',
            HandOffTemplateEnum::DATABASE->value => 'Hand-off of {{ lead_name }}',
        ] as $name => $template) {
            new CreateTemplateAction(TemplateInput::from([
                'app' => $this->currentApp(),
                'name' => $name,
                'template' => $template,
            ]))->execute();
        }

        $this->fakeTwilioSmsTransport($this->messages, function (string $number): object {
            $this->lookedUp[] = $number;

            return self::line(['type' => $number === self::OWNER_LANDLINE ? 'landline' : 'mobile']);
        });
    }

    public function testAnOwnerOnALandlineStillGetsMailAndDatabaseWhileOnlyTheManagerOnAMobileIsTexted(): void
    {
        $owner = $this->userWithPhone($this->colleague(), self::OWNER_LANDLINE);
        $manager = $this->userWithPhone($this->colleague(), self::MANAGER_MOBILE);
        $silent = $this->userWithPhone($this->colleague(), null);
        $lead = $this->leadOf($this->personWithCellphone());

        $this->messages->shouldReceive('create')
            ->once()
            ->with(self::MANAGER_MOBILE, Mockery::on(
                fn (array $options): bool => $options['from'] === self::OUR_NUMBER
                    && str_contains($options['body'], 'Hand-off of')
            ))
            ->andReturn((object) ['sid' => 'SM-manager']);

        $this->handOff($lead, [$owner, $manager, $silent], ['mail', 'sms', 'database']);

        $this->assertSame([self::OWNER_LANDLINE, self::MANAGER_MOBILE], $this->lookedUp);

        foreach ([$owner, $manager, $silent] as $recipient) {
            $this->assertContains($recipient->email, $this->mailedTo(), 'the mail of user ' . $recipient->getId());
            $this->assertTrue(
                Notifications::query()
                    ->where('users_id', $recipient->getId())
                    ->where('entity_id', $lead->getId())
                    ->exists(),
                'the database notification of user ' . $recipient->getId()
            );
        }
    }

    /**
     * `ai_human_handoff_only_sms` leaves the text as the hand-off's only channel: a refused line
     * means that recipient hears nothing, and nothing throws.
     */
    public function testWithSmsAsTheOnlyChannelAnOwnerOnALandlineGetsNothingAndNothingThrows(): void
    {
        $owner = $this->userWithPhone($this->colleague(), self::OWNER_LANDLINE);
        $lead = $this->leadOf($this->personWithCellphone());
        $this->messages->shouldNotReceive('create');

        $this->handOff($lead, [$owner], ['sms']);

        $this->assertSame([self::OWNER_LANDLINE], $this->lookedUp);
        $this->assertNotContains($owner->email, $this->mailedTo());
        $this->assertFalse(
            Notifications::query()
                ->where('users_id', $owner->getId())
                ->where('entity_id', $lead->getId())
                ->exists()
        );
    }

    public function testTheOfficePhoneIsNeverTextedWhenTheOwnerHasNoCellphone(): void
    {
        $owner = $this->userWithPhone($this->colleague(), null);
        $owner->phone_number = self::OWNER_LANDLINE;
        $owner->saveOrFail();
        $lead = $this->leadOf($this->personWithCellphone());
        $this->messages->shouldNotReceive('create');

        $this->handOff($lead, [$owner], ['sms']);

        $this->assertSame([], $this->lookedUp);
    }

    public function testTheCellphoneIsTextedOverTheOfficePhoneAndTheTwoStepNumber(): void
    {
        $owner = $this->userWithPhone($this->colleague(), self::MANAGER_MOBILE);
        $owner->phone_number = self::OWNER_LANDLINE;
        $owner->saveOrFail();
        $profile = $owner->getAppProfile($this->currentApp());
        $profile->two_step_phone_number = '+18295550133';
        $profile->saveOrFail();
        $lead = $this->leadOf($this->personWithCellphone());
        $this->messages->shouldReceive('create')
            ->once()
            ->with(self::MANAGER_MOBILE, Mockery::any())
            ->andReturn((object) ['sid' => 'SM-owner']);

        $this->handOff($lead, [$owner], ['sms']);

        $this->assertSame([self::MANAGER_MOBILE], $this->lookedUp);
    }

    /**
     * @param array<int, Users> $recipients
     * @param array<int, string> $channels
     */
    private function handOff(Lead $lead, array $recipients, array $channels): void
    {
        $notification = new HandOffNotification($lead, HandOffTemplateEnum::EMAIL->value, [
            'lead' => $lead,
            'company' => $lead->company,
            'app' => $lead->app,
            'user' => $recipients[0],
            'handoff_type' => 'human',
            'lead_name' => $lead->people->name,
            'lead_id' => $lead->getId(),
        ]);
        $notification->channels = $channels;
        $notification->setDatabaseTemplateName(HandOffTemplateEnum::DATABASE->value);

        new CompanyNameNotificationService($lead->company, $lead->app)->send(
            collect($recipients),
            $notification,
            fn (string $fromCompany) => $notification->getSubject() . $fromCompany
        );
    }

    /**
     * `Mail::fake()` does not see a mailable a notification sends, so the array transport is read.
     * Only the hand-off counts: registering a user can mail them too.
     *
     * @return array<int, string>
     */
    private function mailedTo(): array
    {
        $addresses = [];

        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $sent) {
            if (! str_contains((string) $sent->getOriginalMessage()->getHtmlBody(), 'Hand-off of')) {
                continue;
            }

            foreach ($sent->getOriginalMessage()->getTo() as $address) {
                $addresses[] = $address->getAddress();
            }
        }

        return $addresses;
    }

    private function colleague(): Users
    {
        $user = $this->createUser();
        $company = $this->currentCompany();
        $company->associateUser($user, StateEnums::YES->getValue(), $company->defaultBranch);
        $company->associateUserApp($user, $this->currentApp(), StateEnums::YES->getValue());

        return $user;
    }

    private function userWithPhone(Users $user, ?string $phone): Users
    {
        $user->cell_phone_number = $phone;
        $user->phone_number = null;
        $user->saveOrFail();

        $profile = $user->getAppProfile($this->currentApp());
        $profile->two_step_phone_number = null;
        $profile->saveOrFail();

        return $user;
    }
}
