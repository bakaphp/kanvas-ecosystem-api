<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Support\Str;
use Closure;
use Illuminate\Support\Sleep;
use Kanvas\Connectors\SalesAssist\Enums\PeopleCustomFieldEnum;
use Kanvas\Connectors\VinSolution\ClientCredential;
use Kanvas\Connectors\VinSolution\DataTransferObject\CreditApp;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Enums\AddressEnum;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\ApiPausedException;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Connectors\VinSolution\Leads\CustomerFormClient;
use Kanvas\Connectors\VinSolution\Leads\LeadDetailClient;
use Kanvas\Connectors\VinSolution\Services\ContactService;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Connectors\VinSolution\Support\CustomerFormFields;
use Kanvas\Guild\Customers\Actions\UpdatePeopleDriverLicenseAction;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\DriverLicense;
use Kanvas\Guild\Customers\Models\AddressType;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Social\Messages\Models\Message;

class PushCreditAppAction
{
    private const int READS = 8;
    private const int SECONDS_BETWEEN_READS = 2;
    private const array PROOF = ['m_Address', 'm_EmployerName', 'm_BirthDay'];
    private const array PROOF_AMOUNTS = ['m_CurrentSalary', 'm_CurrentHousingExpense'];

    public function __construct(
        protected People $people,
        protected Message $message,
        protected ?CustomerFormClient $form = null,
        protected ?LeadDetailClient $customers = null,
        protected ?SessionTokenService $session = null,
    ) {
    }

    public function execute(): Contact
    {
        $dealerId = (int) $this->people->company->get(ConfigurationEnum::COMPANY->value);

        if (ConfigurationEnum::isApiPaused($this->people->app, $dealerId)) {
            return $this->pushThroughSession($dealerId);
        }

        $vinCompany = Dealer::getById($dealerId, $this->people->app);

        $vinUserId = $this->people->user->get(ConfigurationEnum::getUserKey($this->people->company, $this->people->user));

        if (! $vinUserId) {
            throw new VinSolutionException(
                'User not found in VinSolution',
            );
        }

        $vinCredential = ClientCredential::get(
            $this->people->company,
            $this->people->user,
            $this->people->app
        );

        $user = Dealer::getUser(
            $vinCompany,
            $vinUserId,
            $this->people->app,
        );

        $vinContact = new ContactService(
            vinCredential: $vinCredential,
        );

        $contact = $vinContact->getContactByPeople($this->people);
        $creditApp = CreditApp::fromMessage($this->message, $this->people);

        $contact->addresses = $creditApp->address;
        $contact->personalInformation = $creditApp->personalInformation;
        $contact->licenseData = $creditApp->licenseData;

        if ($creditApp->companyName !== null && empty($contact->information['CompanyName'])) {
            $contact->information['CompanyName'] = $creditApp->companyName;
        }

        $this->savePerson($creditApp);

        return $contact->update($vinCompany, $user);
    }

    /**
     * Saved here first: VinSolutions refusing it must not lose what the customer filled in.
     */
    private function pushThroughSession(int $dealerId): Contact
    {
        $creditApp = CreditApp::fromMessage($this->message, $this->people);
        $this->savePerson($creditApp);

        $company = $this->people->company;
        $customerId = (int) $this->people->get(CustomFieldEnum::CONTACT->value);

        if (! SessionTokenService::isStored($company)) {
            throw ApiPausedException::forDealer($dealerId);
        }

        if ($customerId <= 0) {
            throw new VinSolutionException('The person is not linked to a VinSolutions customer');
        }

        $session = $this->session ?? new SessionTokenService($this->people->app, $company);
        $form = $this->form ?? new CustomerFormClient();
        $changes = CustomerFormFields::fromCreditApp($creditApp);

        $customers = $this->customers ?? new LeadDetailClient();
        $readCustomer = fn (): array => $session->withAccessToken(
            fn (string $token): ?array => $customers->customer($token, $customerId, $dealerId)
        ) ?? throw new VinSolutionException("VinSolutions contact {$customerId} not found for this dealer");

        $page = $this->currentForm(
            $form,
            $session->cookies(),
            $customerId,
            $readCustomer,
            isset($changes[CustomerFormFields::PREFIX . 'm_SSN'])
        );
        $form->save(
            $session->cookies(),
            $customerId,
            $page,
            $changes
        );
        $this->confirm(
            $form,
            $session->cookies(),
            $customerId,
            $page,
            $changes
        );

        return new Contact(['ContactId' => $customerId]);
    }

    /**
     * For minutes after a change some of their servers still give the page from before it, and saving that
     * would undo the change. The customer's own record tells an old page apart. Seconds after a change the
     * record itself can come with its address blank, so it is read again with the page.
     *
     * Some also leave the SSN blank on a customer who has one, and saving that would erase it. Blank is
     * believed only when every read agrees.
     *
     * @param Closure(): array<string, mixed> $readCustomer
     */
    private function currentForm(
        CustomerFormClient $form,
        string $cookies,
        int $customerId,
        Closure $readCustomer,
        bool $bringsSsn
    ): array {
        $withoutSsn = null;
        $expected = $this->expectedOnPage($readCustomer());

        for ($try = 1; $try <= self::READS; $try++) {
            $fields = $form->read($cookies, $customerId);
            $isCurrent = array_all($expected, function (mixed $value, string $field) use ($fields): bool {
                $there = Str::squish($fields[CustomerFormFields::PREFIX . $field] ?? '');

                return match (true) {
                    $field === 'm_CellPhone$PhoneTextBox' => Str::digitsOnly($there) === Str::digitsOnly($value),
                    // The page has both lines of the street in one box.
                    $field === 'm_Address' && $value !== '' => stripos($there, $value) === 0,
                    default => strcasecmp($there, $value) === 0,
                };
            });

            if ($isCurrent && ($bringsSsn || ! empty($fields[CustomerFormFields::PREFIX . 'm_SSN']))) {
                return $fields;
            }

            $withoutSsn = $isCurrent ? $fields : $withoutSsn;

            Sleep::for(self::SECONDS_BETWEEN_READS)->seconds();

            if (! $isCurrent && $try < self::READS) {
                $expected = $this->expectedOnPage($readCustomer());
            }
        }

        return $withoutSsn ?? throw new VinSolutionException(
            "The VinSolutions page of contact {$customerId} does not match its record, so it was not saved"
        );
    }

    /**
     * A part the record leaves out says nothing; one it has with no value was cleared, and a page that
     * still shows it is an old one.
     *
     * @return array<string, string>
     */
    private function expectedOnPage(array $customer): array
    {
        $expected = [];

        foreach (['m_FirstName' => 'first', 'm_LastName' => 'last'] as $field => $key) {
            if (array_key_exists($key, $customer)) {
                $expected[$field] = $customer[$key];
            }
        }

        if (isset($customer['emails']) && ($customer['emails'] === [] || isset($customer['emails']['Primary']))) {
            $expected['m_Email'] = $customer['emails']['Primary']['value'] ?? '';
        }

        if (isset($customer['phones'])) {
            $expected['m_CellPhone$PhoneTextBox'] = $customer['phones']['Cell']['value'] ?? '';
        }

        $address = $customer['addresses']['Primary'] ?? [];

        foreach (['m_Address' => 'street1', 'm_City' => 'city', 'm_Zipcode' => 'postalCode'] as $field => $key) {
            if (array_key_exists($key, $address)) {
                $expected[$field] = $address[$key];
            }
        }

        // The second line alone still fills the page's street box.
        if (empty($address['street1']) && ! empty($address['street2'])) {
            unset($expected['m_Address']);
        }

        return array_map(fn (mixed $value): string => Str::squish((string) $value), $expected);
    }

    /**
     * The page answers 200 whether it saved or not. Any server showing what was sent is proof, but only of
     * what was not there before.
     */
    private function confirm(
        CustomerFormClient $form,
        string $cookies,
        int $customerId,
        array $page,
        array $changes
    ): void {
        $sent = array_filter(
            array_intersect_key($changes, array_flip(array_map(
                fn (string $field): string => CustomerFormFields::PREFIX . $field,
                [...self::PROOF, ...self::PROOF_AMOUNTS]
            ))),
            fn (string $value, string $field): bool => ! $this->shows($page, $field, $value),
            ARRAY_FILTER_USE_BOTH
        );

        if ($sent === []) {
            return;
        }

        for ($try = 1; $try <= self::READS; $try++) {
            $fields = $form->read($cookies, $customerId);

            if (array_all($sent, fn (string $value, string $field): bool => $this->shows($fields, $field, $value))) {
                return;
            }

            Sleep::for(self::SECONDS_BETWEEN_READS)->seconds();
        }

        throw new VinSolutionException("VinSolutions did not show the credit app of contact {$customerId} as saved");
    }

    private function shows(array $fields, string $field, string $value): bool
    {
        $there = $fields[$field] ?? '';

        if (! in_array(substr($field, strlen(CustomerFormFields::PREFIX)), self::PROOF_AMOUNTS, true)) {
            return strcasecmp(Str::squish($there), Str::squish($value)) === 0;
        }

        // Shown as "$5,000", to the dollar.
        $amount = preg_replace('/[^\d.]/', '', $there);

        return $amount !== '' && abs((float) $amount - (float) $value) <= 1;
    }

    private function savePerson(CreditApp $creditApp): void
    {
        // Keep the People row in sync so later integrations read the person, not this form.
        if (! empty($creditApp->licenseData['LicenseID'])) {
            new UpdatePeopleDriverLicenseAction(
                $this->people,
                new DriverLicense(
                    number: (string) $creditApp->licenseData['LicenseID'],
                    state: $creditApp->licenseData['State'] ?? null,
                ),
            )->execute();
        }

        // A form that asks for no home address must not turn a blank row into the person's default.
        if (! empty($creditApp->address[0]['StreetAddress'])) {
            $this->people->addDefaultAddress(Address::from([
                'address' => $creditApp->address[0]['StreetAddress'],
                'address_2' => $creditApp->address[0]['StreetAddress2'],
                'city' => $creditApp->address[0]['City'],
                'state' => $creditApp->address[0]['State'],
                'zip' => $creditApp->address[0]['PostalCode'],
                'duration' => $creditApp->address[0]['Duration'],
            ]));
        }

        //add other address
        if (isset($creditApp->address[1]) && ! empty($creditApp->address[1]['StreetAddress'])) {
            $this->people->addAddress(Address::from([
                'address' => $creditApp->address[1]['StreetAddress'],
                'address_2' => $creditApp->address[1]['StreetAddress2'],
                'city' => $creditApp->address[1]['City'],
                'state' => $creditApp->address[1]['State'],
                'zip' => $creditApp->address[1]['PostalCode'],
                'duration' => $creditApp->address[1]['Duration'],
                'address_type_id' => AddressType::getByName(AddressEnum::PREVIOUS_HOME->value)->getId(),
                'is_default' => false,
            ]));
        }

        $this->people->set(
            PeopleCustomFieldEnum::CREDIT_APP->value,
            $creditApp->toArray()
        );
    }
}
