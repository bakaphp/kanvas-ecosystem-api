<?php

declare(strict_types=1);

namespace Tests\Connectors\Unit\HubSpot;

use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\HubSpot\Actions\PushLeadAction;
use Kanvas\Connectors\HubSpot\Actions\PushLeadNoteAction;
use Kanvas\Connectors\HubSpot\Contracts\HubSpotApiInterface;
use Kanvas\Connectors\HubSpot\Enums\CustomFieldEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Social\Messages\Models\Message;
use Mockery;
use Tests\TestCase;

final class HubSpotSyncActionsTest extends TestCase
{
    public function testItCreatesAHubSpotContactForANewLead(): void
    {
        $lead = Mockery::mock(Lead::class)->makePartial();
        $lead->setRawAttributes(['is_deleted' => 0, 'email' => 'person@example.test']);
        $lead->setRelation('company', Mockery::mock(Companies::class));
        $lead->setRelation('people', null);
        $lead->setRelation('organization', null);
        $lead->shouldReceive('get')->with(CustomFieldEnum::CONTACT_ID->value)->andReturn('');
        $lead->shouldReceive('set')->with(CustomFieldEnum::CONTACT_ID->value, 'contact-123')->once();

        $client = Mockery::mock(HubSpotApiInterface::class);
        $client->shouldReceive('request')
            ->once()
            ->with('post', '/crm/v3/objects/contacts', ['properties' => ['email' => 'person@example.test']])
            ->andReturn(['id' => 'contact-123']);

        $result = new PushLeadAction($lead, $client)->execute();

        $this->assertSame(['created' => true, 'id' => 'contact-123'], $result);
    }

    public function testItUpdatesAndDeletesTheLinkedHubSpotContact(): void
    {
        $lead = Mockery::mock(Lead::class)->makePartial();
        $lead->setRawAttributes(['is_deleted' => 0, 'email' => 'person@example.test']);
        $lead->setRelation('company', Mockery::mock(Companies::class));
        $lead->setRelation('people', null);
        $lead->setRelation('organization', null);
        $lead->shouldReceive('get')->with(CustomFieldEnum::CONTACT_ID->value)->andReturn('contact-123');

        $client = Mockery::mock(HubSpotApiInterface::class);
        $client->shouldReceive('request')
            ->once()
            ->with(
                'patch',
                '/crm/v3/objects/contacts/contact-123',
                ['properties' => ['email' => 'person@example.test']],
            )
            ->andReturn([]);

        $this->assertSame(['updated' => true, 'id' => 'contact-123'], new PushLeadAction($lead, $client)->execute());

        $lead->setAttribute('is_deleted', 1);
        $client->shouldReceive('request')
            ->once()
            ->with('delete', '/crm/v3/objects/contacts/contact-123')
            ->andReturn([]);

        $this->assertSame(['deleted' => true, 'id' => 'contact-123'], new PushLeadAction($lead, $client)->execute());
    }

    public function testItCreatesNotesAndSkipsInboundHubSpotNotes(): void
    {
        $lead = Mockery::mock(Lead::class)->makePartial();
        $lead->setRelation('company', Mockery::mock(Companies::class));
        $lead->shouldReceive('get')->with(CustomFieldEnum::CONTACT_ID->value)->andReturn('contact-123');

        $message = Mockery::mock(Message::class)->makePartial();
        $message->setRawAttributes(['slug' => 'kanvas-note', 'created_at' => now()]);
        $message->shouldReceive('contentText')->andReturn('Call back tomorrow');
        $message->shouldReceive('saveQuietly')->once()->andReturn(true);

        $client = Mockery::mock(HubSpotApiInterface::class);
        $client->shouldReceive('request')
            ->once()
            ->with(
                'post',
                '/crm/v3/objects/notes',
                Mockery::on(
                    fn (array $body): bool => $body['properties']['hs_note_body'] === 'Call back tomorrow',
                ),
            )
            ->andReturn(['id' => 'note-456']);
        $client->shouldReceive('request')
            ->once()
            ->with('put', '/crm/v4/objects/notes/note-456/associations/contacts/contact-123/202')
            ->andReturn([]);

        $this->assertSame(
            ['created' => true, 'id' => 'note-456'],
            new PushLeadNoteAction($message, $lead, $client)->execute(),
        );
        $this->assertSame(CustomFieldEnum::NOTE_SLUG_PREFIX . 'note-456', $message->slug);
        $this->assertSame(
            ['message' => 'Inbound HubSpot note; echo skipped'],
            new PushLeadNoteAction($message, $lead, $client)->execute(),
        );

        $inboundMessage = Mockery::mock(Message::class)->makePartial();
        $inboundMessage->setAttribute('slug', CustomFieldEnum::NOTE_SLUG_PREFIX . 'note-456');

        $this->assertSame(
            ['message' => 'Inbound HubSpot note; echo skipped'],
            new PushLeadNoteAction($inboundMessage, $lead, $client)->execute(),
        );
    }
}
