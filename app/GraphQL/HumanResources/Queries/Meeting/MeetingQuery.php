<?php

declare(strict_types=1);

namespace App\GraphQL\HumanResources\Queries\Meeting;

use App\GraphQL\Concerns\ResolvesActingContext;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Apps\Models\Apps;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Search\MeetingSearchService;
use Kanvas\HumanResources\Meetings\Sharing\Actions\GetMeetingByShareTokenAction;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingListScopeEnum;

class MeetingQuery
{
    use ResolvesActingContext;

    /**
     * `MINE` is the list as it was before meetings could be shared, built from the same three scopes
     * the query named then. The other scopes read one company by id, the request's. `search` only
     * narrows whichever scope was asked for.
     */
    public function list(mixed $root, array $request): Builder
    {
        $meetings = $this->inScope($request);
        $search = Str::trimToNull($request['search'] ?? null);

        if ($search === null) {
            return $meetings;
        }

        $ctx = $this->actingContext();

        return new MeetingSearchService($ctx->user, $ctx->company, $ctx->app)->applyTerm($meetings, $search);
    }

    private function inScope(array $request): Builder
    {
        $scope = MeetingListScopeEnum::tryFrom((string) ($request['scope'] ?? '')) ?? MeetingListScopeEnum::MINE;

        if ($scope === MeetingListScopeEnum::MINE) {
            return Meeting::query()->fromApp()->fromCompany()->fromUser($request);
        }

        $ctx = $this->actingContext();

        return match ($scope) {
            MeetingListScopeEnum::SHARED_WITH_ME => Meeting::query()->sharedWith($ctx->user, $ctx->company, $ctx->app),
            MeetingListScopeEnum::COMPANY => Meeting::query()->publishedToCompany($ctx->user, $ctx->company, $ctx->app),
            MeetingListScopeEnum::ALL => Meeting::query()->visibleTo($ctx->user, $ctx->company, $ctx->app),
        };
    }

    public function isOwner(Meeting $meeting): bool
    {
        return $meeting->isOwnedBy(auth()->user());
    }

    /**
     * Public: the token is the only credential. The app is the request's, so a link of another app
     * opens nothing.
     */
    public function sharedByToken(mixed $root, array $request): Meeting
    {
        return new GetMeetingByShareTokenAction(app(Apps::class), (string) $request['token'])->execute();
    }
}
