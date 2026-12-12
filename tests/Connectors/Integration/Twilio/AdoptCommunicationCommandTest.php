<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Twilio;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Twilio\Enums\ConfigurationEnum;
use Kanvas\Connectors\Twilio\Handlers\TwilioHandlers;
use Kanvas\Regions\Models\Regions;
use Kanvas\Workflow\Integrations\Models\IntegrationsCompany;
use Kanvas\Workflow\Models\Integrations;
use Tests\TestCase;

/**
 * A company that saved its Twilio account and number as settings, never through the integration
 * form, texted its notifications before; now it needs the row its SMS connection is set up from.
 */
final class AdoptCommunicationCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem', 'workflow'];

    private const string OUR_NUMBER = '+18095550100';

    private Apps $originalApp;

    private Companies $company;

    private Integrations $twilio;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->originalApp = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();

        $this->twilio = Integrations::firstOrCreate(
            ['handler' => TwilioHandlers::class, 'apps_id' => 0],
            ['name' => 'Twilio', 'config' => []]
        );
        Regions::firstOrCreate(
            ['apps_id' => $this->originalApp->getId(), 'companies_id' => $this->company->getId(), 'is_default' => 1],
            ['users_id' => auth()->user()->getId(), 'name' => 'Region ' . uniqid(), 'is_deleted' => 0]
        );
        IntegrationsCompany::query()
            ->fromApp($this->originalApp)
            ->fromCompany($this->company->getId())
            ->where('integrations_id', $this->twilio->getId())
            ->delete();

        $this->company->set(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value, self::OUR_NUMBER);
    }

    protected function tearDown(): void
    {
        app()->instance(Apps::class, $this->originalApp);

        foreach ([
            ConfigurationEnum::TWILIO_ACCOUNT_SID,
            ConfigurationEnum::TWILIO_AUTH_TOKEN,
            ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER,
            ConfigurationEnum::TWILIO_MESSAGING_SERVICE_SID,
            ConfigurationEnum::TWILIO_ENFORCE_A2P_REGISTRATION,
            ConfigurationEnum::TWILIO_A2P_REGISTRATION_STATUS,
        ] as $key) {
            $this->company->del($key->value);
        }

        parent::tearDown();
    }

    public function testACompanyWithItsOwnAccountAndNumberIsGivenTheIntegrationOnce(): void
    {
        $this->company->set(ConfigurationEnum::TWILIO_ACCOUNT_SID->value, 'ACtest0000000000000000000000000000');
        $this->company->set(ConfigurationEnum::TWILIO_AUTH_TOKEN->value, 'twilio-test-token');

        $this->adopt()->expectsOutputToContain('company=' . $this->company->getId() . ' integration=')->assertSuccessful();
        $this->adopt()->assertSuccessful();

        $this->assertSame(1, $this->twilioRows());
    }

    public function testADryRunWritesNothing(): void
    {
        $this->company->set(ConfigurationEnum::TWILIO_ACCOUNT_SID->value, 'ACtest0000000000000000000000000000');
        $this->company->set(ConfigurationEnum::TWILIO_AUTH_TOKEN->value, 'twilio-test-token');

        $this->adopt(['--dry-run' => true])->expectsOutputToContain('would adopt')->assertSuccessful();

        $this->assertSame(0, $this->twilioRows());
    }

    public function testANumberWithoutCredentialsOfItsOwnIsReportedAndLeftAlone(): void
    {
        $this->company->del(ConfigurationEnum::TWILIO_ACCOUNT_SID->value);
        $this->company->del(ConfigurationEnum::TWILIO_AUTH_TOKEN->value);

        $this->adopt()->expectsOutputToContain('skipped (no Twilio credentials of its own)')->assertSuccessful();

        $this->assertSame(0, $this->twilioRows());
    }

    public function testACompanySharingItsMessagingServiceIsLeftForAPersonToDecide(): void
    {
        $this->withOwnAccount();
        $serviceSid = 'MG' . bin2hex(random_bytes(16));
        $other = Companies::factory()->create();
        $this->company->set(ConfigurationEnum::TWILIO_MESSAGING_SERVICE_SID->value, $serviceSid);
        // Stored as someone pasted it: the handler trims it, so it is the same service.
        $other->set(ConfigurationEnum::TWILIO_MESSAGING_SERVICE_SID->value, ' ' . $serviceSid . ' ');

        try {
            $this->adopt()
                ->expectsOutputToContain('Messaging Service shared with company ' . $other->getId())
                ->assertSuccessful();
        } finally {
            $other->del(ConfigurationEnum::TWILIO_MESSAGING_SERVICE_SID->value);
        }

        $this->assertSame(0, $this->twilioRows());
    }

    public function testACompanyWhoseA2pRegistrationWouldBlockSetupKeepsItsCurrentReceiver(): void
    {
        $this->withOwnAccount();
        $this->company->set(ConfigurationEnum::TWILIO_ENFORCE_A2P_REGISTRATION->value, 1);
        $this->company->set(ConfigurationEnum::TWILIO_A2P_REGISTRATION_STATUS->value, 'pending');

        $this->adopt()->expectsOutputToContain('skipped (A2P registration pending)')->assertSuccessful();

        $this->assertSame(0, $this->twilioRows());
    }

    public function testANumberSavedWithoutItsPlusOneIsStillCheckedForA2p(): void
    {
        $this->withOwnAccount();
        $this->company->set(ConfigurationEnum::TWILIO_FROM_PHONE_NUMBER->value, '8095550100');
        $this->company->set(ConfigurationEnum::TWILIO_ENFORCE_A2P_REGISTRATION->value, 1);
        $this->company->set(ConfigurationEnum::TWILIO_A2P_REGISTRATION_STATUS->value, 'pending');

        $this->adopt()->expectsOutputToContain('skipped (A2P registration pending)')->assertSuccessful();

        $this->assertSame(0, $this->twilioRows());
    }

    public function testACompanyThatDisconnectedTwilioIsNotReportedAsAdopted(): void
    {
        $this->withOwnAccount();
        $this->adopt()->assertSuccessful();
        IntegrationsCompany::query()
            ->fromApp($this->originalApp)
            ->fromCompany($this->company->getId())
            ->where('integrations_id', $this->twilio->getId())
            ->update(['is_deleted' => 1]);

        $this->adopt()->expectsOutputToContain('skipped (Twilio was disconnected for this company)')->assertSuccessful();

        $this->assertSame(0, $this->twilioRows());
    }

    private function withOwnAccount(): void
    {
        $this->company->set(ConfigurationEnum::TWILIO_ACCOUNT_SID->value, 'ACtest0000000000000000000000000000');
        $this->company->set(ConfigurationEnum::TWILIO_AUTH_TOKEN->value, 'twilio-test-token');
    }

    private function adopt(array $options = [])
    {
        return $this->artisan('kanvas:twilio:adopt-communication', [
            'app_id' => $this->originalApp->getId(),
            '--company' => (string) $this->company->getId(),
            ...$options,
        ]);
    }

    private function twilioRows(): int
    {
        return IntegrationsCompany::query()
            ->fromApp($this->originalApp)
            ->fromCompany($this->company->getId())
            ->where('integrations_id', $this->twilio->getId())
            ->notDeleted()
            ->count();
    }
}
