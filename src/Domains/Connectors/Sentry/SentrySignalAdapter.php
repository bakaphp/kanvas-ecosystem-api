<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Sentry;

use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Kanvas\Connectors\Sentry\Enums\ConfigurationEnum;
use Kanvas\Connectors\Sentry\Enums\IssueLevelEnum;
use Kanvas\NervousSystem\Orchestrator\Signals\Contracts\SignalSourceAdapter;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Override;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Sentry Internal Integration `issue` webhook → InboundSignal. Only a new issue (`created`) or one that
 * came back (`unresolved` as a regression or an escalation) becomes work; every other delivery parses to
 * an empty signal, which the orchestrator ignores.
 *
 * The gates (dedupe, daily cap) run here because parse() is the one place that sees both the company and
 * the payload. They are claimed before routing, so a routing failure after the claim does not signal the
 * issue again on retry: losing one report beats waking the PM twice for it.
 */
final class SentrySignalAdapter implements SignalSourceAdapter
{
    public const string SIGNATURE_HEADER = 'sentry-hook-signature';

    public const int DEFAULT_DAILY_CAP = 20;

    /** Sentry sends `created` once per issue; a week covers redeliveries without muting a later regression. */
    private const int DEDUPE_TTL_SECONDS = 7 * 86400;

    /** `unresolved` also fires when a person reopens or unarchives an issue by hand: that is not new work. */
    private const array REGRESSION_SUBSTATUSES = ['regressed', 'escalating'];

    #[Override]
    public function parse(array $payload, ?CompanyInterface $company = null): InboundSignal
    {
        $issue = is_array($payload['data']['issue'] ?? null) ? $payload['data']['issue'] : [];
        $id = $issue['id'] ?? null;
        $issueId = is_string($id) || is_int($id) ? (string) $id : '';
        $action = $payload['action'] ?? null;

        if ($company === null || ! preg_match('/^[1-9][0-9]{0,19}$/D', $issueId) || ! is_string($action)) {
            return $this->empty('');
        }

        if (! $this->isNewWork($action, $issue)) {
            return $this->empty($issueId);
        }

        // Retries share the occurrence time; a later regression of the same issue is new work.
        $occurrence = $action === 'unresolved' ? $this->text($issue, 'lastSeen') : null;
        $key = "sentry:issue:{$company->getId()}:{$issueId}:{$action}";
        if ($occurrence !== null) {
            $key .= ':' . hash('sha256', $occurrence);
        }

        $skip = $this->skipReason($company, $key, IssueLevelEnum::fromIssue($issue['level'] ?? null));
        if ($skip !== null) {
            Log::info('Sentry issue not signalled', [
                'company_id' => $company->getId(),
                'issue_id' => $issueId,
                'action' => $action,
                'reason' => $skip,
            ]);

            return $this->empty($issueId);
        }

        return $this->signal($issueId, $action, $issue);
    }

    /**
     * HMAC-SHA256 hex of the raw body keyed with the Client Secret. `Sentry-Hook-Timestamp` is not part
     * of the signed bytes, so checking its age would not stop a replay; the dedupe does.
     */
    #[Override]
    public function authenticate(Request $request, CompanyInterface $company): bool
    {
        $secret = $this->clientSecret($company);
        $signatures = $request->headers->all(self::SIGNATURE_HEADER);

        // The receiver persists input(), which merges unsigned query parameters into the body.
        if ($secret === null || count($signatures) !== 1 || ! $request->isJson() || $request->query->count() > 0) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $request->getContent(), $secret), (string) $signatures[0]);
    }

    #[Override]
    public function claims(HeaderBag $headers): bool
    {
        return $headers->has(self::SIGNATURE_HEADER) || $headers->has('sentry-hook-resource');
    }

    #[Override]
    public function isSigned(CompanyInterface $company): bool
    {
        return $this->clientSecret($company) !== null;
    }

    /**
     * @param array<string, mixed> $issue
     */
    private function isNewWork(string $action, array $issue): bool
    {
        $substatus = $issue['substatus'] ?? null;

        return match ($action) {
            'created' => true,
            'unresolved' => $substatus === null || in_array($substatus, self::REGRESSION_SUBSTATUSES, true),
            default => false,
        };
    }

    private function skipReason(CompanyInterface $company, string $dedupeKey, IssueLevelEnum $level): ?string
    {
        $minimum = IssueLevelEnum::fromIssue($company->get(ConfigurationEnum::MIN_LEVEL->value));

        if (! $level->isAtLeast($minimum)) {
            return "level {$level->value} is below {$minimum->value}";
        }

        $cap = $this->dailyCap($company);
        if ($cap === 0) {
            return 'daily cap reached';
        }

        if (! Cache::add($dedupeKey, true, self::DEDUPE_TTL_SECONDS)) {
            return 'already signalled';
        }

        $accepted = false;

        try {
            $capKey = "sentry:signals:{$company->getId()}:" . Carbon::now('UTC')->toDateString();
            Cache::add($capKey, 0, 2 * 86400);
            $count = Cache::increment($capKey);
            if ($count === false) {
                return 'daily counter unavailable';
            }
            if ($count > $cap) {
                Cache::decrement($capKey);

                return 'daily cap reached';
            }
            $accepted = true;
        } finally {
            if (! $accepted) {
                Cache::forget($dedupeKey);
            }
        }

        return null;
    }

    private function dailyCap(CompanyInterface $company): int
    {
        $cap = $company->get(ConfigurationEnum::DAILY_SIGNAL_CAP->value);

        return is_numeric($cap) ? max(0, (int) $cap) : self::DEFAULT_DAILY_CAP;
    }

    private function clientSecret(CompanyInterface $company): ?string
    {
        $secret = $company->get(ConfigurationEnum::CLIENT_SECRET->value);

        return is_string($secret) ? Str::trimToNull($secret) : null;
    }

    /**
     * @param array<string, mixed> $issue
     */
    private function signal(string $issueId, string $action, array $issue): InboundSignal
    {
        $shortId = $this->text($issue, 'shortId');
        $title = $this->text($issue, 'title') ?? 'Untitled Sentry issue';
        $project = is_array($issue['project'] ?? null) ? $issue['project'] : [];
        $projectName = $this->text($project, 'slug') ?? $this->text($project, 'name');
        $link = $this->text($issue, 'permalink') ?? $this->text($issue, 'web_url');
        $metadata = is_array($issue['metadata'] ?? null) ? $issue['metadata'] : [];
        $regression = $action === 'unresolved';

        $lines = array_filter([
            sprintf(
                '%s in Sentry%s: %s',
                $regression ? 'Regression' : 'New issue',
                $shortId !== null ? " ({$shortId})" : '',
                $title
            ),
            $this->line('Issue ID', $issueId),
            $this->line('Project', $projectName),
            $this->line('Level', $this->text($issue, 'level')),
            $this->line('Culprit', $this->text($issue, 'culprit')),
            $this->line('Error', $this->errorLine($metadata)),
            $this->line('Platform', $this->text($issue, 'platform')),
            $this->line('Events', $this->text($issue, 'count')),
            $this->line('Users affected', $this->text($issue, 'userCount')),
            $this->line('First seen', $this->text($issue, 'firstSeen')),
            $this->line('Last seen', $this->text($issue, 'lastSeen')),
            $this->line('Status', $this->text($issue, 'substatus')),
            $this->line('Link', $link),
        ]);

        return new InboundSignal(
            source: SignalSourceEnum::SENTRY,
            kind: ProjectIngestTypeEnum::ERROR_REPORT,
            externalId: $issueId,
            title: $shortId !== null ? "{$shortId}: {$title}" : $title,
            content: implode("\n", $lines),
            occurredAt: $this->text($issue, $regression ? 'lastSeen' : 'firstSeen'),
            actors: [],
            metadata: [
                'event_type' => $action,
                'report_url' => (string) $link,
                'sentry_issue_id' => $issueId,
                'sentry_short_id' => $shortId,
                'sentry_project' => $projectName,
                'level' => $this->text($issue, 'level'),
            ],
        );
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function errorLine(array $metadata): ?string
    {
        $type = $this->text($metadata, 'type');
        $value = $this->text($metadata, 'value');

        return match (true) {
            $type !== null && $value !== null => "{$type}: {$value}",
            default => $type ?? $value,
        };
    }

    private function line(string $label, ?string $value): ?string
    {
        return $value !== null ? "{$label}: {$value}" : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) ? Str::trimToNull((string) $value) : null;
    }

    private function empty(string $issueId): InboundSignal
    {
        return new InboundSignal(
            source: SignalSourceEnum::SENTRY,
            kind: ProjectIngestTypeEnum::ERROR_REPORT,
            externalId: $issueId,
            title: 'Untitled Sentry issue',
            content: '',
            occurredAt: null,
            actors: [],
        );
    }
}
