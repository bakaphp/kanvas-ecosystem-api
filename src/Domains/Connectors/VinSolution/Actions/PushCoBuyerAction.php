<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Kanvas\Connectors\SalesAssist\Enums\PeopleCustomFieldEnum;
use Kanvas\Connectors\VinSolution\ClientCredential;
use Kanvas\Connectors\VinSolution\DataTransferObject\CreditApp;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\VinSolutionException;
use Kanvas\Connectors\VinSolution\Leads\Lead;
use Kanvas\Connectors\VinSolution\Services\ContactService;
use Kanvas\Connectors\VinSolution\Services\CreditAppVerificationService;
use Kanvas\Connectors\VinSolution\Services\LeadUserService;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead as ModelsLead;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Workflow\Enums\WorkflowEnum;

class PushCoBuyerAction
{
    public private(set) array $verification = ['status' => 'disabled'];
    public private(set) ?string $skipReason = null;

    public function __construct(protected ModelsLead $lead, protected Message $message)
    {
    }

    public function execute(): ?People
    {
        $buyer = $this->lead->people;
        if (! $buyer) {
            $this->skipReason = 'missing_buyer';

            return null;
        }

        $personal = $this->message->getMessage()['data']['form']['personal'] ?? [];
        $phone = $personal['mobile_number'] ?? '';
        $phone = is_string($phone) || is_int($phone) ? trim((string) $phone) : '';
        $email = is_string($personal['email'] ?? null) ? trim($personal['email']) : '';
        $name = trim(($personal['first_name'] ?? '') . ' ' . ($personal['last_name'] ?? ''));
        $people = null;
        if (preg_match('/[1-9]/', $phone)) {
            $people = $this->resolvePerson($phone, $name, byPhone: true);
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $people = $this->resolvePerson($email, $name, byPhone: false);
        }
        if (! $people || $people->getId() === $buyer->getId()) {
            $this->skipReason = $people ? 'same_buyer' : 'missing_person';

            return null;
        }

        $people->firstname = $personal['first_name'] ?? $people->firstname;
        $people->middlename = $personal['middle_name'] ?? $people->middlename;
        $people->lastname = $personal['last_name'] ?? $people->lastname;
        if ($name !== '') {
            $people->name = trim($people->firstname . ' ' . $people->lastname);
        }
        $people->disableWorkflows();
        try {
            $people->saveOrFail();
        } finally {
            $people->enableWorkflows();
        }

        $people->fireWorkflow(WorkflowEnum::UPDATED->value, true, ['app' => $this->lead->app]);
        $this->lead->addCoBuyerParticipant($people);
        if (ContactService::storedId($people) === null) {
            $this->skipReason = 'missing_contact_id';
            if (rescue(fn () => ConfigurationEnum::verifyCreditAppSync($this->lead->company), false, false)) {
                $this->verification = ['status' => 'skipped', 'reason' => $this->skipReason, 'buyer' => 'co_buyer'];
            }

            return null;
        }

        $this->sync($people);

        return $people;
    }

    protected function resolvePerson(string $identifier, string $name, bool $byPhone): ?People
    {
        $resolve = $byPhone ? People::findByPhoneOrCreate(...) : People::findByEmailOrCreate(...);

        return $resolve(
            $identifier,
            $this->lead->company,
            $this->lead->user,
            $name,
            $this->lead->app
        );
    }

    protected function sync(People $people): void
    {
        $vinUser = LeadUserService::resolve($this->lead);
        if (empty($vinUser?->get(ConfigurationEnum::getUserKey($this->lead->company, $vinUser)))) {
            throw new VinSolutionException('User not found in VinSolution');
        }

        $credential = ClientCredential::get($this->lead->company, $vinUser, $this->lead->app);
        $lead = Lead::getById($credential->dealer, $credential->user, $this->lead->get(CustomFieldEnum::LEADS->value));
        $this->updateContact($people, new ContactService($credential), $lead);
        $lead->update($credential->dealer, $credential->user);
    }

    protected function updateContact(People $people, ContactService $contacts, Lead $lead): void
    {
        $contact = $contacts->getContactByPeople($people);
        $creditApp = CreditApp::fromMessage($this->message, $people);
        $people->set(PeopleCustomFieldEnum::CREDIT_APP->value, $creditApp->toArray());
        $verification = new CreditAppVerificationService($this->lead->company, coBuyer: true);
        $contacts->updateCreditApp($contact, $creditApp, $verification);
        $this->verification = $verification->result;
        $lead->coBuyerContact = $contact->id;
    }
}
