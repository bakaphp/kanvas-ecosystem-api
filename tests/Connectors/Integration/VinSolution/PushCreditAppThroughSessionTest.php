<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Sleep;
use Kanvas\Connectors\SalesAssist\Enums\PeopleCustomFieldEnum;
use Kanvas\Connectors\VinSolution\Actions\PushCreditAppAction;
use Kanvas\Connectors\VinSolution\Exceptions\SessionExpiredException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Leads\CustomerFormClient;
use Kanvas\Connectors\VinSolution\Leads\LeadDetailClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Social\Messages\Models\Message;
use Mockery;
use Override;
use Tests\Connectors\Traits\CreatesVinSolutionAppointmentLead;
use Tests\Connectors\Traits\PausesVinSolutionApi;
use Tests\TestCase;

final class PushCreditAppThroughSessionTest extends TestCase
{
    use CreatesVinSolutionAppointmentLead;
    use DatabaseTransactions;
    use PausesVinSolutionApi;

    private const string P = 'ctl00$ContentPlaceHolder1$';
    private const string STATE = 'ctl00_ContentPlaceHolder1_%s_ClientState';

    protected $connectionsToTransact = [null, 'mysql', 'ecosystem', 'crm', 'social'];

    private array $recorded = [];
    private array $customer = [];
    private array $firstReadOfCustomer = [];
    private array $form = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
    }

    public function testTheWholePageGoesBackWithTheCreditAppOnIt(): void
    {
        $people = $this->people();
        $saved = $this->savedPage();

        $contact = $this->push($people, [$this->page(), new Response(200, [], 'ok'), $saved]);

        $this->assertSame(800200300, $contact->id);
        $sent = $this->sent();

        $this->assertSame('1 Fixture Ave', $sent[self::P . 'm_Address']);
        $this->assertSame('219-09-9999', $sent[self::P . 'm_SSN']);
        $this->assertSame('1980-02-03', $sent[self::P . 'm_BirthDay']);
        $this->assertSame('2/3/1980', $sent[self::P . 'm_BirthDay$dateInput']);
        $this->assertSame('IL', $this->stateOf($sent, 'm_State')['value']);
        $this->assertSame('R', $this->stateOf($sent, 'm_CurrentHousingType')['value']);
        $this->assertSame('E', $this->stateOf($sent, 'm_EmploymentStatus')['value']);
        $this->assertSame('M', $this->stateOf($sent, 'm_CurrentSalaryType')['value']);
        $this->assertSame('5000', $this->stateOf($sent, 'm_CurrentSalary')['valueAsString']);
        $this->assertSame('4', $this->stateOf($sent, 'm_CurrentHousingDurationYears')['valueAsString']);
        $this->assertSame('1980-02-03-00-00-00', $this->stateOf($sent, 'm_BirthDay_dateInput')['valueAsString']);

        $this->assertSame('Kept as it was', $sent[self::P . '_Note']);
        $this->assertSame('viewstate-token', $sent['__VIEWSTATE']);
        $this->assertSame('on', $sent[self::P . 'm_DoNotCall']);
        $this->assertArrayNotHasKey(self::P . 'm_DoNotMail', $sent);
        $this->assertSame('', $sent[self::P . 'm_PreviousEmployer'], 'an empty answer changes nothing');
        $this->assertSame('5', $sent[self::P . 'WindowFrame1SaveButtonTop.x']);
    }

    public function testAnOldCopyOfThePageIsReadAgain(): void
    {
        $saved = $this->savedPage();

        $this->push(
            $this->people(),
            [$this->page(['m_City' => 'Oldtown']), $this->page(), new Response(200, [], 'ok'), $saved]
        );

        $this->assertSame(['GET', 'GET', 'POST', 'GET'], $this->methods());
    }

    public function testAPageWithTheStreetFromBeforeIsAnOldCopy(): void
    {
        $this->customer = ['addresses' => ['Primary' => [
            'street1' => '11 New St',
            'street2' => null,
            'city' => 'Testville',
            'postalCode' => '60002',
        ]]];

        $this->push($this->people(), [
            $this->page(['m_Address' => '9 Old St']),
            $this->page(['m_Address' => "11 New St\nApt 2"]),
            new Response(200, [], 'ok'),
            $this->savedPage(),
        ]);

        $this->assertSame(['GET', 'GET', 'POST', 'GET'], $this->methods());
    }

    public function testAPageWithAnEmailTheRecordNoLongerHasIsAnOldCopy(): void
    {
        $this->customer = ['emails' => []];

        $this->push($this->people(), [
            $this->page(),
            $this->page(['m_Email' => '']),
            new Response(200, [], 'ok'),
            $this->savedPage(),
        ]);

        $this->assertSame(['GET', 'GET', 'POST', 'GET'], $this->methods());
    }

    public function testACustomerRecordWithItsAddressBlankForAMomentIsReadAgain(): void
    {
        $this->firstReadOfCustomer = ['addresses' => ['Primary' => ['street1' => '', 'city' => '', 'postalCode' => '']]];

        $this->push($this->people(), [
            $this->page(),
            $this->page(),
            new Response(200, [], 'ok'),
            $this->savedPage(),
        ]);

        $this->assertSame(['GET', 'GET', 'POST', 'GET'], $this->methods());
    }

    public function testAnAddressWithNoCityDoesNotMixWithTheOneOnThePage(): void
    {
        $this->form = ['housing' => ['city' => '', 'zip_code' => '']];

        $this->push($this->people(), [$this->page(), new Response(200, [], 'ok'), $this->savedPage()]);

        $this->assertSame('9 Old St', $this->sent()[self::P . 'm_Address']);
        $this->assertSame('Ohio', $this->sent()[self::P . 'm_State']);
        $this->assertSame('Fixture Corp', $this->sent()[self::P . 'm_EmployerName']);
    }

    public function testWhatWasAlreadyThereIsNoProofThatTheRestWasSaved(): void
    {
        $before = [
            'm_Address' => '1 Fixture Ave',
            'm_EmployerName' => 'Fixture Corp',
            'm_BirthDay' => '1980-02-03',
            'm_CurrentHousingExpense' => '$1,200',
            'm_CurrentSalary' => '$1,000',
        ];

        $this->expectException(VinSolutionException::class);

        $this->push($this->people(), [
            $this->page($before),
            new Response(200, [], 'ok'),
            ...array_fill(0, 8, $this->page($before)),
        ]);
    }

    public function testAMaintenancePageIsNotAnExpiredSession(): void
    {
        $this->expectException(VinSolutionException::class);

        $this->push($this->people(), [new Response(200, [], '<html>Back soon</html>')]);
    }

    public function testAnSsnMissingFromOneCopyOfThePageIsNotErased(): void
    {
        $saved = $this->savedPage();

        $this->push(
            $this->people(),
            [$this->page(), $this->page(['m_SSN' => '219-09-9999']), new Response(200, [], 'ok'), $saved],
            ssn: ''
        );

        $this->assertSame('219-09-9999', $this->sent()[self::P . 'm_SSN']);
    }

    public function testAnSsnThePageRefusesIsLeftOutAndTheRestIsSaved(): void
    {
        $saved = $this->savedPage();

        $this->push(
            $this->people(),
            [...array_fill(0, 8, $this->page()), new Response(200, [], 'ok'), $saved],
            ssn: '000-11-2222'
        );

        $this->assertSame('', $this->sent()[self::P . 'm_SSN']);
        $this->assertSame('1 Fixture Ave', $this->sent()[self::P . 'm_Address']);
    }

    public function testAPageThatNeverMatchesIsNotSavedButThePersonIs(): void
    {
        $people = $this->people();

        try {
            $this->push($people, array_fill(0, 8, $this->page(['m_City' => 'Oldtown'])));
            $this->fail('An old page was saved over the current one');
        } catch (VinSolutionException) {
            $this->assertNotContains('POST', $this->methods());
        }

        $this->assertNotEmpty($people->fresh()->get(PeopleCustomFieldEnum::CREDIT_APP->value));
    }

    public function testACreditAppThatNeverShowsIsAnError(): void
    {
        $this->expectException(VinSolutionException::class);

        $this->push(
            $this->people(),
            [$this->page(), new Response(200, [], 'ok'), ...array_fill(0, 8, $this->page())]
        );
    }

    public function testAFailedSaveDoesNotCarryTheSsnInItsError(): void
    {
        try {
            $this->push($this->people(), [$this->page(), new Response(500, [], 'echo 219-09-9999')]);
            $this->fail('A save that failed was taken as done');
        } catch (VinSolutionException $e) {
            $this->assertStringNotContainsString('219-09-9999', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function testBeingToldToSlowDownIsNotAnExpiredSession(): void
    {
        $this->expectException(VinSolutionException::class);

        $this->push($this->people(), [new Response(429)]);
    }

    public function testASignInPageIsAnExpiredSession(): void
    {
        $this->expectException(SessionExpiredException::class);

        $this->push($this->people(), [new Response(302, ['Location' => '/login'])]);
    }

    private function push(People $people, array $responses, string $ssn = '219-09-9999'): object
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->recorded));

        $session = Mockery::mock(SessionTokenService::class);
        $session->shouldReceive('cookies')->andReturn('ASP.NET_SessionId=x');
        $session->shouldReceive('withAccessToken')->andReturnUsing(fn (callable $call) => $call('token-xyz'));

        $customers = Mockery::mock(LeadDetailClient::class);
        $customers->shouldReceive('customer')->with('token-xyz', 800200300, 50010)->andReturnValues($this->customerReads());

        return new PushCreditAppAction(
            $people,
            $this->message($people, $ssn),
            new CustomerFormClient(new GuzzleClient(['handler' => $stack])),
            $customers,
            $session
        )->execute();
    }

    private function customerReads(): array
    {
        $customer = [
            'first' => 'Pat',
            'last' => 'Example',
            'phones' => ['Cell' => ['value' => '5555550101']],
            'emails' => ['Primary' => ['value' => 'pat@example.com']],
            'addresses' => ['Primary' => ['city' => 'Testville', 'postalCode' => '60002']],
            ...$this->customer,
        ];

        return [[...$customer, ...$this->firstReadOfCustomer], $customer];
    }

    private function people(): People
    {
        $people = $this->makeVinSolutionMappedLead()->people;
        $people->setRelation('app', $this->appWithVinSolutionPaused());

        return $people;
    }

    private function message(People $people, string $ssn): Message
    {
        $message = new Message();
        $message->setRawAttributes(['message' => json_encode(['verb' => 'credit-app', 'data' => ['form' => array_replace_recursive([
            'personal' => ['ssn' => $ssn, 'dob' => '1980-02-03'],
            'housing' => [
                'address' => '1 Fixture Ave',
                'city' => 'Testville',
                'state' => ['code' => 'IL'],
                'zip_code' => '60002',
                'residence_type' => 'rent',
                'rent' => '1200',
                'time_at_address' => '4.5',
            ],
            'financial' => [
                'employment_status' => 'full time',
                'current_employer' => 'Fixture Corp',
                'gross_income' => '5000',
                'income_interval' => 'monthly',
                'years_at_current_employment' => '7.0',
            ],
        ], $this->form)]])], sync: true);

        $message->setRelation('company', $people->company);

        return $message;
    }

    private function savedPage(): Response
    {
        return $this->page([
            'm_Address' => '1 Fixture Ave',
            'm_EmployerName' => 'Fixture Corp',
            'm_BirthDay' => '1980-02-03',
            'm_CurrentSalary' => '$5,000',
            'm_CurrentHousingExpense' => '$1,200',
        ]);
    }

    private function page(array $overrides = []): Response
    {
        $values = [
            'm_FirstName' => 'Pat',
            'm_LastName' => 'Example',
            'm_Email' => 'PAT@example.com',
            'm_City' => 'Testville',
            'm_State' => 'Ohio',
            'm_Zipcode' => '60002',
            'm_CellPhone$PhoneTextBox' => '(555) 555-0101',
            'm_SSN' => '',
            'm_BirthDay' => '1970-01-01',
            'm_BirthDay$dateInput' => '1/1/1970',
            'm_CurrentHousingType' => 'Other',
            'm_CurrentHousingDurationYears' => '1',
            'm_CurrentHousingDurationMonths' => '0',
            'm_CurrentHousingExpense' => '$1',
            'm_EmploymentStatus' => 'Retired',
            'm_EmployerName' => '',
            'm_CurrentEmployerDurationYears' => '',
            'm_CurrentEmployerDurationMonths' => '',
            'm_CurrentSalary' => '$1',
            'm_CurrentSalaryType' => 'Annual',
            'm_PreviousEmployer' => '',
            ...$overrides,
        ];
        $html = '<input type="hidden" name="__VIEWSTATE" value="viewstate-token">';

        foreach ($values as $name => $value) {
            if ($name !== 'm_Address') {
                $html .= sprintf('<input type="text" name="%s" value="%s">', self::P . $name, e($value));
            }
        }

        foreach ([
            'm_State',
            'm_BirthDay_dateInput',
            'm_CurrentHousingType',
            'm_CurrentHousingDurationYears',
            'm_CurrentHousingDurationMonths',
            'm_CurrentHousingExpense',
            'm_EmploymentStatus',
            'm_CurrentEmployerDurationYears',
            'm_CurrentEmployerDurationMonths',
            'm_CurrentSalary',
            'm_CurrentSalaryType',
        ] as $field) {
            $html .= sprintf('<input type="hidden" name="%s">', sprintf(self::STATE, $field));
        }

        return new Response(200, [], sprintf(
            '<html><form>%s<textarea name="%2$sm_Address">%3$s</textarea><textarea name="%2$s_Note">Kept as it was</textarea>'
            . '<input type="checkbox" name="%2$sm_DoNotCall" checked><input type="checkbox" name="%2$sm_DoNotMail">'
            . '<input type="image" name="%2$sWindowFrame1SaveButtonTop"></form></html>',
            $html,
            self::P,
            e($values['m_Address'] ?? '9 Old St')
        ));
    }

    private function sent(): array
    {
        foreach ($this->recorded as $call) {
            if ($call['request']->getMethod() === 'POST') {
                $fields = [];

                // Not parse_str(): it rewrites the dots in the button's names.
                foreach (explode('&', (string) $call['request']->getBody()) as $pair) {
                    [$name, $value] = array_map(urldecode(...), explode('=', $pair, 2));
                    $fields[$name] = $value;
                }

                return $fields;
            }
        }

        $this->fail('The page was never saved');
    }

    private function stateOf(array $sent, string $field): array
    {
        return (array) json_decode($sent[sprintf(self::STATE, $field)], true);
    }

    private function methods(): array
    {
        return array_map(fn (array $call): string => $call['request']->getMethod(), $this->recorded);
    }
}
