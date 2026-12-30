<?php

declare(strict_types=1);

namespace Tests\Guild\Customers;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Factories\PeopleFactory;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\PeopleChannelService;
use Kanvas\Guild\Leads\Enums\LeadMessageTypeEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Channels\Enums\ChannelNameEnum;
use Tests\TestCase;

final class PeopleDefaultChannelTest extends TestCase
{
    use DatabaseTransactions;

    protected array $connectionsToTransact = ['mysql', 'crm', 'social'];

    public function testANewPersonGetsADefaultChannelBesideTheNotesChannel(): void
    {
        $people = $this->seedPeople();

        $channel = $people->findDefaultChannel();

        $this->assertNotNull($channel);
        $this->assertSame((string) $people->uuid, $channel->slug);
        $this->assertSame(ChannelNameEnum::DEFAULT->value, $channel->name);
        $this->assertSame(People::class, $channel->entity_namespace);
        $this->assertNotSame($people->notes->getId(), $channel->getId());
    }

    public function testANoteLandsOnTheDefaultChannelOnly(): void
    {
        $user = auth()->user();
        $people = $this->seedPeople();
        $conversation = new PeopleChannelService()->findOrCreateForPeople(
            $people,
            app(Apps::class),
            $user->getCurrentCompany(),
            $user
        );

        $note = new RecordPeopleNoteAction($people)->execute('Called, left a voicemail', 'note', $user);

        $this->assertNotNull($note);
        $this->assertSame($user->getId(), (int) $note->users_id);
        $this->assertTrue($people->findDefaultChannel()->messages()->whereKey($note->getId())->exists());
        $this->assertFalse($people->notes->messages()->whereKey($note->getId())->exists());
        $this->assertFalse($conversation->messages()->whereKey($note->getId())->exists());
    }

    public function testAnAiControlNoteLandsOnTheDefaultChannel(): void
    {
        $people = $this->seedPeople();

        $note = new RecordPeopleNoteAction($people)->recordAiControl('AI Off, Follow-Up On.');

        $this->assertSame(LeadMessageTypeEnum::AI_CONTROL->value, $note->messageType->verb);
        $this->assertTrue($people->findDefaultChannel()->messages()->whereKey($note->getId())->exists());
        $this->assertSame(0, $people->notes->messages()->count());
    }

    public function testAPersonCreatedBeforeTheChannelExistedGetsOneOnTheFirstNote(): void
    {
        $people = $this->seedPeople();
        $people->findDefaultChannel()->forceDelete();
        $this->assertNull($people->findDefaultChannel(), 'fixture must look like an older person');

        $note = new RecordPeopleNoteAction($people)->execute('First note on an older contact');

        $channel = $people->findDefaultChannel();
        $this->assertNotNull($channel);
        $this->assertTrue($channel->messages()->whereKey($note->getId())->exists());
        $this->assertSame(1, $people->socialChannels()->where('slug', (string) $people->uuid)->count());
    }

    public function testOnlyAPersonsDefaultChannelIsInternal(): void
    {
        $people = $this->seedPeople();
        $lead = Lead::factory()
            ->withAppId($people->apps_id)
            ->withCompanyId($people->companies_id)
            ->withPeopleId($people->getId())
            ->create();

        $this->assertTrue($people->findDefaultChannel()->isInternalChannel());
        $this->assertFalse($lead->findOrCreateDefaultChannel()->isInternalChannel());
    }

    private function seedPeople(): People
    {
        $user = auth()->user();

        return PeopleFactory::new()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->withUserId($user->getId())
            ->create();
    }
}
