<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Services;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignVariable;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;
use Kanvas\Guild\Campaigns\Support\CampaignContent;
use Kanvas\Guild\Customers\Models\People;

/**
 * What an author can type in a campaign. A name listed here must exist in what the email is rendered
 * with: `toTemplateData()` of the person, company and app, EmailComposer's own keys, or
 * CampaignTemplateContext for the app's users. LeadCampaignSendTest checks it.
 */
final readonly class CampaignVariableService
{
    /**
     * Custom field names are read off this many of the newest people: finding every name a company
     * ever used scans all of its people's values, which takes seconds on a large one.
     */
    private const int CUSTOM_FIELD_SAMPLE = 200;

    public function __construct(
        private Apps $app,
        private Companies $company,
    ) {
    }

    /**
     * @return list<CampaignVariable>
     */
    public function for(RecipientTypeEnum $recipientType): array
    {
        return match ($recipientType) {
            RecipientTypeEnum::USER => $this->user(),
            RecipientTypeEnum::PEOPLE => $this->people(),
            RecipientTypeEnum::LEAD => [...$this->people(), ...$this->lead()],
        };
    }

    /**
     * @return list<CampaignVariable>
     */
    private function people(): array
    {
        return [
            new CampaignVariable('people.name', 'Full name', 'Ana Pérez'),
            new CampaignVariable('people.firstname', 'First name', 'Ana'),
            new CampaignVariable('people.middlename', 'Middle name'),
            new CampaignVariable('people.lastname', 'Last name', 'Pérez'),
            new CampaignVariable('people.dob', 'Date of birth', '1990-05-14'),
            new CampaignVariable('people.email', 'Email', 'ana@example.com'),
            new CampaignVariable('people.phone', 'Phone', '+13055550100'),
            ...$this->customFields(),
            new CampaignVariable('company.name', 'Company name', $this->company->name),
            new CampaignVariable('company.website', 'Company website', $this->company->website),
            new CampaignVariable('company.email', 'Company email', $this->company->email),
            new CampaignVariable('company.phone', 'Company phone', $this->company->phone),
            new CampaignVariable('company.address', 'Company address', $this->company->address),
            new CampaignVariable('company.address_2', 'Company address, line 2', $this->company->address_2),
            new CampaignVariable('company.city', 'Company city', $this->company->city),
            new CampaignVariable('company.state', 'Company state', $this->company->state),
            new CampaignVariable('company.zip', 'Company zip code', $this->company->zip),
            new CampaignVariable('company.country', 'Company country', $this->company->country),
            new CampaignVariable('company.timezone', 'Company time zone', $this->company->timezone),
            new CampaignVariable('company.language', 'Company language', $this->company->language),
            new CampaignVariable('company.profile_image', 'Company logo link', $this->company->profile_image),
            new CampaignVariable('app.name', 'App name', $this->app->name),
            new CampaignVariable('app.description', 'App description', $this->app->description),
            new CampaignVariable('app.url', 'App link', $this->app->url),
            new CampaignVariable('app.domain', 'App domain', $this->app->domain),
            new CampaignVariable('app.frontend_url', 'App website', config('kanvas.app.frontend_url')),
            new CampaignVariable('content', 'The message; write it as {{ content|raw }}', inMessage: false),
            new CampaignVariable('signature', 'Whether to show the template\'s own sign-off', inMessage: false),
            new CampaignVariable(
                'user_signature',
                'The sender\'s signature, when there is one; write it as {{ user_signature|raw }}',
                inMessage: false
            ),
        ];
    }

    /**
     * @return list<CampaignVariable>
     */
    private function lead(): array
    {
        return [
            new CampaignVariable('lead.title', 'Lead title'),
            new CampaignVariable('lead.firstname', 'Lead first name', 'Ana'),
            new CampaignVariable('lead.lastname', 'Lead last name', 'Pérez'),
            new CampaignVariable('lead.email', 'Lead email', 'ana@example.com'),
            new CampaignVariable('lead.phone', 'Lead phone', '+13055550100'),
        ];
    }

    /**
     * @return list<CampaignVariable>
     */
    private function user(): array
    {
        $variables = [
            'recipient.firstname' => ['First name', 'Ana'],
            'recipient.lastname' => ['Last name', 'Pérez'],
            'recipient.email' => ['Email', 'ana@example.com'],
            'campaign.cta_url' => ['Button link', 'https://example.com/offer'],
            'campaign.cta_label' => ['Button text', 'See the offer'],
            'campaign.preheader' => ['Inbox preview text', null],
            'app.name' => ['App name', $this->app->name],
            'app.url' => ['App link', $this->app->url],
            CampaignContent::UNSUBSCRIBE_VARIABLE => ['Unsubscribe link (required)', null],
        ];

        return array_map(
            static fn (string $name, array $variable): CampaignVariable => new CampaignVariable(
                name: $name,
                label: $variable[0],
                example: $variable[1],
                inMessage: false
            ),
            array_keys($variables),
            $variables
        );
    }

    /**
     * Whether anyone in the company has it, the people outside the sample included.
     */
    public function hasCustomField(string $name): bool
    {
        return $this->peopleFields()->where('name', $name)->exists();
    }

    /**
     * @return list<CampaignVariable>
     */
    private function customFields(): array
    {
        $peopleIds = People::query()
            ->fromApp($this->app)
            ->fromCompany($this->company->getId())
            ->notDeleted()
            ->orderByDesc('id')
            ->limit(self::CUSTOM_FIELD_SAMPLE)
            ->pluck('id')
            // The column is text; numbers would keep the query off its index.
            ->map(static fn (mixed $id): string => (string) $id);

        return $this->peopleFields()
            ->whereIn('entity_id', $peopleIds)
            ->distinct()
            ->orderBy('name')
            ->pluck('name')
            ->reject(static fn (string $name): bool => str_contains($name, "'") || str_contains($name, '\\'))
            ->map(static fn (string $name): CampaignVariable => new CampaignVariable(
                CampaignVariable::nameOf(['people', 'custom_fields', $name]),
                Str::headline($name)
            ))
            ->values()
            ->all();
    }

    /**
     * @return Builder<AppsCustomFields>
     */
    private function peopleFields(): Builder
    {
        return AppsCustomFields::query()
            ->where('companies_id', $this->company->getId())
            ->where('model_name', People::class);
    }
}
