<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Services;

use Kanvas\Connectors\VinSolution\Client;
use Kanvas\Connectors\VinSolution\ClientCredential;
use Kanvas\Connectors\VinSolution\DataTransferObject\CreditApp;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\ContactNotFoundException;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Guild\Customers\Models\People;
use Throwable;

class ContactService
{
    public function __construct(protected ClientCredential $vinCredential, private ?Client $client = null)
    {
    }

    public static function storedId(People $people): ?int
    {
        return Contact::validId($people->get(CustomFieldEnum::CONTACT->value));
    }

    public function getContactByPeople(People $people): Contact
    {
        $id = self::storedId($people);
        if ($id === null) {
            throw new ContactNotFoundException('Missing VinSolutions contact');
        }

        $dealer = $this->vinCredential->dealer;
        $user = $this->vinCredential->user;
        try {
            $contact = Contact::getById(
                $dealer,
                $user,
                $id,
                $this->client
            );
        } catch (Throwable $error) {
            // Moved or deleted contacts can still be found by email, then phone.
            $identifiers = [
                'email' => $people->getEmails()->first(),
                'phone' => $people->getPhones()->first() ?? $people->getCellPhones()->first(),
            ];
            foreach (array_filter($identifiers) as $type => $identifier) {
                $matches = Contact::getAll(
                    $dealer,
                    $user,
                    '',
                    [$type => $identifier->value],
                    $this->client
                );
                $id = Contact::validId($matches[0]['ContactId'] ?? null);
                if ($id !== null) {
                    $contact = Contact::getById(
                        $dealer,
                        $user,
                        $id,
                        $this->client
                    );

                    break;
                }
            }
            if (! isset($contact)) {
                throw $error;
            }
        }

        if ($contact->id !== $id) {
            throw new ContactNotFoundException('Unexpected VinSolutions contact');
        }
        if (isset($matches)) {
            $people->set(CustomFieldEnum::CONTACT->value, $contact->id);
        }

        return $contact;
    }

    public function updateCreditApp(
        Contact $contact,
        CreditApp $creditApp,
        CreditAppVerificationService $verification
    ): Contact {
        // A filtered form address must not fall back to a stale County from the initial GET.
        unset($contact->information['Addresses']);
        $contact->addresses = $creditApp->address;
        $contact->personalInformation = $creditApp->personalInformation;
        $contact->licenseData = $creditApp->licenseData;

        return $contact->update(
            $this->vinCredential->dealer,
            $this->vinCredential->user,
            $verification,
            $this->client
        );
    }
}
