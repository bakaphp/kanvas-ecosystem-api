<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Reporting\LeadActivity;

use Baka\Contracts\AppInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Kanvas\Analytics\Reporting\Contracts\WindowedReportInterface;
use Kanvas\Analytics\Reporting\DataTransferObject\ReportColumn;
use Kanvas\Analytics\Reporting\Enums\ReportGrainEnum;
use Kanvas\Analytics\Reporting\Services\ReportSchemaService;
use Kanvas\Companies\Models\Companies;
use Override;

/**
 * One row per thing that happened on a lead, so the Sales AI Performance dashboard counts instead
 * of folding messages, leads, deliveries, events and handoffs from four databases on every request.
 *
 * Every lead-scoped number filters `is_test = 0`: a row whose lead is unknown, deleted or a test
 * carries no `is_test = 0`, so it drops out on that one predicate. The rep columns are the
 * exception. They follow the leaderboard's credit (`rep_id`), which does not go through the row's
 * lead.
 */
final class LeadActivityDefinition implements WindowedReportInterface
{
    public const string MODEL = 'lead_activity';

    /**
     * One company's rows. The tenant predicate is not optional: every app's companies share the table.
     */
    public static function query(AppInterface $app, Companies $company): Builder
    {
        $schema = new ReportSchemaService();

        return $schema->connection()
            ->table($schema->tableFor(new self(), $app->getId()))
            ->where(ReportSchemaService::TENANT_COLUMN, $company->getId());
    }

    #[Override]
    public function model(): string
    {
        return self::MODEL;
    }

    #[Override]
    public function label(): string
    {
        return 'Lead activity';
    }

    #[Override]
    public function grain(): ReportGrainEnum
    {
        return ReportGrainEnum::LEAD_ACTIVITY;
    }

    #[Override]
    public function primaryKey(): string
    {
        return 'activity_id';
    }

    /**
     * @return array<int, ReportColumn>
     */
    #[Override]
    public function columns(): array
    {
        return [
            ReportColumn::string('kind', 24, 'What happened: ' . implode(', ', array_column(
                LeadActivityKindEnum::cases(),
                'value'
            ))),
            new ReportColumn(
                name: 'occurred_at',
                type: 'datetime',
                label: 'When it happened, UTC',
                indexed: true,
            ),
            new ReportColumn(
                name: 'lead_id',
                type: 'bigint',
                label: 'The lead it belongs to; null when no lead of the company matches',
                indexed: true,
            ),
            ReportColumn::datetime('lead_created_at', 'When the lead was created, UTC'),
            new ReportColumn(name: 'people_id', type: 'bigint', label: 'The person'),
            ReportColumn::integer('owner_id', 'The lead owner (user id); 0 is unassigned'),
            ReportColumn::integer('source_id', 'The lead source; 0 is unassigned'),
            ReportColumn::boolean('is_test', 'The lead is a test lead'),
            ReportColumn::integer('rep_id', 'Message rows: the rep (user id) the message counts for'),
            ReportColumn::integer(
                'response_seconds',
                'customer_reply rows a rep answered: seconds the customer waited'
            ),
            ReportColumn::integer('response_rep_id', 'The rep (user id) who answered'),
            ReportColumn::string('channel', 16, 'Message rows: email or messaging'),
            ReportColumn::boolean('recorded', 'ai_message rows: the send has a delivery record'),
            ReportColumn::boolean('delivered', 'ai_message rows: delivered'),
            ReportColumn::boolean('opened', 'ai_message rows: opened or read'),
            ReportColumn::boolean('bounced', 'ai_message rows: bounced'),
            ReportColumn::boolean('failed', 'ai_message rows: the send failed'),
            ReportColumn::boolean(
                'during_hours',
                'Inside the company work hours when it happened; null with no schedule'
            ),
            ReportColumn::string('handoff_type', 64, 'handoff rows: human, service or compliance_internal'),
            ReportColumn::integer('handoff_sequence', 'handoff rows: 1 is the first notification of the lead'),
            ReportColumn::string('reason', 255, 'handoff rows: the reason code'),
            ReportColumn::text('summary', 'handoff rows: the summary sent with it'),
            ReportColumn::integer('assigned_users_id', 'handoff rows: who it was sent to'),
            ReportColumn::boolean('assisted_by_ai', 'lead_sold rows: the AI talked to the lead before the sale'),
        ];
    }

    #[Override]
    public function rowsFor(AppInterface $app, Companies $company, ?array $ids = null): iterable
    {
        $rows = new LeadActivityRows($app, $company);

        return $ids === null ? $rows->all() : $rows->only($ids);
    }

    #[Override]
    public function rowsSince(AppInterface $app, Companies $company, CarbonInterface $since): iterable
    {
        return new LeadActivityRows($app, $company)->since($since);
    }

    #[Override]
    public function companiesSince(AppInterface $app, CarbonInterface $since): array
    {
        return LeadActivityRows::companiesTouchedSince($app, $since);
    }

    /**
     * Nothing refreshes on a save: a message would queue a job per row. The table is filled by the
     * scheduled look-back only.
     */
    #[Override]
    public function invalidatedBy(): array
    {
        return [];
    }
}
