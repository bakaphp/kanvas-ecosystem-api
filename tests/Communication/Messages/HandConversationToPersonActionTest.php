<?php

declare(strict_types=1);

namespace Tests\Communication\Messages;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Communication\Messages\Actions\HandConversationToPersonAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;
use Tests\Communication\Concerns\BuildsCommunicationFixtures;
use Tests\TestCase;

final class HandConversationToPersonActionTest extends TestCase
{
    use BuildsCommunicationFixtures;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'workflow', 'crm', 'social'];

    public function testAConversationUnderTheLegacyLeadNamespaceIsHandedOver(): void
    {
        $person = $this->personWithCellphone('+18095550911');
        $conversation = $this->conversationChannel($this->leadOf($person));
        $conversation->forceFill(['entity_namespace' => SystemModules::getLegacyNamespace(Lead::class)])
            ->saveOrFail();

        new HandConversationToPersonAction($conversation, (int) $person->getId())
            ->execute($this->leadOf($person));

        $conversation->refresh();

        $this->assertSame(People::class, $conversation->entity_namespace);
        $this->assertSame($person->getId(), (int) $conversation->entity_id);
    }

    public function testAMessageAboutNoLeadHandsOverAConversationALeadOwns(): void
    {
        $person = $this->personWithCellphone('+18095550912');
        $conversation = $this->conversationChannel($this->leadOf($person));

        new HandConversationToPersonAction($conversation, (int) $person->getId())->execute(null);

        $conversation->refresh();

        $this->assertSame(People::class, $conversation->entity_namespace);
        $this->assertSame($person->getId(), (int) $conversation->entity_id);
    }

    public function testAConversationNoLeadOwnsStaysAsFound(): void
    {
        $owner = $this->personWithCellphone('+18095550913');
        $other = $this->personWithCellphone('+18095550914');
        $conversation = $this->conversationChannel($this->leadOf($owner));
        $conversation->forceFill(['entity_namespace' => People::class, 'entity_id' => $owner->getId()])
            ->saveOrFail();

        new HandConversationToPersonAction($conversation, (int) $other->getId())
            ->execute($this->leadOf($other));

        $conversation->refresh();

        $this->assertSame(People::class, $conversation->entity_namespace);
        $this->assertSame($owner->getId(), (int) $conversation->entity_id);
    }

    public function testAConversationAnotherPersonsLeadOwnsKeepsItsOwner(): void
    {
        $owner = $this->personWithCellphone('+18095550915');
        $sharingThePhone = $this->personWithCellphone('+18095550915');
        $ownersLead = $this->leadOf($owner);
        $conversation = $this->conversationChannel($ownersLead);

        new HandConversationToPersonAction($conversation, (int) $sharingThePhone->getId())
            ->execute($this->leadOf($sharingThePhone));

        $conversation->refresh();

        $this->assertSame(Lead::class, $conversation->entity_namespace);
        $this->assertSame($ownersLead->getId(), (int) $conversation->entity_id);
    }
}
