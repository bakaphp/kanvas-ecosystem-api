<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Mail;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Connectors\Twilio\Services\NotificationSmsGuardService;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Enums\HandOffTemplateEnum;
use Kanvas\Intelligence\Notifications\HandOffNotification;
use Kanvas\Notifications\Channels\TwilioSmsChannel;
use Kanvas\Notifications\Models\Notifications;
use Kanvas\Notifications\Services\CompanyNameNotificationService;
use Kanvas\Templates\Actions\CreateTemplateAction;
use Kanvas\Templates\DataTransferObject\TemplateInput;
use Kanvas\Users\Models\Users;
use Laravel\Ai\Embeddings;
use Mockery;
use Mockery\MockInterface;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;
use Twilio\Rest\Client as TwilioClient;

/**
 * The hand-off as its recipients get it: the real notification through the real channel class, with
 * only the Twilio client and the Lookup faked.
 */
final class HandOffNotificationSmsGuardTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    private const string OUR_NUMBER = '+18095550100';

    private const string OWNER_LANDLINE = '+18295550111';

    private const string MANAGER_MOBILE = '+18295550122';

    private MockInterface $messages;

    /** @var array<int, string> */
    public array $lookedUp = [];

    protected function setUp(): void
    {
        parent::setUp();

        Embeddings::fake();
        config(['communication.providers' => [TwilioHandlers::class]]);

        $this->messages = Mockery::mock();
        $this->currentCompany()->set(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value, self::OUR_NUMBER);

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

        $client = Mockery::mock(TwilioClient::class);
        $client->messages = $this->messages;
        $guard = new class ($client, $this) extends NotificationSmsGuardService {
            public function __construct(
                TwilioClient $client,
                private readonly HandOffNotificationSmsGuardTest $test
            ) {
                parent::__construct($client);
            }

            protected function lineOf(string $number): object
            {
                $this->test->lookedUp[] = $number;

                return (object) [
                    'valid' => true,
                    'lineTypeIntelligence' => ['type' => $number === '+18295550111' ? 'landline' : 'mobile'],
                    'lineStatus' => ['status' => 'active'],
                ];
            }
        };

        // The notification is queued and resolves its channel through the manager, where the seam goes.
        $channels = app(ChannelManager::class);
        $channels->forgetDrivers();
        $channels->extend(
            TwilioSmsChannel::class,
            fn () => new class ($client, $guard) extends TwilioSmsChannel {
                public function __construct(
                    private readonly TwilioClient $twilio,
                    private readonly NotificationSmsGuardService $fakeGuard
                ) {
                }

                protected function client(Companies $company): TwilioClient
                {
                    return $this->twilio;
                }

                protected function guard(TwilioClient $client): NotificationSmsGuardService
                {
                    return $this->fakeGuard;
                }
            }
        );
    }

    protected function tearDown(): void
    {
        $this->currentCompany()->del(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value);

        parent::tearDown();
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
            ));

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
            Notifications::query()->where('users_id', $owner->getId())->where('entity_id', $lead->getId())->exists()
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
        $this->messages->shouldReceive('create')->once()->with(self::MANAGER_MOBILE, Mockery::any());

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
     *
     * @return array<int, string>
     */
    private function mailedTo(): array
    {
        $addresses = [];

        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $sent) {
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
