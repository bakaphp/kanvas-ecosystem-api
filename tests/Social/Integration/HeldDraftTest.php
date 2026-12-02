<?php

declare(strict_types=1);

namespace Tests\Social\Integration;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Kanvas\Apps\Models\Apps;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\HeldDraft;
use Kanvas\Social\MessagesTypes\Services\MessageTypeService;
use Mockery;
use Tests\TestCase;

/**
 * A held draft ends delivered or withdrawn, and whichever comes second must see what the first did.
 */
final class HeldDraftTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'social'];

    public function testAHeldDraftIsDeliveredAsItIsStoredNow(): void
    {
        $draft = $this->heldDraft();
        $loadedEarlier = Message::query()->findOrFail($draft->getId());
        $draft->addMessage(['content' => 'Edited since it was loaded']);

        $sent = null;
        $delivered = HeldDraft::deliver($loadedEarlier, function (Message $current) use (&$sent): void {
            $sent = $current->message['content'];
        });

        $this->assertTrue($delivered);
        $this->assertSame('Edited since it was loaded', $sent);
    }

    public function testAWithdrawnDraftIsNotDeliveredByWhoeverLoadedItBefore(): void
    {
        $draft = $this->heldDraft();
        $loadedEarlier = Message::query()->findOrFail($draft->getId());

        $this->assertNull(HeldDraft::withdraw($draft), 'nothing had left');

        $delivered = HeldDraft::deliver($loadedEarlier, fn () => $this->fail('a withdrawn draft was sent'));

        $this->assertFalse($delivered);
        $this->assertNull(Message::query()->find($draft->getId()));
    }

    public function testADraftThatAlreadyLeftIsKeptAndHandedBackAsItIs(): void
    {
        $draft = $this->heldDraft();
        $loadedEarlier = Message::query()->findOrFail($draft->getId());
        $draft->setUnlock();

        $left = HeldDraft::withdraw($loadedEarlier);

        $this->assertNotNull($left);
        $this->assertFalse($left->isLocked());
        $this->assertNotNull(Message::query()->find($draft->getId()));
    }

    /**
     * A delivery that cannot be waited out may be about to finish, or its process may be dead. Either
     * way nothing says the draft left, and it must not go out later.
     */
    public function testAWithdrawalThatCannotGetTheDraftLeavesItMarkedAndUnsent(): void
    {
        $draft = $this->heldDraft();
        $this->someoneElseHoldsTheDraft();

        $left = HeldDraft::withdraw($draft);

        $this->assertNull($left, 'a timeout does not establish that the draft left');
        $this->assertNotNull(Message::query()->find($draft->getId()), 'and it is not deleted under a send');
        $this->assertTrue($draft->fresh()->hasTag([HeldDraft::WITHDRAWN_TAG]));
    }

    public function testADraftMarkedWithdrawnIsDiscardedByTheNextDelivery(): void
    {
        $draft = $this->heldDraft();
        $draft->addTag(HeldDraft::WITHDRAWN_TAG);

        $delivered = HeldDraft::deliver($draft, fn () => $this->fail('a withdrawn draft was sent'));

        $this->assertFalse($delivered);
        $this->assertNull(Message::query()->find($draft->getId()));
    }

    private function someoneElseHoldsTheDraft(): void
    {
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('block')->andThrow(new LockTimeoutException());

        // Around the real manager: tagging the draft and the model cache go through the cache too.
        $cache = Mockery::mock(Cache::getFacadeRoot())->makePartial();
        $cache->shouldReceive('lock')->andReturn($lock);
        Cache::swap($cache);
    }

    private function heldDraft(): Message
    {
        $app = app(Apps::class);
        $company = auth()->user()->getCurrentCompany();

        $draft = Message::factory()
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withMessageType(MessageTypeService::getOrCreate($app, 'twilio-sms'))
            ->create(['message' => ['content' => 'Hi Pat! Want to bring the truck by?', 'from_me' => true]]);
        $draft->setLock();

        return $draft;
    }
}
