<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Users\Contracts\UserInterface;
use Illuminate\Support\Carbon;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\HumanResources\Meetings\Enums\MeetingSourceEnum;
use Kanvas\HumanResources\Meetings\Models\Meeting as MeetingModel;
use Kanvas\HumanResources\Meetings\Templates\Services\MeetingNoteTemplateService;
use Kanvas\Users\Models\UserCompanyApps;
use Spatie\LaravelData\Data;

class Meeting extends Data
{
    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly UserInterface $user,
        public readonly string $title,
        public readonly ?string $uuid = null,
        public readonly ?Carbon $startedAt = null,
        public readonly ?Carbon $endedAt = null,
        public readonly ?People $people = null,
        public readonly MeetingSourceEnum $source = MeetingSourceEnum::EXTENSION,
        public readonly ?string $template = null,
    ) {
        if ($startedAt !== null && $endedAt !== null && $endedAt->lt($startedAt)) {
            throw new ValidationException('A meeting cannot end before it starts');
        }
    }

    public static function fromMultiple(
        AppInterface $app,
        UserInterface $user,
        CompanyInterface $company,
        array $data,
    ): self {
        $company = self::companyOfBranch($data['branch_uuid'] ?? null, $user, $app) ?? $company;

        return new self(
            app: $app,
            company: $company,
            user: $user,
            title: (string) $data['title'],
            uuid: $data['uuid'] ?? null,
            startedAt: self::parseDate($data['started_at'] ?? null),
            endedAt: self::parseDate($data['ended_at'] ?? null),
            people: self::findPeople($data['people_id'] ?? null, $company, $app),
            source: MeetingSourceEnum::from((string) ($data['source'] ?? MeetingSourceEnum::EXTENSION->value)),
            template: new MeetingNoteTemplateService()->assertUsable($data['template'] ?? null, $app, $company),
        );
    }

    public static function forUpdate(MeetingModel $meeting, array $data): self
    {
        return new self(
            app: $meeting->app,
            company: $meeting->company,
            user: $meeting->user,
            title: (string) ($data['title'] ?? $meeting->title),
            uuid: $meeting->uuid,
            startedAt: array_key_exists('started_at', $data)
                ? self::parseDate($data['started_at'])
                : $meeting->started_at,
            endedAt: array_key_exists('ended_at', $data)
                ? self::parseDate($data['ended_at'])
                : $meeting->ended_at,
            people: array_key_exists('people_id', $data)
                ? self::findPeople($data['people_id'], $meeting->company, $meeting->app)
                : $meeting->people,
            source: $meeting->source,
            // Sent as null it goes back to the company's default; left out it keeps the one chosen.
            template: array_key_exists('template', $data)
                ? new MeetingNoteTemplateService()->assertUsable($data['template'], $meeting->app, $meeting->company)
                : $meeting->template,
        );
    }

    /**
     * A branch the request names is where the meeting goes, or the request fails. The location header
     * is not enough for that: a branch it cannot use is dropped without a word and the meeting would
     * land in the person's default company.
     */
    protected static function companyOfBranch(mixed $uuid, UserInterface $user, AppInterface $app): ?CompanyInterface
    {
        if ($uuid === null) {
            return null;
        }

        $branch = CompaniesBranches::query()->where('uuid', (string) $uuid)->where('is_deleted', 0)->first();

        $company = $branch?->company;
        $isOfApp = $company !== null && UserCompanyApps::query()
            ->where('companies_id', $company->getId())
            ->where('apps_id', $app->getId())
            ->where('is_deleted', 0)
            ->exists();

        return $isOfApp && LocationContext::canActIn($user, $company)
            ? $company
            : throw new ValidationException('This branch cannot be used for the meeting');
    }

    /**
     * Scoped to the meeting's own company and app: an id from another tenant resolves to nothing.
     */
    protected static function findPeople(mixed $id, CompanyInterface $company, AppInterface $app): ?People
    {
        if ($id === null) {
            return null;
        }

        // By company id: given the model, an app key with no branch widens the lookup to every company.
        $people = People::query()
            ->fromApp($app)
            ->fromCompany($company->getId())
            ->notDeleted()
            ->find((int) $id);

        return $people ?? throw new ValidationException('No person found with ID ' . $id);
    }

    protected static function parseDate(mixed $value): ?Carbon
    {
        return $value !== null ? Carbon::parse($value) : null;
    }
}
