<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\DataTransferObject;

use Baka\Support\DateHelper;
use Baka\Support\Str;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Users\Models\Users;
use Spatie\LaravelData\Data;

/**
 * A campaign as asked for, before anyone is checked: the agent tools and the GraphQL mutations both
 * build one and hand it to ResolveCampaignAudienceAction / LaunchCampaignAction.
 */
class CampaignDraft extends Data
{
    /**
     * @param list<int> $leadIds
     * @param array<int, array{attachment_urls: list<string>, variables: array<string, mixed>}> $people  keyed by people id
     * @param list<string> $attachmentUrls  shared by every recipient
     * @param list<int> $fileIds  uploaded files paired to people by $matchField
     * @param bool $requiresOwnFiles  people added to a campaign that paired files to people bring their own
     */
    public function __construct(
        public readonly Apps $app,
        public readonly Companies $company,
        public readonly Users $user,
        public readonly string $message,
        public readonly string $channel = 'email',
        public readonly ?string $subject = null,
        public readonly ?string $templateName = null,
        public readonly array $attachmentUrls = [],
        public readonly bool $important = false,
        public readonly ?Carbon $scheduledAt = null,
        public readonly ?Agent $agent = null,
        public readonly array $leadIds = [],
        public readonly array $people = [],
        public readonly array $fileIds = [],
        public readonly ?string $matchField = null,
        public readonly bool $requiresOwnFiles = false,
    ) {
    }

    public function isForLeads(): bool
    {
        return $this->leadIds !== [];
    }

    /**
     * @param array<string, mixed> $input  LeadCampaignInput
     */
    public static function fromMultiple(
        Apps $app,
        Users $user,
        Companies $company,
        array $input,
    ): self {
        /** @var Agent|null $agent */
        $agent = isset($input['agent_id'])
            ? Agent::getByIdFromCompanyApp((int) $input['agent_id'], $company, $app)
            : null;
        // A bound app key widens fromCompany() to the whole app; a campaign never speaks as another company's agent.
        if ($agent !== null && $agent->companies_id !== $company->getId()) {
            throw new ValidationException('That agent does not belong to this company.');
        }

        return new self(
            app: $app,
            company: $company,
            user: $user,
            message: trim((string) ($input['message'] ?? '')),
            channel: strtolower(trim((string) ($input['channel'] ?? 'email'))),
            subject: Str::trimToNull($input['subject'] ?? null),
            templateName: Str::trimToNull($input['template_name'] ?? null),
            attachmentUrls: self::urls($input['attachment_urls'] ?? []),
            important: (bool) ($input['important'] ?? false),
            scheduledAt: self::scheduledAt($input['scheduled_at'] ?? null),
            agent: $agent,
            leadIds: self::ids($input['lead_ids'] ?? []),
            people: self::peopleFromInput($input),
            fileIds: self::ids($input['attachment_filesystem_ids'] ?? []),
            matchField: Str::trimToNull($input['attachment_match_field'] ?? null),
        );
    }

    /**
     * The people to append to a campaign that is still scheduled, checked the way the campaign's own
     * recipients were.
     *
     * @param array<int, array{attachment_urls: list<string>, variables: array<string, mixed>}> $people
     */
    public static function forAddingTo(Campaign $campaign, array $people): self
    {
        return new self(
            app: $campaign->app,
            company: $campaign->company,
            user: $campaign->user,
            message: $campaign->message,
            channel: $campaign->channel,
            subject: $campaign->subject,
            templateName: $campaign->template_name,
            people: $people,
            requiresOwnFiles: ($campaign->criteria['attachment_match_field'] ?? null) !== null,
        );
    }

    /**
     * A stored campaign as its job sends it, with the user and agent it goes out as already looked up.
     */
    public static function forSending(Campaign $campaign, Users $user, ?Agent $agent): self
    {
        return new self(
            app: $campaign->app,
            company: $campaign->company,
            user: $user,
            message: $campaign->message,
            channel: $campaign->channel,
            subject: $campaign->subject,
            templateName: $campaign->template_name,
            attachmentUrls: $campaign->attachment_urls ?? [],
            important: (bool) $campaign->is_important,
            agent: $agent,
        );
    }

    /**
     * `people_ids` (everyone the same) and `people` (each with their own values and files) from a
     * GraphQL input; a person in both takes the `people` row.
     *
     * @param array<string, mixed> $input
     * @return array<int, array{attachment_urls: list<string>, variables: array<string, mixed>}>
     */
    public static function peopleFromInput(array $input): array
    {
        $people = [];
        foreach (self::ids($input['people_ids'] ?? []) as $peopleId) {
            $people[$peopleId] = self::recipient($peopleId);
        }
        foreach ($input['people'] ?? [] as $row) {
            $peopleId = (int) ($row['people_id'] ?? 0);
            if ($peopleId > 0) {
                $people[$peopleId] = self::recipient(
                    $peopleId,
                    $row['variables'] ?? null,
                    $row['attachment_urls'] ?? [],
                );
            }
        }

        return $people;
    }

    /**
     * @param array<int, mixed> $ids
     * @return list<int>
     */
    public static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0,
        )));
    }

    /**
     * Web addresses only. The mailer attaches any other string as a path on this server, so a
     * `/etc/passwd` here would be emailed out; an http(s) URL goes through the SSRF guard when fetched.
     *
     * @param array<array-key, mixed> $urls
     * @return list<string>
     */
    public static function urls(array $urls): array
    {
        $clean = [];
        foreach ($urls as $url) {
            $url = Str::trimmedStringOrNull($url);
            if ($url === null) {
                continue;
            }
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (! in_array($scheme, ['http', 'https'], true) || parse_url($url, PHP_URL_HOST) === null) {
                throw new ValidationException("Attachments must be http(s) links; \"{$url}\" is not one. Nothing was sent.");
            }
            $clean[] = $url;
        }

        return array_values(array_unique($clean));
    }

    /**
     * One person's own template values and files. Variables arrive as a JSON object string from the
     * agent and as an object from GraphQL; a list is refused because its keys can't be template names.
     *
     * @param mixed $attachmentUrls  a list, or a comma-separated string from the agent
     * @return array{attachment_urls: list<string>, variables: array<string, mixed>}
     */
    public static function recipient(int $peopleId, mixed $variables = null, mixed $attachmentUrls = []): array
    {
        $attachmentUrls ??= [];
        if (! is_string($attachmentUrls) && ! is_array($attachmentUrls)) {
            throw new ValidationException(
                "attachment_urls for person {$peopleId} must be a list of links or a comma-separated string. Nothing was sent."
            );
        }

        $blank = $variables === null || (is_string($variables) && trim($variables) === '');
        $decoded = $blank ? [] : Str::jsonToArray($variables);
        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new ValidationException(
                "variables for person {$peopleId} must be an object of template values, such as {\"Saludo\":\"Hola\"}. Nothing was sent."
            );
        }

        return [
            'attachment_urls' => self::urls(
                is_string($attachmentUrls) ? explode(',', $attachmentUrls) : $attachmentUrls,
            ),
            'variables' => $decoded,
        ];
    }

    public static function scheduledAt(mixed $value): ?Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (Str::trimmedStringOrNull($value) === null) {
            return null;
        }

        return DateHelper::tryParseCarbon($value)
            ?? throw new ValidationException('Could not understand the send time. Use a date-time like "2026-08-10 09:00".');
    }
}
