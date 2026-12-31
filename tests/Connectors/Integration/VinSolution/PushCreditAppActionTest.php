<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Kanvas\Connectors\VinSolution\Actions\PushCreditAppAction;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Social\Messages\Models\Message;
use Tests\TestCase;

final class PushCreditAppActionTest extends TestCase
{
    public function testInvalidIdSkipsBeforeDealerLookup(): void
    {
        foreach ([null, '', 0, -1, '0', '12invalid', true, []] as $id) {
            $person = $this->createStub(People::class);
            $person->method('get')->willReturn($id);
            $action = $this->getMockBuilder(PushCreditAppAction::class)->setConstructorArgs([$person, new Message()])
                ->onlyMethods(['contacts'])->getMock();
            $action->expects($this->never())->method('contacts');
            $this->assertNull($action->execute());
        }
    }
}
