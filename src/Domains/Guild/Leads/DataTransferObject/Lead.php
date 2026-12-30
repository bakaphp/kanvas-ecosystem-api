<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Guild\Customers\DataTransferObject\Address;
use Kanvas\Guild\Customers\DataTransferObject\Contact;
use Kanvas\Guild\Customers\DataTransferObject\People;
use Kanvas\Guild\Organizations\DataTransferObject\Organization;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class Lead extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompaniesBranches $branch,
        public readonly UserInterface $user,
        public readonly string $title,
        public readonly int $pipeline_stage_id,
        #[DataCollectionOf(People::class)]
        public readonly People $people,
        public readonly int $leads_owner_id = 0,
        public readonly int $type_id = 0,
        public readonly ?int $status_id = null,
        public readonly int $source_id = 0,
        public readonly ?int $sub_source_id = null,
        public readonly int $receiver_id = 0,
        public readonly ?string $description = null,
        public readonly ?string $reason_lost = null,
        public readonly Organization|null $organization = null,
        public readonly array $custom_fields = [],
        public readonly array $files = [],
        public bool $runWorkflow = true,
        public readonly array $followers = []
    ) {
    }

    /**
     *  @psalm-suppress ArgumentTypeCoercion
     */
    public static function fromMultiple(UserInterface $user, AppInterface $app, array $request): self
    {
        $branch = isset($request['branch_id']) ? CompaniesBranches::getById($request['branch_id']) : $user->getCurrentCompany()->branch;
        CompaniesRepository::userAssociatedToCompanyAndBranch(
            $branch->company,
            $branch,
            $user
        );

        $peopleData = isset($request['people']) && is_array($request['people'])
            ? $request['people']
            : [];

        $firstname = $peopleData['firstname'] ?? '';
        $lastname = $peopleData['lastname'] ?? '';
        $title = $request['title'] ?? $firstname . ' ' . $lastname;

        $contacts = isset($peopleData['contacts']) && is_array($peopleData['contacts'])
            ? $peopleData['contacts']
            : [];

        $contacts = array_filter($contacts, function ($contact) {
            return isset($contact['value']) && ! empty($contact['value']);
        });

        // Re-index the array if needed
        $contacts = array_values($contacts);

        $organization = isset($request['organization'])
        ? Organization::from(array_merge(
            [
                'company' => $branch->company,
                'user' => $user,
                'app' => $app,
            ],
            is_array($request['organization'])
                ? $request['organization']
                : ['name' => $request['organization']]
        )) : null;

        return new self(
            $app,
            $branch,
            $user,
            (string) $title,
            (int) ($request['pipeline_stage_id'] ?? 0),
            People::from([
                'app' => $app,
                'branch' => $branch,
                'user' => $user,
                'firstname' => $firstname,
                'lastname' => $lastname,
                'contacts' => Contact::collect($contacts, DataCollection::class),
                'address' => Address::collect($peopleData['address'] ?? [], DataCollection::class),
                'id' => $peopleData['id'] ?? 0,
                'dob' => $peopleData['dob'] ?? null,
                'facebook_contact_id' => $peopleData['facebook_contact_id'] ?? null,
                'google_contact_id' => $peopleData['google_contact_id'] ?? null,
                'apple_contact_id' => $peopleData['apple_contact_id'] ?? null,
                'linkedin_contact_id' => $peopleData['linkedin_contact_id'] ?? null,
                'custom_fields' => $peopleData['custom_fields'] ?? [],
            ]),
            (int) ($request['leads_owner_id'] ?? 0),
            (int) ($request['type_id'] ?? 0),
            isset($request['status_id']) ? (int) $request['status_id'] : null,
            (int) ($request['source_id'] ?? 0),
            isset($request['sub_source_id']) ? (int) $request['sub_source_id'] : null,
            (int) ($request['receiver_id'] ?? 0),
            $request['description'] ?? null,
            $request['reason_lost'] ?? null,
            $organization,
            $request['custom_fields'] ?? [],
            $request['files'] ?? []
        );
    }
}
