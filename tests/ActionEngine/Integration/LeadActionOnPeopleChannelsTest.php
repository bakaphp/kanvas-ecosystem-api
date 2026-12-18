<?php

declare(strict_types=1);

namespace Tests\ActionEngine\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\ActionEngine\Engagements\Actions\AttachLeadActionToPeopleChannelsAction;
use Kanvas\ActionEngine\Engagements\Actions\CreateEngagementAction;
use Kanvas\ActionEngine\Engagements\DataTransferObject\Engagement as EngagementData;
use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Enums\ActionStatusEnum;
use Kanvas\ActionEngine\Support\Setup;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Events\ChannelMessageAttachedEvent;
use Kanvas\Social\Messages\Models\Message;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * An action sent on a lead is the same message on the lead's default channel, on its person's and on
 * the co-buyer's it was sent to.
 *
 * Serial: Setup writes the global `companies_id = 0` actions row every process shares.
 */
#[Group('serial')]
final class LeadActionOnPeopleChannelsTest extends TestCase
{
    use DatabaseTransactions;

    private const string BACKFILL = 'kanvas-action-engine:backfill-lead-actions-on-people-channels';

    protected $connectionsToTransact = [null, 'ecosystem', 'action_engine', 'crm', 'social'];

    private Apps $currentApp;
    private Companies $company;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);
        $this->company = auth()->user()->getCurrentCompany();

        Queue::fake();

        $this->lead = Lead::factory()
            ->withAppAndCompany($this->currentApp->getId(), $this->company->getId())
            ->create();
        $this->lead->companies_branches_id = $this->company->defaultBranch()->firstOrFail()->getId();
        $this->lead->saveOrFail();

        new Setup($this->currentApp, auth()->user(), $this->company)->run();
    }

    public function testAnActionSentToTheLeadsPersonIsOnTheLeadAndOnThePerson(): void
    {
        $message = $this->sendAction()->message;

        $this->assertTrue($this->isOnDefaultChannelOf($this->lead, $message));
        $this->assertTrue($this->isOnDefaultChannelOf($this->lead->people, $message));
        $this->assertCount(2, $message->channels);
    }

    public function testAnActionSentToACoBuyerIsOnTheLeadItsPersonAndTheCoBuyer(): void
    {
        $coBuyer = $this->person();

        $message = $this->sendAction($coBuyer)->message;

        $this->assertTrue($this->isOnDefaultChannelOf($this->lead, $message));
        $this->assertTrue($this->isOnDefaultChannelOf($this->lead->people, $message));
        $this->assertTrue($this->isOnDefaultChannelOf($coBuyer, $message));
        $this->assertCount(3, $message->channels);
    }

    public function testTheActionIsPostedOnceOnTheLeadAndOnlyAttachedToThePeople(): void
    {
        Event::fake([ChannelMessageAttachedEvent::class]);

        $message = $this->sendAction($this->person())->message;

        Event::assertDispatchedTimes(ChannelMessageAttachedEvent::class, 1);
        $this->assertSame(
            (string) $this->lead->uuid,
            $message->channels->first()->slug,
            'the lead\'s channel stays the one the action was written on',
        );
        $this->assertSame(
            $message->getId(),
            (int) $this->lead->people->findDefaultChannel()->refresh()->last_message_id,
        );
    }

    public function testAPersonOfAnotherCompanyIsLeftOut(): void
    {
        $message = $this->sendAction()->message;
        $outsider = $this->person();
        $outsider->companies_id = $this->company->getId() + 1;

        $people = new AttachLeadActionToPeopleChannelsAction($this->lead, $outsider, $message)->people();

        $this->assertSame([$this->lead->people->getId()], $people->map->getId()->all());
    }

    public function testTheBackfillFilesAnOldActionOnItsPeopleOnce(): void
    {
        $coBuyer = $this->person();
        $message = $this->sendAction($coBuyer)->message;
        $this->lead->people->findDefaultChannel()->messages()->detach($message->getId());
        $coBuyer->findDefaultChannel()->messages()->detach($message->getId());
        $options = ['--apps_id' => $this->currentApp->getId(), '--companies_id' => $this->company->getId()];

        $this->artisan(self::BACKFILL, $options + ['--dry-run' => true])->assertExitCode(0);
        $this->assertFalse($this->isOnDefaultChannelOf($coBuyer, $message));

        $this->artisan(self::BACKFILL, $options)->assertExitCode(0);
        $this->artisan(self::BACKFILL, $options)->assertExitCode(0);

        $this->assertTrue($this->isOnDefaultChannelOf($this->lead->people, $message));
        $this->assertTrue($this->isOnDefaultChannelOf($coBuyer, $message));
        $this->assertCount(3, $message->refresh()->channels);
    }

    public function testTheBackfillFilesAnActionWithNoRecordedPersonOnTheLeadsPerson(): void
    {
        $engagement = $this->sendAction();
        $this->lead->people->findDefaultChannel()->messages()->detach($engagement->message->getId());
        Engagement::query()->whereKey($engagement->getId())->update(['people_id' => null]);

        $this->artisan(self::BACKFILL, ['--apps_id' => $this->currentApp->getId()])->assertExitCode(0);

        $this->assertTrue($this->isOnDefaultChannelOf($this->lead->people, $engagement->message));
    }

    public function testTheBackfillNeedsAnApp(): void
    {
        $this->artisan(self::BACKFILL)->assertExitCode(1);
    }

    private function sendAction(?People $sentTo = null): Engagement
    {
        return new CreateEngagementAction(
            EngagementData::from(
                $this->currentApp,
                $this->company,
                auth()->user(),
                $this->lead,
                [
                    'action' => ActionEnum::SYNC->value,
                    'request_id' => Str::uuid()->toString(),
                    'source' => 'test',
                    'status' => ActionStatusEnum::SENT->value,
                    'data' => ['foo' => 'bar'],
                ],
                $sentTo
            )
        )->execute();
    }

    private function person(): People
    {
        return People::factory()
            ->withAppId($this->currentApp->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId(auth()->user()->getId())
            ->create();
    }

    private function isOnDefaultChannelOf(Lead|People $entity, Message $message): bool
    {
        return (bool) $entity->findDefaultChannel()
            ?->messages()
            ->where('messages.id', $message->getId())
            ->exists();
    }
}
