<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignAudience;
use Kanvas\Guild\Campaigns\DataTransferObject\CampaignDraft;
use Kanvas\Guild\Campaigns\Exceptions\CampaignTemplateNotFoundException;
use Kanvas\Guild\Campaigns\Services\CampaignAttachmentMatcherService;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\BatchRecipientResolverService;
use Kanvas\Templates\Repositories\TemplatesRepository;

/**
 * Checks a campaign draft and works out who would get it, writing nothing. Every front (the agent
 * tools, the GraphQL preview, test send and launch) goes through here, so an id list from a stale UI
 * or a model is never trusted: opted-out, do-not-contact, undeliverable and duplicate recipients are
 * dropped whatever was passed.
 *
 * Lookups pass the company id, not the model: with an app key bound and no branch, fromCompany() on a
 * model widens to every company of the app.
 */
class ResolveCampaignAudienceAction
{
    public const int MAX_RECIPIENTS = 5000;

    private const int FIRST_RECIPIENT_CHUNK = 50;

    /** @var Collection<int, Filesystem>|null */
    private ?Collection $files = null;

    public function __construct(
        private readonly CampaignDraft $draft,
        private readonly BatchRecipientResolverService $resolver = new BatchRecipientResolverService(),
    ) {
    }

    public function execute(): CampaignAudience
    {
        $this->validate();

        return $this->draft->isForLeads()
            ? $this->leads($this->draft->leadIds)
            : $this->people(array_keys($this->draft->people));
    }

    /**
     * Only as much of the audience as it takes to find its first eligible recipient, who is the one
     * execute() puts first. Null when nobody can be reached.
     */
    public function first(): ?CampaignAudience
    {
        $this->validate();

        $isForLeads = $this->draft->isForLeads();
        $ids = $isForLeads ? $this->draft->leadIds : array_keys($this->draft->people);
        sort($ids);
        $checkedPeople = [];

        foreach (array_chunk($ids, self::FIRST_RECIPIENT_CHUNK) as $chunk) {
            $audience = $isForLeads ? $this->leads($chunk, $checkedPeople) : $this->people($chunk);
            if (! $audience->isEmpty()) {
                return $audience;
            }

            $checkedPeople = [
                ...$checkedPeople,
                ...array_filter(array_map(intval(...), array_column($audience->excluded, 'people_id'))),
            ];
        }

        return null;
    }

    private function validate(): void
    {
        $draft = $this->draft;

        if ($draft->message === '') {
            throw new ValidationException('A message body is required.');
        }
        if (! in_array($draft->channel, ['email', 'sms'], true)) {
            throw new ValidationException('Invalid channel. Use "email" or "sms".');
        }
        $hasPeople = $draft->people !== [];
        if ($draft->isForLeads() === $hasPeople) {
            throw new ValidationException('Pick the recipients as leads or as people, one of the two.');
        }

        $count = $draft->isForLeads() ? count($draft->leadIds) : count($draft->people);
        if ($count > self::MAX_RECIPIENTS) {
            throw new ValidationException('Too many recipients in one campaign (max ' . self::MAX_RECIPIENTS . '). Narrow the list.');
        }
        if ($draft->scheduledAt?->isPast()) {
            throw new ValidationException('The send time must be in the future.');
        }

        if (! $draft->isForLeads() && $draft->channel !== 'email') {
            throw new ValidationException('A campaign to people is email only; SMS goes to leads.');
        }
        if ($draft->isForLeads() && ($draft->attachmentUrls !== [] || $draft->fileIds !== [])) {
            throw new ValidationException('Attachments go out on campaigns to people; a campaign to leads sends the message only.');
        }
        if ($draft->fileIds !== [] && $draft->matchField === null) {
            throw new ValidationException('Name the person field the file names match (attachment_match_field) to pair uploaded files to people.');
        }

        if ($draft->templateName === null) {
            return;
        }
        if ($draft->channel !== 'email') {
            throw new ValidationException('A template is for email; an SMS sends the message as written.');
        }

        try {
            TemplatesRepository::getByName($draft->templateName, $draft->app, $draft->company);
        } catch (ModelNotFoundException) {
            throw new CampaignTemplateNotFoundException("No template named \"{$draft->templateName}\" exists for this company.");
        }
    }

    /**
     * @param list<int> $leadIds
     * @param list<int> $checkedPeople  people an earlier lead already ruled out; their later leads are duplicates
     */
    private function leads(array $leadIds, array $checkedPeople = []): CampaignAudience
    {
        $leads = Lead::query()
            ->fromApp($this->draft->app)
            ->fromCompany($this->draft->company->getId())
            ->notDeleted()
            ->whereIn('id', $leadIds)
            ->when($checkedPeople !== [], fn (Builder $query) => $query->whereNotIn('people_id', $checkedPeople))
            ->orderBy('id')
            ->with(['people', 'owner', 'stage'])
            ->get()
            ->keyBy('id');

        $resolved = $this->resolver->resolve($leads->values(), $this->draft->channel);

        return new CampaignAudience(
            eligible: $resolved['eligible'],
            excluded: [
                ...$resolved['excluded'],
                ...$this->notFound($leadIds, $leads->keys()->all(), 'lead_id'),
            ],
            unmatchedFiles: [],
            candidates: $leads,
        );
    }

    /**
     * @param list<int> $peopleIds
     */
    private function people(array $peopleIds): CampaignAudience
    {
        $people = People::query()
            ->fromApp($this->draft->app)
            ->fromCompany($this->draft->company->getId())
            ->notDeleted()
            ->whereIn('id', $peopleIds)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $resolved = $this->resolver->resolvePeople($people->values(), 'email');
        $eligible = $resolved['eligible'];
        $excluded = [...$resolved['excluded'], ...$this->notFound($peopleIds, $people->keys()->all(), 'people_id')];
        $unmatchedFiles = [];
        $extras = $this->draft->people;

        if ($this->draft->fileIds !== []) {
            $eligibleIds = array_map(static fn (array $row): int => (int) $row['people_id'], $eligible);
            $match = new CampaignAttachmentMatcherService()->match(
                $people->only($eligibleIds)->values(),
                $this->files(),
                (string) $this->draft->matchField,
            );
            $unmatchedFiles = $match['unmatched_files'];

            $kept = [];
            foreach ($eligible as $row) {
                $peopleId = (int) $row['people_id'];
                if (! isset($match['matched'][$peopleId])) {
                    $excluded[] = [...$row, 'compliance_status' => 'missing_attachment'];

                    continue;
                }
                $extras[$peopleId]['attachment_urls'] = [
                    ...$extras[$peopleId]['attachment_urls'],
                    ...$match['matched'][$peopleId],
                ];
                $kept[] = $row;
            }
            $eligible = $kept;
        }

        if ($this->draft->requiresOwnFiles) {
            $kept = [];
            foreach ($eligible as $row) {
                if ($extras[(int) $row['people_id']]['attachment_urls'] === []) {
                    $excluded[] = [...$row, 'compliance_status' => 'missing_attachment'];

                    continue;
                }
                $kept[] = $row;
            }
            $eligible = $kept;
        }

        return new CampaignAudience(
            eligible: array_map(
                static fn (array $row): array => [...$row, ...$extras[(int) $row['people_id']]],
                $eligible,
            ),
            excluded: $excluded,
            unmatchedFiles: $unmatchedFiles,
            candidates: $people,
        );
    }

    /**
     * Ids that are not this company's, or deleted: reported, so a selection that shrank says so.
     *
     * @param list<int> $asked
     * @param array<int, int> $found
     * @return list<array<string, mixed>>
     */
    private function notFound(array $asked, array $found, string $key): array
    {
        return array_map(
            static fn (int $id): array => [
                'lead_id' => null,
                'people_id' => null,
                'name' => null,
                $key => $id,
                'compliance_status' => 'not_found',
            ],
            array_values(array_diff($asked, $found)),
        );
    }

    /**
     * @return Collection<int, Filesystem>
     */
    private function files(): Collection
    {
        return $this->files ??= Filesystem::query()
            ->fromApp($this->draft->app)
            ->fromCompany($this->draft->company->getId())
            ->notDeleted()
            ->whereIn('id', $this->draft->fileIds)
            ->get();
    }
}
