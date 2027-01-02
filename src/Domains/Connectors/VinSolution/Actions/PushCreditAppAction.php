<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Baka\Support\Str;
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

        $customer = $session->withAccessToken(
            fn (string $token): ?array => ($this->customers ?? new LeadDetailClient())->customer(
                $token,
                $customerId,
                $dealerId
            )
        );

        if ($customer === null) {
            throw new VinSolutionException("VinSolutions contact {$customerId} not found for this dealer");
        }

        $form->save(
            $session->cookies(),
            $customerId,
            $this->currentForm(
                $form,
                $session->cookies(),
                $customerId,
                $customer,
                isset($changes[CustomerFormFields::PREFIX . 'm_SSN'])
            ),
            $changes
        );
        $this->confirm(
            $form,
            $session->cookies(),
            $customerId,
            $changes
        );

        return new Contact(['ContactId' => $customerId]);
    }

    /**
     * For minutes after a change some of their servers still give the page from before it, and saving that
     * would undo the change. The customer's own record tells an old page apart.
     *
     * Some also leave the SSN blank on a customer who has one, and saving that would erase it. Blank is
     * believed only when every read agrees.
     */
    private function currentForm(
        CustomerFormClient $form,
        string $cookies,
        int $customerId,
        array $customer,
        bool $bringsSsn
    ): array {
        $withoutSsn = null;
        $expected = array_filter([
            'm_FirstName' => $customer['first'] ?? '',
            'm_LastName' => $customer['last'] ?? '',
            'm_Email' => $customer['emails']['Primary']['value'] ?? '',
            'm_City' => $customer['addresses']['Primary']['city'] ?? '',
            'm_Zipcode' => $customer['addresses']['Primary']['postalCode'] ?? '',
            'm_CellPhone$PhoneTextBox' => Str::digitsOnly((string) ($customer['phones']['Cell']['value'] ?? '')),
        ], fn (mixed $value): bool => Str::trimToNull((string) $value) !== null);

        for ($try = 1; $try <= self::READS; $try++) {
            $fields = $form->read($cookies, $customerId);
            $isCurrent = array_all($expected, function (mixed $value, string $field) use ($fields): bool {
                $there = $fields[CustomerFormFields::PREFIX . $field] ?? '';

                return strcasecmp(
                    trim($field === 'm_CellPhone$PhoneTextBox' ? Str::digitsOnly($there) : $there),
                    trim((string) $value)
                ) === 0;
            });

            if ($isCurrent && ($bringsSsn || ! empty($fields[CustomerFormFields::PREFIX . 'm_SSN']))) {
                return $fields;
            }

            $withoutSsn = $isCurrent ? $fields : $withoutSsn;

            Sleep::for(self::SECONDS_BETWEEN_READS)->seconds();
        }

        return $withoutSsn ?? throw new VinSolutionException(
            "The VinSolutions page of contact {$customerId} does not match its record, so it was not saved"
        );
    }

    /**
     * The page answers 200 whether it saved or not. Any server showing what was sent is proof.
     */
    private function confirm(
        CustomerFormClient $form,
        string $cookies,
        int $customerId,
        array $changes
    ): void {
        $sent = array_filter(
            [
                'm_Address' => $changes[CustomerFormFields::PREFIX . 'm_Address'] ?? null,
                'm_EmployerName' => $changes[CustomerFormFields::PREFIX . 'm_EmployerName'] ?? null,
                'm_BirthDay' => $changes[CustomerFormFields::PREFIX . 'm_BirthDay'] ?? null,
            ],
            fn (?string $value): bool => $value !== null
        );

        if ($sent === []) {
            return;
        }

        for ($try = 1; $try <= self::READS; $try++) {
            $fields = $form->read($cookies, $customerId);

            if (array_all(
                $sent,
                function (string $value, string $field) use ($fields): bool {
                    $there = $fields[CustomerFormFields::PREFIX . $field] ?? '';

                    return strcasecmp(Str::squish($there), Str::squish($value)) === 0;
                }
            )) {
                return;
            }

            Sleep::for(self::SECONDS_BETWEEN_READS)->seconds();
        }

        throw new VinSolutionException("VinSolutions did not show the credit app of contact {$customerId} as saved");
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
