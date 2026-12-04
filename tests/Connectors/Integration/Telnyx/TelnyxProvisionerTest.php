<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\Telnyx;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Communication\Connections\Enums\CleanupTaskStatusEnum;
use Kanvas\Communication\Connections\Exceptions\SetupBlockedException;
use Kanvas\Communication\Connections\Models\Connection;
use Kanvas\Connectors\Telnyx\Handlers\TelnyxHandler;
use Kanvas\Connectors\Telnyx\TelnyxProvisioner;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\Connectors\Traits\HasTelnyxConfiguration;
use Tests\TestCase;

/**
 * A Telnyx number takes its inbound from its messaging profile, a resource every number on the
 * profile shares: it is set only while free or already ours, and released only while still ours.
 */
final class TelnyxProvisionerTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;
    use HasTelnyxConfiguration;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    private const string OURS = 'https://kanvas.test/v1/receiver/ours';
    private const string PROFILE = 'profile-1';

    /** @var array<string, mixed>|null the number's messaging settings, null when not on the account */
    private ?array $number = ['id' => '1001', 'messaging_profile_id' => self::PROFILE];

    /** @var array<string, mixed> */
    private array $profile = ['id' => self::PROFILE, 'organization_id' => 'org-1', 'webhook_url' => ''];

    /** @var list<array<string, mixed>> */
    private array $updates = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://kanvas.test', 'communication.providers' => [TelnyxHandler::class]]);
        $this->configureTelnyx($this->currentCompany());

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/phone_numbers/messaging')) {
                return Http::response(['data' => $this->number !== null ? [$this->number] : []]);
            }

            if (str_contains($request->url(), '/messaging_profiles/' . self::PROFILE)) {
                if ($request->method() === 'PATCH') {
                    $this->updates[] = $request->data();
                    $this->profile = $request->data() + $this->profile;
                }

                return Http::response(['data' => $this->profile]);
            }

            if (str_ends_with($request->url(), '/balance')) {
                return Http::response(['data' => ['balance' => '10.00']]);
            }

            return Http::response(['errors' => [['code' => '10005', 'title' => 'Not found']]], 404);
        });
    }

    protected function tearDown(): void
    {
        $this->forgetTelnyx($this->currentCompany());

        parent::tearDown();
    }

    public function testTheNumbersProfileIsPointedAtTheReceiverAndReadBack(): void
    {
        $registration = new TelnyxProvisioner()->registerInbound($this->telnyxConnection(), self::OURS);

        $this->assertSame(self::OURS, $this->profile['webhook_url']);
        $this->assertSame([['webhook_url' => self::OURS, 'webhook_api_version' => '2']], $this->updates);
        $this->assertSame(self::PROFILE, $registration->shared->resource_key);
        $this->assertSame('org-1', $registration->shared->provider_account_key);
    }

    public function testAProfileAlreadyOursIsNotWrittenAgain(): void
    {
        $this->profile['webhook_url'] = self::OURS;
        $this->profile['webhook_api_version'] = '2';

        new TelnyxProvisioner()->registerInbound($this->telnyxConnection(), self::OURS);

        $this->assertSame([], $this->updates);
    }

    public function testAProfileAnsweringSomewhereElseIsBlockedNotReplaced(): void
    {
        $this->profile['webhook_url'] = 'https://their-crm.example.com/sms';

        $this->assertBlocked('foreign_registration');
        $this->assertSame([], $this->updates);
    }

    /**
     * A profile has one webhook and each company its own receiver: a second company on the same
     * profile would take the first one's texts, so it is blocked until the first lets go.
     */
    public function testAProfileAnotherCompanyDependsOnIsNotTakenOver(): void
    {
        $theirs = new TelnyxProvisioner()->registerInbound($this->telnyxConnection(), self::OURS)->shared;
        $theirs->dependents()->update(['companies_id' => $this->otherCompany()->getId()]);
        $ours = $this->connection('telnyx', '+18095550701');
        $ourReceiver = 'https://kanvas.test/v1/receiver/second-company';

        try {
            new TelnyxProvisioner()->registerInbound($ours, $ourReceiver);
            $this->fail('A profile serving another company was taken over.');
        } catch (SetupBlockedException $blocked) {
            $this->assertSame('messaging_profile_shared', $blocked->reason);
        }

        $this->assertSame(self::OURS, $this->profile['webhook_url']);

        $theirs->dependents()->update(['released_at' => now()]);
        new TelnyxProvisioner()->registerInbound($ours, $ourReceiver);

        $this->assertSame($ourReceiver, $this->profile['webhook_url']);
    }

    public function testANumberOnNoProfileIsBlocked(): void
    {
        $this->number['messaging_profile_id'] = null;

        $this->assertBlocked('number_without_messaging_profile');
    }

    public function testANumberNotOnTheAccountIsBlocked(): void
    {
        $this->number = null;

        $this->assertBlocked('number_not_on_account');
    }

    public function testTheProbeSaysWhenThereIsNoKey(): void
    {
        $connection = $this->telnyxConnection();
        $this->assertNull(new TelnyxProvisioner()->probe($connection->integrationCompany, $this->currentApp()));

        $this->forgetTelnyx($this->currentCompany());

        $this->assertNotNull(new TelnyxProvisioner()->probe($connection->integrationCompany, $this->currentApp()));
    }

    public function testReleaseClearsOnlyAWebhookThatIsStillOurs(): void
    {
        $registration = new TelnyxProvisioner()->registerInbound($this->telnyxConnection(), self::OURS)->shared;

        $this->profile['webhook_url'] = 'https://someone-else.example.com/sms';
        $this->assertSame(CleanupTaskStatusEnum::SUPERSEDED, new TelnyxProvisioner()->releaseShared($registration));

        $this->profile['webhook_url'] = self::OURS;
        $this->assertSame(CleanupTaskStatusEnum::DONE, new TelnyxProvisioner()->releaseShared($registration));
        $this->assertNull($this->profile['webhook_url']);
    }

    private function telnyxConnection(): Connection
    {
        return $this->connection('telnyx', self::TELNYX_NUMBER);
    }

    private function assertBlocked(string $reason): void
    {
        try {
            new TelnyxProvisioner()->registerInbound($this->telnyxConnection(), self::OURS);
            $this->fail('Setup went ahead.');
        } catch (SetupBlockedException $blocked) {
            $this->assertSame($reason, $blocked->reason);
        }
    }
}
