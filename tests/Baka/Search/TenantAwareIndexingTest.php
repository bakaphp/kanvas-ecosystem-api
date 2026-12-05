<?php

declare(strict_types=1);

namespace Tests\Baka\Search;

use Baka\Search\Jobs\TenantAwareMakeSearchable;
use Baka\Search\Jobs\TenantAwareRemoveFromSearch;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Kanvas\Apps\Models\Apps;
use Kanvas\Users\Models\Users;
use Laravel\Scout\Scout;
use Override;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;

/**
 * Queued Scout indexing resolves the engine via app(Apps::class), which in a worker is NOT the
 * dispatching tenant — so without capturing + rebinding the app, queued index writes silently
 * route to the wrong / Null engine. These lock the tenant capture + job registration.
 */
final class TenantAwareIndexingTest extends TestCase
{
    public function testScoutUsesTheTenantAwareJobs(): void
    {
        $this->assertSame(TenantAwareMakeSearchable::class, Scout::$makeSearchableJob);
        $this->assertSame(TenantAwareRemoveFromSearch::class, Scout::$removeFromSearchJob);
    }

    public function testMakeSearchableCapturesCurrentAppAtDispatch(): void
    {
        $app = app(Apps::class);

        $job = new TenantAwareMakeSearchable(new Collection());

        $this->assertSame($app->getId(), $job->appId);
    }

    public function testRemoveFromSearchCapturesCurrentAppAtDispatch(): void
    {
        $app = app(Apps::class);

        $job = new TenantAwareRemoveFromSearch(new Collection());

        $this->assertSame($app->getId(), $job->appId);
    }

    /**
     * The job rebinds the app for engine resolution but must NOT touch the Bouncer scope — Scout can
     * run inline on the sync queue while the caller holds a company-scoped scope (e.g. saving a Role
     * during permission setup). overwriteAppService() would reset it to company 0 and corrupt them.
     */
    public function testHandleDoesNotResetTheBouncerScope(): void
    {
        $scope = 'app_' . app(Apps::class)->getId() . '_company_999';
        Bouncer::scope()->to($scope);

        new TenantAwareMakeSearchable(new Collection())->handle();

        $this->assertSame($scope, Bouncer::scope()->get());
    }

    public function testRepeatSavesOfARowQueueOneJobWhileItWaits(): void
    {
        Queue::fake();
        $user = $this->unsavedUser();

        $user->queueMakeSearchable(new Collection([$user]));
        $user->queueMakeSearchable(new Collection([$user]));
        $user->queueRemoveFromSearch(new Collection([$user]));
        $user->queueRemoveFromSearch(new Collection([$user]));

        Queue::assertPushed(TenantAwareMakeSearchable::class, 1);
        Queue::assertPushed(TenantAwareRemoveFromSearch::class, 1);
    }

    public function testDifferentRowsQueueTheirOwnJobs(): void
    {
        Queue::fake();
        $first = $this->unsavedUser();
        $second = $this->unsavedUser();

        $first->queueMakeSearchable(new Collection([$first]));
        $second->queueMakeSearchable(new Collection([$second]));
        $first->queueMakeSearchable(new Collection([$first, $second]));

        Queue::assertPushed(TenantAwareMakeSearchable::class, 3);
    }

    public function testTheSameRowsForAnotherAppAreAnotherJob(): void
    {
        $user = $this->unsavedUser();
        $job = new TenantAwareMakeSearchable(new Collection([$user]));
        $otherApp = new TenantAwareMakeSearchable(new Collection([$user]));
        $otherApp->appId = $job->appId + 1;

        $this->assertNotSame($job->uniqueId(), $otherApp->uniqueId());
    }

    /**
     * Unique only while waiting: a save that lands while the job is indexing must still queue its
     * own job, or that change never reaches the index.
     */
    public function testTheLockDropsWhenTheJobStartsNotWhenItEnds(): void
    {
        $this->assertInstanceOf(
            ShouldBeUniqueUntilProcessing::class,
            new TenantAwareMakeSearchable(new Collection())
        );
        $this->assertInstanceOf(
            ShouldBeUniqueUntilProcessing::class,
            new TenantAwareRemoveFromSearch(new Collection())
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        if (Queue::getFacadeRoot() instanceof QueueFake) {
            $lock = new UniqueLock(app(Cache::class));

            foreach ([TenantAwareMakeSearchable::class, TenantAwareRemoveFromSearch::class] as $class) {
                Queue::pushed($class)->each(fn ($job) => $lock->release($job));
            }
        }

        parent::tearDown();
    }

    private function unsavedUser(): Users
    {
        $user = new Users();
        $user->id = random_int(900_000_000, 999_999_999);

        return $user;
    }
}
