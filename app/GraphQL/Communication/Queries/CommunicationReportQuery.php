<?php

declare(strict_types=1);

namespace App\GraphQL\Communication\Queries;

use App\GraphQL\Communication\Presenters\CommunicationPresenter;
use App\GraphQL\Concerns\ResolvesActingContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Enums\AnalyticsBucketEnum;
use Kanvas\Communication\Messages\Enums\DeliveryOutcomeEnum;
use Kanvas\Communication\Messages\Enums\DeliveryStatusEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Messages\Models\Request;
use Kanvas\Communication\Reports\Actions\BuildCommunicationStatsAction;
use Kanvas\Communication\Reports\DataTransferObject\ReportFilter;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;

class CommunicationReportQuery
{
    use ResolvesActingContext;

    public function deliveries(mixed $root, array $args): LengthAwarePaginator
    {
        $ctx = $this->actingContext();
        $timezone = AnalyticsRequest::timezoneFor($args, $ctx->company);

        $paginator = Delivery::query()
            ->fromApp($ctx->app)
            ->fromCompany($ctx->company)
            ->notDeleted()
            ->matchingReport(ReportFilter::fromArgs($args))
            ->when(
                isset($args['outcome']),
                fn (Builder $query) => $this->withOutcome($query, (string) $args['outcome'])
            )
            ->when(
                isset($args['from']),
                fn (Builder $query) => $query
                    ->where('created_at', '>=', Date::parse((string) $args['from'], $timezone)->startOfDay()->utc())
            )
            ->when(
                isset($args['to']),
                fn (Builder $query) => $query
                    ->where('created_at', '<=', Date::parse((string) $args['to'], $timezone)->endOfDay()->utc())
            )
            ->with([
                'connection.channelDefaults',
                'events' => fn ($events) => $events->orderBy('id'),
                'request.people',
                'request.lead',
                'request.campaign',
                'request.user',
            ])
            ->orderByDesc('id')
            ->paginate(perPage: (int) ($args['first'] ?? 25), page: (int) ($args['page'] ?? 1));

        return $paginator->through(fn (Delivery $delivery): array => CommunicationPresenter::delivery($delivery));
    }

    public function stats(mixed $root, array $args): array
    {
        $ctx = $this->actingContext();

        return new BuildCommunicationStatsAction(
            app: $ctx->app,
            company: $ctx->company,
            request: AnalyticsRequest::fromGraphQL($args, $ctx->company),
            filter: ReportFilter::fromArgs($args),
            comparePrevious: (bool) ($args['compare_previous'] ?? true),
        )->execute();
    }

    /**
     * A campaign's whole life, from the moment it was made until now. The range is built here, not
     * from a date: a date is read on the company's clock, and `created_at` is UTC.
     */
    public function campaign(Campaign $campaign): array
    {
        return new BuildCommunicationStatsAction(
            app: $campaign->app,
            company: $campaign->company,
            request: new AnalyticsRequest(
                from: $campaign->created_at->copy(),
                to: Date::now(),
                bucket: AnalyticsBucketEnum::MONTH,
                timezone: AnalyticsRequest::timezoneFor([], $campaign->company),
            ),
            filter: new ReportFilter(campaignId: $campaign->getId()),
            comparePrevious: false,
        )->execute();
    }

    /**
     * The latest attempt for the slot: a retried send is a new delivery for the same recipient.
     */
    public function campaignRecipientDelivery(CampaignRecipient $recipient): ?array
    {
        $delivery = Delivery::query()
            ->fromApp($recipient->apps_id)
            ->fromCompany($recipient->companies_id)
            ->notDeleted()
            ->whereIn(
                'request_id',
                Request::query()
                    ->select('id')
                    ->where('campaign_recipient_id', $recipient->getId())
            )
            ->with(['connection.channelDefaults', 'events' => fn ($events) => $events->orderBy('id')])
            ->orderByDesc('id')
            ->first();

        return $delivery !== null ? CommunicationPresenter::delivery($delivery) : null;
    }

    private function withOutcome(Builder $query, string $outcome): Builder
    {
        if ($outcome === 'sent') {
            return $query->whereNotNull('accepted_at');
        }

        $status = DeliveryStatusEnum::tryFrom($outcome);

        if (in_array($status, [DeliveryStatusEnum::FAILED, DeliveryStatusEnum::SKIPPED], true)) {
            return $query->where('status', $status->value);
        }

        $reached = DeliveryOutcomeEnum::tryFrom($outcome)
            ?? throw new ValidationException('Unknown outcome ' . $outcome . '.');

        return $query->whereNotNull($reached->column());
    }
}
