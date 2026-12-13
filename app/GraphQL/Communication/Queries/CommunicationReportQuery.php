<?php

declare(strict_types=1);

namespace App\GraphQL\Communication\Queries;

use App\GraphQL\Communication\Loaders\CampaignRecipientDeliveryLoader;
use App\GraphQL\Communication\Presenters\CommunicationPresenter;
use App\GraphQL\Concerns\ActingContext;
use App\GraphQL\Concerns\ResolvesActingContext;
use GraphQL\Deferred;
use GraphQL\Type\Definition\ResolveInfo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Kanvas\Analytics\DataTransferObject\AnalyticsRequest;
use Kanvas\Analytics\Enums\AnalyticsBucketEnum;
use Kanvas\Communication\Messages\Models\Delivery;
use Kanvas\Communication\Reports\Actions\BuildCommunicationStatsAction;
use Kanvas\Communication\Reports\DataTransferObject\ReportFilter;
use Kanvas\Communication\Reports\Models\DailyStat;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Leads\Enums\LeadFilterEnum;
use Nuwave\Lighthouse\Execution\BatchLoader\BatchLoaderRegistry;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

class CommunicationReportQuery
{
    use ResolvesActingContext;

    public function deliveries(mixed $root, array $args): LengthAwarePaginator
    {
        $ctx = $this->actingContext();
        $timezone = AnalyticsRequest::timezoneFor($args, $ctx->company);

        // Newest first by `created_at`, so the tenant index is read backwards instead of every row sorted.
        $paginator = Delivery::query()
            ->fromApp($ctx->app)
            // The id, not the model: a model under an app key with no branch widens to every company.
            ->fromCompany($ctx->company->getId())
            ->notDeleted()
            ->matchingReport($this->visibleTo($ctx, ReportFilter::fromArgs($args)))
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
            ->orderByDesc('created_at')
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
            filter: $this->visibleTo($ctx, ReportFilter::fromArgs($args)),
            comparePrevious: (bool) ($args['compare_previous'] ?? true),
        )->execute();
    }

    /**
     * A campaign's whole life, from the moment it was made until now. The range is built here, not
     * from a date: a date is read on the company's clock, and `created_at` is UTC.
     */
    public function campaign(Campaign $campaign): array
    {
        $ctx = $this->actingContext();

        return new BuildCommunicationStatsAction(
            app: $campaign->app,
            company: $campaign->company,
            request: new AnalyticsRequest(
                from: $campaign->created_at->copy(),
                to: Date::now(),
                bucket: AnalyticsBucketEnum::MONTH,
                timezone: AnalyticsRequest::timezoneFor([], $campaign->company),
            ),
            filter: $this->visibleTo($ctx, new ReportFilter(campaignId: $campaign->getId())),
            comparePrevious: false,
        )->execute();
    }

    public function campaignRecipientDelivery(
        CampaignRecipient $recipient,
        array $args,
        GraphQLContext $context,
        ResolveInfo $info
    ): Deferred {
        $onlySentBy = $this->visibleTo($this->actingContext(), new ReportFilter())->userId;

        return BatchLoaderRegistry::instance(
            $info->path,
            static fn (): CampaignRecipientDeliveryLoader => new CampaignRecipientDeliveryLoader($onlySentBy)
        )->load($recipient);
    }

    /**
     * In an app that shows each user only some leads, a teammate who is not an admin sees only the
     * messages they sent: the history carries the lead, the address and what the customer did.
     */
    private function visibleTo(ActingContext $ctx, ReportFilter $filter): ReportFilter
    {
        if ($this->actingThroughAppKeyOnly()
            || $ctx->user->isAdmin()
            || ! LeadFilterEnum::narrowsLeadsPerUser($ctx->app)) {
            return $filter;
        }

        return $filter->onlySentBy($ctx->user->getId());
    }

    private function withOutcome(Builder $query, string $outcome): Builder
    {
        $count = DailyStat::counts()[$outcome]
            ?? throw new ValidationException('Unknown outcome ' . $outcome . '.');
        $condition = $count->condition($query->getModel()->getTable());

        return $query->whereRaw($condition['sql'], $condition['bindings']);
    }
}
