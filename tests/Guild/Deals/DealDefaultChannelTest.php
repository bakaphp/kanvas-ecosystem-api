<?php

declare(strict_types=1);

namespace Tests\Guild\Deals;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Tests\TestCase;

final class DealDefaultChannelTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'crm', 'social'];

    public function testANewDealGetsItsOwnDefaultChannel(): void
    {
        Queue::fake();

        $deal = Deal::factory()
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create();

        $createdWithTheDeal = $deal->defaultChannel()->firstOrFail();

        $this->assertSame(Deal::class, $createdWithTheDeal->entity_namespace);
        $this->assertSame((string) $deal->uuid, $createdWithTheDeal->slug);
        $this->assertSame(ChannelNameEnum::DEFAULT->value, $createdWithTheDeal->name);
        $this->assertSame($createdWithTheDeal->getId(), $deal->findOrCreateDefaultChannel()->getId());
    }
}
