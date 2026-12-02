<?php

declare(strict_types=1);

namespace Tests\Intelligence\Tools;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Deals\Models\Deal;
use Kanvas\Intelligence\Agents\Neuron\Tools\CRM\AddDealNoteTool;
use Kanvas\Social\Messages\Models\Message;
use Tests\TestCase;
use Tests\Traits\MakesFilesystemRows;

class AddDealNoteToolTest extends TestCase
{
    use DatabaseTransactions;
    use MakesFilesystemRows;

    protected array $connectionsToTransact = ['mysql', 'crm', 'intelligence', 'social'];

    private function deal(?Companies $company = null): Deal
    {
        /** @var Deal $deal */
        $deal = Deal::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(($company ?? auth()->user()->getCurrentCompany())->getId())
            ->create();

        return $deal;
    }

    private function tool(): AddDealNoteTool
    {
        $user = auth()->user();

        return new AddDealNoteTool()->withContext(app(Apps::class), $user->getCurrentCompany(), $user);
    }

    public function testWritesTheNoteOnTheDealsThread(): void
    {
        $deal = $this->deal();

        $result = $this->tool()->__invoke(deal_id: $deal->getId(), note: 'Customer agreed to the annual plan.');

        $this->assertSame('success', $result['status']);
        $this->assertSame($deal->getId(), $result['deal_id']);

        $note = Message::query()->find($result['message_id']);

        $this->assertNotNull($note);
        $this->assertStringContainsString('Customer agreed to the annual plan.', (string) $note->message['content']);
        $this->assertSame(auth()->user()->getId(), (int) $note->users_id);
        $this->assertTrue($note->tags()->where('name', 'agent-note')->exists());

        $channel = $note->channels()->first();
        $this->assertSame(Deal::class, $channel?->entity_namespace);
        $this->assertSame((string) $deal->getId(), (string) $channel?->entity_id);
    }

    public function testAFileHandedOverWithTheNoteIsAttachedToIt(): void
    {
        $deal = $this->deal();
        $file = $this->makeFilesystemRow($deal->companies_id, 'call-transcript.txt');

        $result = $this->tool()->__invoke(
            deal_id: $deal->getId(),
            note: 'Call summary attached.',
            filesystem_ids: [$file->getId()],
        );

        $this->assertSame('success', $result['status']);
        $this->assertSame([$file->getId()], array_column($result['files_attached'], 'filesystem_id'));
        $this->assertContains(
            'call-transcript.txt',
            Message::query()->find($result['message_id'])->getFiles()->pluck('name')->all(),
        );
    }

    public function testEmptyNoteIsRejected(): void
    {
        $result = $this->tool()->__invoke(deal_id: $this->deal()->getId(), note: '   ');

        $this->assertSame('error', $result['status']);
        $this->assertArrayNotHasKey('message_id', $result);
    }

    public function testADealOfAnotherCompanyIsRefused(): void
    {
        $foreign = $this->deal(Companies::factory()->create());

        $result = $this->tool()->__invoke(deal_id: $foreign->getId(), note: 'Should never be written.');

        $this->assertSame('error', $result['status']);
        $this->assertArrayNotHasKey('message_id', $result);
    }
}
