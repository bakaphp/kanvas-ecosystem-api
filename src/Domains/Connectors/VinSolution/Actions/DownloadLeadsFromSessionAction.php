<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Exceptions\SessionExpiredException;
use Kanvas\Connectors\VinSolution\Leads\DeskLogClient;
use Kanvas\Connectors\VinSolution\Session\SessionTokenService;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Throwable;

/**
 * The dealer's leads from its Desk Log, for when the API is paused. A lead is only read again when its
 * row changed.
 */
class DownloadLeadsFromSessionAction
{
    private const int ACTIVE = 1;
    private const int FINGERPRINT_DAYS = 3;

    // The first run and the one after an outage find leads hours old; those get no first message.
    private const int CONVERSATION_MINUTES = 60;

    public function __construct(
        protected readonly Apps $app,
        protected readonly Companies $company,
        protected readonly Users $user,
        protected readonly DeskLogClient $client = new DeskLogClient(),
        protected readonly ?SessionTokenService $session = null,
    ) {
    }

    /**
     * @param int $days days before today to read too. Before yesterday, a lead we have is only read
     *                  again when its status differs from ours.
     * @return array{created: int, updated: int, skipped: int, failed: int}
     */
    public function execute(bool $startConversation, int $days = 1): array
    {
        $cookies = ($this->session ?? new SessionTokenService($this->app, $this->company))->cookies();
        $dealerId = (int) $this->company->get(ConfigurationEnum::COMPANY->value);
        $today = Carbon::now($this->company->getTimezoneOrUtc());
        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];

        for ($ago = 0; $ago <= $days; $ago++) {
            foreach ($this->client->entries($cookies, $dealerId, $today->copy()->subDays($ago)) as $row) {
                try {
                    $outcome = $this->import($row, $startConversation, isRecent: $ago <= 1);
                } catch (SessionExpiredException $e) {
                    throw $e;
                } catch (Throwable $e) {
                    report($e);
                    $counts['failed']++;
                    // One that always fails is tried again in an hour, not on every run.
                    Cache::put($this->fingerprintKey($row), $this->fingerprint($row), now()->addHour());

                    continue;
                }

                $counts[match ($outcome) {
                    ImportOutcomeEnum::CREATED => 'created',
                    ImportOutcomeEnum::UPDATED => 'updated',
                    default => 'skipped',
                }]++;
            }
        }

        return $counts;
    }

    private function import(array $row, bool $startConversation, bool $isRecent): ImportOutcomeEnum
    {
        $vinLeadId = (int) ($row['autoLeadId'] ?? 0);

        if ($vinLeadId <= 0) {
            return ImportOutcomeEnum::SKIPPED;
        }

        $fingerprintKey = $this->fingerprintKey($row);
        $fingerprint = $this->fingerprint($row);

        if (Cache::get($fingerprintKey) === $fingerprint) {
            return ImportOutcomeEnum::SKIPPED;
        }

        $outcome = ImportOutcomeEnum::SKIPPED;

        if ($this->needsReading($row, $vinLeadId, $isRecent)) {
            $createdAt = $this->createdAt($row);
            $outcome = $this->importAction()->execute(
                [
                    'leadId' => $vinLeadId,
                    // "Internet Lead", "Service Leads": the list row of the API says "Internet", "Service".
                    'leadType' => preg_replace('/\s+leads?$/i', '', trim((string) ($row['leadTypeName'] ?? ''))),
                    'createdUtc' => $createdAt?->toIso8601ZuluString() ?? '',
                ],
                startConversation: $startConversation
                    && $this->isActive($row)
                    && $createdAt !== null
                    && $createdAt->diffInMinutes(Carbon::now()) <= self::CONVERSATION_MINUTES,
                markDownloaded: true
            );
        }

        Cache::put($fingerprintKey, $fingerprint, now()->addDays(self::FINGERPRINT_DAYS));

        return $outcome;
    }

    /**
     * Like the API download, a lead that is already closed is not brought in.
     */
    private function needsReading(array $row, int $vinLeadId, bool $isRecent): bool
    {
        /** @var Lead|null $lead */
        $lead = Lead::getByCustomFieldTransactionSafe(CustomFieldEnum::LEADS->value, $vinLeadId, $this->company);

        if ($lead === null) {
            return $this->isActive($row);
        }

        return $isRecent
            || strcasecmp((string) $lead->statusName(), (string) ($row['leadStatusTypeName'] ?? '')) !== 0;
    }

    private function isActive(array $row): bool
    {
        return (int) ($row['leadStatusTypeId'] ?? 0) === self::ACTIVE;
    }

    private function createdAt(array $row): ?Carbon
    {
        return empty($row['createdLocal'])
            ? null
            : Carbon::parse((string) $row['createdLocal'], $this->company->getTimezoneOrUtc())->utc();
    }

    private function fingerprintKey(array $row): string
    {
        return "vinsolution-desk-log:{$this->company->getId()}:" . (int) ($row['autoLeadId'] ?? 0);
    }

    private function fingerprint(array $row): string
    {
        return sha1((string) json_encode(array_intersect_key($row, array_flip([
            'globalCustomerId',
            'fullName',
            'leadTypeId',
            'leadStatusTypeId',
            'leadStatusName',
            'leadSourceName',
            'salesRepDisplay',
            'salesRepFirstName',
            'salesRepLastName',
            'firstAttemptedContactLocal',
            'vehicle',
            'tradeVehicle',
        ]))));
    }

    protected function importAction(): ImportLeadAction
    {
        return new ImportLeadAction($this->app, $this->company, $this->user);
    }
}
