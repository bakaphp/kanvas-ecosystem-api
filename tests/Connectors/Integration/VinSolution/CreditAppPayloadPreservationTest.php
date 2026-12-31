<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Actions\PushCoBuyerAction;
use Kanvas\Connectors\VinSolution\Actions\PushCreditAppAction;
use Kanvas\Connectors\VinSolution\ClientCredential;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Connectors\VinSolution\Leads\Lead as RemoteLead;
use Kanvas\Connectors\VinSolution\Services\ContactService;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Connectors\Integration\VinSolution\SDK\OfflineClient;
use Tests\TestCase;

final class CreditAppPayloadPreservationTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['social'];

    public static function forms(): iterable
    {
        foreach ([ActionEnum::CREDIT_APP, ActionEnum::CO_SIGNER, ActionEnum::BUSINESS_CREDIT_APP] as $verb) {
            yield [$verb, 'Own', 'Self Employed'];
            yield [$verb, 'Mortgage', 'Self-Employed'];
        }
    }

    #[DataProvider('forms')]
    public function testStoredFormSurvivesSync(ActionEnum $verb, string $home, string $employment): void
    {
        $personal = ['email' => 'test@example.test'];
        $housing = [
            'residence_type' => $home, 'county' => ' North ', 'previous_county' => ' South ',
            'state' => ['code' => 'ME'], 'previous_state' => ['code' => 'ME'],
            'previous_address' => 'Test Street', 'time_at_address' => '2.3', 'rent' => '410',
        ];
        $business = $verb === ActionEnum::BUSINESS_CREDIT_APP;
        $fallback = $business && $home === 'Own';
        $financial = [
            'employment_status' => $employment,
            'gross_income' => $fallback ? '0' : '1200.50',
            'income_interval' => 'Bi Weekly',
        ];
        $form = $business
            ? ['personal' => ['gross_income' => '22000'], 'cojoint' => $personal + $housing + $financial]
            : compact('personal', 'housing', 'financial');
        $message = Message::factory()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => auth()->user()->getCurrentCompany()->getId(),
            'message' => ['verb' => $verb->value, 'data' => ['form' => $form]],
        ])->refresh();
        $snapshot = $message->getMessage();
        $company = $this->createStub(Companies::class);
        $message->setRelation('company', $company);
        $person = $this->getMockBuilder(People::class)->onlyMethods([
            'get', 'set', 'getDriverLicense', 'addAddress', 'saveOrFail', 'fireWorkflow', 'getEmails', 'getPhones',
        ])->getMock();
        $person->id = 8;
        $person->setRelation('company', $company);
        $person->expects($this->atLeastOnce())->method('get')->willReturn('12');
        $person->method('getDriverLicense')->willReturn(null);
        $person->method('getEmails')->willReturn(new Collection([(object) ['value' => $personal['email']]]));
        $person->method('getPhones')->willReturn(new Collection());
        $coBuyer = $verb === ActionEnum::CO_SIGNER;
        $responses = $coBuyer ? [new Response(200, [], '[]'), new Response(200, [], '[{"ContactId":17}]')] : [];
        $id = $coBuyer ? 17 : 12;
        $responses[] = new Response(200, [], json_encode(['ContactId' => $id]));
        $responses[] = new Response(204);
        $client = new OfflineClient($responses);
        $user = $this->createStub(User::class);
        $user->id = 2;
        $dealer = new Dealer(
            1,
            'Test',
            'Test',
            'ME'
        );
        $contacts = new ContactService(new ClientCredential($dealer, $user), $client);
        if ($coBuyer) {
            $lead = $this->getMockBuilder(Lead::class)->onlyMethods(['addCoBuyerParticipant'])->getMock();
            $buyer = new People();
            $buyer->id = 3;
            $lead->setRelation('people', $buyer)
                ->setRelation('company', $company)
                ->setRelation('app', app(Apps::class));
            $lead->expects($this->once())->method('addCoBuyerParticipant')->with($person);
            $action = new class ($lead, $message) extends PushCoBuyerAction {
                public People $person;
                public ContactService $contacts;
                public RemoteLead $remote;

                #[Override]
                protected function resolvePerson(string $identifier, string $name, bool $byPhone): ?People
                {
                    return $this->person;
                }

                #[Override]
                protected function sync(People $people): void
                {
                    $this->updateContact($people, $this->contacts, $this->remote);
                }
            };
            $action->person = $person;
            $action->remote = $this->createStub(RemoteLead::class);
            $action->contacts = $contacts;
            $this->assertSame($person, $action->execute());
            $this->assertSame($id, $action->remote->coBuyerContact);
        } else {
            $action = $this->getMockBuilder(PushCreditAppAction::class)->setConstructorArgs([$person, $message])
                ->onlyMethods(['contacts'])->getMock();
            $action->expects($this->once())->method('contacts')->willReturn($contacts);
            $this->assertSame($id, $action->execute()?->id);
        }
        $request = $client->history[array_key_last($client->history)]['request'];
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('/gateway/v1/contact/' . $id, $request->getUri()->getPath());
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame(['North', 'South'], array_column($body['ContactInformation']['Addresses'], 'County'));
        $info = $body['PersonalInformation'];
        $this->assertSame([
            'HousingType' => 'Homeowner', 'DurationYears' => 2, 'DurationMonths' => 3, 'Expense' => 410,
        ], $info['HousingInformation']);
        $job = $info['CurrentEmploymentInformation'];
        $this->assertSame('Employed', $job['EmploymentStatusType']);
        $this->assertSame($fallback ? 'Annual' : 'BiWeekly', $job['IncomeType']);
        $this->assertSame($fallback ? 22000 : 1200.50, $job['Income']);
        $this->assertSame($snapshot, $message->getMessage());
        $this->assertSame($snapshot, $message->fresh()->getMessage());
    }
}
