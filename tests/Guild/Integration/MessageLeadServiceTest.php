<?php

declare(strict_types=1);

namespace Tests\Guild\Integration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Services\MessageLeadService;
use Kanvas\Social\Messages\Models\Message;
use Tests\TestCase;

final class MessageLeadServiceTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'social', 'crm', 'ecosystem'];

    public function testLinkedLeadWinsOverThePersonsOwn(): void
    {
        $linked = $this->createLead();
        $newer = $this->createLead($linked->people);

        $message = $this->createMessage();
        $linked->people->notes->addMessage($message, auth()->user());
        $message->addEntity($linked);

        $this->assertGreaterThan($linked->getId(), $newer->getId());
        $this->assertSame($linked->getId(), new MessageLeadService($message->fresh())->lead()?->getId());
    }

    public function testNoteOnAPersonResolvesTheirLeadAndNotesChannel(): void
    {
        $lead = $this->createLead();
        $message = $this->createMessage();
        $lead->people->notes->addMessage($message, auth()->user());

        $service = new MessageLeadService($message->fresh());

        $this->assertSame($lead->getId(), $service->lead()?->getId());
        $this->assertSame($lead->people->notes->getId(), $service->personNotesChannel()?->getId());
    }

    public function testAgentAnswerOnAPersonsNotesResolvesNothing(): void
    {
        $lead = $this->createLead();
        $message = $this->createMessage(['content' => 'Here is what I found', 'from_ia' => true]);
        $lead->people->notes->addMessage($message, auth()->user());

        $service = new MessageLeadService($message->fresh());

        $this->assertNull($service->lead());
        $this->assertNull($service->personNotesChannel());
    }

    public function testMessageOnNoChannelResolvesNothing(): void
    {
        $this->assertNull(new MessageLeadService($this->createMessage()->fresh())->lead());
    }

    private function createLead(?People $people = null): Lead
    {
        $user = auth()->user();
        $app = app(Apps::class);
        $company = $user->getCurrentCompany();

        $people ??= People::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->create();

        return Lead::factory()
            ->withUserId($user->getId())
            ->withAppId($app->getId())
            ->withCompanyId($company->getId())
            ->withPeopleId($people->getId())
            ->create();
    }

    private function createMessage(array $body = ['content' => 'Wants the blue one']): Message
    {
        return Message::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId(auth()->user()->getCurrentCompany()->getId())
            ->create(['message' => $body]);
    }
}
