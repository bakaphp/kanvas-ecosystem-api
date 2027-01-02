<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\ClientCredential;
use Kanvas\Connectors\VinSolution\DataTransferObject\CreditApp;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Connectors\VinSolution\Services\ContactService;
use Kanvas\Connectors\VinSolution\Services\CreditAppVerificationService;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Connectors\Integration\VinSolution\SDK\OfflineClient;
use Tests\TestCase;

class ContactUpdateVerificationTest extends TestCase
{
    private const array CONTACT = [
        'ContactId' => 42,
        'PersonalInformation' => [
            'HousingInformation' => ['HousingType' => 'Homeowner'],
            'CurrentEmploymentInformation' => ['EmploymentStatusType' => 'Employed'],
            'SSN' => 'private',
        ],
        'ContactInformation' => ['Addresses' => [
            ['AddressType' => 'Primary', 'State' => 'ME', 'County' => 'private north'],
            ['AddressType' => 'Previous', 'State' => 'ME', 'County' => 'private south'],
        ]],
    ];

    private function submit(OfflineClient $client, ?CreditAppVerificationService $verification = null): Contact
    {
        $user = $this->createStub(User::class);
        $user->id = 2;
        $dealer = new Dealer(
            1,
            'Demo',
            'Test',
            'ME'
        );

        return new Contact(self::CONTACT)->update(
            $dealer,
            $user,
            $verification,
            $client
        );
    }

    private function verification(?string $setting = '1'): CreditAppVerificationService
    {
        $company = $this->createMock(Companies::class);
        $company->expects($this->once())->method('get')
            ->with(ConfigurationEnum::VERIFY_CREDIT_APP_SYNC->value)->willReturn($setting);

        return new CreditAppVerificationService($company);
    }

    public function testOtherCompaniesDefaultOffAndOrdinaryUpdatesNeverReadBack(): void
    {
        foreach ([$this->verification(null), $this->verification('false'), null] as $verification) {
            $client = new OfflineClient([new Response(200, [], '{"ContactId":99}')]);
            $updated = $this->submit($client, $verification);
            $this->assertSame(42, $updated->id);
            $this->assertSame(self::CONTACT['PersonalInformation'], $updated->personalInformation);
            $this->assertSame('disabled', $verification?->result['status'] ?? 'disabled');
            $this->assertCount(1, $client->history);
            $this->assertSame('PUT', $client->history[0]['request']->getMethod());
        }
    }

    public static function responses(): iterable
    {
        $echo = json_encode(self::CONTACT);
        $matched = self::CONTACT;
        $matched['ContactInformation']['Addresses'] = array_reverse($matched['ContactInformation']['Addresses']);
        yield 'reordered' => [$echo, [$matched], 'verified'];
        $ambiguous = $matched;
        array_unshift($ambiguous['ContactInformation']['Addresses'], [
            'AddressType' => 'Previous', 'County' => 'private conflicting',
        ]);
        yield 'conflicting previous counties' => [$echo, $ambiguous, 'incomplete', ['PreviousCounty']];
        yield 'empty PUT' => ['', $matched, 'verified'];
        yield 'ack' => ['{"success":true}', $matched, 'verified'];
        yield 'invalid PUT' => ['invalid', $matched, 'verified'];
        yield 'partial PUT' => ['{"ContactId":42}', $matched, 'verified'];
        yield 'wrong PUT' => [str_replace('42', '43', $echo), $matched, 'incomplete'];
        yield 'malformed GET' => [$echo, new Response(200, [], 'private'), 'unavailable'];
        $changed = self::CONTACT;
        $changed['PersonalInformation']['HousingInformation']['HousingType'] = 'Other';
        yield 'housing' => [$echo, $changed, 'mismatch', ['HousingType']];
        $changed['PersonalInformation']['CurrentEmploymentInformation']['EmploymentStatusType'] = 'Retired';
        yield 'both' => ["[$echo]", $changed, 'mismatch', ['HousingType', 'EmploymentStatusType']];
        $changed['PersonalInformation']['HousingInformation']['HousingType'] = 'Homeowner';
        yield 'employment' => [$echo, $changed, 'mismatch', ['EmploymentStatusType']];
        unset($changed['PersonalInformation']['CurrentEmploymentInformation']);
        yield 'missing enum' => [$echo, $changed, 'incomplete', ['EmploymentStatusType']];
        foreach (['Primary', 'Previous'] as $index => $type) {
            $changed = self::CONTACT;
            $changed['ContactInformation']['Addresses'][$index]['County'] = 'private different';
            yield $type => [$echo, $changed, 'mismatch', [$type . 'County']];
            unset($changed['ContactInformation']['Addresses'][$index]['County']);
            yield "missing $type" => [$echo, $changed, 'incomplete', [$type . 'County']];
        }
        yield 'empty' => [$echo, [], 'unavailable'];
        yield 'wrong contact' => [$echo, ['ContactId' => 99], 'unavailable'];
        yield 'rate limit' => [$echo, new Response(429, [], 'private'), 'unavailable'];
        yield 'server error' => [$echo, new Response(503), 'unavailable'];
        yield 'timeout' => [$echo, new ConnectException('private', new Request('GET', '/')), 'unavailable'];
    }

    #[DataProvider('responses')]
    public function testShepardToyotaReadBack(
        string $put,
        array|Response|ConnectException $get,
        string $status,
        array $affected = []
    ): void {
        Log::spy();
        $client = new OfflineClient([
            new Response($put === '' ? 204 : 200, [], $put),
            is_array($get) ? new Response(200, [], json_encode($get)) : $get,
            new Response(200, [], '[]'),
        ]);
        $verification = $this->verification();
        $updated = $this->submit($client, $verification);
        $this->assertSame(42, $updated->id);
        $this->assertSame(self::CONTACT['PersonalInformation'], $updated->personalInformation);
        $this->assertCount(2, $client->history);
        [$write, $read] = $client->history;
        $this->assertSame('PUT', $write['request']->getMethod());
        $this->assertSame('/gateway/v1/contact/42', (string) $write['request']->getUri());
        $body = json_decode((string) $write['request']->getBody(), true);
        $this->assertSame([1, 2], [$body['DealerId'], $body['UserId']]);
        $this->assertSame(self::CONTACT['PersonalInformation'], $body['PersonalInformation']);
        $this->assertSame(self::CONTACT['ContactInformation']['Addresses'], $body['ContactInformation']['Addresses']);
        $this->assertSame('GET', $read['request']->getMethod());
        $this->assertSame('/gateway/v1/contact/42?dealerId=1&userId=2', (string) $read['request']->getUri());
        $this->assertSame(5, $read['options']['timeout']);
        $result = $verification->result;
        $this->assertSame($status, $result['status']);
        $this->assertStringNotContainsString('private', json_encode($result));
        if ($status !== 'unavailable') {
            $this->assertCount(4, $result['fields']);
            foreach ($result['fields'] as $name => $field) {
                $this->assertSame(in_array($name, $affected, true) ? $status : 'verified', $field['status']);
            }
            $housing = $result['fields']['HousingType'];
            $this->assertSame('Homeowner', $housing['sent']);
            $this->assertSame(in_array('HousingType', $affected, true) ? 'Other' : 'Homeowner', $housing['persisted']);
            $this->assertSame(str_contains($put, '"ContactId":42,') ? 'Homeowner' : null, $housing['put']);
        }
        if ($status === 'verified') {
            Log::shouldNotHaveReceived('warning');
        } else {
            $this->assertStringNotContainsString('42', json_encode($result));
            $this->assertStringNotContainsString('contactid', strtolower(json_encode($result)));
            Log::shouldHaveReceived('warning')->once()->with('VinSolutions Credit App verification', $result);
        }
    }

    public function testFilteredAddressIsNotReplacedByStoredCountyOrVerified(): void
    {
        $client = new OfflineClient([new Response(204), new Response(200, [], json_encode(self::CONTACT))]);
        $user = $this->createStub(User::class);
        $user->id = 2;
        $dealer = new Dealer(
            1,
            'Demo',
            'Test',
            'ME'
        );
        $service = new ContactService(new ClientCredential($dealer, $user), $client);
        $verification = $this->verification();
        $credit = new CreditApp(
            address: [['AddressType' => 'Primary', 'State' => '', 'County' => 'private']],
            personalInformation: self::CONTACT['PersonalInformation'],
            licenseData: []
        );
        $service->updateCreditApp(new Contact(self::CONTACT), $credit, $verification);
        $body = json_decode((string) $client->history[0]['request']->getBody(), true);
        $this->assertArrayNotHasKey('Addresses', $body['ContactInformation']);
        $this->assertSame('verified', $verification->result['status']);
        $this->assertSame(['HousingType', 'EmploymentStatusType'], array_keys($verification->result['fields']));
    }

    public function testFailedReadPreservesPutDiscrepancyWithoutLeakingValues(): void
    {
        Log::spy();
        $put = self::CONTACT;
        $put['PersonalInformation']['HousingInformation']['HousingType'] = 'private unknown';
        $client = new OfflineClient([new Response(200, [], json_encode($put)), new Response(503)]);
        $verification = $this->verification();
        $this->submit($client, $verification);
        $result = $verification->result;
        $this->assertSame('unavailable', $result['status']);
        $this->assertSame('mismatch', $result['fields']['HousingType']['putStatus']);
        $this->assertSame('unavailable', $result['fields']['HousingType']['persistedStatus']);
        $this->assertStringNotContainsString('private', json_encode($result));
        $this->assertCount(2, $client->history);
        Log::shouldHaveReceived('warning')->once()->with('VinSolutions Credit App verification', $result);
    }

    public function testPutAndPersistedDiscrepanciesSurviveLoggerFailure(): void
    {
        Log::shouldReceive('warning')->once()->andThrow(new RuntimeException('private'));
        $put = self::CONTACT;
        $put['PersonalInformation']['HousingInformation']['HousingType'] = 'private';
        $put['ContactInformation']['Addresses'][0]['County'] = 'private changed';
        $get = self::CONTACT;
        $get['ContactInformation']['Addresses'][0]['County'] = 'private missing';
        $client = new OfflineClient([
            new Response(200, [], json_encode($put)),
            new Response(200, [], json_encode($get)),
        ]);
        $verification = $this->verification();
        $this->submit($client, $verification);
        $this->assertCount(2, $client->history);
        $this->assertSame('mismatch', $verification->result['status']);
        $fields = $verification->result['fields'];
        $this->assertSame('unknown', $fields['HousingType']['put']);
        $this->assertSame('mismatch', $fields['HousingType']['putStatus']);
        $this->assertSame('match', $fields['HousingType']['persistedStatus']);
        $this->assertSame('mismatch', $fields['PrimaryCounty']['putStatus']);
        $this->assertSame('mismatch', $fields['PrimaryCounty']['persistedStatus']);
        $this->assertStringNotContainsString('private', json_encode($verification->result));
    }

    public function testCreditAppPutIsNotRetriedOnTransientFailure(): void
    {
        $client = new OfflineClient([new Response(503), new Response(200)]);
        $this->expectException(ServerException::class);
        try {
            $this->submit($client, new CreditAppVerificationService(new Companies()));
        } finally {
            $this->assertCount(1, $client->history);
            $this->assertTrue($client->history[0]['options']['vin_no_retry']);
        }
    }

    public function testWriteFailureStillThrowsAndNeverVerifies(): void
    {
        $client = new OfflineClient([new Response(400)]);
        $this->expectException(ClientException::class);

        try {
            $this->submit($client, new CreditAppVerificationService(new Companies()));
        } finally {
            $this->assertCount(1, $client->history);
        }
    }
}
